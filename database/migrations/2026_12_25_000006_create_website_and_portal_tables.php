<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'shipment_request_items', 'shipment_requests', 'merchant_documents', 'contact_messages', 'faqs', 'testimonials',
        'website_banners', 'website_menus', 'website_sections', 'website_pages', 'website_settings',
    ];

    public function up(): void
    {
        // A claim that was never proved must not block the real owner, so only verified hosts are unique.
        Schema::table('tenant_domains', function (Blueprint $table) {
            $table->dropUnique(['host']);
            $table->string('token', 64)->nullable();
            $table->boolean('points_here')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('verified_host', 191)->nullable()->virtualAs('IF(verified_at IS NULL, NULL, host)')->unique();
            $table->unique(['tenant_id', 'host']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('merchant_id')->nullable()->after('type');
            $table->string('locale', 8)->nullable();
            $this->belongs($table, 'merchant_id', 'merchants');
        });

        Schema::table('merchants', function (Blueprint $table) {
            $table->string('source', 20)->default('staff');
            $table->string('website', 191)->nullable();
            $table->string('monthly_volume', 20)->nullable();
        });

        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 12);
            $table->string('label', 80)->nullable();
            $table->string('name', 120);
            $table->string('company', 120)->nullable();
            $table->string('phone', 40);
            $table->string('email', 191)->nullable();
            $table->string('line1', 191);
            $table->string('line2', 191)->nullable();
            $table->string('city', 120);
            $table->string('state', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->char('country', 2);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'merchant_id', 'kind', 'name']);
            $table->index(['tenant_id', 'user_id', 'kind']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->after('merchant_id');
            $table->unsignedBigInteger('address_id')->nullable()->after('customer_id');
            $table->index(['tenant_id', 'merchant_id', 'created_at']);
            $this->belongs($table, 'customer_id', 'users');
            $this->belongs($table, 'address_id', 'addresses');
        });

        Schema::table('imports', function (Blueprint $table) {
            $table->unsignedBigInteger('address_id')->nullable()->after('merchant_id');
            $table->boolean('from_portal')->default(false);
            $this->belongs($table, 'address_id', 'addresses');
        });

        // Where online bookings start when no branch collects in the sender's city.
        Schema::table('shipping_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('online_branch_id')->nullable();
            $this->belongs($table, 'online_branch_id', 'branches');
        });

        Schema::create('merchant_documents', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id');
            $table->string('type', 30);
            $table->unsignedBigInteger('stored_file_id');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('status', 12)->default('waiting');
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'stored_file_id', 'stored_files');
            $this->belongs($table, 'uploaded_by', 'users');
            $this->belongs($table, 'reviewed_by', 'users');
        });

        Schema::create('shipment_requests', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('address_id')->nullable();
            $table->string('kind', 12);
            $table->string('status', 12)->default('open');
            $table->date('wanted_date')->nullable();
            $table->string('wanted_window', 20)->nullable();
            $table->unsignedSmallInteger('parcels')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('reply', 500)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'merchant_id', 'id']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'address_id', 'addresses');
            $this->belongs($table, 'decided_by', 'users');
        });

        Schema::create('shipment_request_items', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('shipment_request_id');
            $table->unsignedBigInteger('shipment_id');
            $table->primary(['shipment_request_id', 'shipment_id']);
            $table->foreign(['tenant_id', 'shipment_request_id'])->references(['tenant_id', 'id'])->on('shipment_requests')->cascadeOnDelete();
            $this->belongs($table, 'shipment_id', 'shipments');
        });

        Schema::create('website_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->string('default_locale', 8);
            $table->json('locales');
            $table->json('contact');
            $table->json('social');
            $table->json('texts');
            $table->json('switches');
            $table->unsignedBigInteger('favicon_file_id')->nullable();
            $table->timestamps();
            $this->belongs($table, 'favicon_file_id', 'stored_files');
        });

        Schema::create('website_pages', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('locale', 8);
            $table->string('kind', 30)->nullable();
            $table->string('slug', 80);
            $table->string('title', 120);
            $table->string('intro', 500)->nullable();
            $table->string('seo_title', 120)->nullable();
            $table->string('seo_description', 300)->nullable();
            $table->string('status', 12)->default('draft');
            $table->boolean('is_starter')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'locale', 'slug']);
            $table->unique(['tenant_id', 'locale', 'kind']);
            $this->belongs($table, 'updated_by', 'users');
        });

        Schema::create('website_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('website_page_id');
            $table->string('type', 30);
            $table->unsignedSmallInteger('position');
            $table->boolean('is_visible')->default(true);
            $table->json('content');
            $table->foreign(['tenant_id', 'website_page_id'])->references(['tenant_id', 'id'])->on('website_pages')->cascadeOnDelete();
            $table->index(['website_page_id', 'position']);
        });

        Schema::create('website_menus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('place', 12);
            $table->string('locale', 8);
            $table->json('items');
            $table->timestamps();
            $table->unique(['tenant_id', 'place', 'locale']);
        });

        Schema::create('website_banners', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('locale', 8)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->string('heading', 120);
            $table->string('text', 300)->nullable();
            $table->string('link_label', 60)->nullable();
            $table->string('link', 300)->nullable();
            $table->unsignedBigInteger('image_file_id')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $this->belongs($table, 'image_file_id', 'stored_files');
        });

        Schema::create('testimonials', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('locale', 8)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->string('author', 120);
            $table->string('role', 120)->nullable();
            $table->string('quote', 600);
        });

        Schema::create('faqs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('locale', 8)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->string('topic', 80)->nullable();
            $table->string('question', 200);
            $table->text('answer');
        });

        Schema::create('contact_messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('name', 120);
            $table->string('email', 191);
            $table->string('phone', 40)->nullable();
            $table->string('topic', 30);
            $table->string('tracking_no', 40)->nullable();
            $table->text('message');
            $table->string('locale', 8);
            $table->unsignedBigInteger('handled_by')->nullable();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'handled_at', 'id']);
            $this->belongs($table, 'handled_by', 'users');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        foreach (['imports' => ['address_id'], 'shipments' => ['customer_id', 'address_id']] as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($name, $columns) {
                foreach ($columns as $column) {
                    $table->dropForeign(['tenant_id', $column]);
                }

                if ($name === 'shipments') {
                    // The foreign key leans on this index, so it goes first and returns with its own.
                    $table->dropForeign(['tenant_id', 'merchant_id']);
                    $table->dropIndex(['tenant_id', 'merchant_id', 'created_at']);
                    $this->belongs($table, 'merchant_id', 'merchants');
                }

                $table->dropColumn($name === 'imports' ? [...$columns, 'from_portal'] : $columns);
            });
        }

        Schema::table('shipping_settings', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'online_branch_id']);
            $table->dropColumn('online_branch_id');
        });
        Schema::dropIfExists('addresses');
        Schema::table('merchants', fn (Blueprint $table) => $table->dropColumn(['source', 'website', 'monthly_volume']));
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'merchant_id']);
            $table->dropColumn(['merchant_id', 'locale']);
        });
        Schema::table('tenant_domains', function (Blueprint $table) {
            $table->dropUnique(['verified_host']);
            $table->dropColumn('verified_host');
        });
        Schema::table('tenant_domains', function (Blueprint $table) {
            $table->unique('host');
            $table->dropColumn(['token', 'points_here', 'checked_at']);
        });
    }

    private function belongs(Blueprint $table, string $column, string $on): void
    {
        $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
