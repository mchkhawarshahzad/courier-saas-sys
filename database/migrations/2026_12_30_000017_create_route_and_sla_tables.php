<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8: planned routes with arrival times, and promises of service with their breaches. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('speed_kmh')->default(25);
            $table->unsignedSmallInteger('stop_minutes')->default(6);
            $table->string('starts_at', 5)->default('09:00');
            // An OSRM server of the company. Without one, straight lines are measured.
            $table->string('router_url', 255)->nullable();
        });

        Schema::table('runs', function (Blueprint $table) {
            $table->decimal('route_km', 9, 2)->nullable();
            $table->string('route_source', 8)->nullable();
            $table->string('route_problem', 255)->nullable();
            $table->unsignedSmallInteger('route_unknown')->default(0);
            $table->timestamp('back_at')->nullable();
            $table->timestamp('routed_at')->nullable();
        });

        Schema::table('run_stops', function (Blueprint $table) {
            $table->timestamp('arrives_at')->nullable();
            // The end of the time window or the promised time, whichever comes first.
            $table->timestamp('must_by')->nullable();
            $table->timestamp('late_told_at')->nullable();
            $table->index(['tenant_id', 'late_told_at']);
        });

        Schema::create('sla_policies', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 80);
            $table->string('kind', 10);
            $table->unsignedBigInteger('service_type_id')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->char('from_country', 2)->nullable();
            $table->char('to_country', 2)->nullable();
            $table->string('starts', 10);
            $table->unsignedSmallInteger('hours');
            $table->boolean('skip_holds')->default(true);
            $table->boolean('skip_closed_days')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign(['tenant_id', 'service_type_id'])->references(['tenant_id', 'id'])->on('service_types')->restrictOnDelete();
            $table->foreign(['tenant_id', 'merchant_id'])->references(['tenant_id', 'id'])->on('merchants')->restrictOnDelete();
        });

        // The promise as it was when the parcel was booked. Later changes of the policy do not touch it.
        Schema::create('shipment_slas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('sla_policy_id')->nullable();
            $table->string('kind', 10);
            $table->string('starts', 10);
            $table->unsignedSmallInteger('hours');
            $table->boolean('skip_holds');
            $table->boolean('skip_closed_days');
            $table->string('state', 10);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('held_at')->nullable();
            $table->unsignedInteger('held_minutes')->default(0);
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('breached_at')->nullable();
            $table->timestamps();
            $table->unique(['shipment_id', 'kind']);
            $table->index(['tenant_id', 'state', 'due_at']);
            $table->foreign(['tenant_id', 'shipment_id'])->references(['tenant_id', 'id'])->on('shipments')->restrictOnDelete();
            $table->foreign(['tenant_id', 'sla_policy_id'])->references(['tenant_id', 'id'])->on('sla_policies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_slas');
        Schema::dropIfExists('sla_policies');
        Schema::table('run_stops', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'late_told_at']);
            $table->dropColumn(['arrives_at', 'must_by', 'late_told_at']);
        });
        Schema::table('runs', fn (Blueprint $table) => $table->dropColumn(['route_km', 'route_source', 'route_problem', 'route_unknown', 'back_at', 'routed_at']));
        Schema::table('delivery_settings', fn (Blueprint $table) => $table->dropColumn(['speed_kmh', 'stop_minutes', 'starts_at', 'router_url']));
    }
};
