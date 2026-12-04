<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per invoice, reminder stage and owner, so each owner gets each
 * grace period reminder once and a failed email can be retried on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_invoice_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('platform_invoice_id')->constrained('platform_invoices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('stage', 20);
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->unsignedTinyInteger('email_attempts')->default(0);
            $table->timestamps();

            $table->unique(['platform_invoice_id', 'stage', 'user_id'], 'platform_invoice_reminders_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_invoice_reminders');
    }
};
