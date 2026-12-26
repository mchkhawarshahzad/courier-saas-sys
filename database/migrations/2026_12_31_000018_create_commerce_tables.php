<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the platform sells to companies, and the money it gets for it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreignId('next_plan_id')->nullable()->after('amount')->constrained('plans')->restrictOnDelete();
            $table->string('next_interval', 10)->nullable()->after('next_plan_id');
            $table->decimal('next_amount', 19, 4)->nullable()->after('next_interval');
        });

        Schema::create('platform_counters', function (Blueprint $table) {
            $table->string('name', 40)->primary();
            $table->unsignedBigInteger('last')->default(0);
        });

        Schema::create('billing_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->string('name', 160)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('address', 500)->nullable();
            $table->char('country', 2)->nullable();
            $table->string('tax_number', 60)->nullable();
            $table->boolean('tax_exempt')->default(false);
            $table->boolean('auto_pay')->default(true);
            $table->string('gateway', 20)->nullable();
            $table->string('customer_ref', 80)->nullable();
            $table->string('card_ref', 80)->nullable();
            $table->string('card_brand', 30)->nullable();
            $table->char('card_last4', 4)->nullable();
            $table->char('card_expires', 7)->nullable();
            $table->timestamps();
        });

        Schema::create('addons', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('name', 80)->unique();
            $table->string('description', 500)->nullable();
            $table->string('kind', 12)->comment('feature, carrier, credits, metered, service');
            $table->string('feature_key', 60)->nullable();
            $table->unsignedBigInteger('feature_value')->nullable()->comment('added per piece; null = unlimited');
            $table->string('carrier', 20)->nullable();
            $table->unsignedInteger('credits')->nullable();
            $table->unsignedSmallInteger('validity_days')->nullable()->comment('null = does not expire');
            $table->unsignedInteger('monthly_cap')->nullable()->comment('pay per use: at most so many a month');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['kind', 'carrier', 'is_active']);
        });

        Schema::create('addon_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('addon_id')->constrained()->cascadeOnDelete();
            $table->string('price_type', 10)->comment('one_time, monthly, annual, usage');
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->timestamps();
            $table->unique(['addon_id', 'currency', 'price_type']);
        });

        Schema::create('addon_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('addon_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 80);
            $table->string('basis', 10)->comment('use, month, sale');
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->date('effective_from');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['addon_id', 'provider', 'basis', 'effective_from']);
        });

        Schema::create('plan_addons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('addon_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->unique(['plan_id', 'addon_id']);
        });

        Schema::create('tenant_addons', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('addon_id')->constrained()->restrictOnDelete();
            $table->string('source', 15)->comment('purchased, complimentary');
            $table->string('status', 10)->comment('pending, active, ended');
            $table->unsignedInteger('quantity')->default(1);
            $table->string('price_type', 10)->nullable();
            $table->char('currency', 3)->nullable();
            $table->decimal('amount', 19, 4)->nullable()->comment('agreed price per piece and period');
            $table->decimal('usage_price', 19, 4)->nullable()->comment('agreed price per use');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('period_end')->nullable()->comment('null = no end');
            $table->boolean('auto_renew')->default(false);
            $table->string('reason', 255)->nullable();
            $table->string('ordered_by', 120);
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['status', 'period_end']);
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('code', 40)->nullable()->unique()->comment('null = applies by itself');
            $table->string('name', 80)->comment('shown on invoices');
            $table->decimal('percent', 7, 4)->nullable();
            $table->decimal('amount', 19, 4)->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('scope', 10)->default('all')->comment('all, plans, addons, chosen');
            $table->unsignedSmallInteger('invoices')->nullable()->comment('for so many invoices; null = for ever');
            $table->unsignedInteger('max_companies')->nullable();
            $table->unsignedInteger('companies')->default(0);
            $table->boolean('new_only')->default(false)->comment('only companies that have not paid yet');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('coupon_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('addon_id')->nullable()->constrained()->cascadeOnDelete();
        });

        Schema::create('tenant_coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('invoices_left')->nullable();
            $table->string('added_by', 120);
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'coupon_id']);
        });

        Schema::create('platform_invoices', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 40)->unique();
            $table->string('kind', 10)->comment('renewal, order, change, usage, typed');
            $table->string('status', 10)->comment('open, paid, void');
            $table->char('currency', 3);
            $table->decimal('net', 19, 4);
            $table->decimal('tax', 19, 4);
            $table->decimal('total', 19, 4);
            $table->decimal('paid', 19, 4)->default(0);
            $table->decimal('refunded', 19, 4)->default(0);
            $table->string('tax_name', 40)->nullable();
            $table->decimal('tax_rate', 7, 4)->default(0);
            $table->json('buyer');
            $table->json('seller');
            $table->string('note', 500)->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('due_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('last_reminder', 20)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status', 'due_at']);
            $table->index(['status', 'due_at']);
            $table->index(['status', 'paid_at']);
        });

        Schema::create('platform_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedSmallInteger('position');
            $table->string('kind', 10)->comment('plan, addon, usage, unused, typed');
            $table->string('income', 10)->comment('recurring, one_time, usage');
            $table->foreignId('plan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('addon_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tenant_addon_id')->nullable();
            $table->string('description', 255);
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('amount', 19, 4);
            $table->decimal('discount', 19, 4)->default(0);
            $table->decimal('net', 19, 4);
            $table->decimal('tax', 19, 4);
            $table->decimal('refunded_net', 19, 4)->default(0);
            $table->decimal('refunded_tax', 19, 4)->default(0);
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->string('effect', 20)->nullable();
            $table->json('effect_data')->nullable();
            $table->string('effect_key', 80)->nullable()->unique();
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('platform_invoices')->restrictOnDelete();
            $table->foreign(['tenant_id', 'tenant_addon_id'])->references(['tenant_id', 'id'])->on('tenant_addons')->restrictOnDelete();
            $table->index(['addon_id', 'invoice_id']);
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('invoice_id');
            $table->decimal('amount', 19, 4);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['coupon_id', 'invoice_id']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('platform_invoices')->restrictOnDelete();
        });

        Schema::create('platform_payments', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('invoice_id');
            $table->string('method', 10)->comment('bank, cash, other, stripe, credit');
            $table->string('reference', 120);
            $table->string('operation_key', 191)->unique();
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->decimal('applied', 19, 4)->comment('the rest became credit');
            $table->decimal('refunded', 19, 4)->default(0);
            $table->string('details', 120)->nullable();
            $table->string('recorded_by', 120);
            $table->timestamp('received_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tenant_id', 'id']);
            $table->index(['received_at', 'currency']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('platform_invoices')->restrictOnDelete();
        });

        Schema::create('platform_refunds', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('invoice_id');
            $table->string('state', 10)->comment('asking, done, failed, unsure');
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->string('reference', 120)->nullable();
            $table->string('reason', 255);
            $table->string('problem', 500)->nullable();
            $table->string('recorded_by', 120);
            $table->char('operation_id', 36)->unique();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['state', 'refunded_at']);
            $table->foreign(['tenant_id', 'payment_id'])->references(['tenant_id', 'id'])->on('platform_payments')->restrictOnDelete();
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('platform_invoices')->restrictOnDelete();
        });

        Schema::create('platform_refund_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('refund_id');
            $table->foreignId('line_id')->constrained('platform_invoice_lines')->restrictOnDelete();
            $table->decimal('net', 19, 4);
            $table->decimal('tax', 19, 4);
            $table->foreign(['tenant_id', 'refund_id'])->references(['tenant_id', 'id'])->on('platform_refunds')->restrictOnDelete();
        });

        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedTinyInteger('number');
            $table->string('state', 10)->comment('asking, paid, failed, unsure');
            $table->decimal('amount', 19, 4);
            $table->string('card_ref', 80);
            $table->string('reference', 120)->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamps();
            $table->unique(['invoice_id', 'number']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('platform_invoices')->restrictOnDelete();
        });

        Schema::create('tenant_credit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->decimal('balance_after', 19, 4);
            $table->string('reason', 255);
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('recorded_by', 120);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'currency', 'id']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('platform_invoices')->restrictOnDelete();
        });

        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 20)->unique();
            $table->text('credentials');
            $table->boolean('is_active')->default(false);
            $table->string('account_name', 120)->nullable();
            $table->boolean('is_test')->default(true);
            $table->timestamp('checked_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('gateway_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 20);
            $table->string('event_id', 120);
            $table->string('type', 80);
            $table->string('result', 255)->nullable();
            $table->timestamp('handled_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['gateway', 'event_id']);
            $table->index('created_at');
        });

        Schema::create('usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('metric', 30)->comment('monthly_shipments, api_requests, carrier');
            $table->string('source', 60);
            $table->foreignId('addon_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tenant_addon_id')->nullable();
            $table->integer('quantity');
            $table->decimal('unit_price', 19, 4)->nullable()->comment('null = costs nothing');
            $table->char('currency', 3)->nullable();
            $table->char('month', 7)->comment('of the company');
            $table->timestamp('occurred_at');
            $table->foreignId('invoice_line_id')->nullable()->constrained('platform_invoice_lines')->restrictOnDelete();
            $table->unique(['tenant_id', 'metric', 'source']);
            $table->index(['tenant_id', 'month', 'invoice_line_id']);
            $table->index(['addon_id', 'month']);
            $table->foreign(['tenant_id', 'tenant_addon_id'])->references(['tenant_id', 'id'])->on('tenant_addons')->restrictOnDelete();
        });

        Schema::create('shipment_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tenant_addon_id')->nullable();
            $table->unsignedInteger('granted');
            $table->unsignedInteger('remaining');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'remaining', 'expires_at']);
            $table->index(['expires_at', 'remaining']);
            $table->foreign(['tenant_id', 'tenant_addon_id'])->references(['tenant_id', 'id'])->on('tenant_addons')->restrictOnDelete();
        });

        Schema::create('shipment_credit_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('credit_id');
            $table->string('type', 10)->comment('purchase, use, expire, adjust');
            $table->integer('quantity');
            $table->unsignedInteger('balance_after')->comment('of all credits of the company');
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->string('actor_name', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tenant_id', 'shipment_id']);
            $table->index(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'credit_id'])->references(['tenant_id', 'id'])->on('shipment_credits')->restrictOnDelete();
            $table->foreign(['tenant_id', 'shipment_id'])->references(['tenant_id', 'id'])->on('shipments')->restrictOnDelete();
        });

        Schema::create('platform_costs', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('kind', 10)->comment('provider, typed');
            $table->string('category', 20);
            $table->string('provider', 80)->nullable();
            $table->string('description', 255);
            $table->foreignId('addon_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->integer('quantity')->default(1);
            $table->char('currency', 3);
            $table->decimal('amount', 19, 4);
            $table->date('incurred_on');
            $table->string('source_key', 120)->nullable()->unique();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('platform_costs')->restrictOnDelete();
            $table->string('recorded_by', 120);
            $table->timestamps();
            $table->index(['incurred_on', 'currency']);
        });

        Schema::create('tenant_usage_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->date('day');
            foreach (['shipments', 'delivered', 'api_requests', 'staff', 'riders', 'branches', 'merchants', 'storage_mb', 'people'] as $column) {
                $table->unsignedInteger($column)->default(0);
            }
            $table->unique(['tenant_id', 'day']);
            $table->index('day');
        });

        Schema::create('platform_tickets', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 20)->unique();
            $table->string('subject', 160);
            $table->string('topic', 20);
            $table->string('priority', 10)->default('normal');
            $table->string('state', 10)->default('open');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 120);
            $table->foreignId('admin_id')->nullable()->constrained('platform_admins')->restrictOnDelete();
            $table->timestamp('last_message_at');
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('solved_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['state', 'last_message_at']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('platform_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('ticket_id');
            $table->boolean('is_platform');
            $table->boolean('is_internal')->default(false);
            $table->string('author_name', 120);
            $table->text('body');
            $table->unsignedBigInteger('file_id')->nullable();
            $table->char('operation_id', 36)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'operation_id']);
            $table->foreign(['tenant_id', 'ticket_id'])->references(['tenant_id', 'id'])->on('platform_tickets')->restrictOnDelete();
            $table->foreign(['tenant_id', 'file_id'])->references(['tenant_id', 'id'])->on('stored_files')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['platform_ticket_messages', 'platform_tickets', 'tenant_usage_days', 'platform_costs', 'shipment_credit_entries', 'shipment_credits', 'usage_records', 'gateway_events', 'payment_gateways', 'tenant_credit_entries', 'payment_attempts', 'platform_refund_lines', 'platform_refunds', 'platform_payments', 'coupon_redemptions', 'platform_invoice_lines', 'platform_invoices', 'tenant_coupons', 'coupon_items', 'coupons', 'tenant_addons', 'plan_addons', 'addon_costs', 'addon_prices', 'addons', 'billing_profiles', 'platform_counters'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('next_plan_id');
            $table->dropColumn(['next_interval', 'next_amount']);
        });
    }
};
