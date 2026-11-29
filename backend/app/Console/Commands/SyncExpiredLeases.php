<?php

namespace App\Console\Commands;

use App\Models\Lease;
use App\Support\BusinessTime;
use App\Services\LeaseLifecycleService;
use Illuminate\Console\Command;

class SyncExpiredLeases extends Command
{
    protected $signature = 'leases:sync-expired';

    protected $description = 'End leases whose contract end dates have passed and release their rooms.';

    public function handle(LeaseLifecycleService $lifecycle): int
    {
        $today = BusinessTime::date();

        $expiredLeases = Lease::query()
            ->where('status', 'active')
            ->whereNotNull('end_date')
            ->where('end_date', '<', $today);

        $count = (clone $expiredLeases)->count();
        if ($count === 0) {
            $this->info('No leases are past their contract end date.');
            return self::SUCCESS;
        }
        (clone $expiredLeases)->orderBy('id')->chunkById(100, function ($leases) use ($lifecycle) {
            foreach ($leases as $lease) {
                $lifecycle->end($lease, scheduled: true);
            }
        });
        $this->info($count.' expired lease(s) ended and room availability refreshed.');

        return self::SUCCESS;
    }
}

