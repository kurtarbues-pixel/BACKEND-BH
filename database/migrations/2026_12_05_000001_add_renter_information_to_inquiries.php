<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inquiries', function (Blueprint $table) {
            if (! Schema::hasColumn('inquiries', 'renter_type')) {
                $table->string('renter_type', 32)->nullable();
            }
            if (! Schema::hasColumn('inquiries', 'occupant_arrangement')) {
                $table->string('occupant_arrangement', 24)->nullable();
            }
            if (! Schema::hasColumn('inquiries', 'expected_length_of_stay')) {
                $table->string('expected_length_of_stay', 100)->nullable();
            }
        });
    }

    public function down(): void
    {
        foreach (['renter_type', 'occupant_arrangement', 'expected_length_of_stay'] as $column) {
            if (Schema::hasColumn('inquiries', $column)) {
                Schema::table('inquiries', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
