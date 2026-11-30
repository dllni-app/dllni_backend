<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_payment_checkouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('section', 24);
            $table->string('purpose', 16);
            $table->uuid('quote_id');
            $table->string('idempotency_key', 80);
            // One nonterminal checkout per domain subject (cart, schedule, revision).
            $table->char('active_subject', 64)->nullable()->unique();
            $table->string('subject', 128);
            $table->char('quote_fingerprint', 64);
            $table->decimal('amount', 18, 2);
            $table->unsignedTinyInteger('currency_id');
            $table->string('state', 40)->index();
            $table->json('reservation_reference');
            $table->json('receipt')->nullable();
            $table->string('exception_code', 80)->nullable();
            $table->unsignedTinyInteger('finalization_attempts')->default(0);
            $table->timestamp('finalization_retry_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'section', 'idempotency_key'], 'cpc_owner_key_uq');
            $table->unique(['user_id', 'section', 'quote_id'], 'cpc_owner_quote_uq');
        });
        Schema::create('customer_payment_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('checkout_id')->unique()->constrained('customer_payment_checkouts')->restrictOnDelete();
            $table->char('provider_account', 64);
            $table->string('bill_no', 100)->unique();
            $table->string('state', 32)->index();
            $table->boolean('mapping_verified')->default(false);
            $table->string('provider_tran_id', 20)->nullable();
            $table->unsignedTinyInteger('provider_status')->nullable();
            $table->text('payment_url')->nullable(); // encrypted at rest
            $table->timestamp('payment_expires_at');
            $table->timestamp('fallback_due_at')->index();
            $table->timestamp('fallback_claimed_at')->nullable();
            $table->timestamp('fallback_finished_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['provider_account', 'provider_tran_id'], 'cpa_account_tran_uq');
        });
        Schema::create('customer_payment_events', function (Blueprint $table): void {
            $table->id();
            $table->char('event_key', 64)->unique();
            $table->char('provider_account', 64);
            $table->string('bill_no', 100)->index();
            $table->unsignedTinyInteger('status_id');
            $table->string('provider_tran_id', 20)->nullable();
            $table->string('state', 24)->index();
            $table->string('exception_code', 80)->nullable();
            $table->timestamps();
        });
        Schema::create('customer_payment_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('checkout_id')->constrained('customer_payment_checkouts')->restrictOnDelete();
            $table->string('target_type', 32);
            $table->string('target_id', 80);
            $table->decimal('amount', 18, 2);
            $table->unsignedTinyInteger('currency_id');
            $table->timestamps();
            $table->unique(['checkout_id', 'target_type', 'target_id'], 'cpa_checkout_target_uq');
        });
        Schema::create('customer_payment_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('checkout_id')->constrained('customer_payment_checkouts')->restrictOnDelete();
            $table->foreignUuid('allocation_id')->nullable()->constrained('customer_payment_allocations')->restrictOnDelete();
            $table->string('intent_key', 80);
            $table->string('provider_idempotency_key', 80)->unique();
            $table->string('provider_tran_id', 20)->nullable();
            $table->decimal('amount', 18, 2);
            $table->unsignedTinyInteger('currency_id');
            $table->string('reason', 80);
            $table->string('state', 24)->index();
            $table->timestamps();
            $table->unique(['checkout_id', 'intent_key'], 'cpr_checkout_intent_uq');
        });
    }

    public function down(): void
    {
        // Preserve evidence, even for an attempted or ambiguous collection.
        foreach (['customer_payment_refunds', 'customer_payment_allocations', 'customer_payment_events', 'customer_payment_attempts', 'customer_payment_checkouts'] as $name) {
            if (Schema::hasTable($name) && DB::table($name)->exists()) {
                throw new RuntimeException('Cannot delete customer payment audit history.');
            }
        }
        foreach (['customer_payment_refunds', 'customer_payment_allocations', 'customer_payment_events', 'customer_payment_attempts', 'customer_payment_checkouts'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
