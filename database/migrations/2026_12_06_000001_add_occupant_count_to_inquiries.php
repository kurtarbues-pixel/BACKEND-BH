<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inquiries', 'occupant_count')) {
            Schema::table('inquiries', function (Blueprint $table) {
                $table->unsignedSmallInteger('occupant_count')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inquiries', 'occupant_count')) {
            Schema::table('inquiries', function (Blueprint $table) {
                $table->dropColumn('occupant_count');
            });
        }
    }
};
