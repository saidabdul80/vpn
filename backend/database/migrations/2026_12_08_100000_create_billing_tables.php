<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8: optional, admin-controlled billing (Paystack). Nothing here is used while billing is off. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();            // e.g. monthly
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('duration_days');
            $table->unsignedSmallInteger('device_limit')->default(5);
            $table->json('features')->nullable();            // see App\Support\Features
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->boolean('is_public')->default(true);     // shown on the pricing page
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->char('currency', 3);                      // NGN, USD, GHS, ZAR, KES
            $table->unsignedBigInteger('amount_minor');       // kobo / cents
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['plan_id', 'currency']);
        });

        Schema::table('access_codes', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->after('features')->constrained('plans')->nullOnDelete();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('access_code_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('plans');
            $table->foreignId('plan_price_id')->nullable()->constrained('plan_prices')->nullOnDelete();
            $table->string('buyer_email');                    // receipts and code recovery only
            $table->string('status', 16);                     // trialing|active|past_due|cancelled|expired
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->boolean('auto_renew')->default(false);
            $table->string('provider', 16)->default('paystack');
            $table->text('authorization')->nullable();        // encrypted Paystack reusable authorization
            $table->string('card_summary', 64)->nullable();   // e.g. "visa •••• 4081"
            $table->unsignedSmallInteger('renewal_failures')->default(0);
            $table->timestamp('next_renewal_attempt_at')->nullable();
            $table->char('recovery_token_hash', 64)->nullable();
            $table->timestamp('recovery_expires_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'current_period_end']);
            $table->index('buyer_email');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('access_code_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('plan_id')->constrained('plans');
            $table->foreignId('plan_price_id')->nullable()->constrained('plan_prices')->nullOnDelete();
            $table->string('provider', 16)->default('paystack');
            $table->string('reference', 64)->unique();
            $table->string('purpose', 16);                    // new | renew | auto_renew
            $table->string('email');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 16)->default('pending'); // pending|success|failed|abandoned|refunded
            $table->string('provider_transaction_id', 32)->nullable();
            $table->string('channel', 32)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->text('code_ciphertext')->nullable();      // new code, encrypted, until shown once on the success page
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 16);
            $table->string('event_id', 100);
            $table->string('type', 64);
            $table->boolean('signature_valid');
            $table->json('payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 32)->unique();           // ASH-2026-000001
            $table->timestamp('issued_at');
            $table->string('buyer_email');
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->json('lines');
            $table->timestamps();
        });

        // One free trial per email address (stored as an HMAC, not the address).
        Schema::create('trial_claims', function (Blueprint $table) {
            $table->id();
            $table->char('email_hash', 64)->unique();
            $table->foreignId('access_code_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trial_claims');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('subscriptions');
        Schema::table('access_codes', fn (Blueprint $table) => $table->dropConstrainedForeignId('plan_id'));
        Schema::dropIfExists('plan_prices');
        Schema::dropIfExists('plans');
    }
};
