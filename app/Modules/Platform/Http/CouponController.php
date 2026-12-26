<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\CouponItem;
use App\Modules\Billing\Models\Plan;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CouponController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        return view('platform.coupons.index', [
            'coupons' => Coupon::query()->withCount('redemptions')->latest('id')->paginate(30),
            'given' => DB::table('coupon_redemptions')->join('platform_invoices', 'platform_invoices.id', '=', 'coupon_redemptions.invoice_id')->where('platform_invoices.status', 'paid')
                ->groupBy('coupon_id', 'platform_invoices.currency')->selectRaw('coupon_id, platform_invoices.currency, SUM(coupon_redemptions.amount) as amount')->get()->groupBy('coupon_id'),
        ]);
    }

    public function create(): View
    {
        return $this->form(new Coupon(['is_active' => true, 'scope' => 'all', 'invoices' => 1]));
    }

    public function store(Request $request): RedirectResponse
    {
        $coupon = $this->save($request, new Coupon);

        return to_route('platform.coupons.index')->with('status', "{$coupon->name} is created.");
    }

    public function edit(Coupon $coupon): View
    {
        return $this->form($coupon->load('items'));
    }

    public function update(Request $request, Coupon $coupon): RedirectResponse
    {
        $this->save($request, $coupon);

        return to_route('platform.coupons.index')->with('status', 'Discount saved. It applies to invoices from now on.');
    }

    private function form(Coupon $coupon): View
    {
        return view('platform.coupons.form', ['coupon' => $coupon, 'plans' => Plan::query()->orderBy('sort_order')->get(), 'addons' => Addon::query()->orderBy('name')->get()]);
    }

    private function save(Request $request, Coupon $coupon): Coupon
    {
        $request->merge(['code' => $request->filled('code') ? mb_strtoupper(trim((string) $request->input('code'))) : null]);
        $fixed = $request->input('type') === 'amount';
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Z0-9][A-Z0-9_-]{2,}$/', Rule::unique('coupons')->ignore($coupon->id)],
            'type' => ['required', 'in:percent,amount'], 'percent' => [Rule::excludeIf($fixed), 'required', 'numeric', 'gt:0', 'max:100', 'decimal:0,4'],
            'amount' => [Rule::excludeIf(! $fixed), 'required', InvoiceController::AMOUNT, 'not_regex:/^0+(\.0+)?$/'], 'currency' => [Rule::excludeIf(! $fixed), 'required', Rule::in(config('platform.currencies'))],
            'scope' => ['required', Rule::in(array_keys(Coupon::SCOPES))], 'plans' => ['array'], 'plans.*' => ['string'], 'addons' => ['array'], 'addons.*' => ['string'],
            'invoices' => ['nullable', 'integer', 'between:1,1000'], 'max_companies' => ['nullable', 'integer', 'between:1,1000000'], 'starts_at' => ['nullable', 'date_format:Y-m-d'], 'ends_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_at'],
        ], ['code.regex' => 'Use at least three letters, digits or dashes.']);
        $items = $data['scope'] !== 'chosen' ? [] : [
            ...Plan::query()->whereIn('ulid', $data['plans'] ?? [])->pluck('id')->map(fn ($id) => ['plan_id' => $id])->all(),
            ...Addon::query()->whereIn('ulid', $data['addons'] ?? [])->pluck('id')->map(fn ($id) => ['addon_id' => $id])->all(),
        ];

        if ($data['scope'] === 'chosen' && $items === []) {
            throw ValidationException::withMessages(['scope' => 'Choose at least one plan or add-on.']);
        }

        return DB::transaction(function () use ($request, $coupon, $data, $items) {
            $before = $coupon->exists ? $this->snapshot($coupon) : [];
            $coupon->fill([
                'name' => $data['name'], 'code' => $data['code'] ?? null, 'percent' => $data['percent'] ?? null, 'amount' => $data['amount'] ?? null, 'currency' => $data['currency'] ?? null, 'scope' => $data['scope'],
                'invoices' => $data['invoices'] ?? null, 'max_companies' => $data['max_companies'] ?? null, 'new_only' => $request->boolean('new_only'), 'is_active' => $request->boolean('is_active'),
                'starts_at' => $data['starts_at'] ?? null, 'ends_at' => isset($data['ends_at']) ? now()->parse($data['ends_at'])->endOfDay() : null,
            ])->save();
            $coupon->items()->delete();
            $coupon->items()->createMany($items);
            $this->audit->record($before === [] ? 'coupon.created' : 'coupon.updated', ($before === [] ? 'Created' : 'Updated')." the discount {$coupon->name}", $coupon, $before, $this->snapshot($coupon->refresh()));

            return $coupon;
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(Coupon $coupon): array
    {
        return [...$coupon->only(['name', 'code', 'scope', 'invoices', 'max_companies', 'new_only', 'is_active']), 'value' => $coupon->describe(), 'from' => $coupon->starts_at?->toDateString(), 'until' => $coupon->ends_at?->toDateString(), 'items' => $coupon->items->map(fn (CouponItem $i) => $i->only(['plan_id', 'addon_id']))->all()];
    }
}
