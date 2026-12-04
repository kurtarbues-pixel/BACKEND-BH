<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Each step checks the current schema so this can resume after a MySQL
        // DDL statement succeeded but a later data/schema step failed.
        // If a prior run added the final index before failing later, remove it
        // while nullable legacy rows are backfilled and consolidated.
        foreach (Schema::getIndexes('lease_conversations') as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['landlord_id', 'tenant_id', 'room_id']) {
                Schema::table('lease_conversations', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }

        if (! Schema::hasColumn('lease_conversations', 'room_id')) {
            Schema::table('lease_conversations', function (Blueprint $table) {
                $table->unsignedBigInteger('room_id')->nullable()->after('lease_id');
            });
        }
        if (! $this->hasForeignKey('lease_conversations', ['room_id'], 'rooms')) {
            Schema::table('lease_conversations', function (Blueprint $table) {
                $table->foreign('room_id')->references('id')->on('rooms')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('lease_conversations', 'merged_into_id')) {
            Schema::table('lease_conversations', function (Blueprint $table) {
                $table->unsignedBigInteger('merged_into_id')->nullable()->after('room_id');
            });
        }
        if (! $this->hasForeignKey('lease_conversations', ['merged_into_id'], 'lease_conversations')) {
            Schema::table('lease_conversations', function (Blueprint $table) {
                $table->foreign('merged_into_id')->references('id')->on('lease_conversations')->nullOnDelete();
            });
        }

        foreach (['edited_at', 'deleted_at'] as $column) {
            if (! Schema::hasColumn('conversation_messages', $column)) {
                Schema::table('conversation_messages', function (Blueprint $table) use ($column) {
                    $table->timestamp($column)->nullable();
                });
            }
        }

        // Recover room IDs for conversations from the prior lease-based
        // schema. Previously merged rows are intentionally left unlinked.
        $unlinked = DB::table('lease_conversations')
            ->join('leases', 'leases.id', '=', 'lease_conversations.lease_id')
            ->whereNull('lease_conversations.room_id')
            ->whereNull('lease_conversations.merged_into_id')
            ->get(['lease_conversations.id', 'leases.room_id']);
        foreach ($unlinked as $row) {
            DB::table('lease_conversations')->where('id', $row->id)->update(['room_id' => $row->room_id]);
        }

        // Keep one visible conversation for each exact landlord/tenant/room
        // tuple. Retain every original conversation row as a merged marker;
        // keep each lease_id unchanged so the old unique index cannot collide.
        $groups = DB::table('lease_conversations')
            ->whereNull('merged_into_id')
            ->whereNotNull('room_id')
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($row) => $row->landlord_id.':'.$row->tenant_id.':'.$row->room_id);

        foreach ($groups as $group) {
            if ($group->count() < 2) continue;
            $canonical = $group->first();
            $duplicates = $group->skip(1);

            foreach ($duplicates as $duplicate) {
                DB::table('conversation_messages')
                    ->where('conversation_id', $duplicate->id)
                    ->update(['conversation_id' => $canonical->id]);

                $this->retargetMessageNotifications((int) $duplicate->id, (int) $canonical->id);

                DB::table('lease_conversations')->where('id', $duplicate->id)->update([
                    'room_id' => null,
                    'merged_into_id' => $canonical->id,
                ]);
            }
        }

        // MySQL may be using the unique lease_id index to support the
        // lease_conversations.lease_id -> leases.id foreign key. Install a
        // regular supporting index first, then remove only the old uniqueness.
        if (! $this->hasIndex('lease_conversations', ['lease_id'], false)) {
            Schema::table('lease_conversations', function (Blueprint $table) {
                $table->index('lease_id', 'lease_conversations_lease_id_index');
            });
        }

        // No lease_id values are reassigned. Replace lease-based uniqueness
        // with the intended landlord + tenant + room uniqueness rule.
        foreach (Schema::getIndexes('lease_conversations') as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['lease_id']) {
                Schema::table('lease_conversations', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }
        if (! $this->hasUniqueIndex('lease_conversations', ['landlord_id', 'tenant_id', 'room_id'])) {
            Schema::table('lease_conversations', function (Blueprint $table) {
                $table->unique(['landlord_id', 'tenant_id', 'room_id'], 'lease_conversations_participants_room_unique');
            });
        }
    }

    public function down(): void
    {
        // Preserve merged conversation markers, room associations, and message
        // edit/delete history on rollback. Restore the legacy lease index only;
        // all retained rows still have distinct lease IDs.
        foreach (Schema::getIndexes('lease_conversations') as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['landlord_id', 'tenant_id', 'room_id']) {
                Schema::table('lease_conversations', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }
        if (! $this->hasUniqueIndex('lease_conversations', ['lease_id'])) {
            Schema::table('lease_conversations', function (Blueprint $table) {
                $table->unique('lease_id', 'lease_conversations_lease_id_unique');
            });
        }
    }

    private function hasUniqueIndex(string $table, array $columns): bool
    {
        return $this->hasIndex($table, $columns, true);
    }

    private function hasIndex(string $table, array $columns, bool $unique): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ((bool) ($index['unique'] ?? false) === $unique && ($index['columns'] ?? []) === $columns) return true;
        }

        return false;
    }

    private function hasForeignKey(string $table, array $columns, string $foreignTable): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (($foreignKey['columns'] ?? []) === $columns && ($foreignKey['foreign_table'] ?? null) === $foreignTable) return true;
        }

        return false;
    }

    private function retargetMessageNotifications(int $oldConversationId, int $canonicalConversationId): void
    {
        if (! Schema::hasTable('notifications')) return;

        foreach (DB::table('notifications')->where('type', 'message')->whereNotNull('data')->get(['id', 'data']) as $notification) {
            $data = is_array($notification->data) ? $notification->data : json_decode($notification->data, true);
            if (! is_array($data) || (int) ($data['conversation_id'] ?? 0) !== $oldConversationId) continue;

            $data['conversation_id'] = $canonicalConversationId;
            DB::table('notifications')->where('id', $notification->id)->update(['data' => json_encode($data)]);
        }
    }
};
