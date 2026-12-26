<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8: what customs needs to know, and what may not cross which border. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customs_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('shipment_id')->unique();
            $table->char('incoterm', 3);
            $table->string('reason', 12);
            $table->string('invoice_number', 60)->nullable();
            $table->date('invoice_date');
            $table->char('currency', 3);
            $table->string('sender_tax_number', 60)->nullable();
            $table->string('receiver_tax_number', 60)->nullable();
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'updated_by', 'users');
        });

        Schema::create('customs_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('customs_declaration_id');
            $table->unsignedSmallInteger('position');
            $table->string('description', 191);
            $table->string('hs_code', 10);
            $table->char('origin', 2);
            $table->unsignedInteger('quantity');
            // Of all of them together, without packing.
            $table->decimal('weight', 10, 3);
            $table->decimal('unit_value', 19, 4);
            $table->unique(['customs_declaration_id', 'position']);
            $table->foreign(['tenant_id', 'customs_declaration_id'])->references(['tenant_id', 'id'])->on('customs_declarations')->cascadeOnDelete();
        });

        Schema::create('customs_documents', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('shipment_id');
            $table->string('name', 80);
            $table->unsignedBigInteger('stored_file_id');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'stored_file_id', 'stored_files');
            $this->belongs($table, 'uploaded_by', 'users');
        });

        Schema::create('duty_rates', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->char('country', 2);
            // Empty for all goods.
            $table->string('hs_prefix', 10)->default('');
            $table->decimal('duty_percent', 7, 4);
            $table->decimal('tax_percent', 7, 4);
            // Nothing is due up to this value of all goods, in the currency of the company.
            $table->decimal('allowance', 19, 4)->default(0);
            $table->boolean('on_freight')->default(false);
            $table->timestamps();
            $table->unique(['tenant_id', 'country', 'hs_prefix']);
        });

        Schema::create('restricted_commodities', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            // Empty for every country.
            $table->char('country', 2)->nullable();
            $table->string('hs_prefix', 10)->nullable();
            $table->string('word', 60)->nullable();
            // Named: goods that need it. Empty: goods that are refused.
            $table->string('document', 80)->nullable();
            $table->string('note', 200)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'country']);
        });
    }

    public function down(): void
    {
        foreach (['restricted_commodities', 'duty_rates', 'customs_documents', 'customs_items', 'customs_declarations'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
