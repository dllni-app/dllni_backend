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
        Schema::table('customer_payment_refunds', function (Blueprint $table): void {
            $table->char('provider_account', 64)->nullable();
            $table->unsignedTinyInteger('execution_attempts')->default(0);
            $table->timestamp('execution_claimed_at')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('exception_code', 80)->nullable();
            $table->unique(['provider_account', 'provider_tran_id'], 'cpr_account_tran_uq');
            $table->index(['state', 'retry_at'], 'cpr_execution_due_idx');
        });
        // Only normalized provider evidence, not tokens, notes, or raw replies.
        // An account/transaction identity cannot be reused for another bill/type.
        Schema::create('customer_payment_provider_transactions', function (Blueprint $table): void {
            $table->id();
            $table->char('provider_account', 64);
            $table->unsignedBigInteger('tran_id');
            $table->string('bill_no', 100);
            $table->unsignedTinyInteger('tran_type_id');
            $table->decimal('amount', 18, 2);
            $table->unsignedTinyInteger('currency_id');
            $table->foreignUuid('checkout_id')->nullable()->constrained('customer_payment_checkouts')->restrictOnDelete();
            $table->foreignUuid('refund_id')->nullable()->constrained('customer_payment_refunds')->restrictOnDelete();
            $table->string('state', 24)->index();
            $table->string('exception_code', 80)->nullable();
            $table->timestamps();
            $table->unique(['provider_account', 'tran_id'], 'cppt_account_tran_uq');
            $table->index(['provider_account', 'bill_no'], 'cppt_account_bill_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('customer_payment_provider_transactions')->exists()
            || DB::table('customer_payment_refunds')->where('execution_attempts', '>', 0)->exists()) {
            throw new RuntimeException('Cannot delete provider refund execution evidence.');
        }
        Schema::dropIfExists('customer_payment_provider_transactions');
        Schema::table('customer_payment_refunds', function (Blueprint $table): void {
            $table->dropUnique('cpr_account_tran_uq');
            $table->dropIndex('cpr_execution_due_idx');
            $table->dropColumn(['provider_account', 'execution_attempts', 'execution_claimed_at',
                'retry_at', 'submitted_at', 'confirmed_at', 'exception_code']);
        });
    }
};
