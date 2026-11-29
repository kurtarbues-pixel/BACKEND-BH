<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('rental_reviews', function (Blueprint $table) {
            $table->string('status', 20)->default('published')->change();
        });

        // Keep all review content while translating the old moderation states into visibility.
        DB::table('rental_reviews')->whereIn('status', ['pending', 'approved'])->update(['status' => 'published']);
        DB::table('rental_reviews')->where('status', 'rejected')->update(['status' => 'hidden']);

        Schema::create('rental_review_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained('rental_reviews')->restrictOnDelete();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 40);
            $table->text('details')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('resolution', 20)->nullable();
            $table->text('moderator_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['review_id', 'reported_by'], 'one_report_per_user_per_review');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_review_reports');

        DB::table('rental_reviews')->where('status', 'published')->update(['status' => 'approved']);
        DB::table('rental_reviews')->where('status', 'hidden')->update(['status' => 'rejected']);

        Schema::table('rental_reviews', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending')->change();
        });
    }
};
