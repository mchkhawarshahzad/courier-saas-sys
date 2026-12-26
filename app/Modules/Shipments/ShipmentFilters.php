<?php

namespace App\Modules\Shipments;

use App\Core\Support\LocalTime;
use App\Core\Support\Period;
use App\Modules\Branches\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Enums\StatusCategory;
use App\Modules\Shipments\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The filters of the shipment list. Dashboard counters, alerts and saved filters link to the same ones. */
class ShipmentFilters
{
    private const NUMBERS = ['tracking_no', 'awb_no', 'order_ref', 'receiver_phone'];

    /** As many matches are looked up one by one. */
    private const FEW = 1000;

    public const ALERTS = [
        'delayed' => 'Past the expected delivery date',
        'not_received' => 'Booked over a day ago, not yet with you',
        'failed' => 'Failed delivery, waiting for a decision',
        'held' => 'On hold for more than two days',
        'unrouted' => 'No destination branch',
    ];

    public const PLACES = ['origin' => 'From this branch', 'destination' => 'To this branch', 'current' => 'Now at this branch', 'incoming' => 'On its way to this branch', 'outgoing' => 'Waiting to leave this branch'];

    /** @return array<string, string> only the filters that are set */
    public static function from(Request $request): array
    {
        return array_filter($request->validate(self::rules()), fn ($v) => $v !== null && $v !== '');
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:40'],
            'group' => ['nullable', Rule::in(array_keys(StatusCategory::groups()))],
            'alert' => ['nullable', Rule::in(array_keys(self::ALERTS))],
            'branch' => ['nullable', 'string', 'max:26'],
            'place' => ['nullable', Rule::in(array_keys(self::PLACES))],
            'service' => ['nullable', 'string', 'max:26'],
            'merchant' => ['nullable', 'string', 'max:26'],
            'rider' => ['nullable', 'string', 'max:26'],
            'payment' => ['nullable', Rule::in(array_keys(Shipment::PAYMENT))],
            'cod' => ['nullable', Rule::in(['1'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<Shipment>
     */
    public static function query(array $filters, User $user): Builder
    {
        $get = fn (string $key) => $filters[$key] ?? null;

        return Shipment::query()->visibleTo($user)
            ->when($get('q'), fn ($q, $term) => self::search($q, $term))
            ->when($get('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($get('group'), fn ($q, $v) => $q->whereIn('category', StatusCategory::groups()[$v]['categories']))
            ->when($get('alert'), fn ($q, $v) => self::alert($q, $v))
            ->when($get('service'), fn ($q, $v) => $q->whereHas('service', fn ($q) => $q->where('ulid', $v)))
            ->when($get('merchant'), fn ($q, $v) => $q->whereHas('merchant', fn ($q) => $q->where('ulid', $v)))
            ->when($get('rider'), fn ($q, $v) => $q->whereHas('openStop.run.rider', fn ($q) => $q->where('ulid', $v)))
            ->when($get('payment'), fn ($q, $v) => $q->where('payment_method', $v))
            ->when($get('cod'), fn ($q) => $q->where('cod_amount', '>', 0))
            ->when($get('branch'), fn ($q, $v) => self::place($q, (int) Branch::query()->where('ulid', $v)->value('id'), $get('place')))
            ->when($get('from') || $get('to'), function ($q) use ($get) {
                [$from, $until] = Period::between($get('from') ?? '2000-01-01', $get('to') ?? '2099-12-31')->range();
                $q->where('shipments.created_at', '>=', $from)->where('shipments.created_at', '<', $until);
            });
    }

    /**
     * Words with a digit are looked up as numbers, which have indexes; the rest as names.
     *
     * @param  Builder<Shipment>  $query
     */
    private static function search(Builder $query, string $term): void
    {
        $like = addcslashes(trim($term), '%_\\').'%';

        if (preg_match('/\d/', $term)) {
            $piece = Shipment::query()->whereHas('pieces', fn ($q) => $q->where('barcode', trim($term)))->value('id');
            $ids = $piece ? [$piece] : [];

            // Each column has its own index, but one query with "or" between them reads all shipments of the company.
            foreach (self::NUMBERS as $column) {
                $found = Shipment::query()->where($column, 'like', $like)->limit(self::FEW)->pluck('id')->all();

                if (count($found) === self::FEW) {
                    // Many match, so the newest of them are found soon without a list.
                    $query->where(fn ($q) => $q->whereAny(self::NUMBERS, 'like', $like)->when($piece, fn ($q) => $q->orWhere('shipments.id', $piece)));

                    return;
                }

                array_push($ids, ...$found);
            }

            $query->whereIn('shipments.id', array_unique($ids));
        } else {
            $query->whereAny(['receiver_name', 'sender_name', 'receiver_company', 'sender_company', 'receiver_city', 'order_ref'], 'like', '%'.$like);
        }
    }

    /** @param  Builder<Shipment>  $query */
    public static function alert(Builder $query, string $alert): void
    {
        match ($alert) {
            'delayed' => $query->delayed(),
            'not_received' => $query->where('category', StatusCategory::Booked)->where('shipments.created_at', '<', now()->subDay())
                ->where(fn ($q) => $q->whereNull('pickup_date')->orWhere('pickup_date', '<', now(LocalTime::timezone())->toDateString())),
            'failed' => $query->where('category', StatusCategory::Failed),
            'held' => $query->where('category', StatusCategory::Held)->where('status_changed_at', '<', now()->subDays(2)),
            default => $query->whereNull('closed_at')->whereNull('destination_branch_id'),
        };
    }

    /** @param  Builder<Shipment>  $query */
    public static function place(Builder $query, int $branchId, ?string $place): void
    {
        match ($place) {
            'origin' => $query->where('origin_branch_id', $branchId),
            'destination' => $query->where('destination_branch_id', $branchId),
            'current' => $query->where('current_branch_id', $branchId),
            // Not yet here, and still coming.
            'incoming' => $query->where('destination_branch_id', $branchId)->whereNull('closed_at')->where(fn ($q) => $q->whereNull('current_branch_id')->orWhere('current_branch_id', '!=', $branchId)),
            'outgoing' => $query->where('current_branch_id', $branchId)->whereNull('closed_at')->where(fn ($q) => $q->whereNull('destination_branch_id')->orWhere('destination_branch_id', '!=', $branchId)),
            default => $query->where(fn ($q) => $q->where('origin_branch_id', $branchId)->orWhere('destination_branch_id', $branchId)->orWhere('current_branch_id', $branchId)),
        };
    }
}
