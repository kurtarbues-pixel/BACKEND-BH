<?php

namespace App\Console\Commands;

use App\Models\Lease;
use App\Services\RoomAvailabilityService;
use App\Services\TenantActiveRental;
use App\Services\UpfrontPaymentWorkflow;
use App\Support\BusinessTime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ActivateScheduledLeases extends Command
{
    protected $signature = 'leases:activate-scheduled';
    protected $description = 'Activate accepted rental agreements on their start date after any required upfront payments are settled';

    public function handle(UpfrontPaymentWorkflow $workflow, RoomAvailabilityService $availability, TenantActiveRental $tenantRental): int
    {
        $leaseIds = Lease::query()->where('status', 'draft')->where('agreement_status', 'accepted')
            ->whereDate('start_date', '<=', BusinessTime::date())->orderBy('id')->pluck('id');
        $activated = 0;

        foreach ($leaseIds as $leaseId) {
            $didActivate = DB::transaction(function () use ($leaseId, $workflow, $availability, $tenantRental) {
                $lease = Lease::query()->whereKey($leaseId)->first();
                if (! $lease) return false;
                $tenantRental->lockTenant((int) $lease->tenant_id);
                return $workflow->activateAcceptedLease($lease, $availability);
            });
            if ($didActivate) $activated++;
        }

        $this->info("Activated {$activated} scheduled lease(s).");
        return self::SUCCESS;
    }
}
