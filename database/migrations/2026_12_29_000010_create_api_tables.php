<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 7: keys of merchants for the API, requests that must not run twice, and the log. */
return new class extends Migration
{
    public function up(): void
    {
        // Stands for a program, not for a person: it cannot sign in and is no member of a team.
        Schema::table('users', fn (Blueprint $table) => $table->boolean('is_service')->default(false)->after('type'));

        Schema::create('api_keys', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id');
            $table->string('name', 80);
            $table->string('prefix', 16);
            // Only the hash: the key itself is shown once.
            $table->char('key_hash', 64)->unique();
            $table->json('scopes');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'merchant_id']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'created_by', 'users');
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('api_key_id');
            // Compared byte by byte: "a" and "A" are two keys.
            $table->string('key', 100)->collation('utf8mb4_bin');
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('status')->nullable();
            $table->mediumText('response')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('expires_at')->index();
            $table->unique(['tenant_id', 'api_key_id', 'key']);
            $this->belongs($table, 'api_key_id', 'api_keys');
        });

        // Grows without bound between two cleanings, and holds no business truth.
        Schema::create('api_request_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('api_key_id');
            $table->uuid('request_id');
            $table->string('method', 7);
            $table->string('route', 120);
            $table->unsignedSmallInteger('status');
            $table->string('code', 60)->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');
            $table->index(['tenant_id', 'api_key_id', 'id']);
            $table->index('created_at');
            $this->belongs($table, 'api_key_id', 'api_keys');
        });
    }

    public function down(): void
    {
        array_map(Schema::dropIfExists(...), ['api_request_logs', 'idempotency_keys', 'api_keys']);
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_service'));
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
