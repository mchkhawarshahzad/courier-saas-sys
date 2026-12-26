<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8: franchises and delivery partners, their agreements, commissions and statements. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('kind', 12);
            $table->string('code', 12);
            $table->string('name', 120);
            $table->string('contact_name', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('tax_number', 60)->nullable();
            $table->string('bank_details', 500)->nullable();
            // Signs in and sees the branches of the franchise only.
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->unique('owner_id');
            $this->belongs($table, 'owner_id', 'users');
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->unsignedBigInteger('partner_id')->nullable()->after('manager_id');
            $this->belongs($table, 'partner_id', 'partners');
        });

        Schema::create('partner_agreements', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('partner_id');
            $table->string('number', 60);
            $table->date('starts_on');
            // The last day on which it earns.
            $table->date('ends_on')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('stored_file_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['partner_id', 'number']);
            $this->belongs($table, 'partner_id', 'partners');
            $this->belongs($table, 'stored_file_id', 'stored_files');
            $this->belongs($table, 'created_by', 'users');
        });

        Schema::create('commission_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('agreement_id');
            $table->string('event', 10);
            $table->unsignedBigInteger('service_type_id')->nullable();
            $table->string('type', 7);
            $table->decimal('value', 19, 4);
            $table->timestamps();
            // A plain unique key would let two rules for "all services" pass, because NULL never equals NULL.
            $table->unsignedBigInteger('service_key')->storedAs('IFNULL(service_type_id, 0)');
            $table->unique(['agreement_id', 'event', 'service_key']);
            $table->foreign(['tenant_id', 'agreement_id'])->references(['tenant_id', 'id'])->on('partner_agreements')->cascadeOnDelete();
            $this->belongs($table, 'service_type_id', 'service_types');
        });

        Schema::create('partner_statements', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 30);
            $table->unsignedBigInteger('partner_id');
            $table->char('currency', 3);
            $table->date('through');
            $table->decimal('commissions', 19, 4);
            $table->decimal('adjustment', 19, 4)->default(0);
            $table->string('adjustment_note', 160)->nullable();
            $table->decimal('net', 19, 4);
            $table->string('status', 10)->default('prepared');
            $table->unsignedBigInteger('paid_branch_id')->nullable();
            $table->unsignedBigInteger('paid_bank_id')->nullable();
            $table->string('reference', 100)->nullable();
            $table->uuid('operation_id');
            $table->unsignedBigInteger('prepared_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'operation_id']);
            $table->index(['tenant_id', 'status']);
            $this->belongs($table, 'partner_id', 'partners');
            $this->belongs($table, 'paid_branch_id', 'branches');
            $this->belongs($table, 'paid_bank_id', 'bank_accounts');

            foreach (['prepared_by', 'approved_by', 'paid_by'] as $column) {
                $this->belongs($table, $column, 'users');
            }
        });

        // Only added to. Taking a commission back adds a row below zero that names the first one.
        Schema::create('commission_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('rule_id');
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('event', 10);
            $table->char('currency', 3);
            $table->decimal('base', 19, 4);
            $table->decimal('amount', 19, 4);
            $table->date('earned_on');
            $table->unsignedBigInteger('reversal_of_id')->nullable()->unique();
            $table->boolean('is_reversed')->default(false);
            $table->unsignedBigInteger('statement_id')->nullable();
            $table->timestamps();
            // One live commission for a shipment and event, whatever arrives twice.
            $table->unsignedBigInteger('live_shipment')->storedAs('IF(is_reversed OR reversal_of_id IS NOT NULL, NULL, shipment_id)');
            $table->unique(['live_shipment', 'event']);
            $table->index(['tenant_id', 'partner_id', 'statement_id', 'earned_on'], 'commission_entries_open_index');
            $this->belongs($table, 'partner_id', 'partners');
            $this->belongs($table, 'rule_id', 'commission_rules');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'branch_id', 'branches');
            $this->belongs($table, 'reversal_of_id', 'commission_entries');
            $this->belongs($table, 'statement_id', 'partner_statements');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_entries');
        Schema::dropIfExists('partner_statements');
        Schema::dropIfExists('commission_rules');
        Schema::dropIfExists('partner_agreements');
        Schema::table('branches', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'partner_id']);
            $table->dropColumn('partner_id');
        });
        Schema::dropIfExists('partners');
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
