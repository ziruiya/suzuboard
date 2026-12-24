<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\SendEmailJob;
use App\Models\GuestIdentity;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Guest support channel (2026-12-18): lets an unauthenticated visitor
 * leave a message through the floating support widget.
 *
 * Identity model: after the visitor proves mailbox ownership with the
 * regular email verification code (sent by the unchanged
 * passport/comm/sendEmailVerify endpoint, Turnstile included), the
 * service finds-or-creates a shadow account — an ordinary v2_user row
 * flagged by a v2_guest_identity row — and issues credentials through
 * the exact login mechanism (AuthService::generateAuthData). From that
 * point the conversation is an ordinary ticket: the widget talks to
 * /api/v1/user/ticket and the Telegram ticket bridge needs no changes.
 *
 * Hard boundary: an email that belongs to a NON-guest account is
 * refused everywhere in this service. A guest credential is a login
 * credential; it must never become a takeover path for a real account.
 */
class GuestSupportService
{
    /** Fixed server-side subject; the ticket bridge prints it, which is
     *  how staff tell guest tickets from logged-in ones at a glance. */
    public const SUBJECT = '游客咨询';

    public const LEVEL = 0;

    /** Failed attempts allowed per issued code; the 5th failure burns it. */
    public const MAX_CODE_ATTEMPTS = 5;

    /** Attempt counter lifetime, aligned with the code TTL (300s). */
    public const CODE_ATTEMPT_WINDOW = 300;

    /** Minimum seconds between two reply-notification emails per ticket. */
    public const DOORBELL_INTERVAL = 3600;

