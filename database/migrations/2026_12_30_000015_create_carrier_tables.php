<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8: parcels handed to other carriers, what they report, and what they charge. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carrier_accounts', function (Blueprint $table) {
            // Settles the cash and the charges of this carrier. Without one, its invoices become supplier bills.
            $table->unsignedBigInteger('partner_id')->nullable()->after('name');
            $this->belongs($table, 'partner_id', 'partners');
        });
        // Where a carrier says it happened. Our own events have a branch.
        Schema::table('shipment_events', fn (Blueprint $table) => $table->string('place', 120)->nullable()->after('branch_id'));

        Schema::create('carrier_shipments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->string('state', 10);
            $table->string('service', 60)->nullable();
            $table->string('service_name', 120)->nullable();
            $table->string('number', 60)->nullable();
            $table->decimal('price', 19, 4)->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedBigInteger('label_file_id')->nullable();
            // What needs somebody's attention, in words.
            $table->string('problem', 500)->nullable();
            $table->string('end_note', 300)->nullable();
            $table->timestamp('booked_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamp('cancel_asked_at')->nullable();
            $table->timestamp('asked_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            // One open handover per shipment, whatever happens at the same time.
            $table->unsignedBigInteger('open_shipment')->nullable()->storedAs("IF(state IN ('booking', 'booked', 'unsure'), shipment_id, NULL)")->unique();
            $table->unique(['account_id', 'number']);
            $table->index(['tenant_id', 'state', 'asked_at']);
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'account_id', 'carrier_accounts');
            $this->belongs($table, 'partner_id', 'partners');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'label_file_id', 'stored_files');
        });

        Schema::create('carrier_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('handover_id');
            // Their words stay as they are. The group is ours, or empty when we do not know the word.
            $table->string('words', 191);
            $table->string('group', 20)->nullable();
            $table->string('place', 120)->nullable();
            $table->timestamp('happened_at');
            // Set when a person typed it in.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->char('fingerprint', 64);
            $table->timestamps();
            $table->unique(['handover_id', 'fingerprint']);
            $this->belongs($table, 'handover_id', 'carrier_shipments');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('carrier_pickups', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->date('wanted_on');
            $table->unsignedSmallInteger('parcels');
            $table->string('state', 10);
            $table->string('answer', 300)->nullable();
            $table->uuid('operation_id');
            $table->timestamps();
            $table->unique(['tenant_id', 'operation_id']);
            $this->belongs($table, 'account_id', 'carrier_accounts');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('carrier_invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->string('number', 60);
            $table->char('currency', 3);
            $table->date('invoiced_on');
            $table->decimal('tax', 19, 4)->default(0);
            // Net and tax of the accepted lines, once posted.
            $table->decimal('accepted', 19, 4)->default(0);
            $table->string('state', 10)->default('open');
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->unsignedBigInteger('expense_id')->nullable();
            $table->unsignedBigInteger('partner_statement_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->date('posted_on')->nullable();
            $table->timestamps();
            $table->string('live_number', 60)->nullable()->storedAs("IF(state = 'discarded', NULL, number)");
            $table->unique(['account_id', 'live_number']);
            $this->belongs($table, 'account_id', 'carrier_accounts');
            $this->belongs($table, 'partner_id', 'partners');
            $this->belongs($table, 'stored_file_id', 'stored_files');
            $this->belongs($table, 'expense_id', 'expenses');
            $this->belongs($table, 'partner_statement_id', 'partner_statements');
            $this->belongs($table, 'created_by', 'users');
            $this->belongs($table, 'posted_by', 'users');
        });

        Schema::create('carrier_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('handover_id')->nullable();
            $table->string('number', 60);
            $table->decimal('charged', 19, 4);
            $table->decimal('agreed', 19, 4)->nullable();
            $table->string('result', 10);
            $table->string('decision', 10)->nullable();
            $table->timestamps();
            // The same parcel is accepted for payment once.
            $table->unsignedBigInteger('paid_handover')->nullable()->storedAs("IF(decision = 'accepted', handover_id, NULL)")->unique();
            $table->index(['tenant_id', 'number']);
            $this->belongs($table, 'invoice_id', 'carrier_invoices');
            $this->belongs($table, 'handover_id', 'carrier_shipments');
        });

        // Cash that a delivery partner holds for us, and the statement that brings it in.
        Schema::table('cash_collections', function (Blueprint $table) {
            $table->unsignedBigInteger('partner_id')->nullable()->after('rider_id');
            $table->unsignedBigInteger('partner_statement_id')->nullable()->after('partner_id');
            $this->belongs($table, 'partner_id', 'partners');
            $this->belongs($table, 'partner_statement_id', 'partner_statements');
        });
        Schema::table('partner_statements', function (Blueprint $table) {
            $table->decimal('charges', 19, 4)->default(0)->after('commissions');
            $table->decimal('collected', 19, 4)->default(0)->after('charges');
        });
    }

    public function down(): void
    {
        Schema::table('partner_statements', fn (Blueprint $table) => $table->dropColumn(['charges', 'collected']));
        Schema::table('cash_collections', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'partner_id']);
            $table->dropForeign(['tenant_id', 'partner_statement_id']);
            $table->dropColumn(['partner_id', 'partner_statement_id']);
        });

        foreach (['carrier_invoice_lines', 'carrier_invoices', 'carrier_pickups', 'carrier_events', 'carrier_shipments'] as $name) {
            Schema::dropIfExists($name);
        }

        Schema::table('shipment_events', fn (Blueprint $table) => $table->dropColumn('place'));
        Schema::table('carrier_accounts', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'partner_id']);
            $table->dropColumn('partner_id');
        });
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
