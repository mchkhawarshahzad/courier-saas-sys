<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Two-factor sign-in, retention, erased people, backups and monitoring. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'platform_admins'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->text('two_factor_secret')->nullable()->comment('encrypted');
                $table->text('two_factor_codes')->nullable()->comment('hashes of unused recovery codes');
                $table->timestamp('two_factor_at')->nullable()->comment('confirmed');
                $table->unsignedInteger('two_factor_step')->nullable()->comment('the time step of the last used code');

                if ($name === 'users') {
                    $table->timestamp('erased_at')->nullable();
                }
            });
        }

        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('require_two_factor')->default(false);
            $table->timestamp('purged_at')->nullable();
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->timestamp('erased_at')->nullable()->comment('the people on it were removed');
            $table->index(['tenant_id', 'erased_at', 'closed_at']);
            $table->index(['tenant_id', 'receiver_email']);
        });
        Schema::table('tickets', fn (Blueprint $table) => $table->timestamp('erased_at')->nullable());
        Schema::table('imports', fn (Blueprint $table) => $table->unsignedBigInteger('stored_file_id')->nullable()->change());

        Schema::create('retention_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('subject', 30);
            $table->unsignedSmallInteger('days');
            $table->timestamps();
            $table->unique(['tenant_id', 'subject']);
        });

        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('state', 10)->default('running')->comment('running, done, failed, pruned');
            $table->string('disk', 40);
            $table->string('path', 191)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->char('checksum', 64)->nullable();
            $table->boolean('is_encrypted')->default(false);
            $table->json('contents')->nullable()->comment('rows and money totals at that moment');
            $table->unsignedInteger('files')->default(0);
            $table->unsignedBigInteger('files_size')->default(0);
            $table->text('problem')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('checked_at')->nullable()->comment('restored and compared');
            $table->string('check_result', 500)->nullable();
            $table->timestamps();
            $table->index(['state', 'created_at']);
        });

        Schema::create('system_issues', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 40)->unique();
            $table->string('kind', 10)->comment('error, query');
            $table->string('title', 500);
            $table->string('place', 255)->nullable();
            $table->text('details')->nullable();
            $table->unsignedInteger('times')->default(0);
            $table->unsignedInteger('worst_ms')->nullable();
            $table->timestamp('first_at');
            $table->timestamp('last_at');
            $table->timestamp('told_at')->nullable();
            $table->timestamp('solved_at')->nullable();
            $table->index(['kind', 'solved_at', 'last_at']);
        });

        // No foreign keys and no tenant: numbers about the system, not about people.
        Schema::create('route_hours', function (Blueprint $table) {
            $table->id();
            $table->string('route', 150);
            $table->timestamp('hour');
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->unsignedBigInteger('total_ms')->default(0);
            $table->unsignedInteger('worst_ms')->default(0);
            foreach ([50, 100, 200, 400, 800, 1600, 3200] as $limit) {
                $table->unsignedInteger("under_{$limit}")->default(0);
            }
            $table->unique(['route', 'hour']);
            $table->index('hour');
        });
    }

    public function down(): void
    {
        foreach (['route_hours', 'system_issues', 'backups', 'retention_rules'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('tickets', fn (Blueprint $table) => $table->dropColumn('erased_at'));
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'erased_at', 'closed_at']);
            $table->dropIndex(['tenant_id', 'receiver_email']);
            $table->dropColumn('erased_at');
        });
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['require_two_factor', 'purged_at']));
        Schema::table('platform_admins', fn (Blueprint $table) => $table->dropColumn(['two_factor_secret', 'two_factor_codes', 'two_factor_at', 'two_factor_step']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['two_factor_secret', 'two_factor_codes', 'two_factor_at', 'two_factor_step', 'erased_at']));
    }
};