    /**
     * Verify an email code against the same cache entry registration
     * uses. Throws ApiException on any failure; counts attempts and
     * burns the code once the attempt budget is exhausted.
     */
    public function verifyEmailCode(string $email, string $code): void
    {
        $cached = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        if ($cached === null) {
            // No live code (chief review P2-1): never count here.
            // Counting codeless attempts would let anyone pre-poison
            // the counter for an address they do not own and lock the
            // mailbox holder out of the guest channel.
            throw new ApiException(__('Incorrect email verification code'));
        }

        // The counter is bound to this code instance: a freshly
        // issued code hashes to a different key and starts at zero,
        // so a burned code can never lock out its replacement.
        $attemptsKey = $this->codeAttemptsKey($email, (string) $cached);
        if ((int) Cache::get($attemptsKey, 0) >= self::MAX_CODE_ATTEMPTS) {
            throw new ApiException(__('Verification code has been locked, please request a new one'));
        }

        if (!hash_equals((string) $cached, $code)) {
            // F-P-21-10: atomic counting. The previous get/+1/put
            // read-modify-write let parallel guesses overwrite each
            // other, stretching the burn budget past MAX_CODE_ATTEMPTS.
            // add() seeds a missing counter at 0 with the window TTL;
            // increment() then bumps it atomically in the store.
            Cache::add($attemptsKey, 0, self::CODE_ATTEMPT_WINDOW);
            $attempts = (int) Cache::increment($attemptsKey);
            if ($attempts >= self::MAX_CODE_ATTEMPTS) {
                Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $email));
            }
            throw new ApiException(__('Incorrect email verification code'));
        }
    }

    /** Consume the code (and its attempt counter) after a success. */
    public function consumeEmailCode(string $email): void
    {
        $cached = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        if ($cached !== null) {
            Cache::forget($this->codeAttemptsKey($email, (string) $cached));
        }
        Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        // Pre-P2-1 email-only counter key: clear any stale survivor.
        Cache::forget(CacheKey::get('GUEST_SUPPORT_CODE_ATTEMPTS', $email));
    }

    /** Attempt-counter key for one issued code instance. */
    private function codeAttemptsKey(string $email, string $code): string
    {
        return CacheKey::get('GUEST_SUPPORT_CODE_ATTEMPTS', $email . ':' . hash('sha256', $code));
    }

    /**
     * First message (or a follow-up while no ticket is open): resolves
     * the guest identity for $email and stores the message. An existing
     * open ticket is appended to — TicketService::createTicket enforces
     * one open ticket per user, and a guest is no exception.
     *
     * @return array{0: User, 1: Ticket}
     */
    public function submit(string $email, string $message): array
    {
        return DB::transaction(function () use ($email, $message) {
            // F-P-21-11: the registered-account check and the guest
            // lookup used to run OUTSIDE the transaction on a stale
            // snapshot (check-then-act): two concurrent submits for
            // the same new email both saw "no user" and both walked
            // into createGuestUser, the loser surfacing a raw DB
            // unique-constraint error instead of a clean outcome.
            // The lookup now happens inside the transaction under a
            // row lock, so the second submit serialises behind the
            // first and sees the committed guest row.
            $existing = User::byEmail($email)->lockForUpdate()->first();
            if ($existing && !GuestIdentity::isGuest($existing->id)) {
                throw new ApiException(__('This email is already registered, please log in to contact support'));
            }
            $user = $existing ?? $this->createGuestUser($email);

            $ticketService = new TicketService();
            $open = Ticket::where('user_id', $user->id)
                ->where('status', Ticket::STATUS_OPENING)
                ->orderBy('id', 'DESC')
                ->first();
            if ($open) {
                // Design section 4 promises ticket_must_wait_reply
                // binds guests on every path (chief review P2-3). The
                // widget reply endpoint enforces it in TicketController,
                // but this branch calls TicketService::reply directly,
                // so the same check is applied here: while the last
                // word on the open ticket is the guest's own, a create
                // carrying a fresh code may not append either. The
                // refusal text mirrors TicketController verbatim.
                if ((int) admin_setting('ticket_must_wait_reply', 0)) {
                    $last = TicketMessage::where('ticket_id', $open->id)
                        ->orderBy('id', 'DESC')
                        ->first();
                    if ($last && (int) $last->user_id === (int) $user->id) {
                        throw new ApiException(__('Please wait for the technical enginneer to reply'));
                    }
                }
                if (!$ticketService->reply($open, $message, $user->id)) {
                    throw new ApiException(__('Message send failed, please try again later'));
                }
                return [$user, $open];
            }

            $ticket = $ticketService->createTicket($user->id, self::SUBJECT, self::LEVEL, $message);
            return [$user, $ticket];
        });
    }

    /**
     * Returning guest: the identity must already exist as a guest.
     * Registered accounts and unknown emails are both refused (with a
     * distinguishing message for the registered case, which the
     * registration page already makes public information).
     */
    public function access(string $email): User
    {
        $user = User::byEmail($email)->first();
        if ($user && !GuestIdentity::isGuest($user->id)) {
            throw new ApiException(__('This email is already registered, please log in to contact support'));
        }
        if (!$user) {
            throw new ApiException(__('No guest conversation was found for this email'));
        }
        return $user;
    }

    /** Issue credentials exactly the way login does. */
    public function issueAuth(User $user): array
    {
        $authService = new AuthService($user);
        return $authService->generateAuthData((int) $user->auth_version);
    }

    /**
     * Content-free doorbell: when staff reply to a guest ticket, email
     * the guest that a reply is waiting. The reply body never leaves
     * the site; reading it requires the email-code lookup. Throttled to
     * one email per ticket per hour. Never fails the reply itself.
     */
    public function notifyAdminReply(Ticket $ticket): void
    {
        try {
            if (!GuestIdentity::isGuest((int) $ticket->user_id)) {
                return;
            }
            $user = $ticket->user;
            if (!$user) {
                return;
            }
            $doorbellKey = CacheKey::get('GUEST_SUPPORT_DOORBELL', (string) $ticket->id);
            $sent = Cache::add(
                $doorbellKey,
                time(),
                self::DOORBELL_INTERVAL
            );
            if (!$sent) {
                return;
            }
            try {
                SendEmailJob::dispatch([
                    'email' => $user->email,
                    'event_key' => 'guest_support_reply',
                    'template_name' => 'notify',
                    'template_value' => [
                        'name' => admin_setting('app_name', 'Suzu'),
                        'content' => MailEventRegistry::contentFor('guest_support_reply', 'zh'),
                        'content_en' => MailEventRegistry::contentFor('guest_support_reply', 'en'),
                        'url' => admin_setting('app_url')
                    ]
                ]);
            } catch (\Throwable $dispatchError) {
                // F-P-21-12: the throttle slot was claimed BEFORE
                // dispatch; a dispatch failure used to leave the
                // slot consumed, silently losing this ticket's
                // reply notification for a full hour. Release the
                // slot so the next staff reply can retry the bell.
                Cache::forget($doorbellKey);
                throw $dispatchError;
            }
        } catch (\Throwable $e) {
            Log::warning('guest support doorbell failed: ' . $e->getMessage());
        }
    }

    private function createGuestUser(string $email): User
    {
        if ((int) admin_setting('stop_register', 0)) {
            throw new ApiException(__('Guest messages are temporarily unavailable, please try again later'));
        }

        // 'system_generated' (D-P1-12): the account receives an
        // unguessable placeholder password nobody knows, so the ONLY
        // way in is the email-code flow in this service.
        $user = app(UserService::class)->createUserPersisted([
            'email' => $email,
            'system_generated' => true,
        ]);

        // Registration attaches the try-out plan inside createUser;
        // a guest identity must hold no entitlement at all.
        if ($user->plan_id !== null || (int) $user->transfer_enable !== 0 || $user->expired_at !== null
            || $user->group_id !== null || (int) $user->speed_limit !== 0) {
            $user->plan_id = null;
            $user->transfer_enable = 0;
            $user->expired_at = null;
            // setTryOutPlan also writes group_id / speed_limit
            // (chief review P2-2): the "no entitlement at all"
            // invariant covers all five fields, not three.
            $user->group_id = null;
            $user->speed_limit = 0;
            $user->save();
        }

        GuestIdentity::create([
            'user_id' => $user->id,
            'email' => $email,
        ]);

        return $user;
    }
}
