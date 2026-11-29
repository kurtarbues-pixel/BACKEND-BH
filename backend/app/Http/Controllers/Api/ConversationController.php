<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConversationMessage;
use App\Models\Lease;
use App\Models\LeaseConversation;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isTenant() || $user->isLandlord(), 403);
        $field = $user->isTenant() ? 'tenant_id' : 'landlord_id';
        $items = LeaseConversation::with(['lease.room:id,room_number,title', 'tenant:id,name', 'landlord:id,name'])
            ->withCount(['messages as unread_count' => fn ($query) => $query->whereNull('read_at')->where('sender_id', '!=', $user->id)])
            ->where($field, $user->id)
            ->whereHas('lease', function ($leaseQuery) {
                $leaseQuery
                    ->whereColumn('leases.tenant_id', 'lease_conversations.tenant_id')
                    ->whereColumn('leases.landlord_id', 'lease_conversations.landlord_id')
                    ->whereHas('room', fn ($roomQuery) => $roomQuery->whereColumn('rooms.landlord_id', 'leases.landlord_id'));
            })
            ->withMax('messages', 'created_at')->latest('messages_max_created_at')->get();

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

        $conversation = LeaseConversation::firstOrCreate(
            ['lease_id' => $lease->id],
            ['tenant_id' => $lease->tenant_id, 'landlord_id' => $roomLandlordId],
        );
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

    private function details(int $id, int $userId): array
    {
        $conversation = LeaseConversation::with(['lease.room:id,room_number,title', 'tenant:id,name', 'landlord:id,name'])->findOrFail($id);
        $conversation->messages()->whereNull('read_at')->where('sender_id', '!=', $userId)->update(['read_at' => now()]);
        $messages = $conversation->messages()->with('sender:id,name')->oldest()->limit(200)->get();

        return ['conversation' => $conversation, 'messages' => $messages];
    }

    private function authorizeParticipant(Request $request, LeaseConversation $conversation): void
    {
        $user = $request->user();
        $conversation->loadMissing('lease.room');
        $lease = $conversation->lease;
        $roomLandlordId = $lease?->room?->landlord_id;

        abort_unless($lease && $roomLandlordId
            && (int) $conversation->tenant_id === (int) $lease->tenant_id
            && (int) $conversation->landlord_id === (int) $lease->landlord_id
            && (int) $roomLandlordId === (int) $lease->landlord_id, 404);
        abort_unless(($user->isTenant() && (int) $conversation->tenant_id === (int) $user->id)
            || ($user->isLandlord() && (int) $roomLandlordId === (int) $user->id), 404);
    }
}
