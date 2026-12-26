<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 7: shops of merchants and their orders, and accounts at carriers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id');
            // The service account that books, so that history shows which shop it was.
            $table->unsignedBigInteger('user_id');
            $table->string('provider', 20);
            $table->string('name', 70);
            $table->string('store_url', 300)->nullable();
            // Encrypted as a whole.
            $table->text('credentials');
            $table->json('settings');
            $table->boolean('is_active')->default(true);
            $table->timestamp('imported_until')->nullable();
            $table->timestamp('failing_since')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'removed_at', 'provider']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'created_by', 'users');
        });

        // One row for each order of a shop, before anything is booked: that is what makes a second arrival harmless.
        Schema::create('integration_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('integration_id');
            $table->string('external_id', 100)->collation('utf8mb4_bin');
            $table->string('number', 80);
            $table->string('state', 10)->default('waiting');
            $table->string('reason', 500)->nullable();
            // Contains the receiver, so it is emptied some time after the booking.
            $table->json('data')->nullable();
            $table->boolean('is_edited')->default(false);
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->timestamp('ordered_at')->nullable();
            // What the shop has been told, and what it still has to be told.
            $table->timestamp('shipped_told_at')->nullable();
            $table->string('result_told', 10)->nullable();
            $table->string('tell_state', 10)->nullable();
            $table->unsignedTinyInteger('tell_attempts')->default(0);
            $table->timestamp('tell_next_at')->nullable();
            $table->string('tell_error', 500)->nullable();
            $table->timestamps();
            $table->unique(['integration_id', 'external_id']);
            $table->unique('shipment_id');
            $table->index(['integration_id', 'state', 'id']);
            $table->index(['tell_state', 'tell_next_at']);
            $table->foreign(['tenant_id', 'integration_id'])->references(['tenant_id', 'id'])->on('integrations')->cascadeOnDelete();
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        Schema::create('integration_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('integration_id');
            $table->string('direction', 3);
            $table->string('action', 160);
            $table->unsignedSmallInteger('status')->nullable();
            $table->boolean('is_ok');
            $table->string('detail', 500)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at');
            $table->index(['integration_id', 'id']);
            $table->index('created_at');
            $table->foreign(['tenant_id', 'integration_id'])->references(['tenant_id', 'id'])->on('integrations')->cascadeOnDelete();
        });

        Schema::create('carrier_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('carrier', 20);
            $table->string('name', 70);
            $table->text('credentials');
            $table->boolean('is_active')->default(false);
            // Set only by an answer of the carrier itself.
            $table->timestamp('checked_at')->nullable();
            $table->string('account_name', 191)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });
    }

    public function down(): void
    {
        foreach (['carrier_accounts', 'integration_logs', 'integration_orders', 'integrations'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
