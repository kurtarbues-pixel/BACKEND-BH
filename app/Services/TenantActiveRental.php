<?php

namespace App\Services;

use App\Models\Lease;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Serializes rental creation paths on the tenant row and enforces one active lease. */
class TenantActiveRental
{
    public function lockTenant(int $tenantId): User
    {
        return User::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
    }

    public function assertNoActiveLease(int $tenantId, ?int $exceptLeaseId = null): void
    {
        if (Lease::query()->where('tenant_id', $tenantId)->when($exceptLeaseId, fn ($query) => $query->where('id', '!=', $exceptLeaseId))->where(function ($query) {
            $query->where('status', 'active')
                ->orWhere(fn ($draft) => $draft->where('status', 'draft')->where('agreement_status', 'accepted'));
        })->exists()) {
            throw ValidationException::withMessages([
                'rental' => 'You already have an active rental or an accepted lease awaiting required upfront payment. You can apply for another room after that rental has officially ended.',
            ]);
        }
    }
}
