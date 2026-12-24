<?php
namespace App\Services;


use App\Exceptions\ApiException;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TicketService
{
    public function reply($ticket, $message, $userId)
    {
        // F-P-32-21: reply() is the public primitive - the caller-rights
        // check must live here, not only in the replyByAdmin() wrapper.
        // Only the ticket owner, or an account holding admin/staff
        // privileges, may append a message. Previously any non-owner
        // user id was recorded as a staff reply and flipped the ticket
        // to REPLY_STATUS_REPLIED, so any caller that reached reply()
        // directly could impersonate support on arbitrary tickets.
        $isOwner = (int) $userId === (int) $ticket->user_id;
        if (!$isOwner) {
            $replier = User::find($userId);
            if (!$replier || !($replier->is_admin || $replier->is_staff)) {
                return false;
            }
        }
        try {
            DB::beginTransaction();
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);
            // F-P-32-22: ids arrive as int from some callers and as
            // string from others; a strict comparison misclassified
            // the ticket owner's own reply as a staff reply.
            $isAdmin = (int) $userId !== (int) $ticket->user_id;
            $ticket->reply_status = $isAdmin
                ? Ticket::REPLY_STATUS_REPLIED
                : Ticket::REPLY_STATUS_WAITING;
            $ticket->last_reply_user_id = $userId;
            // F-P-32-25: create() above either returns a model or
            // throws, so the former !$ticketMessage dead check is
            // gone; a failed save() is the only post-create failure.
            if (!$ticket->save()) {
                throw new \Exception('ticket save failed');
            }
            DB::commit();
            return $ticketMessage;
        } catch (\Exception $e) {
            DB::rollback();
            // F-P-32-25: reply failures must be diagnosable; the
            // exception was previously swallowed with no log at all.
            Log::error('Ticket reply failed', [
                'ticket_id' => $ticket->id ?? null,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    public function replyByAdmin($ticketId, $message, $userId): void
    {
        // SB-ER-001: an "admin reply" must come from an account that
        // actually holds admin/staff privileges. Previously any caller
        // that knew a ticket id could speak as support — the Telegram
        // plugin passed the *bound* user's id, so every bound customer
        // could reply to (and close out) arbitrary tickets as staff.
        // The check lives here, at the service entry, so every caller
        // (admin panel, console bridge, Telegram) is held to it.
        $replier = User::find($userId);
        if (!$replier || !($replier->is_admin || $replier->is_staff)) {
            throw new ApiException('无权以客服身份回复工单');
        }
        $ticket = Ticket::where('id', $ticketId)->first();
        if (!$ticket) {
            throw new ApiException('工单不存在');
        }
        $ticketMessage = $this->reply($ticket, $message, $userId);
        if (!$ticketMessage) {
            throw new ApiException('工单回复失败');
        }
        // Guest support channel (2026-12-18): ring the content-free
        // doorbell email when staff reply to a guest ticket. No-op for
        // regular accounts; never throws (see GuestSupportService).
        app(GuestSupportService::class)->notifyAdminReply($ticket);
    }

    public function createTicket($userId, $subject, $level, $message)
    {
        try {
            DB::beginTransaction();
            // F-P-32-23: lockForUpdate() on the open-ticket query locks
            // nothing when no such row exists yet, so two concurrent
            // creations could both pass the check. Locking the user
            // row (which always exists) serializes creators per user.
            User::where('id', $userId)->lockForUpdate()->first();
            if (Ticket::where('status', 0)->where('user_id', $userId)->lockForUpdate()->first()) {
                // F-P-32-24: no explicit rollBack here — the catch
                // below performs the single rollback; a second one
                // unwinds one level of a caller's outer transaction.
                throw new ApiException('存在未关闭的工单');
            }
            $ticket = Ticket::create([
                'user_id' => $userId,
                'subject' => $subject,
                'level' => $level,
                'reply_status' => Ticket::REPLY_STATUS_WAITING,
                'last_reply_user_id' => $userId,
            ]);
            if (!$ticket) {
                throw new ApiException('工单创建失败');
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message
            ]);
            if (!$ticketMessage) {
                // F-P-32-24: single rollback lives in the catch below.
                throw new ApiException('工单消息创建失败');
            }
            DB::commit();
            return $ticket;
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

}
