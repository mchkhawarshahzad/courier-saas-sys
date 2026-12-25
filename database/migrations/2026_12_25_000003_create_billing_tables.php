<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->char('currency', 3);
            $table->string('billing_interval', 10);
            $table->decimal('amount', 19, 4);
            $table->timestamps();
            $table->unique(['plan_id', 'currency', 'billing_interval']);
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->string('feature_key', 60);
            $table->unsignedBigInteger('value')->nullable()->comment('null = unlimited; switches use 0 and 1');
            $table->timestamps();
            $table->unique(['plan_id', 'feature_key']);
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->string('billing_interval', 10);
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->timestamp('grace_ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('ended_at')->nullable();
            $table->string('last_reminder', 40)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['status', 'current_period_end']);
        });

        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('subscription_id');
            $table->string('event', 40);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->string('billing_interval', 10);
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->timestamp('period_end')->nullable();
            $table->string('reference', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('actor_name', 120);
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['tenant_id', 'subscription_id'])->references(['tenant_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });

        Schema::create('tenant_feature_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('feature_key', 60);
            $table->unsignedBigInteger('value')->nullable();
            $table->string('reason', 255);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'feature_key']);
        });
    }

    public function down(): void
    {
        foreach (['tenant_feature_overrides', 'subscription_events', 'subscriptions', 'plan_features', 'plan_prices'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
