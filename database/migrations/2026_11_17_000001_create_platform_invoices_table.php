<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly platform subscription invoices issued manually by PawPrint
 * (WordPress) to this facility. Kept separate from the customer appointment
 * `invoices` table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('invoice_number', 40)->unique();
            $table->unsignedBigInteger('wordpress_facility_owner_id')->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('USD');
            $table->date('due_date');
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->unsignedSmallInteger('grace_period_days')->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('sent')->index();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->decimal('amount_paid', 10, 2)->nullable();
            $table->string('stripe_checkout_session_id')->nullable()->unique();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->string('wordpress_callback_url', 500)->nullable();
            $table->text('wordpress_callback_secret')->nullable();
            $table->timestamp('wordpress_synced_at')->nullable();
            $table->unsignedInteger('wordpress_sync_attempts')->default(0);
            $table->text('wordpress_sync_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_invoices');
    }
};
