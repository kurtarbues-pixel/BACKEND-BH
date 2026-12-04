<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_reminder_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('notification_id')->constrained('notifications')->restrictOnDelete();
            $table->string('stage', 32);
            $table->date('due_date');
            $table->decimal('balance_at_delivery', 10, 2);
            $table->timestamps();

            $table->unique(['invoice_id', 'stage'], 'invoice_reminder_stage_unique');
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_reminder_deliveries');
    }
};
