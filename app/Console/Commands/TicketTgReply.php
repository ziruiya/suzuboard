<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Support\Facades\Log;
use Illuminate\Console\Command;

/**
 * PATCH 09 (ticket <-> Telegram bridge).
 * Reply to a ticket as the first admin, via the official TicketService path.
 * Payload is base64-encoded message text (safe for arbitrary user text).
 *
 * F-P-03-15: the bridge must not pin the reply to an arbitrary
 * "first admin" regardless of that account's state. The replier is
 * the lowest-id admin who is actually enabled (is_admin=1 and
 * not banned — the account-state flag the schema carries); a ticket that is already closed is
 * refused instead of silently re-opened by a bridge reply; and the
 * chosen replier's id is logged so every bridge reply is traceable
 * to the account it was sent as.
 */
class TicketTgReply extends Command
{
    protected $signature = 'ticket:tg-reply {ticket} {payload}';
    protected $description = 'Reply to a ticket as admin from the Telegram ticket bridge (payload = base64 text)';

    /** Maximum decoded reply length (bytes) accepted from the bridge. */
    private const MAX_MESSAGE_BYTES = 10000;

    public function handle(): int
    {
        $ticketId = (int) $this->argument('ticket');
        $message = base64_decode((string) $this->argument('payload'), true);
        if ($message === false || trim($message) === '') {
            $this->error('bad payload');
            return 1;
        }
        if (strlen($message) > self::MAX_MESSAGE_BYTES) {
            $this->error('payload too long: ' . strlen($message) . ' bytes (max ' . self::MAX_MESSAGE_BYTES . ')');
            return 1;
        }
        $ticket = Ticket::find($ticketId);
        if (!$ticket) {
            $this->error('ticket not found');
            return 1;
        }
        if ((int) $ticket->status === Ticket::STATUS_CLOSED) {
            $this->error('ticket is closed');
            Log::warning('ticket.tg_reply.refused_closed', ['ticket_id' => $ticketId]);
            return 1;
        }
        // Enabled = not banned (the account-state flag the schema
        // carries; there is no separate disable column on v2_user).
        $adminId = User::where('is_admin', 1)
            ->where('banned', 0)
            ->orderBy('id')->value('id');
        if (!$adminId) {
            $this->error('no enabled admin user');
            return 1;
        }
        try {
            (new TicketService())->replyByAdmin($ticketId, $message, (int) $adminId);
        } catch (\Throwable $e) {
            $this->error('reply failed: ' . $e->getMessage());
            return 1;
        }
        Log::info('ticket.tg_reply.sent', ['ticket_id' => $ticketId, 'as_admin_id' => (int) $adminId]);
        $this->info('OK');
        return 0;
    }
}
