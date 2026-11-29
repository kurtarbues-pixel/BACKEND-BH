<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminActivityLogFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_events_are_hidden_by_default_but_available_in_login_and_all_filters(): void
    {
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create();
        $this->log($tenant, 'auth.login');
        $this->log($tenant, 'auth.logout');
        $this->log($tenant, 'payment.recorded');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/activity-logs')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', 'payment.recorded');

        $this->getJson('/api/admin/activity-logs?activity_type=login')->assertOk()
            ->assertJsonPath('meta.total', 2);
        $this->getJson('/api/admin/activity-logs?activity_type=all')->assertOk()
            ->assertJsonPath('meta.total', 3);
    }

    public function test_search_actor_role_event_and_manila_date_filters_combine(): void
    {
        $admin = User::factory()->admin()->create();
        $landlord = User::factory()->landlord()->create(['name' => 'Lee Landlord', 'email' => 'lee@example.test']);
        $tenant = User::factory()->tenant()->create(['name' => 'Terry Tenant', 'email' => 'terry@example.test']);
        $this->log($landlord, 'payment.recorded', ['invoice' => 'INV-SEARCH-42'], '2026-11-26 18:00:00');
        $this->log($landlord, 'room.updated', ['room' => 'Unit A'], '2026-11-27 02:00:00');
        $this->log($tenant, 'payment.recorded', ['invoice' => 'INV-SEARCH-42'], '2026-11-27 02:00:00');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/activity-logs?'.http_build_query([
            'role' => 'landlord',
            'actor' => 'lee@',
            'activity_type' => 'payment.recorded',
            'search' => 'INV-SEARCH-42',
            'date_from' => '2026-11-27',
            'date_to' => '2026-11-27',
        ]))->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.user.name', 'Lee Landlord');
    }

    public function test_activity_log_results_are_server_paginated(): void
    {
        $admin = User::factory()->admin()->create();
        $actor = User::factory()->landlord()->create();
        foreach (range(1, 35) as $number) {
            $this->log($actor, 'room.updated', ['number' => $number]);
        }
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/activity-logs?per_page=10&page=2')->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 4)
            ->assertJsonPath('meta.total', 35)
            ->assertJsonCount(10, 'data');
    }

    private function log(User $actor, string $action, array $properties = [], ?string $createdAt = null): ActivityLog
    {
        $log = ActivityLog::create([
            'user_id' => $actor->id,
            'action' => $action,
            'properties' => $properties ?: null,
        ]);

        if ($createdAt) {
            $log->forceFill(['created_at' => CarbonImmutable::parse($createdAt, 'UTC')])->save();
        }

        return $log;
    }
}
