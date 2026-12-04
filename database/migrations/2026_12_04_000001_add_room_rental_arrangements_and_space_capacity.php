<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rooms', 'rental_arrangement')) {
            Schema::table('rooms', function (Blueprint $table) {
                $table->string('rental_arrangement', 24)->default('entire_room');
            });
        }
        if (! Schema::hasColumn('leases', 'reserved_spaces')) {
            Schema::table('leases', function (Blueprint $table) {
                $table->unsignedSmallInteger('reserved_spaces')->default(1);
            });
        }
        if (! Schema::hasColumn('inquiries', 'requested_spaces')) {
            Schema::table('inquiries', function (Blueprint $table) {
                $table->unsignedSmallInteger('requested_spaces')->default(1);
            });
        }

        // The legacy unique key encoded one active lease per room. Preserve an
        // index for queries while allowing multiple leases on shared-space rooms.
        $indexes = collect(Schema::getIndexes('leases'))->keyBy('name');
        if ($indexes->has('one_active_lease_per_room')) {
            Schema::table('leases', fn (Blueprint $table) => $table->dropUnique('one_active_lease_per_room'));
            $indexes = collect(Schema::getIndexes('leases'))->keyBy('name');
        }
        if (! $indexes->has('leases_active_room_id_index')) {
            Schema::table('leases', fn (Blueprint $table) => $table->index('active_room_id', 'leases_active_room_id_index'));
        }
    }

    public function down(): void
    {
        $duplicates = DB::table('leases')->whereNotNull('active_room_id')
            ->select('active_room_id')->groupBy('active_room_id')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new RuntimeException('Cannot restore the one-active-lease-per-room constraint while shared-room leases exist. Resolve shared leases before rolling back.');
        }

        $indexes = collect(Schema::getIndexes('leases'))->keyBy('name');
        if ($indexes->has('leases_active_room_id_index')) {
            Schema::table('leases', fn (Blueprint $table) => $table->dropIndex('leases_active_room_id_index'));
        }
        if (! collect(Schema::getIndexes('leases'))->keyBy('name')->has('one_active_lease_per_room')) {
            Schema::table('leases', fn (Blueprint $table) => $table->unique('active_room_id', 'one_active_lease_per_room'));
        }

        foreach ([['inquiries', 'requested_spaces'], ['leases', 'reserved_spaces'], ['rooms', 'rental_arrangement']] as [$tableName, $column]) {
            if (Schema::hasColumn($tableName, $column)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
