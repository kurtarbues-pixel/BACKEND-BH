<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->string('room_number')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('rooms')->whereNull('room_number')->exists()) {
            throw new RuntimeException('Cannot make room identifiers required while listings without an identifier exist. Set identifiers first, then retry the rollback.');
        }

        Schema::table('rooms', function (Blueprint $table) {
            $table->string('room_number')->nullable(false)->change();
        });
    }
};
