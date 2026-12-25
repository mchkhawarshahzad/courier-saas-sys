<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'report_exports', 'saved_filters', 'import_rows', 'imports', 'shipment_attachments', 'shipment_events', 'shipment_charges',
        'shipment_pieces', 'shipments', 'shipment_status_rules', 'shipment_statuses', 'basic_rates', 'shipping_settings',
        'parcel_categories', 'service_types', 'usage_counters', 'tracking_sequences', 'merchants', 'branch_coverage', 'branch_user', 'branches',
    ];

    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('code', 12);
            $table->string('name', 120);
            $table->string('type', 30);
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('manager_id')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('line1', 191);
            $table->string('line2', 191)->nullable();
            $table->string('city', 120);
            $table->string('state', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->char('country', 2);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('opening_hours')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $this->belongs($table, 'parent_id', 'branches');
            $this->belongs($table, 'manager_id', 'users');
        });

        Schema::create('branch_user', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->string('scope', 10)->default('branch');
            $table->primary(['user_id', 'branch_id']);
            $table->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::create('branch_coverage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->char('country', 2);
            $table->string('city', 120);
            $table->string('postal_prefix', 12)->nullable();
            $table->boolean('pickup')->default(true);
            $table->boolean('delivery')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'country', 'city']);
            $table->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->cascadeOnDelete();
        });

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('code', 20);
            $table->string('business_name', 160);
            $table->string('contact_name', 120);
            $table->string('email', 191)->nullable();
            $table->string('phone', 40);
            $table->string('tax_number', 60)->nullable();
            $table->string('line1', 191);
            $table->string('line2', 191)->nullable();
            $table->string('city', 120);
            $table->string('state', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->char('country', 2);
            $table->string('billing_type', 20)->default('cash');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('status_reason', 255)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status', 'business_name']);
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'decided_by', 'users');
        });

        // One row per kind of number. The counter only ever goes up.
        Schema::create('tracking_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('scope', 20);
            $table->unsignedBigInteger('next_value')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'scope']);
        });

        Schema::create('usage_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('feature', 40);
            $table->char('period', 7);
            $table->unsignedBigInteger('used')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'feature', 'period']);
        });

        Schema::create('service_types', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('code', 12);
            $table->string('name', 80);
            $table->string('scope', 20)->default('domestic');
            $table->unsignedSmallInteger('transit_hours');
            $table->unsignedInteger('volumetric_divisor')->default(5000);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('parcel_categories', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 80);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('shipping_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->string('tracking_pattern', 60);
            $table->string('awb_pattern', 60);
            $table->decimal('weight_step', 10, 3)->default('0.500');
            $table->decimal('fuel_percent', 7, 4)->default(0);
            $table->decimal('insurance_percent', 7, 4)->default(0);
            $table->decimal('cod_fee_percent', 7, 4)->default(0);
            $table->decimal('cod_fee_minimum', 19, 4)->default(0);
            $table->string('tax_name', 30)->default('Tax');
            $table->decimal('tax_percent', 7, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('basic_rates', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('service_type_id');
            $table->string('scope', 20)->default('domestic');
            $table->decimal('weight_to', 10, 3)->nullable();
            $table->decimal('amount', 19, 4);
            $table->decimal('per_extra_kg', 19, 4)->nullable();
            $table->char('currency', 3);
            $table->timestamps();
            $table->unique(['tenant_id', 'service_type_id', 'scope', 'currency', 'weight_to'], 'basic_rates_slab_unique');
            $table->foreign(['tenant_id', 'service_type_id'])->references(['tenant_id', 'id'])->on('service_types')->restrictOnDelete();
        });

        Schema::create('shipment_statuses', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('code', 40);
            $table->string('label', 60);
            $table->string('public_label', 60);
            $table->string('category', 20);
            $table->string('permission', 80);
            $table->boolean('is_public')->default(true);
            $table->boolean('needs_remarks')->default(false);
            $table->boolean('is_system')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('shipment_status_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('from_status', 40);
            $table->string('to_status', 40);
            $table->boolean('same_branch_only')->default(false);
            $table->unique(['tenant_id', 'from_status', 'to_status']);
            $table->foreign(['tenant_id', 'from_status'])->references(['tenant_id', 'code'])->on('shipment_statuses')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'to_status'])->references(['tenant_id', 'code'])->on('shipment_statuses')->cascadeOnDelete();
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('tracking_no', 40);
            $table->string('awb_no', 40);
            $table->string('source', 20);
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('order_ref', 80)->nullable();
            $table->string('sender_name', 120);
            $table->string('sender_company', 120)->nullable();
            $table->string('sender_phone', 40);
            $table->string('sender_email', 191)->nullable();
            $table->string('sender_line1', 191);
            $table->string('sender_line2', 191)->nullable();
            $table->string('sender_city', 120);
            $table->string('sender_state', 120)->nullable();
            $table->string('sender_postal_code', 20)->nullable();
            $table->char('sender_country', 2);
            $table->string('receiver_name', 120);
            $table->string('receiver_company', 120)->nullable();
            $table->string('receiver_phone', 40);
            $table->string('receiver_email', 191)->nullable();
            $table->string('receiver_line1', 191);
            $table->string('receiver_line2', 191)->nullable();
            $table->string('receiver_city', 120);
            $table->string('receiver_state', 120)->nullable();
            $table->string('receiver_postal_code', 20)->nullable();
            $table->char('receiver_country', 2);
            $table->unsignedBigInteger('service_type_id');
            $table->unsignedBigInteger('parcel_category_id')->nullable();
            $table->unsignedBigInteger('origin_branch_id');
            $table->unsignedBigInteger('destination_branch_id')->nullable();
            $table->unsignedBigInteger('current_branch_id')->nullable();
            $table->string('status', 40);
            $table->string('category', 20);
            $table->string('held_from_status', 40)->nullable();
            $table->unsignedSmallInteger('piece_count');
            $table->decimal('actual_weight', 10, 3);
            $table->decimal('volumetric_weight', 10, 3);
            $table->decimal('chargeable_weight', 10, 3);
            $table->decimal('declared_value', 19, 4)->default(0);
            $table->boolean('is_insured')->default(false);
            $table->decimal('cod_amount', 19, 4)->default(0);
            $table->string('payment_method', 20);
            $table->decimal('total_amount', 19, 4);
            $table->char('currency', 3);
            $table->string('instructions', 500)->nullable();
            $table->date('pickup_date')->nullable();
            $table->string('pickup_window', 20)->nullable();
            $table->timestamp('expected_delivery_at')->nullable();
            $table->timestamp('status_changed_at');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('booked_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'tracking_no']);
            $table->unique(['tenant_id', 'awb_no']);
            $table->index(['tenant_id', 'created_at', 'category', 'expected_delivery_at'], 'shipments_period_index');
            $table->index(['tenant_id', 'category', 'status_changed_at']);
            $table->index(['tenant_id', 'delivered_at']);
            $table->index(['tenant_id', 'closed_at', 'expected_delivery_at']);
            $table->index(['tenant_id', 'order_ref']);
            $table->index(['tenant_id', 'receiver_phone']);
            $table->index(['tenant_id', 'origin_branch_id', 'created_at']);
            $table->index(['tenant_id', 'destination_branch_id', 'created_at']);
            $table->index(['tenant_id', 'current_branch_id', 'closed_at']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'service_type_id', 'service_types');
            $this->belongs($table, 'parcel_category_id', 'parcel_categories');
            $this->belongs($table, 'origin_branch_id', 'branches');
            $this->belongs($table, 'destination_branch_id', 'branches');
            $this->belongs($table, 'current_branch_id', 'branches');
            $this->belongs($table, 'booked_by', 'users');
            $table->foreign(['tenant_id', 'status'])->references(['tenant_id', 'code'])->on('shipment_statuses')->restrictOnDelete();
        });

        Schema::create('shipment_pieces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedSmallInteger('piece_no');
            $table->string('barcode', 50);
            $table->decimal('weight', 10, 3);
            $table->decimal('length', 10, 2)->nullable();
            $table->decimal('width', 10, 2)->nullable();
            $table->decimal('height', 10, 2)->nullable();
            $table->string('contents', 191)->nullable();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'barcode']);
            $table->unique(['shipment_id', 'piece_no']);
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        Schema::create('shipment_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedTinyInteger('position');
            $table->string('kind', 20);
            $table->string('description', 120);
            $table->decimal('amount', 19, 4);
            $table->char('currency', 3);
            $table->unique(['shipment_id', 'position']);
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        // Append-only. The unique operation id makes a repeated request harmless.
        Schema::create('shipment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('shipment_id');
            $table->string('kind', 20)->default('status');
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->string('category', 20);
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_name', 120)->nullable();
            $table->string('remarks', 500)->nullable();
            $table->string('received_by', 120)->nullable();
            $table->boolean('is_public')->default(true);
            $table->char('operation_id', 36);
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->index(['shipment_id', 'id']);
            $table->index(['tenant_id', 'category', 'occurred_at', 'shipment_id'], 'shipment_events_report_index');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('shipment_attachments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('event_id')->nullable();
            $table->unsignedBigInteger('stored_file_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'event_id', 'shipment_events');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'stored_file_id', 'stored_files');
        });

        Schema::create('imports', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('stored_file_id');
            $table->char('checksum', 64);
            $table->string('status', 20);
            $table->unsignedBigInteger('origin_branch_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedInteger('booked_rows')->default(0);
            $table->string('failure', 500)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'checksum']);
            $this->belongs($table, 'origin_branch_id', 'branches');
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'stored_file_id', 'stored_files');
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('import_id');
            $table->unsignedInteger('row_no');
            $table->string('status', 10);
            $table->json('payload');
            $table->json('errors')->nullable();
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->unique(['import_id', 'row_no']);
            $table->index(['import_id', 'status', 'row_no']);
            $this->belongs($table, 'import_id', 'imports');
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        Schema::create('saved_filters', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('user_id');
            $table->string('page', 30);
            $table->string('name', 60);
            $table->json('query');
            $table->timestamps();
            $table->unique(['user_id', 'page', 'name']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        Schema::create('report_exports', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('user_id');
            $table->string('report', 40);
            $table->string('format', 5);
            $table->json('filters');
            $table->string('status', 10)->default('queued');
            $table->unsignedInteger('row_count')->nullable();
            $table->string('failure', 255)->nullable();
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'user_id', 'created_at']);
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'stored_file_id', 'stored_files');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** A reference MySQL refuses to point at another tenant's row. */
    private function belongs(Blueprint $table, string $column, string $parent): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($parent)->restrictOnDelete();
    }
};
