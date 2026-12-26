<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Money\Money;
use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\Discounts;
use App\Modules\Billing\Invoicing;
use App\Modules\Billing\Models\Addon;
use App\Modules\Billing\Models\BillingProfile;
use App\Modules\Billing\Models\TenantAddon;
use App\Modules\Billing\ShipmentCredits;
use App\Modules\Billing\TenantAddons;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Add-ons, credits, discounts and tax of one company, set by platform staff. */
class TenantBillingController
{
    public function giveAddon(Request $request, Tenant $tenant, TenantAddons $addons): RedirectResponse
    {
        $data = $request->validate(['addon' => ['required', 'string', 'exists:addons,ulid'], 'quantity' => ['required', 'integer', 'between:1,10000'], 'until' => ['nullable', 'date_format:Y-m-d', 'after:today'], 'reason' => ['required', 'string', 'max:255']]);
        $addon = Addon::query()->where('ulid', $data['addon'])->firstOrFail();
        $addons->give($tenant, $addon, (int) $data['quantity'], isset($data['until']) ? now()->parse($data['until'], $tenant->timezone)->endOfDay()->utc() : null, $data['reason'], Invoicing::actor());

        return back()->with('status', "{$tenant->name} has {$addon->name} now, for free.");
    }

    /** Sells one: the company gets an invoice, and the add-on starts when it is paid. */
    public function sellAddon(Request $request, Tenant $tenant, CompanyBilling $billing): RedirectResponse
    {
        $data = $request->validate(['addon' => ['required', 'string', 'exists:addons,ulid'], 'quantity' => ['required', 'integer', 'between:1,10000'], 'price_type' => ['required', 'in:one_time,monthly,annual,usage']]);
        $addon = Addon::query()->with('prices')->where('ulid', $data['addon'])->firstOrFail();
        $held = $billing->buy($tenant, $addon, $data['price_type'] === 'usage' ? null : $data['price_type'], (int) $data['quantity']);

        return back()->with('status', $held->status === 'active' ? "{$addon->name} is active." : "{$addon->name} starts when its invoice is paid.");
    }

    public function endAddon(Request $request, TenantAddon $held, TenantAddons $addons): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        abort_unless($held->status === 'active', 404);
        $addons->end($held, $data['reason']);

        return back()->with('status', "{$held->addon->name} has ended.");
    }

    public function shipmentCredits(Request $request, Tenant $tenant, ShipmentCredits $credits, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['direction' => ['required', 'in:add,take'], 'quantity' => ['required', 'integer', 'between:1,10000000'], 'until' => ['nullable', 'date_format:Y-m-d', 'after:today'], 'note' => ['required', 'string', 'max:255']]);
        $data['direction'] === 'add' ? $credits->grant($tenant, (int) $data['quantity'], isset($data['until']) ? now()->parse($data['until'], $tenant->timezone)->endOfDay()->utc() : null, note: $data['note']) : $credits->take($tenant, (int) $data['quantity'], $data['note']);
        $audit->record('billing.shipment_credits', ($data['direction'] === 'add' ? 'Added ' : 'Took back ')."{$data['quantity']} shipment credits", $tenant, [], ['note' => $data['note']], $tenant);

        return back()->with('status', 'Shipment credits changed.');
    }

    public function credit(Request $request, Tenant $tenant, Invoicing $invoicing, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['direction' => ['required', 'in:add,take'], 'currency' => ['required', Rule::in(config('platform.currencies'))], 'amount' => ['required', InvoiceController::AMOUNT, 'not_regex:/^0+(\.0+)?$/'], 'reason' => ['required', 'string', 'max:255']]);
        $amount = Money::of($data['amount'], $data['currency'])->rounded();
        $invoicing->credit($tenant, $data['direction'] === 'add' ? $amount : $amount->negated(), $data['reason']);
        $audit->record('billing.credit', ($data['direction'] === 'add' ? 'Added ' : 'Took back ')."{$amount} of credit", $tenant, [], ['reason' => $data['reason']], $tenant);

        return back()->with('status', 'Credit changed. It pays the next invoice by itself.');
    }

    public function coupon(Request $request, Tenant $tenant, Discounts $discounts): RedirectResponse
    {
        $coupon = $discounts->add($tenant, $request->validate(['code' => ['required', 'string', 'max:40']])['code'], Invoicing::actor(), $tenant->subscription()->value('currency'));

        return back()->with('status', "{$coupon->name} applies: {$coupon->describe()}.");
    }

    public function tax(Request $request, Tenant $tenant, AuditLogger $audit): RedirectResponse
    {
        $profile = BillingProfile::of($tenant->id);
        $profile->fill(['tax_exempt' => $request->boolean('tax_exempt')])->save();
        $audit->record('billing.tax', $profile->tax_exempt ? 'No tax on invoices' : 'Tax on invoices', $tenant, [], ['tax_exempt' => $profile->tax_exempt], $tenant);

        return back()->with('status', 'Saved.');
    }
}
