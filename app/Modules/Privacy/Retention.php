<?php

namespace App\Modules\Privacy;

use App\Core\Audit\AuditLogger;
use App\Modules\Privacy\Models\RetentionRule;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What a company keeps, for how long, and the nightly removal of the rest. Money is never part of it. */
class Retention
{
    public function __construct(private readonly TenantContext $context, private readonly TenantStorage $storage, private readonly ShipmentPrivacy $shipments, private readonly AuditLogger $audit) {}

    /** @return array<string, array{label: string, text: string, min: int, max: int, default: int}> */
    public static function subjects(): array
    {
        $texts = [
            'shipments' => [__('People on shipments'), __('Names, telephone numbers, addresses and email of finished shipments. Numbers, amounts, dates and cities stay.')],
            'proofs' => [__('Signatures and photos'), __('Pictures taken at the door, and pictures and files attached to a shipment. Who received it, and when, stays.')],
            'tickets' => [__('Closed tickets'), __('Questions and answers with their files. Tickets with a claim keep their number and result.')],
            'messages' => [__('Sent messages'), __('Emails, SMS and notifications, with the address they went to.')],
            'positions' => [__('Positions of riders'), __('Where riders were during their shifts.')],
            'logs' => [__('Technical logs'), __('Requests of the API, of shops, and calls to webhooks.')],
            'audit' => [__('Audit log'), __('Who changed what.')],
        ];
        $subjects = [];

        foreach ($texts as $key => [$label, $text]) {
            $subjects[$key] = ['label' => $label, 'text' => $text, ...config("privacy.retention.{$key}")];
        }

        return $subjects;
    }

    /** @return array<string, int> */
    public function days(): array
    {
        $own = RetentionRule::query()->pluck('days', 'subject');

        $days = [];

        foreach (self::subjects() as $key => $s) {
            // Limits that the platform tightened later count at once.
            $days[$key] = min($s['max'], max($s['min'], (int) ($own[$key] ?? $s['default'])));
        }

        return $days;
    }

    /** @param  array<string, int>  $days */
    public function save(array $days): void
    {
        DB::transaction(function () use ($days) {
            $before = $this->days();

            foreach (array_intersect_key($days, self::subjects()) as $subject => $value) {
                RetentionRule::query()->updateOrCreate(['subject' => $subject], ['days' => $value]);
            }

            $after = $this->days();

            if ($changed = array_diff_assoc($after, $before)) {
                $this->audit->record('privacy.retention_changed', 'Changed how long records are kept', null, array_intersect_key($before, $changed), $changed);
            }
        });
    }

    /** @return array<string, int> how many of each were removed */
    public function clean(): array
    {
        $days = $this->days();
        $before = fn (string $subject) => now()->subDays($days[$subject])->toDateTimeString();
        $done = [
            'logs' => $this->delete('api_request_logs', fn ($q) => $q->where('created_at', '<', $before('logs')))
                + $this->delete('integration_logs', fn ($q) => $q->where('created_at', '<', $before('logs')))
                + $this->delete('webhook_deliveries', fn ($q) => $q->where('created_at', '<', $before('logs'))),
            'messages' => $this->delete('messages', fn ($q) => $q->where('created_at', '<', $before('messages'))),
            'positions' => $this->delete('rider_locations', fn ($q) => $q->where('recorded_at', '<', $before('positions'))),
            'proofs' => $this->proofs($before('proofs')),
            'tickets' => $this->tickets($before('tickets')),
            'shipments' => $this->people($before('shipments')),
            'audit' => $this->delete('audit_logs', fn ($q) => $q->where('created_at', '<', $before('audit'))),
        ];

        return array_filter($done);
    }

    /** In steps, so that no request waits for a long lock. */
    private function delete(string $table, \Closure $which): int
    {
        $total = 0;

        do {
            $total += $n = DB::table($table)->where('tenant_id', $this->context->idOrFail())->tap(fn (Builder $q) => $which($q))->limit(5000)->delete();
        } while ($n === 5000);

        return $total;
    }

    private function proofs(string $before): int
    {
        $tenant = $this->context->idOrFail();
        $count = 0;

        foreach (['signature_file_id', 'photo_file_id'] as $column) {
            $count += $this->files(fn () => DB::table('proofs_of_delivery')->where('tenant_id', $tenant)->where('delivered_at', '<', $before)->whereNotNull($column)->limit(200)->pluck($column, 'id')->all(),
                fn (array $ids) => DB::table('proofs_of_delivery')->where('tenant_id', $tenant)->whereIn('id', $ids)->update([$column => null]));
        }

        return $count + $this->files(
            fn () => DB::table('shipment_attachments')->join('shipments', fn ($j) => $j->on('shipments.id', '=', 'shipment_attachments.shipment_id')->on('shipments.tenant_id', '=', 'shipment_attachments.tenant_id'))
                ->where('shipment_attachments.tenant_id', $tenant)->where('shipments.closed_at', '<', $before)->limit(200)->pluck('stored_file_id', 'shipment_attachments.id')->all(),
            fn (array $ids) => DB::table('shipment_attachments')->where('tenant_id', $tenant)->whereIn('id', $ids)->delete());
    }

    private function tickets(string $before): int
    {
        $tenant = $this->context->idOrFail();
        $count = 0;

        while (($ids = DB::table('tickets')->where('tenant_id', $tenant)->where('state', 'closed')->where('closed_at', '<', $before)->whereNull('erased_at')->limit(200)->pluck('id')->all()) !== []) {
            $this->eraseTickets($ids);
            $count += count($ids);
        }

        return $count;
    }

    /** @param  list<int>  $ids */
    public function eraseTickets(array $ids): void
    {
        $tenant = $this->context->idOrFail();
        $messages = fn () => DB::table('ticket_messages')->where('tenant_id', $tenant)->whereIn('ticket_id', $ids)->pluck('id');
        $this->files(fn () => DB::table('ticket_files')->where('tenant_id', $tenant)->whereIn('ticket_message_id', $messages())->limit(200)->pluck('stored_file_id', 'id')->all(),
            fn (array $files) => DB::table('ticket_files')->where('tenant_id', $tenant)->whereIn('id', $files)->delete());
        DB::transaction(function () use ($ids, $tenant) {
            DB::table('ticket_messages')->where('tenant_id', $tenant)->whereIn('ticket_id', $ids)->delete();
            // The number, the topic and the times stay: they are what the reports count.
            DB::table('tickets')->where('tenant_id', $tenant)->whereIn('id', $ids)->update(['name' => ShipmentPrivacy::GONE, 'email' => null, 'phone' => null, 'subject' => ShipmentPrivacy::GONE, 'visitor_key' => null, 'erased_at' => now()]);
        });
    }

    private function people(string $before): int
    {
        $count = 0;

        while (($ids = $this->shipments->finished()->where('shipments.closed_at', '<', $before)->orderBy('shipments.closed_at')->limit(200)->pluck('shipments.id')->all()) !== []) {
            $this->shipments->erase($ids);
            $count += count($ids);
        }

        return $count;
    }

    /**
     * @param  \Closure(): array<int, int>  $next  file by row
     * @param  \Closure(list<int>): mixed  $detach
     */
    public function files(\Closure $next, \Closure $detach): int
    {
        $count = 0;

        while (($rows = $next()) !== []) {
            DB::transaction(function () use ($rows, $detach) {
                $detach(array_keys($rows));
                StoredFile::query()->whereIn('id', $rows)->get()->each($this->storage->delete(...));
            });
            $count += count($rows);
        }

        return $count;
    }
}
