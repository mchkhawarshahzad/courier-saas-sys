<?php

namespace App\Modules\Privacy;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Settings\PlatformSettings;
use App\Tenancy\Enums\TenantStatus;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Deletes a closed company: every row and file, except what the platform itself billed and was paid. */
class Purge
{
    /** The platform's own books. They name the company, never one of its customers. */
    public const KEEP = [
        'platform_invoices', 'platform_invoice_lines', 'platform_payments', 'platform_refunds', 'platform_refund_lines', 'platform_costs',
        'subscriptions', 'subscription_events', 'tenant_addons', 'coupon_redemptions', 'tenant_credit_entries',
    ];

    public function __construct(private readonly PlatformSettings $settings, private readonly AuditLogger $audit) {}

    /** The first day on which it is possible, or null for a company that is not closed. */
    public function possibleFrom(Tenant $tenant): ?Carbon
    {
        $closed = $tenant->status === TenantStatus::Terminated ? $tenant->terminated_at : ($tenant->status === TenantStatus::Rejected ? $tenant->updated_at : null);

        return $closed ? Carbon::instance($closed)->addDays((int) $this->settings->get('purge_after_days')) : null;
    }

    public function assertPossible(Tenant $tenant): void
    {
        $from = $this->possibleFrom($tenant);

        if ($tenant->purged_at !== null || $from === null || $from->isFuture()) {
            throw new DomainRuleViolation($from === null ? 'Only a closed company can be deleted.' : ($tenant->purged_at ? 'This company was deleted already.' : "This company can be deleted from {$from->format('j M Y')}."));
        }
    }

    /** Works in steps and can be started again after a stop: what is gone stays gone, and the rest follows. */
    public function run(Tenant $tenant): int
    {
        $this->assertPossible($tenant);
        $tables = array_values(array_filter(array_column(Schema::getTables(DB::getDatabaseName()), 'name'), fn ($t) => Schema::hasColumn($t, 'tenant_id') && ! in_array($t, self::KEEP, true)));
        $this->assertNothingPointsAt($tables);
        $rows = 0;

        DB::table('sessions')->whereIn('user_id', DB::table('users')->where('tenant_id', $tenant->id)->select('id'))->delete();
        // Every table with the company in it goes, so the order between them does not matter.
        DB::statement('SET SESSION foreign_key_checks = 0');

        try {
            foreach ($tables as $table) {
                do {
                    $rows += $n = DB::table($table)->where('tenant_id', $tenant->id)->limit(5000)->delete();
                } while ($n === 5000);
            }
        } finally {
            DB::statement('SET SESSION foreign_key_checks = 1');
        }

        $disk = Storage::disk(config('tenancy.disk'));

        if (! $disk->deleteDirectory("tenants/{$tenant->ulid}") && $disk->allFiles("tenants/{$tenant->ulid}") !== []) {
            throw new RuntimeException("The files of company {$tenant->id} could not be deleted.");
        }

        DB::transaction(function () use ($tenant, $rows) {
            DB::table('subscription_events')->where('tenant_id', $tenant->id)->update(['actor_name' => ShipmentPrivacy::GONE, 'note' => null]);
            $tenant->forceFill(['email' => "deleted-{$tenant->ulid}@example.invalid", 'phone' => null, 'address' => null, 'city' => null, 'logo_file_id' => null, 'onboarding' => null, 'purged_at' => now()])->save();
            $this->audit->record('tenant.purged', "Deleted all data of {$tenant->name}", $tenant, [], ['rows' => $rows], $tenant);
        });

        return $rows;
    }

    /**
     * A row that stays must not point at one that goes.
     *
     * @param  list<string>  $gone
     */
    private function assertNothingPointsAt(array $gone): void
    {
        foreach (self::KEEP as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                if (in_array($key['foreign_table'], $gone, true)) {
                    throw new RuntimeException("{$table} stays, but points at {$key['foreign_table']}.");
                }
            }
        }
    }
}
