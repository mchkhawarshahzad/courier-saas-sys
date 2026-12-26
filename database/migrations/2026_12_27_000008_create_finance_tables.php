<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const TABLES = [
        'expenses', 'suppliers', 'rider_earnings', 'payouts', 'settlement_items', 'settlements', 'payment_allocations', 'payments', 'invoice_items',
        'merchant_charges', 'invoices', 'cash_differences', 'cash_collections', 'cash_transfers', 'merchant_bank_accounts', 'bank_accounts',
        'ledger_balances', 'journal_lines', 'journal_entries', 'ledger_heads', 'ledger_accounts', 'finance_settings',
        'promotions', 'tax_rates', 'rate_surcharges', 'rate_slabs', 'rate_rules', 'rate_card_versions', 'rate_cards', 'price_zone_places', 'price_zones', 'exchange_rates',
    ];

    /** Settings that are now part of a price list or a tax. */
    private const MOVED = ['weight_step', 'fuel_percent', 'insurance_percent', 'cod_fee_percent', 'cod_fee_minimum', 'tax_name', 'tax_percent'];

    public function up(): void
    {
        // What one unit of a currency is worth in the company's own. Rows are only ever added.
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->char('base_currency', 3);
            $table->char('currency', 3);
            $table->decimal('rate', 20, 10);
            $table->date('effective_on');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'currency', 'effective_on', 'id']);
            $this->belongs($table, 'created_by', 'users');
        });

        Schema::create('price_zones', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 80);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('price_zone_places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('price_zone_id');
            $table->char('country', 2);
            $table->string('city', 120)->nullable();
            $table->string('postal_prefix', 12)->nullable();
            $table->foreign(['tenant_id', 'price_zone_id'])->references(['tenant_id', 'id'])->on('price_zones')->cascadeOnDelete();
        });

        // Without a merchant: the company's own list in this currency. With one: that merchant's contract.
        Schema::create('rate_cards', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 120);
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->char('currency', 3);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unsignedBigInteger('owner')->storedAs('IF(is_active, IFNULL(merchant_id, 0), NULL)');
            $table->unique(['tenant_id', 'owner', 'currency'], 'rate_cards_one_active');
            $this->belongs($table, 'merchant_id', 'merchants');
        });

        Schema::create('rate_card_versions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('rate_card_id');
            $table->unsignedInteger('version');
            $table->string('status', 12)->default('draft');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->decimal('weight_step', 10, 3)->default('0.500');
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['rate_card_id', 'version']);
            $table->unsignedBigInteger('draft_of')->storedAs("IF(status = 'draft', rate_card_id, NULL)");
            $table->unique('draft_of');
            $this->belongs($table, 'rate_card_id', 'rate_cards');
            $this->belongs($table, 'created_by', 'users');
            $this->belongs($table, 'published_by', 'users');
        });

        Schema::create('rate_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('rate_card_version_id');
            $table->unsignedSmallInteger('position');
            $table->unsignedBigInteger('service_type_id');
            $table->string('scope', 20)->nullable();
            foreach (['from', 'to'] as $side) {
                $table->string("{$side}_kind", 10)->default('any');
                $table->char("{$side}_country", 2)->nullable();
                $table->string("{$side}_city", 120)->nullable();
                $table->unsignedBigInteger("{$side}_zone_id")->nullable();
            }
            $table->decimal('free_km', 10, 2)->nullable();
            $table->decimal('per_km', 19, 4)->nullable();
            $table->decimal('extra_piece', 19, 4)->nullable();
            $table->decimal('minimum', 19, 4)->nullable();
            $this->belongs($table, 'rate_card_version_id', 'rate_card_versions');
            $this->belongs($table, 'service_type_id', 'service_types');
            $this->belongs($table, 'from_zone_id', 'price_zones');
            $this->belongs($table, 'to_zone_id', 'price_zones');
        });

        Schema::create('rate_slabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('rate_rule_id');
            $table->decimal('weight_to', 10, 3)->nullable();
            $table->decimal('amount', 19, 4);
            $table->decimal('step', 10, 3)->nullable();
            $table->decimal('per_step', 19, 4)->nullable();
            $table->foreign(['tenant_id', 'rate_rule_id'])->references(['tenant_id', 'id'])->on('rate_rules')->cascadeOnDelete();
        });

        Schema::create('rate_surcharges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('rate_card_version_id');
            $table->unsignedSmallInteger('position');
            $table->string('kind', 12);
            $table->string('name', 60);
            $table->string('basis', 12);
            $table->decimal('value', 19, 4);
            $table->decimal('minimum', 19, 4)->nullable();
            $table->decimal('maximum', 19, 4)->nullable();
            $table->unsignedBigInteger('price_zone_id')->nullable();
            $table->unsignedBigInteger('service_type_id')->nullable();
            $table->boolean('is_taxable')->default(true);
            $this->belongs($table, 'rate_card_version_id', 'rate_card_versions');
            $this->belongs($table, 'price_zone_id', 'price_zones');
            $this->belongs($table, 'service_type_id', 'service_types');
        });

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 30);
            $table->decimal('percent', 7, 4);
            $table->string('applies_to', 20)->default('all');
            $table->char('country', 2)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->timestamps();
        });

        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 80);
            $table->string('code', 30)->nullable();
            $table->string('kind', 10);
            $table->decimal('value', 19, 4);
            $table->char('currency', 3)->nullable();
            $table->decimal('maximum', 19, 4)->nullable();
            $table->decimal('minimum_order', 19, 4)->nullable();
            $table->unsignedBigInteger('service_type_id')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $this->belongs($table, 'service_type_id', 'service_types');
            $this->belongs($table, 'merchant_id', 'merchants');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->unsignedBigInteger('rate_card_version_id')->nullable()->after('currency');
            $table->unsignedBigInteger('promotion_id')->nullable()->after('rate_card_version_id');
            $table->decimal('exchange_rate', 20, 10)->nullable()->after('promotion_id');
            // Its price is set aside in the prepaid balance of the merchant until the parcel is accepted.
            $table->boolean('is_reserved')->default(false)->after('exchange_rate');
            $table->index(['tenant_id', 'merchant_id', 'category']);
            $this->belongs($table, 'rate_card_version_id', 'rate_card_versions');
            $this->belongs($table, 'promotion_id', 'promotions');
        });

        Schema::create('finance_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->string('settle_after', 12)->default('counted');
            $table->unsignedSmallInteger('payment_days')->default(14);
            $table->string('invoice_note', 500)->nullable();
            $table->string('tax_number', 60)->nullable();
            $table->date('closed_through')->nullable();
            $table->timestamps();
        });

        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('code', 12);
            $table->string('name', 80);
            $table->string('type', 10);
            $table->string('purpose', 30)->nullable();
            $table->string('party', 12)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'purpose']);
        });

        // One row per company. Locking it puts postings in order, which gives numbers without gaps and the chain of hashes.
        Schema::create('ledger_heads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->char('last_hash', 64)->default(str_repeat('0', 64));
        });

        // Append-only. A source and purpose post once.
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('number');
            $table->date('entry_date');
            $table->string('description', 255);
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->string('purpose', 40);
            $table->unsignedBigInteger('reversal_of_id')->nullable()->unique();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->string('actor_name', 120);
            $table->char('previous_hash', 64);
            $table->char('hash', 64);
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'source_type', 'source_id', 'purpose'], 'journal_entries_once');
            $table->index(['tenant_id', 'entry_date', 'id']);
            $this->belongs($table, 'reversal_of_id', 'journal_entries');
            $this->belongs($table, 'posted_by', 'users');
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedSmallInteger('line_no');
            $table->unsignedBigInteger('ledger_account_id');
            $table->string('party_type', 12)->nullable();
            $table->unsignedBigInteger('party_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('service_type_id')->nullable();
            $table->char('currency', 3);
            $table->decimal('debit', 19, 4)->default(0);
            $table->decimal('credit', 19, 4)->default(0);
            $table->decimal('base_debit', 19, 4)->default(0);
            $table->decimal('base_credit', 19, 4)->default(0);
            $table->unique(['journal_entry_id', 'line_no']);
            $table->index(['tenant_id', 'ledger_account_id', 'party_type', 'party_id', 'id'], 'journal_lines_party_index');
            $this->belongs($table, 'journal_entry_id', 'journal_entries');
            $this->belongs($table, 'ledger_account_id', 'ledger_accounts');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'service_type_id', 'service_types');
        });
        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_one_side CHECK (debit >= 0 AND credit >= 0 AND base_debit >= 0 AND base_credit >= 0 AND (debit = 0 OR credit = 0) AND (base_debit = 0 OR base_credit = 0))');

        // Debits minus credits. party_type '' and party_id 0 stand for "no party", because a unique key ignores NULL.
        Schema::create('ledger_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('ledger_account_id');
            $table->string('party_type', 12)->default('');
            $table->unsignedBigInteger('party_id')->default(0);
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4)->default(0);
            $table->decimal('base_amount', 19, 4)->default(0);
            $table->unique(['tenant_id', 'ledger_account_id', 'party_type', 'party_id', 'currency'], 'ledger_balances_unique');
            $this->belongs($table, 'ledger_account_id', 'ledger_accounts');
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 80);
            $table->string('bank_name', 120);
            $table->text('account_number');
            $table->char('currency', 3);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::table('riders', function (Blueprint $table) {
            $table->decimal('pay_per_delivery', 19, 4)->default(0);
            $table->decimal('pay_per_pickup', 19, 4)->default(0);
        });

        // A rider hands in to a branch, or a branch sends to another branch or the bank.
        Schema::create('cash_transfers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 20);
            $table->string('kind', 12);
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->unsignedBigInteger('from_branch_id')->nullable();
            $table->unsignedBigInteger('to_branch_id')->nullable();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->decimal('counted', 19, 4)->nullable();
            $table->string('status', 12)->default('sent');
            $table->string('reference', 80)->nullable();
            $table->string('note', 500)->nullable();
            $table->char('operation_id', 36);
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->timestamp('sent_at');
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->index(['tenant_id', 'status', 'kind']);
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'from_branch_id', 'branches');
            $this->belongs($table, 'to_branch_id', 'branches');
            $this->belongs($table, 'bank_account_id', 'bank_accounts');
            $this->belongs($table, 'sent_by', 'users');
            $this->belongs($table, 'received_by', 'users');
        });

        // Money taken for a shipment: from the receiver, from the sender, or from the sender of a returned parcel.
        Schema::create('cash_collections', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('shipment_id');
            $table->string('kind', 10);
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->unsignedBigInteger('branch_id');
            $table->char('currency', 3);
            $table->decimal('cod_amount', 19, 4)->default(0);
            $table->decimal('charge_amount', 19, 4)->default(0);
            $table->decimal('amount', 19, 4);
            $table->string('state', 12);
            $table->unsignedBigInteger('handover_id')->nullable();
            $table->unsignedBigInteger('remittance_id')->nullable();
            $table->unsignedBigInteger('collected_by')->nullable();
            $table->timestamp('collected_at');
            $table->timestamps();
            $table->unsignedBigInteger('live_shipment')->storedAs("IF(state = 'reversed', NULL, shipment_id)");
            $table->unique(['live_shipment', 'kind']);
            $table->index(['tenant_id', 'state', 'currency', 'merchant_id']);
            $table->index(['tenant_id', 'rider_id', 'state']);
            $table->index(['tenant_id', 'collected_at']);
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'handover_id', 'cash_transfers');
            $this->belongs($table, 'remittance_id', 'cash_transfers');
            $this->belongs($table, 'collected_by', 'users');
        });

        Schema::create('cash_differences', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('cash_transfer_id')->unique();
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->unsignedBigInteger('branch_id');
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->string('status', 12)->default('open');
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
            $this->belongs($table, 'cash_transfer_id', 'cash_transfers');
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'decided_by', 'users');
        });

        Schema::table('merchants', function (Blueprint $table) {
            $table->char('currency', 3)->nullable()->after('billing_type');
            $table->decimal('credit_limit', 19, 4)->nullable()->after('currency');
            $table->string('billing_cycle', 10)->default('monthly')->after('credit_limit');
            $table->unsignedSmallInteger('payment_days')->nullable()->after('billing_cycle');
            $table->string('settlement_cycle', 10)->default('manual')->after('payment_days');
        });

        Schema::create('merchant_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id');
            $table->char('currency', 3);
            $table->string('holder', 160);
            $table->string('bank_name', 120);
            $table->text('account_number');
            $table->string('bank_code', 30)->nullable();
            $table->string('status', 12)->default('pending');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index(['merchant_id', 'currency', 'status']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'created_by', 'users');
            $this->belongs($table, 'checked_by', 'users');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('kind', 12)->default('invoice');
            $table->string('number', 20);
            $table->unsignedBigInteger('relates_to_id')->nullable();
            $table->unsignedBigInteger('merchant_id');
            $table->char('currency', 3);
            $table->date('issued_on');
            $table->date('due_on')->nullable();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            // Set for invoices made by the scheduler, so a period is billed once.
            $table->string('period_key', 30)->nullable();
            $table->decimal('net', 19, 4);
            $table->decimal('tax', 19, 4);
            $table->decimal('total', 19, 4);
            $table->decimal('settled', 19, 4)->default(0);
            $table->string('note', 500)->nullable();
            $table->char('operation_id', 36)->nullable();
            $table->unsignedBigInteger('issued_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['merchant_id', 'currency', 'period_key']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->index(['tenant_id', 'issued_on']);
            $this->belongs($table, 'relates_to_id', 'invoices');
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'issued_by', 'users');
        });

        // What a merchant owes for one service. It ends up on exactly one invoice.
        Schema::create('merchant_charges', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('shipment_id');
            $table->string('kind', 10);
            $table->string('description', 191);
            $table->char('currency', 3);
            $table->decimal('net', 19, 4);
            $table->decimal('tax', 19, 4);
            $table->decimal('amount', 19, 4);
            $table->boolean('is_prepaid')->default(false);
            $table->boolean('is_reversed')->default(false);
            $table->date('charged_on');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('live_shipment')->storedAs('IF(is_reversed, NULL, shipment_id)');
            $table->unique(['live_shipment', 'kind']);
            $table->index(['tenant_id', 'merchant_id', 'currency', 'invoice_id', 'is_reversed'], 'merchant_charges_open_index');
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'invoice_id', 'invoices');
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedInteger('position');
            $table->unsignedBigInteger('merchant_charge_id')->nullable()->unique();
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->string('description', 191);
            $table->decimal('net', 19, 4);
            $table->decimal('tax', 19, 4);
            $table->decimal('amount', 19, 4);
            $table->unique(['invoice_id', 'position']);
            $this->belongs($table, 'invoice_id', 'invoices');
            $this->belongs($table, 'merchant_charge_id', 'merchant_charges');
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 20);
            $table->unsignedBigInteger('merchant_id');
            $table->string('method', 10);
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->decimal('allocated', 19, 4)->default(0);
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->string('reference', 80)->nullable();
            $table->date('received_on');
            $table->string('note', 500)->nullable();
            $table->boolean('is_reversed')->default(false);
            $table->char('operation_id', 36);
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->string('live_reference', 80)->nullable()->storedAs('IF(is_reversed, NULL, reference)');
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->unique(['tenant_id', 'method', 'live_reference']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'bank_account_id', 'bank_accounts');
            $this->belongs($table, 'recorded_by', 'users');
        });

        // Money or a credit note set against an invoice.
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('credit_note_id')->nullable();
            $table->decimal('amount', 19, 4);
            $table->boolean('is_reversed')->default(false);
            $table->timestamps();
            $this->belongs($table, 'invoice_id', 'invoices');
            $this->belongs($table, 'payment_id', 'payments');
            $this->belongs($table, 'credit_note_id', 'invoices');
        });

        Schema::create('settlements', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 20);
            $table->string('batch', 20)->nullable();
            $table->unsignedBigInteger('merchant_id');
            $table->char('currency', 3);
            $table->decimal('gross', 19, 4);
            $table->decimal('deductions', 19, 4);
            $table->decimal('net', 19, 4);
            $table->decimal('paid', 19, 4)->default(0);
            $table->string('status', 12)->default('prepared');
            $table->string('note', 500)->nullable();
            $table->char('operation_id', 36);
            $table->unsignedBigInteger('prepared_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->index(['tenant_id', 'status']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'prepared_by', 'users');
            $this->belongs($table, 'approved_by', 'users');
        });
        DB::statement('ALTER TABLE settlements ADD CONSTRAINT settlements_two_people CHECK (approved_by IS NULL OR prepared_by IS NULL OR approved_by <> prepared_by)');

        Schema::create('settlement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('settlement_id');
            $table->string('kind', 12);
            $table->unsignedBigInteger('cash_collection_id')->nullable();
            $table->unsignedBigInteger('merchant_charge_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('description', 191);
            $table->decimal('amount', 19, 4);
            $table->boolean('is_void')->default(false);
            foreach (['cash_collection', 'merchant_charge', 'invoice'] as $of) {
                $table->unsignedBigInteger("live_{$of}")->nullable()->storedAs("IF(is_void, NULL, {$of}_id)");
            }
            $table->unique('live_cash_collection');
            $table->unique('live_merchant_charge');
            $table->unique(['settlement_id', 'live_invoice']);
            $this->belongs($table, 'settlement_id', 'settlements');
            $this->belongs($table, 'cash_collection_id', 'cash_collections');
            $this->belongs($table, 'merchant_charge_id', 'merchant_charges');
            $this->belongs($table, 'invoice_id', 'invoices');
        });

        // Money the company pays: a settlement, a walk-in sender's COD, a rider's pay, or a merchant's credit back.
        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 20);
            $table->string('kind', 12);
            $table->unsignedBigInteger('settlement_id')->nullable();
            $table->unsignedBigInteger('cash_collection_id')->nullable();
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('payee', 160);
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->string('status', 10);
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('merchant_bank_account_id')->nullable();
            $table->string('export', 20)->nullable();
            $table->string('reference', 80)->nullable();
            $table->date('paid_on')->nullable();
            $table->string('note', 500)->nullable();
            $table->char('operation_id', 36);
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->string('live_reference', 80)->nullable()->storedAs("IF(status = 'failed', NULL, reference)");
            $table->unsignedBigInteger('live_collection')->nullable()->storedAs("IF(status = 'failed', NULL, cash_collection_id)");
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->unique(['tenant_id', 'live_reference']);
            $table->unique('live_collection');
            $table->index(['tenant_id', 'status', 'kind']);
            $this->belongs($table, 'settlement_id', 'settlements');
            $this->belongs($table, 'cash_collection_id', 'cash_collections');
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'bank_account_id', 'bank_accounts');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'merchant_bank_account_id', 'merchant_bank_accounts');
            $this->belongs($table, 'recorded_by', 'users');
        });

        Schema::create('rider_earnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('shipment_id');
            $table->string('kind', 10);
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->boolean('is_reversed')->default(false);
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->timestamp('earned_at');
            $table->timestamps();
            $table->unsignedBigInteger('live_shipment')->storedAs('IF(is_reversed, NULL, shipment_id)');
            $table->unique(['live_shipment', 'kind']);
            $table->index(['tenant_id', 'rider_id', 'payout_id']);
            $this->belongs($table, 'rider_id', 'riders');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'payout_id', 'payouts');
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 120);
            $table->string('contact', 191)->nullable();
            $table->string('tax_number', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 20);
            $table->unsignedBigInteger('ledger_account_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('description', 191);
            $table->date('spent_on');
            $table->char('currency', 3);
            $table->decimal('net', 19, 4);
            $table->decimal('tax', 19, 4)->default(0);
            $table->decimal('amount', 19, 4);
            $table->string('paid_from', 10);
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->string('reference', 80)->nullable();
            $table->date('paid_on')->nullable();
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->boolean('is_reversed')->default(false);
            $table->char('operation_id', 36);
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->index(['tenant_id', 'spent_on']);
            $this->belongs($table, 'ledger_account_id', 'ledger_accounts');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'supplier_id', 'suppliers');
            $this->belongs($table, 'bank_account_id', 'bank_accounts');
            $this->belongs($table, 'stored_file_id', 'stored_files');
            $this->belongs($table, 'recorded_by', 'users');
        });

        $this->existing();
    }

    /** Today's prices become version 1 of a price list, so nothing changes for the customers of a company. */
    private function existing(): void
    {
        $row = fn (int $tenant, array $data) => ['ulid' => strtolower((string) Str::ulid()), 'tenant_id' => $tenant, 'created_at' => now(), 'updated_at' => now(), ...$data];

        foreach (DB::table('shipping_settings')->join('tenants', 'tenants.id', '=', 'shipping_settings.tenant_id')->get(['shipping_settings.*', 'tenants.currency']) as $s) {
            foreach (DB::table('basic_rates')->where('tenant_id', $s->tenant_id)->get()->groupBy('currency') as $currency => $rates) {
                // Rates in a currency the company has left were not in use.
                if ($currency !== $s->currency) {
                    continue;
                }

                $card = DB::table('rate_cards')->insertGetId($row($s->tenant_id, ['name' => 'Standard prices', 'currency' => $currency, 'is_active' => true]));
                $version = DB::table('rate_card_versions')->insertGetId($row($s->tenant_id, ['rate_card_id' => $card, 'version' => 1, 'status' => 'published', 'weight_step' => $s->weight_step, 'published_at' => now()]));
                $keys = ['tenant_id' => $s->tenant_id, 'rate_card_version_id' => $version];

                foreach ($rates->groupBy(fn ($r) => $r->service_type_id.'|'.$r->scope)->values() as $i => $slabs) {
                    $rule = DB::table('rate_rules')->insertGetId([...$keys, 'position' => $i + 1, 'service_type_id' => $slabs[0]->service_type_id, 'scope' => $slabs[0]->scope]);
                    DB::table('rate_slabs')->insert($slabs->map(fn ($r) => ['tenant_id' => $s->tenant_id, 'rate_rule_id' => $rule, 'weight_to' => $r->weight_to, 'amount' => $r->amount, 'per_step' => $r->per_extra_kg])->all());
                }

                foreach ([['fuel', 'Fuel surcharge', 'freight', $s->fuel_percent, null], ['cod', 'Cash on delivery fee', 'cod', $s->cod_fee_percent, $s->cod_fee_minimum], ['insurance', 'Insurance', 'value', $s->insurance_percent, null]] as $i => [$kind, $name, $basis, $value, $minimum]) {
                    if ((float) $value > 0 || (float) $minimum > 0) {
                        DB::table('rate_surcharges')->insert([...$keys, 'position' => $i + 1, 'kind' => $kind, 'name' => $name, 'basis' => $basis, 'value' => $value, 'minimum' => $minimum]);
                    }
                }

                DB::table('shipments')->where('tenant_id', $s->tenant_id)->where('currency', $currency)->whereNull('closed_at')->update(['rate_card_version_id' => $version]);
            }

            if ((float) $s->tax_percent > 0) {
                DB::table('tax_rates')->insert($row($s->tenant_id, ['name' => $s->tax_name, 'percent' => $s->tax_percent]));
            }
        }

        Schema::drop('basic_rates');
        Schema::table('shipping_settings', fn (Blueprint $table) => $table->dropColumn(self::MOVED));
    }

    /** Tables return, prices do not: they are versions now, which the old table cannot hold. */
    public function down(): void
    {
        Schema::table('shipping_settings', function (Blueprint $table) {
            $table->decimal('weight_step', 10, 3)->default('0.500');
            foreach (['fuel_percent', 'insurance_percent', 'cod_fee_percent', 'tax_percent'] as $percent) {
                $table->decimal($percent, 7, 4)->default(0);
            }
            $table->decimal('cod_fee_minimum', 19, 4)->default(0);
            $table->string('tax_name', 30)->default('Tax');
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
            $this->belongs($table, 'service_type_id', 'service_types');
        });
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'rate_card_version_id']);
            $table->dropForeign(['tenant_id', 'promotion_id']);
            $table->dropIndex(['tenant_id', 'merchant_id', 'category']);
            $table->dropColumn(['rate_card_version_id', 'promotion_id', 'exchange_rate', 'is_reserved']);
        });
        Schema::disableForeignKeyConstraints();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();
        Schema::table('merchants', fn (Blueprint $table) => $table->dropColumn(['currency', 'credit_limit', 'billing_cycle', 'payment_days', 'settlement_cycle']));
        Schema::table('riders', fn (Blueprint $table) => $table->dropColumn(['pay_per_delivery', 'pay_per_pickup']));
    }

    /** A reference that MySQL accepts only within the same company. */
    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
