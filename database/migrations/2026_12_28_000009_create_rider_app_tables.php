<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 6: phones of riders, what they send, and where riders were during a shift. */
return new class extends Migration
{
    private const TABLES = ['rider_actions', 'rider_uploads', 'rider_locations', 'rider_breaks', 'rider_devices'];

    public function up(): void
    {
        Schema::create('rider_devices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->uuid('installation');
            $table->string('name', 120);
            $table->string('platform', 10);
            $table->string('app_version', 20);
            $table->string('locale', 5)->nullable();
            // Only the hash: the token itself is in the keystore of the phone.
            $table->char('token_hash', 64)->unique();
            $table->string('push_token', 500)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('signed_out_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'user_id', 'installation']);
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('rider_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('rider_shift_id');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $this->belongs($table, 'rider_shift_id', 'rider_shifts');
        });

        Schema::create('rider_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('rider_shift_id');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedSmallInteger('accuracy')->nullable();
            $table->timestamp('recorded_at');
            // A batch that is sent twice adds nothing.
            $table->unique(['tenant_id', 'rider_id', 'recorded_at']);
            $table->index('recorded_at');
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'rider_shift_id', 'rider_shifts');
        });

        Schema::create('rider_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('rider_id');
            $table->uuid('uuid');
            $table->string('kind', 10);
            $table->unsignedBigInteger('file_id');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'uuid']);
            $table->index(['used_at', 'created_at']);
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'file_id', 'stored_files');
        });

        Schema::create('rider_actions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid');
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('rider_device_id')->nullable();
            $table->string('kind', 30);
            $table->unsignedBigInteger('run_id')->nullable();
            $table->unsignedBigInteger('run_stop_id')->nullable();
            $table->json('payload');
            $table->timestamp('happened_at');
            $table->timestamp('received_at');
            $table->string('status', 10);
            $table->string('message', 500)->nullable();
            $table->unsignedBigInteger('settled_by')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->string('settled_note', 500)->nullable();
            // Each action once, however often the phone sends it.
            $table->unique(['tenant_id', 'uuid']);
            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'rider_id', 'received_at']);
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'rider_device_id', 'rider_devices');
            $this->belongs($table, 'run_id', 'runs');
            $this->belongs($table, 'run_stop_id', 'run_stops');
            $this->belongs($table, 'settled_by', 'users');
        });
    }

    public function down(): void
    {
        array_map(Schema::dropIfExists(...), self::TABLES);
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
