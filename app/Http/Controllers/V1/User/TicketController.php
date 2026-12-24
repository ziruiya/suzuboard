<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\TicketSave;
use App\Http\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\TicketService;
use Illuminate\Http\Request;

/**
 * Online-consultation （在线咨询） API backing the floating support widget.
 *
 * The ticket product surface (user ticket pages, admin ticket desk) was
 * removed in v1.4.57; what remains here is the consultation transport the
 * widget (chat-widget.js, injected on the panel host) talks to. The route
 * paths are unchanged because the widget hardcodes them. Conversations are
 * still stored in the v2_ticket / v2_ticket_message tables and the owner's
 * Telegram replies still arrive through `ticket:tg-reply`
 * (TicketService::replyByAdmin).
 */
class TicketController extends Controller
{
    public function fetch(Request $request)
    {
        if ($request->input('id')) {
            $ticket = Ticket::where('id', $request->input('id'))
                ->where('user_id', $request->user()->id)
                ->with('message')
                ->first();
            if (!$ticket) {
                return $this->fail([404, __('Ticket does not exist')]);
            }
            $ticket->message->each(function ($message) use ($ticket) {
                $message['is_me'] = ($message['user_id'] == $ticket->user_id);
            });
            return $this->success(TicketResource::make($ticket)->additional(['message' => true]));
        }
        $ticket = Ticket::where('user_id', $request->user()->id)
            ->orderBy('created_at', 'DESC')
            ->get();
        return $this->success(TicketResource::collection($ticket));
    }

    public function save(TicketSave $request)
    {
        $ticketService = new TicketService();
        // F-P-05-07: honour the service result - a falsy return means
        // the ticket was not created and must not read as success.
        $ticket = $ticketService->createTicket(
            $request->user()->id,
            $request->input('subject'),
            $request->input('level'),
            $request->input('message')
        );
        if (!$ticket) {
            return $this->fail([500, __('Ticket creation failed')]);
        }
        return $this->success(true);

    }

    public function reply(Request $request)
    {
        if (empty($request->input('id'))) {
            return $this->fail([400, __('Invalid parameter')]);
        }
        if (empty($request->input('message'))) {
            return $this->fail([400, __('Message cannot be empty')]);
        }
        $ticket = Ticket::where('id', $request->input('id'))
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$ticket) {
            return $this->fail([400, __('Ticket does not exist')]);
        }
        if ($ticket->status) {
            return $this->fail([400, __('The ticket is closed and cannot be replied')]);
        }
        // F-P-05-06: a ticket with zero messages has no last message;
        // guard the dereference instead of 500ing on ->user_id of null.
        $lastMessage = $this->getLastMessage($ticket->id);
        if ((int) admin_setting('ticket_must_wait_reply', 0) && $lastMessage && $request->user()->id == $lastMessage->user_id) {
            // F-P-05-08: user-visible spelling corrected.
            return $this->fail(codeResponse: [400, __('Please wait for the technical engineer to reply')]);
        }
        $ticketService = new TicketService();
        if (
            !$ticketService->reply(
                $ticket,
                $request->input('message'),
                $request->user()->id
            )
        ) {
            return $this->fail([400, __('Ticket reply failed')]);
        }
        return $this->success(true);
    }

    private function getLastMessage($ticketId)
    {
        return TicketMessage::where('ticket_id', $ticketId)
            ->orderBy('id', 'DESC')
            ->first();
    }
}
