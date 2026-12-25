<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 4: custody, riders, dispatch, proof of delivery, bags, manifests, trips and returns. */
return new class extends Migration
{
    private const TABLES = [
        'return_items', 'returns', 'manifest_items', 'manifests', 'trip_stops', 'trips', 'bag_events', 'bag_items', 'bags',
        'delivery_codes', 'proofs_of_delivery', 'delivery_attempts', 'run_stops', 'runs', 'rider_zone', 'delivery_zones', 'delivery_settings',
        'rider_shifts', 'riders', 'vehicles', 'custody_events',
    ];

    /** Steps the network screens need. Added to every company; its own steps stay as they are. */
    private const STEPS = [['sorting', 'in_transit', 0], ['bagged', 'in_transit', 0], ['out_for_delivery', 'received_destination', 0], ['received_hub', 'return_initiated', 0]];

    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_id')->nullable()->after('order_ref');
            $table->string('relation', 10)->nullable()->after('parent_id');
            $table->boolean('is_priority')->default(false)->after('service_type_id');
            $table->date('delivery_date')->nullable()->after('expected_delivery_at');
            $table->string('delivery_window', 20)->nullable()->after('delivery_date');
            $table->decimal('receiver_latitude', 10, 7)->nullable()->after('receiver_country');
            $table->decimal('receiver_longitude', 10, 7)->nullable()->after('receiver_latitude');
            $this->belongs($table, 'parent_id', 'shipments');
        });
        Schema::table('service_types', fn (Blueprint $table) => $table->boolean('is_priority')->default(false)->after('name'));
        Schema::table('shipment_pieces', function (Blueprint $table) {
            $table->string('holder_type', 10)->default('sender');
            $table->unsignedBigInteger('holder_id')->nullable();
            $table->index(['tenant_id', 'holder_type', 'holder_id']);
        });
        Schema::table('shipment_events', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable()->after('received_by');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
        });

        // Append-only. The holder names are kept as they were at that moment.
        Schema::create('custody_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('piece_id');
            $table->string('from_type', 10)->nullable();
            $table->unsignedBigInteger('from_id')->nullable();
            $table->string('from_name', 191)->nullable();
            $table->string('to_type', 10);
            $table->unsignedBigInteger('to_id')->nullable();
            $table->string('to_name', 191);
            $table->string('cause', 30);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_name', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamp('occurred_at');
            $table->index(['piece_id', 'id']);
            $table->index(['shipment_id', 'id']);
            $table->index(['tenant_id', 'to_type', 'to_id', 'occurred_at'], 'custody_to_index');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'piece_id', 'shipment_pieces');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('registration', 20);
            $table->string('type', 20);
            $table->decimal('capacity_kg', 10, 3)->nullable();
            $table->unsignedInteger('capacity_pieces')->nullable();
            $table->unsignedBigInteger('branch_id');
            $table->boolean('is_active')->default(true);
            $table->unique(['tenant_id', 'registration']);
            $this->belongs($table, 'branch_id', 'branches');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('riders', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('employee_code', 30)->nullable();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('vehicle_id')->nullable();
            $table->string('licence_no', 40)->nullable();
            $table->date('licence_expires_on')->nullable();
            $table->boolean('on_break')->default(false);
            $table->decimal('last_latitude', 10, 7)->nullable();
            $table->decimal('last_longitude', 10, 7)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unique(['tenant_id', 'user_id']);
            $table->unique(['tenant_id', 'employee_code']);
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'vehicle_id', 'vehicles');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('rider_shifts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('rider_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->index(['tenant_id', 'starts_at']);
            $table->index(['rider_id', 'starts_at']);
            $this->belongs($table, 'rider_id', 'riders');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('delivery_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->boolean('needs_signature')->default(false);
            $table->boolean('needs_photo')->default(false);
            $table->boolean('needs_code')->default(false);
            $table->boolean('needs_position')->default(false);
            $table->unsignedTinyInteger('max_attempts')->default(3);
            $table->unsignedSmallInteger('max_stops')->default(60);
            $table->timestamps();
        });
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->unsignedBigInteger('branch_id');
            $table->json('postal_codes')->nullable();
            $table->json('cities')->nullable();
            $table->json('polygon')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unique(['tenant_id', 'branch_id', 'name']);
            $this->belongs($table, 'branch_id', 'branches');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('rider_zone', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('delivery_zone_id');
            $table->primary(['rider_id', 'delivery_zone_id']);
            $table->foreign(['tenant_id', 'rider_id'])->references(['tenant_id', 'id'])->on('riders')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'delivery_zone_id'])->references(['tenant_id', 'id'])->on('delivery_zones')->cascadeOnDelete();
        });

        Schema::create('runs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 30);
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('vehicle_id')->nullable();
            $table->unsignedBigInteger('branch_id');
            $table->date('date');
            $table->string('status', 10)->default('planned');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // A rider has one open run a day; a finished one makes room for another.
            $table->string('open_key', 40)->nullable()->storedAs("IF(status = 'finished', NULL, CONCAT(rider_id, ':', date))");
            $table->unique(['tenant_id', 'number']);
            $table->unique('open_key');
            $table->index(['tenant_id', 'date', 'status']);
            $table->index(['tenant_id', 'finished_at']);
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'vehicle_id', 'vehicles');
            $this->belongs($table, 'branch_id', 'branches');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('run_stops', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('run_id');
            $table->string('kind', 10);
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->unsignedBigInteger('shipment_request_id')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->string('status', 10)->default('assigned');
            $table->string('note', 255)->nullable();
            $table->timestamp('loaded_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('open_shipment')->nullable()->storedAs("IF(status IN ('assigned', 'loaded'), shipment_id, NULL)");
            $table->unique('open_shipment');
            $table->index(['run_id', 'sequence']);
            $table->index(['shipment_id', 'id']);
            $this->belongs($table, 'run_id', 'runs');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'shipment_request_id', 'shipment_requests');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('delivery_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->unsignedBigInteger('run_stop_id')->nullable();
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 10);
            $table->string('outcome', 10);
            $table->string('reason', 30)->nullable();
            $table->string('note', 500)->nullable();
            $table->date('wanted_date')->nullable();
            $table->string('wanted_window', 20)->nullable();
            $table->unsignedSmallInteger('parcels')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->char('operation_id', 36);
            $table->timestamp('occurred_at');
            $table->unique(['tenant_id', 'operation_id']);
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['shipment_id', 'id']);
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'run_stop_id', 'run_stops');
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'user_id', 'users');
        });
        Schema::create('proofs_of_delivery', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('attempt_id');
            $table->unsignedBigInteger('shipment_id');
            $table->string('recipient', 120);
            $table->string('relation', 30)->nullable();
            $table->unsignedBigInteger('signature_file_id')->nullable();
            $table->unsignedBigInteger('photo_file_id')->nullable();
            $table->timestamp('code_verified_at')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('amount_due', 19, 4)->default(0);
            $table->decimal('amount_collected', 19, 4)->default(0);
            $table->char('currency', 3);
            $table->unsignedSmallInteger('pieces');
            $table->unsignedSmallInteger('pieces_total');
            $table->string('note', 500)->nullable();
            $table->string('delivered_by', 120);
            $table->timestamp('delivered_at');
            $table->timestamp('voided_at')->nullable();
            $table->unique('attempt_id');
            $table->index(['shipment_id', 'id']);
            $this->belongs($table, 'attempt_id', 'delivery_attempts');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'signature_file_id', 'stored_files');
            $this->belongs($table, 'photo_file_id', 'stored_files');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('delivery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shipment_id');
            $table->char('code_hash', 64);
            $table->string('sent_to', 191)->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique('shipment_id');
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        Schema::create('bags', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 30);
            $table->string('kind', 10)->default('forward');
            $table->unsignedBigInteger('origin_branch_id');
            $table->unsignedBigInteger('destination_branch_id');
            $table->string('status', 10)->default('open');
            $table->string('seal_no', 40)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status']);
            $this->belongs($table, 'origin_branch_id', 'branches');
            $this->belongs($table, 'destination_branch_id', 'branches');
            $this->belongs($table, 'user_id', 'users');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('bag_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('bag_id');
            $table->unsignedBigInteger('piece_id');
            $table->timestamp('added_at');
            $table->timestamp('removed_at')->nullable();
            $table->unsignedBigInteger('open_piece')->nullable()->storedAs('IF(removed_at IS NULL, piece_id, NULL)');
            $table->unique('open_piece');
            $table->index(['bag_id', 'removed_at']);
            $this->belongs($table, 'bag_id', 'bags');
            $this->belongs($table, 'piece_id', 'shipment_pieces');
        });
        Schema::create('bag_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('bag_id');
            $table->string('kind', 20);
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('occurred_at');
            $table->index(['bag_id', 'id']);
            $this->belongs($table, 'bag_id', 'bags');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 30);
            $table->unsignedBigInteger('vehicle_id');
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->string('driver_name', 120);
            $table->string('driver_phone', 40)->nullable();
            $table->string('status', 10)->default('planned');
            $table->string('note', 255)->nullable();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status']);
            $this->belongs($table, 'vehicle_id', 'vehicles');
            $this->belongs($table, 'driver_id', 'riders');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('trip_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('trip_id');
            $table->unsignedTinyInteger('sequence');
            $table->unsignedBigInteger('branch_id');
            $table->timestamp('planned_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('departed_at')->nullable();
            $table->unique(['trip_id', 'sequence']);
            $table->unique(['trip_id', 'branch_id']);
            $this->belongs($table, 'trip_id', 'trips');
            $this->belongs($table, 'branch_id', 'branches');
        });
        Schema::create('manifests', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 30);
            $table->string('kind', 10)->default('forward');
            $table->unsignedBigInteger('trip_id')->nullable();
            $table->unsignedBigInteger('from_branch_id');
            $table->unsignedBigInteger('to_branch_id');
            $table->string('status', 12)->default('draft');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('dispatched_by')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'from_branch_id', 'status']);
            $table->index(['tenant_id', 'to_branch_id', 'status']);
            $this->belongs($table, 'trip_id', 'trips');
            $this->belongs($table, 'from_branch_id', 'branches');
            $this->belongs($table, 'to_branch_id', 'branches');
            $this->belongs($table, 'created_by', 'users');
            $this->belongs($table, 'dispatched_by', 'users');
            $this->belongs($table, 'received_by', 'users');
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('manifest_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('manifest_id');
            $table->unsignedBigInteger('piece_id');
            $table->unsignedBigInteger('bag_id')->nullable();
            $table->string('result', 10)->default('pending');
            $table->string('settlement', 12)->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->unsignedBigInteger('settled_by')->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            // The piece is on the way with this manifest until it is scanned or its loss is settled.
            $table->unsignedBigInteger('open_piece')->nullable()->storedAs("IF(result = 'pending' OR (result = 'missing' AND settlement IS NULL), piece_id, NULL)");
            $table->unique('open_piece');
            $table->unique(['manifest_id', 'piece_id']);
            $table->index(['manifest_id', 'result']);
            $table->index(['tenant_id', 'piece_id']);
            $this->belongs($table, 'manifest_id', 'manifests');
            $this->belongs($table, 'piece_id', 'shipment_pieces');
            $this->belongs($table, 'bag_id', 'bags');
            $this->belongs($table, 'settled_by', 'users');
            $this->belongs($table, 'stored_file_id', 'stored_files');
        });

        Schema::create('returns', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 30);
            $table->unsignedBigInteger('shipment_id');
            $table->string('kind', 10);
            $table->string('reason', 30);
            $table->string('note', 500)->nullable();
            $table->string('status', 12)->default('requested');
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->decimal('charge', 19, 4)->default(0);
            $table->char('currency', 3);
            $table->unsignedBigInteger('reverse_shipment_id')->nullable();
            $table->unsignedBigInteger('exchange_shipment_id')->nullable();
            $table->string('handed_to', 120)->nullable();
            $table->unsignedBigInteger('signature_file_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('merchant_answer', 10)->nullable();
            $table->string('merchant_note', 500)->nullable();
            $table->unsignedBigInteger('merchant_user_id')->nullable();
            $table->timestamp('merchant_answered_at')->nullable();
            $table->unsignedBigInteger('open_shipment')->nullable()->storedAs("IF(status IN ('requested', 'authorised'), shipment_id, NULL)");
            $table->unique(['tenant_id', 'number']);
            $table->unique('open_shipment');
            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['shipment_id', 'id']);

            foreach (['shipment_id' => 'shipments', 'reverse_shipment_id' => 'shipments', 'exchange_shipment_id' => 'shipments', 'requested_by' => 'users', 'decided_by' => 'users', 'merchant_user_id' => 'users', 'signature_file_id' => 'stored_files'] as $column => $on) {
                $this->belongs($table, $column, $on);
            }
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('return_id');
            $table->unsignedBigInteger('piece_id');
            $table->unique(['return_id', 'piece_id']);
            $this->belongs($table, 'return_id', 'returns');
            $this->belongs($table, 'piece_id', 'shipment_pieces');
        });

        $this->existing();
    }

    /** Parcels already on their way get their present holder as the start of the history. */
    private function existing(): void
    {
        $holder = "CASE
            WHEN s.category = 'delivered' THEN 'receiver' WHEN s.category = 'returned' THEN 'sender' WHEN s.category = 'lost' THEN 'lost'
            WHEN s.category = 'transit' THEN 'transit' WHEN s.current_branch_id IS NOT NULL THEN 'branch'
            WHEN s.category IN ('booked', 'cancelled') OR s.status IN ('pickup_requested', 'pickup_assigned') THEN 'sender' ELSE 'transit' END";
        DB::statement("UPDATE shipment_pieces p JOIN shipments s ON s.id = p.shipment_id SET p.holder_type = {$holder}");
        DB::statement("UPDATE shipment_pieces p JOIN shipments s ON s.id = p.shipment_id SET p.holder_id = s.current_branch_id WHERE p.holder_type = 'branch'");
        DB::statement("INSERT INTO custody_events (tenant_id, shipment_id, piece_id, to_type, to_id, to_name, cause, occurred_at)
            SELECT p.tenant_id, p.shipment_id, p.id, p.holder_type, p.holder_id,
                CASE p.holder_type WHEN 'branch' THEN b.name WHEN 'sender' THEN s.sender_name WHEN 'receiver' THEN s.receiver_name WHEN 'lost' THEN 'Lost' ELSE 'On the way' END,
                'start', s.status_changed_at
            FROM shipment_pieces p JOIN shipments s ON s.id = p.shipment_id LEFT JOIN branches b ON b.id = p.holder_id AND p.holder_type = 'branch'");

        foreach (self::STEPS as [$from, $to, $same]) {
            DB::statement('INSERT IGNORE INTO shipment_status_rules (tenant_id, from_status, to_status, same_branch_only)
                SELECT a.tenant_id, a.code, b.code, ? FROM shipment_statuses a JOIN shipment_statuses b ON b.tenant_id = a.tenant_id WHERE a.code = ? AND b.code = ?', [$same, $from, $to]);
        }

        // Rider roles belonged to staff without any right. They are now roles of rider accounts.
        DB::table('roles')->whereIn('key', ['pickup_rider', 'delivery_rider'])->where('is_system', true)->update(['audience' => 'rider']);
    }

    public function down(): void
    {
        DB::table('roles')->whereIn('key', ['pickup_rider', 'delivery_rider'])->where('is_system', true)->update(['audience' => 'staff']);

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('shipment_events', fn (Blueprint $table) => $table->dropColumn(['latitude', 'longitude']));
        Schema::table('shipment_pieces', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'holder_type', 'holder_id']);
            $table->dropColumn(['holder_type', 'holder_id']);
        });
        Schema::table('service_types', fn (Blueprint $table) => $table->dropColumn('is_priority'));
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'parent_id']);
            $table->dropColumn(['parent_id', 'relation', 'is_priority', 'delivery_date', 'delivery_window', 'receiver_latitude', 'receiver_longitude']);
        });
    }

    /** A reference MySQL refuses to point at another tenant's row. */
    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
