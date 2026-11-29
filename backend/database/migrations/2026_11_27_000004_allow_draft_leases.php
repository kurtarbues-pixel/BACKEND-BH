<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            // Keep existing active/ended values while allowing application-derived drafts.
            $table->string('status', 16)->default('active')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('leases')->where('status', 'draft')->exists()) {
            throw new RuntimeException('Draft leases exist; resolve them before rolling back draft lease support.');
        }

        Schema::table('leases', function (Blueprint $table) {
            $table->enum('status', ['active', 'ended'])->default('active')->change();
        });
    }
};
