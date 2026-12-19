<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_fine_rules', function (Blueprint $t) {
            $t->id();
            $t->string('section', 24);
            $t->string('order_type', 40);
            $t->string('code', 80);
            $t->string('name');
            $t->text('description');
            $t->decimal('amount', 14, 2);
            $t->string('mode', 16)->default('manual');
            $t->json('conditions')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->boolean('active')->default(false);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['section', 'code', 'version']);
        });
        Schema::create('customer_fines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('section', 24);
            $t->string('order_id', 64);
            $t->string('incident_key', 191)->unique();
            $t->unsignedBigInteger('rule_id')->nullable();
            $t->unsignedInteger('rule_version')->nullable();
            $t->string('reason');
            $t->text('description');
            $t->text('evidence')->nullable();
            $t->decimal('amount', 14, 2);
            $t->string('source', 16);
            $t->string('status', 20)->default('due');
            $t->unsignedTinyInteger('deferrals')->default(0);
            $t->string('reserved_checkout_id', 36)->nullable()->unique();
            $t->string('collection_section', 24)->nullable();
            $t->string('collection_order_id', 64)->nullable();
            $t->string('payment_method', 24)->nullable();
            $t->string('receipt_reference', 100)->nullable()->unique();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'status', 'created_at', 'id']);
        });
        Schema::create('customer_fine_quotes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('section', 24);
            $t->string('quote_id', 36);
            $t->unsignedBigInteger('fine_id')->nullable();
            $t->string('decision', 12);
            $t->decimal('amount', 14, 2)->default(0);
            $t->unsignedTinyInteger('deferrals')->default(0);
            $t->string('checkout_id', 36)->nullable()->unique();
            $t->string('state', 16)->default('quoted');
            $t->json('collection_order_ids')->nullable();
            $t->timestamp('deferral_restored_at')->nullable();
            $t->timestamps();
            $t->unique(['section', 'quote_id']);
        });
        Schema::create('customer_fine_audits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('fine_id')->nullable()->index();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('action', 32);
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->text('reason')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_fine_audits');
        Schema::dropIfExists('customer_fine_quotes');
        Schema::dropIfExists('customer_fines');
        Schema::dropIfExists('customer_fine_rules');
    }
};
