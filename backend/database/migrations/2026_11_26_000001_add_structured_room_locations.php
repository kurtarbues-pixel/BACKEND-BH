<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->string('province')->nullable();
            $table->string('province_code', 20)->nullable();
            $table->string('province_type', 16)->nullable();
            $table->string('city_municipality')->nullable();
            $table->string('city_municipality_code', 20)->nullable();
            $table->string('barangay')->nullable();
            $table->string('barangay_code', 20)->nullable();
            $table->string('street_landmark')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn([
                'province', 'province_code', 'province_type',
                'city_municipality', 'city_municipality_code',
                'barangay', 'barangay_code', 'street_landmark',
            ]);
        });
    }
};
