<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Phase 8: tickets, their due times, and claims. Messages of the contact form become tickets. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            // Weekday => [open, close], or null when closed. Without any, every hour counts.
            $table->json('working_hours')->nullable();
            // Per shipment, in the company's currency, unless the parcel is insured.
            $table->decimal('liability', 19, 4)->nullable();
            $table->timestamps();
        });

        Schema::create('closed_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->date('day');
            $table->string('name', 80);
            $table->timestamps();
            $table->unique(['tenant_id', 'day']);
        });

        Schema::create('ticket_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('priority', 10);
            $table->unsignedInteger('answer_minutes');
            $table->unsignedInteger('solve_minutes');
            $table->timestamps();
            $table->unique(['tenant_id', 'priority']);
        });

        Schema::create('ticket_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            // For all priorities when empty.
            $table->string('priority', 10)->nullable();
            $table->string('about', 10);
            $table->unsignedInteger('after_minutes');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
            $this->belongs($table, 'role_id', 'roles')->cascadeOnDelete();
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 20);
            $table->string('source', 10);
            $table->unsignedBigInteger('merchant_id')->nullable();
            // Who asked, when that person has an account.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name', 160);
            $table->string('email', 191)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('locale', 8);
            // Opens the ticket for a visitor without an account. Encrypted.
            $table->text('visitor_key')->nullable();
            $table->unsignedBigInteger('shipment_id')->nullable();
            $table->unsignedBigInteger('follows_id')->nullable();
            $table->string('topic', 20);
            $table->string('subject', 160);
            $table->string('priority', 10);
            $table->string('state', 10);
            $table->unsignedBigInteger('assignee_id')->nullable();
            $table->timestamp('answer_due_at');
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('solve_due_at');
            $table->timestamp('solved_at')->nullable();
            // The clock stands still from here on.
            $table->timestamp('paused_at')->nullable();
            $table->unsignedInteger('paused_minutes')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_message_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'state', 'solve_due_at']);
            $table->index(['tenant_id', 'merchant_id', 'id']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index(['tenant_id', 'assignee_id', 'state']);
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'follows_id', 'tickets');
            $this->belongs($table, 'assignee_id', 'users');
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('author', 160);
            $table->boolean('is_staff');
            $table->boolean('is_internal')->default(false);
            $table->text('body');
            $table->timestamps();
            $this->belongs($table, 'ticket_id', 'tickets');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('ticket_files', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('ticket_message_id');
            $table->unsignedBigInteger('stored_file_id');
            $table->timestamps();
            $this->belongs($table, 'ticket_message_id', 'ticket_messages');
            $this->belongs($table, 'stored_file_id', 'stored_files');
        });

        Schema::create('ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 20);
            $table->json('data')->nullable();
            $table->unsignedBigInteger('ticket_step_id')->nullable();
            $table->timestamps();
            // A step of the escalation is taken once for a ticket.
            $table->unique(['ticket_id', 'ticket_step_id']);
            $this->belongs($table, 'ticket_id', 'tickets');
            $this->belongs($table, 'user_id', 'users');
        });

        Schema::create('claims', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->string('number', 20);
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('shipment_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('kind', 10);
            $table->char('currency', 3);
            $table->decimal('claimed', 19, 4);
            $table->decimal('approved', 19, 4)->nullable();
            $table->string('state', 10);
            $table->text('reason');
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->string('live_claim', 40)->nullable()->storedAs("IF(state IN ('declined', 'withdrawn'), NULL, CONCAT(shipment_id, '-', kind))")->unique();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'state', 'id']);
            $this->belongs($table, 'ticket_id', 'tickets');
            $this->belongs($table, 'shipment_id', 'shipments');
            $this->belongs($table, 'merchant_id', 'merchants');
            $this->belongs($table, 'user_id', 'users');
            $this->belongs($table, 'decided_by', 'users');
            $this->belongs($table, 'payment_id', 'payments');
            $this->belongs($table, 'payout_id', 'payouts');
            $this->belongs($table, 'paid_by', 'users');
        });

        $this->moveMessages();
        Schema::drop('contact_messages');
    }

    /** Every message becomes a ticket with the same words. Its number has no year of its own series, so it cannot meet a later one. */
    private function moveMessages(): void
    {
        DB::table('contact_messages')->orderBy('id')->each(function (stdClass $m) {
            $shipment = $m->tracking_no ? DB::table('shipments')->where('tenant_id', $m->tenant_id)->where('tracking_no', $m->tracking_no)->value('id') : null;
            $done = $m->handled_at !== null;
            $id = DB::table('tickets')->insertGetId([
                'ulid' => $m->ulid, 'tenant_id' => $m->tenant_id, 'number' => "WEB-{$m->id}", 'source' => 'website', 'name' => $m->name, 'email' => $m->email, 'phone' => $m->phone, 'locale' => $m->locale, 'shipment_id' => $shipment,
                'topic' => $m->topic, 'subject' => Str::limit(trim((string) preg_replace('/\s+/', ' ', $m->message)), 150), 'priority' => 'normal', 'state' => $done ? 'closed' : 'open', 'assignee_id' => $m->handled_by,
                'answer_due_at' => $m->created_at, 'answered_at' => $m->handled_at, 'solve_due_at' => $m->created_at, 'solved_at' => $m->handled_at, 'closed_at' => $m->handled_at, 'last_message_at' => $m->created_at, 'created_at' => $m->created_at, 'updated_at' => $m->updated_at,
            ]);
            DB::table('ticket_messages')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $m->tenant_id, 'ticket_id' => $id, 'author' => $m->name, 'is_staff' => false, 'body' => $m->message, 'created_at' => $m->created_at, 'updated_at' => $m->created_at]);
        });
    }

    public function down(): void
    {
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
        });

        foreach (['claims', 'ticket_events', 'ticket_files', 'ticket_messages', 'tickets', 'ticket_steps', 'ticket_policies', 'closed_days', 'support_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function belongs(Blueprint $table, string $column, string $on): ForeignKeyDefinition
    {
        return $table->foreign(['tenant_id', $column])->references(['tenant_id', 'id'])->on($on)->restrictOnDelete();
    }
};
