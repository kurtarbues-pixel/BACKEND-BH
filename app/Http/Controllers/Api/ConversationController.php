<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConversationMessage;
use App\Models\Lease;
use App\Models\LeaseConversation;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConversationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isTenant() || $user->isLandlord(), 403);
        $field = $user->isTenant() ? 'tenant_id' : 'landlord_id';
        $items = LeaseConversation::with(['lease.room:id,room_number,title', 'room:id,room_number,title', 'tenant:id,name', 'landlord:id,name'])
            ->withCount(['messages as unread_count' => fn ($query) => $query->whereNull('read_at')->whereNull('deleted_at')->where('sender_id', '!=', $user->id)])
            ->where($field, $user->id)
            ->whereNull('merged_into_id')
            ->whereHas('room', fn ($roomQuery) => $roomQuery->whereColumn('rooms.landlord_id', 'lease_conversations.landlord_id'))
            ->whereHas('lease', fn ($leaseQuery) => $leaseQuery
                ->whereColumn('leases.tenant_id', 'lease_conversations.tenant_id')
                ->whereColumn('leases.landlord_id', 'lease_conversations.landlord_id')
                ->whereColumn('leases.room_id', 'lease_conversations.room_id'))
            ->whereHas('tenant.role', fn ($roleQuery) => $roleQuery->where('name', 'tenant'))
            ->whereHas('landlord.role', fn ($roleQuery) => $roleQuery->where('name', 'landlord'))
            ->withMax('messages', 'created_at')->latest('messages_max_created_at')->get();

        $items->each(function (LeaseConversation $conversation) {
            $today = BusinessTime::date();
            $leases = $conversation->room->leases()
                ->where('tenant_id', $conversation->tenant_id)
                ->where('landlord_id', $conversation->landlord_id)
                ->where('status', 'active');
            $isCurrent = (clone $leases)->whereDate('start_date', '<=', $today)
                ->where(fn ($dates) => $dates->whereNull('end_date')->orWhereDate('end_date', '>=', $today))->exists();
            $isUpcoming = (clone $leases)->whereDate('start_date', '>', $today)->exists();
            $conversation->setAttribute('rental_status', $isCurrent ? 'current' : ($isUpcoming ? 'upcoming' : 'past'));
        });

        return response()->json(['data' => $items]);
    }

    public function start(Request $request, Lease $lease)
    {
        $user = $request->user();
        $lease->loadMissing(['room', 'tenant.role']);
        $roomLandlordId = $lease->room?->landlord_id;

        abort_unless($roomLandlordId && (int) $lease->landlord_id === (int) $roomLandlordId, 404);
        abort_unless(($user->isTenant() && (int) $lease->tenant_id === (int) $user->id)
            || ($user->isLandlord() && (int) $roomLandlordId === (int) $user->id), 404);
        abort_unless($lease->tenant?->isTenant(), 404);
        abort_unless(in_array($lease->status, ['active', 'ended'], true), 404);

        $conversation = DB::transaction(function () use ($lease, $roomLandlordId) {
            $room = $lease->room()->lockForUpdate()->firstOrFail();
            $conversation = LeaseConversation::query()
                ->where('room_id', $room->id)
                ->where('tenant_id', $lease->tenant_id)
                ->where('landlord_id', $roomLandlordId)
                ->lockForUpdate()
                ->first();

            if ($conversation) {
                if ((int) $conversation->lease_id !== (int) $lease->id) {
                    $conversation->update(['lease_id' => $lease->id]);
                }

                return $conversation;
            }

            return LeaseConversation::create([
                'lease_id' => $lease->id,
                'room_id' => $room->id,
                'tenant_id' => $lease->tenant_id,
                'landlord_id' => $roomLandlordId,
            ]);
        });
        abort_unless((int) $conversation->tenant_id === (int) $lease->tenant_id
            && (int) $conversation->landlord_id === (int) $roomLandlordId, 404);

        return response()->json($this->details($conversation->id, $user->id));
    }

    public function show(Request $request, LeaseConversation $conversation)
    {
        $this->authorizeParticipant($request, $conversation);
        return response()->json($this->details($conversation->id, $request->user()->id));
    }

    public function send(Request $request, LeaseConversation $conversation)
    {
        $this->authorizeParticipant($request, $conversation);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $message = $conversation->messages()->create(['sender_id' => $request->user()->id, 'body' => trim($data['body'])]);
        $recipient = $request->user()->id === $conversation->tenant_id ? $conversation->landlord_id : $conversation->tenant_id;
        \App\Models\Notification::create(['user_id' => $recipient, 'type' => 'message', 'title' => 'New message', 'body' => $request->user()->name.' sent you a message.', 'data' => ['conversation_id' => $conversation->id]]);

        return response()->json($message->load('sender:id,name'), 201);
    }

    public function updateMessage(Request $request, LeaseConversation $conversation, ConversationMessage $message)
    {
        $this->authorizeParticipant($request, $conversation);
        abort_unless((int) $message->conversation_id === (int) $conversation->id, 404);
        abort_unless((int) $message->sender_id === (int) $request->user()->id, 403);
        if ($message->deleted_at) {
            throw ValidationException::withMessages(['message' => 'A deleted message cannot be edited.']);
        }

        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $body = trim($data['body']);
        if ($body === '') throw ValidationException::withMessages(['body' => 'A message cannot be empty.']);
        $message->update(['body' => $body, 'edited_at' => now()]);

        return response()->json($message->fresh()->load('sender:id,name'));
    }

    public function deleteMessage(Request $request, LeaseConversation $conversation, ConversationMessage $message)
    {
        $this->authorizeParticipant($request, $conversation);
        abort_unless((int) $message->conversation_id === (int) $conversation->id, 404);
        abort_unless((int) $message->sender_id === (int) $request->user()->id, 403);
        if (! $message->deleted_at) {
            $message->update(['body' => ConversationMessage::DELETED_PLACEHOLDER, 'deleted_at' => now(), 'edited_at' => null]);
        }

        return response()->json($message->fresh()->load('sender:id,name'));
    }

    private function details(int $id, int $userId): array
    {
        $conversation = LeaseConversation::with(['lease.room:id,room_number,title', 'room:id,room_number,title', 'tenant:id,name', 'landlord:id,name'])->findOrFail($id);
        $conversation->messages()->whereNull('read_at')->where('sender_id', '!=', $userId)->update(['read_at' => now()]);
        $messages = $conversation->messages()->with('sender:id,name')->orderBy('created_at')->orderBy('id')->limit(200)->get();

        return ['conversation' => $conversation, 'messages' => $messages];
    }

    private function authorizeParticipant(Request $request, LeaseConversation $conversation): void
    {
        $user = $request->user();
        $conversation->loadMissing('lease.room');
        $roomLandlordId = $conversation->room?->landlord_id;
        $lease = $conversation->lease;

        abort_unless($lease && (int) $lease->tenant_id === (int) $conversation->tenant_id
            && (int) $lease->landlord_id === (int) $conversation->landlord_id
            && (int) $lease->room_id === (int) $conversation->room_id
            && $roomLandlordId && (int) $roomLandlordId === (int) $conversation->landlord_id
            && $conversation->tenant?->isTenant() && $conversation->landlord?->isLandlord(), 404);
        abort_unless(($user->isTenant() && (int) $conversation->tenant_id === (int) $user->id)
            || ($user->isLandlord() && (int) $roomLandlordId === (int) $user->id), 404);
    }
}
