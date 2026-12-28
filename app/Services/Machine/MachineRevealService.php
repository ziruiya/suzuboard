<?php

namespace App\Services\Machine;

use App\Models\ServerMachine;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * F-P-06-33 convergence batch: one-time, short-lived reveal tickets
 * for machine credentials.
 *
 * A machine token (or the install command embedding it) is never
 * returned by a standing read endpoint any more. Disclosure always
 * takes the shape: an authorised admin is issued a single-use ticket
 * (this service), and the plaintext is produced exactly once when the
 * ticket is redeemed. Tickets live 60 seconds — the strictest
 * short-TTL in the codebase (quick-login tickets use 60s in
 * LoginService::generateQuickLoginUrl; mail-link tickets use 300s) —
 * are bound to the issuing admin, and are consumed atomically under a
 * cache lock, mirroring MailLinkService::redeemLoginTicket.
 *
 * Purposes:
 *  - token / install_command: an explicit reveal via the dedicated
 *    reveal endpoints (MachineRevealGate + confirm=true).
 *  - created / rotated: the creation / rotation moment in
 *    MachineController::save / resetToken (F-P-06-33 condition 5) —
 *    the mutation response carries only the ticket, so the one-time
 *    display at creation/rotation time goes through the same gated,
 *    audited, single-use channel as every other reveal.
 */
class MachineRevealService
{
    public const TICKET_TTL_SECONDS = 60;

    public const PURPOSE_TOKEN = 'token';
    public const PURPOSE_INSTALL_COMMAND = 'install_command';
    public const PURPOSE_CREATED = 'created';
    public const PURPOSE_ROTATED = 'rotated';

    /**
     * Issue a reveal ticket for a machine and write the grant to the
     * audit log (ids and purpose only, never the ticket or the token).
     */
    public function issue(int $adminId, ServerMachine $machine, string $purpose): string
    {
        $code = Helper::guid();
        Cache::put(CacheKey::get('MACHINE_REVEAL_TICKET', $code), [
            'admin_id' => $adminId,
            'machine_id' => (int) $machine->id,
            'purpose' => $purpose,
        ], self::TICKET_TTL_SECONDS);

        Log::info('machine.reveal.granted', [
            'machine_id' => (int) $machine->id,
            'admin_id' => $adminId,
            'purpose' => $purpose,
        ]);

        return $code;
    }

    /**
     * Atomically consume a ticket. Returns the bound machine and
     * purpose, or null when the ticket is unknown, expired, already
     * consumed, or presented by a different admin than the issuer.
     *
     * @return array{machine: ServerMachine, purpose: string}|null
     */
    public function redeem(int $adminId, string $code): ?array
    {
        $key = CacheKey::get('MACHINE_REVEAL_TICKET', $code);
        $lock = Cache::lock('machine_reveal_consume_' . md5($code), 10);
        try {
            return $lock->block(5, function () use ($key, $adminId) {
                $payload = Cache::get($key);
                if (!is_array($payload) || !Cache::forget($key)) {
                    return null;
                }
                if ((int) ($payload['admin_id'] ?? 0) !== $adminId) {
                    return null;
                }
                $machine = ServerMachine::find((int) ($payload['machine_id'] ?? 0));
                if (!$machine) {
                    return null;
                }
                return [
                    'machine' => $machine,
                    'purpose' => (string) ($payload['purpose'] ?? ''),
                ];
            });
        } catch (LockTimeoutException $e) {
            return null;
        }
    }
}
