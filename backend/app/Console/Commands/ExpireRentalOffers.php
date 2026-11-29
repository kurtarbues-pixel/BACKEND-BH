<?php

namespace App\Console\Commands;

use App\Models\Inquiry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireRentalOffers extends Command
{
    protected $signature = 'inquiries:expire-offers';

    protected $description = 'Release rooms when a tenant rental offer expires.';

    public function handle(\App\Services\InquiryApprovalService $approvalService): int
    {
        $expired = Inquiry::query()
            ->where('status', Inquiry::APPROVED)
            ->whereNotNull('offer_expires_at')
            ->where('offer_expires_at', '<=', now())
            ->pluck('id');

        foreach ($expired as $id) {
            DB::transaction(function () use ($id, $approvalService) {
                $inquiry = Inquiry::whereKey($id)->lockForUpdate()->first();
                if (! $inquiry || $inquiry->status !== Inquiry::APPROVED || $inquiry->offer_expires_at?->isFuture()) {
                    return;
                }

                $room = \App\Models\Room::whereKey($inquiry->room_id)->lockForUpdate()->first();
                $approvalService->cancelUnacceptedDraft($inquiry);
                $inquiry->update(['status' => Inquiry::REJECTED, 'decision_reason' => 'The rental offer expired without a response.']);
                if ($room) $approvalService->refreshRoomHold($room, $inquiry->id);

                \App\Services\ActivityLogger::log('inquiry.offer_expired', $inquiry);
            });
        }

        $this->info($expired->count().' rental offer(s) expired.');
        return self::SUCCESS;
    }
}
