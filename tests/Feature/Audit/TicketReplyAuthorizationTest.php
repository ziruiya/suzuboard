<?php

namespace Tests\Feature\Audit;

use App\Exceptions\ApiException;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SB-ER-001: TicketService::replyByAdmin must verify the replier
 * actually holds admin/staff privileges. Before the fix, the Telegram
 * plugin passed the *bound* user's id, so any bound customer could
 * reply to arbitrary tickets as support (and flip their state).
 */
class TicketReplyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'tix-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeTicket(User $owner): Ticket
    {
        return Ticket::create([
            'user_id' => $owner->id,
            'subject' => '需要帮助',
            'level' => 1,
            'status' => 0,
            'reply_status' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_plain_customer_cannot_reply_as_admin(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $ticket = $this->makeTicket($owner);

        try {
            (new TicketService())->replyByAdmin($ticket->id, '冒充客服的回复', $stranger->id);
            $this->fail('a non-staff replyByAdmin call must be refused');
        } catch (ApiException) {
            // expected
        }
        $this->assertSame(0, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(0, (int) $ticket->fresh()->reply_status);
    }

    public function test_ticket_owner_cannot_reply_as_admin_to_own_ticket(): void
    {
        $owner = $this->makeUser();
        $ticket = $this->makeTicket($owner);

        try {
            (new TicketService())->replyByAdmin($ticket->id, '把自己的工单标成已回复', $owner->id);
            $this->fail('a ticket owner replyByAdmin call must be refused');
        } catch (ApiException) {
            // expected
        }
        // F-TP-02-04: the refusal must happen before any side effect,
        // mirroring the stranger case above - no message may be
        // persisted and reply_status must stay untouched even if the
        // guard were moved after the write path.
        $this->assertSame(0, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(0, (int) $ticket->fresh()->reply_status);
    }

    /**
     * F-TP-02-05: entry-chain coverage. The service-level cases above
     * cannot catch a regression in the caller that feeds replyByAdmin.
     * In the current codebase the Telegram ticket bridge is the
     * console command `ticket:tg-reply` (the old plugin passed the
     * bound user's id; the bridge must resolve an admin itself), so
     * pin the whole chain here: a successful bridge reply is authored
     * by the admin account, never by the ticket owner, and with no
     * admin account the bridge refuses and writes nothing.
     */
    public function test_telegram_bridge_command_replies_as_admin_not_as_ticket_owner(): void
    {
        $owner = $this->makeUser();
        $admin = $this->makeUser(['is_admin' => 1]);
        $ticket = $this->makeTicket($owner);

        $exit = Artisan::call('ticket:tg-reply', [
            'ticket' => (string) $ticket->id,
            'payload' => base64_encode('桥接客服回复'),
        ]);

        $this->assertSame(0, $exit);
        $message = TicketMessage::where('ticket_id', $ticket->id)->sole();
        $this->assertSame($admin->id, (int) $message->user_id);
        $this->assertSame(Ticket::REPLY_STATUS_REPLIED, (int) $ticket->fresh()->reply_status);
    }

    public function test_telegram_bridge_command_without_any_admin_writes_nothing(): void
    {
        $owner = $this->makeUser();
        $ticket = $this->makeTicket($owner);

        $exit = Artisan::call('ticket:tg-reply', [
            'ticket' => (string) $ticket->id,
            'payload' => base64_encode('无人可冒充的回复'),
        ]);

        $this->assertSame(1, $exit);
        $this->assertSame(0, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(0, (int) $ticket->fresh()->reply_status);
    }

    public function test_staff_and_admin_can_reply_as_admin(): void
    {
        $owner = $this->makeUser();
        $staff = $this->makeUser(['is_staff' => 1]);
        $admin = $this->makeUser(['is_admin' => 1]);
        $ticket = $this->makeTicket($owner);
        $ticket2 = $this->makeTicket($owner);

        (new TicketService())->replyByAdmin($ticket->id, '客服回复', $staff->id);
        (new TicketService())->replyByAdmin($ticket2->id, '管理员回复', $admin->id);

        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket2->id)->count());
        $this->assertSame(Ticket::REPLY_STATUS_REPLIED, (int) $ticket->fresh()->reply_status);
    }
}
