<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 7: what happened, and who is told about it, by message or by webhook. */
return new class extends Migration
{
    public function up(): void
    {
        // Written in the transaction of the change itself, so it is neither lost nor told when the change was undone.
        Schema::create('happenings', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('kind', 40);
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('subject_id');
            $table->json('data');
            $table->timestamp('created_at');
            $table->timestamp('spread_at')->nullable();
            $table->index(['spread_at', 'tenant_id', 'id']);
            $table->index('created_at');
            $this->belongs($table, 'merchant_id', 'merchants');
        });

        Schema::create('message_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('channel', 10);
            $table->boolean('is_active')->default(false);
            // Encrypted as a whole: it contains passwords and tokens.
            $table->text('settings');
            $table->timestamp('tested_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'channel']);
        });

        // Only what differs from the standard in EventCatalogue.
        Schema::create('message_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('event', 40);
            $table->string('audience', 10);
            $table->string('channel', 10);
            $table->boolean('is_on');
            $table->unique(['tenant_id', 'event', 'audience', 'channel']);
        });

        Schema::create('message_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('event', 40);
            $table->string('audience', 10);
            $table->string('channel', 10);
            $table->string('locale', 5);
            $table->string('subject', 191)->nullable();
            $table->text('body');
            $table->timestamps();
            $table->unique(['tenant_id', 'event', 'audience', 'channel', 'locale'], 'message_texts_one');
        });

        Schema::create('message_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('event', 40);
            $table->string('channel', 10);
            $table->boolean('is_on');
            $table->unique(['tenant_id', 'user_id', 'event', 'channel']);
            $this->belongs($table, 'user_id', 'users');
        });

        // People without an account who want no more messages.
        Schema::create('message_optouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('channel', 10);
            $table->string('address', 191);
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'channel', 'address']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('happening_id')->nullable();
            $table->string('event', 40);
            $table->string('audience', 10);
            $table->string('channel', 10);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('shipment_id')->nullable();
            // An address, a number, or the account for messages inside the system.
            $table->string('recipient', 191);
            $table->string('locale', 5);
            $table->string('subject', 191)->nullable();
            $table->text('body');
            $table->json('values')->nullable();
            $table->string('url', 500)->nullable();
            $table->string('state', 10)->default('waiting');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('provider_id', 191)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('next_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['happening_id', 'channel', 'recipient', 'audience']);
            $table->index(['tenant_id', 'user_id', 'channel', 'read_at', 'id']);
            $table->index(['tenant_id', 'id']);
            $table->index(['state', 'next_at']);
            $table->index('provider_id');
            $table->index('created_at');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('endpoint', 700);
            $table->char('endpoint_hash', 64)->unique();
            $table->string('p256dh', 120);
            $table->string('auth', 60);
            $table->string('device', 120)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'user_id']);
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id');
            $table->string('url', 500);
            $table->json('events');
            $table->text('secret');
            $table->boolean('is_active')->default(true);
            // Since when nothing has arrived. After three days it is switched off.
            $table->timestamp('failing_since')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'created_by', 'users');
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('endpoint_id');
            $table->unsignedBigInteger('happening_id')->nullable();
            $table->string('event', 40);
            $table->text('payload');
            $table->string('state', 10)->default('waiting');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('status')->nullable();
            $table->string('error', 300)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('next_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['endpoint_id', 'happening_id']);
            $table->index(['state', 'next_at']);
            $table->index('created_at');
            $table->foreign(['tenant_id', 'endpoint_id'])->references(['tenant_id', 'id'])->on('webhook_endpoints')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        array_map(Schema::dropIfExists(...), ['webhook_deliveries', 'webhook_endpoints', 'push_subscriptions', 'messages', 'message_optouts', 'message_preferences', 'message_texts', 'message_rules', 'message_channels', 'happenings']);
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
