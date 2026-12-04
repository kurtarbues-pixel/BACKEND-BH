<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('invoice_type', 32)->default('regular');
            $table->string('description', 255)->nullable();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['lease_id', 'billing_period']);
            $table->unique(['lease_id', 'billing_period', 'invoice_type'], 'invoices_lease_period_type_unique');
        });
    }

    public function down(): void
    {
        $periodDuplicatesExist = DB::table('invoices')
            ->select('lease_id', 'billing_period')
            ->groupBy('lease_id', 'billing_period')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if ($periodDuplicatesExist) {
            throw new RuntimeException('Cannot roll back invoice types while multiple categorized invoices exist for a lease and billing period. No schema changes were made.');
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique('invoices_lease_period_type_unique');
            $table->unique(['lease_id', 'billing_period']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['invoice_type', 'description']);
        });
    }
};
