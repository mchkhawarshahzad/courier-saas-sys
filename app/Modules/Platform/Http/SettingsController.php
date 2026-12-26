<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Settings\PlatformSettings;
use App\Core\Support\Regions;
use App\Modules\Billing\Cards;
use App\Modules\Billing\Gateways\Stripe;
use App\Modules\Company\Http\CompanyRecordsController;
use App\Modules\Identity\TwoFactor;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController
{
    public function edit(PlatformSettings $settings): View
    {
        return view('platform.settings', ['settings' => $settings->all(), 'stripe' => Stripe::account()]);
    }

    public function update(Request $request, PlatformSettings $settings, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'platform_name' => ['required', 'string', 'max:60'],
            'support_email' => ['required', 'email:rfc', 'max:191'],
            'default_grace_days' => ['required', 'integer', 'between:0,90'],
        ]);
        $this->save($settings, $audit, [
            ...$data,
            'default_grace_days' => (int) $data['default_grace_days'],
            'signups_open' => $request->boolean('signups_open'),
            'auto_approve_signups' => $request->boolean('auto_approve_signups'),
        ]);

        return back()->with('status', 'Settings saved.');
    }

    /** How the platform writes and collects its own invoices. */
    public function billing(Request $request, PlatformSettings $settings, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'seller_name' => ['required', 'string', 'max:160'], 'seller_address' => ['nullable', 'string', 'max:500'], 'seller_tax_number' => ['nullable', 'string', 'max:60'], 'bank_details' => ['nullable', 'string', 'max:1000'],
            'invoice_prefix' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\/-]+$/'], 'invoice_days_before' => ['required', 'integer', 'between:0,60'], 'payment_terms_days' => ['required', 'integer', 'between:0,90'],
            'card_retry_days' => ['nullable', 'string', 'regex:/^\s*\d{1,2}(\s*,\s*\d{1,2}){0,5}\s*$/'], 'taxes' => ['nullable', 'array', 'max:250'], 'taxes.*.country' => ['nullable', 'distinct', Rule::in(['*', ...array_keys(Regions::countries())])],
            'taxes.*.name' => ['nullable', 'required_with:taxes.*.country', 'string', 'max:40'], 'taxes.*.rate' => ['nullable', 'required_with:taxes.*.country', 'numeric', 'between:0,100', 'decimal:0,4'],
        ], ['card_retry_days.regex' => 'Enter days separated by commas, such as 1, 3, 5.'], ['taxes.*.country' => 'country', 'taxes.*.name' => 'name', 'taxes.*.rate' => 'rate']);
        $this->save($settings, $audit, [
            ...array_diff_key($data, ['taxes' => 1]), 'invoice_days_before' => (int) $data['invoice_days_before'], 'payment_terms_days' => (int) $data['payment_terms_days'],
            'card_retry_days' => array_map(intval(...), array_filter(explode(',', $data['card_retry_days'] ?? ''), fn (string $d) => trim($d) !== '')),
            'tax_rates' => array_values(array_map(fn (array $t) => ['country' => $t['country'], 'name' => $t['name'], 'rate' => (string) $t['rate']], array_filter($data['taxes'] ?? [], fn (array $t) => filled($t['country'] ?? null)))),
        ]);

        return back()->with('status', 'Billing settings saved. Invoices that are written already stay as they are.');
    }

    public function security(Request $request, PlatformSettings $settings, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['purge_after_days' => ['required', 'integer', 'between:7,3650']]);
        $admins = $request->boolean('admins_two_factor');

        if ($admins && ! TwoFactor::isOn($request->user('platform'))) {
            throw new DomainRuleViolation('Switch on two-factor sign-in for your own account first.');
        }

        $this->save($settings, $audit, ['admins_two_factor' => $admins, 'purge_after_days' => (int) $data['purge_after_days']]);

        return back()->with('status', 'Settings saved.');
    }

    /** Stripe answers with the account before anything is switched on. */
    public function stripe(Request $request, Cards $cards): RedirectResponse
    {
        $known = Stripe::account()->credentials ?? [];
        $data = $request->validate([
            'secret_key' => [$known === [] ? 'required' : 'nullable', 'string', 'max:300', 'regex:/^(sk|rk)_(test|live)_[A-Za-z0-9_]+$/'], 'webhook_secret' => [$known === [] ? 'required' : 'nullable', 'string', 'max:300', 'starts_with:whsec_'],
        ], ['secret_key.regex' => 'A secret key starts with sk_test_, sk_live_, rk_test_ or rk_live_.', 'webhook_secret.starts_with' => 'A signing secret starts with whsec_.']);
        $gateway = $cards->connect(['secret_key' => $data['secret_key'] ?? $known['secret_key'], 'webhook_secret' => $data['webhook_secret'] ?? $known['webhook_secret']]);

        return back()->with('status', "Connected with {$gateway->account_name}".($gateway->is_test ? ', in test mode.' : '.'));
    }

    public function stripeOff(AuditLogger $audit): RedirectResponse
    {
        Stripe::account()?->update(['is_active' => false]);
        $audit->record('settings.gateway_off', 'Switched card payments off');

        return back()->with('status', 'Card payments are off. Companies pay by bank transfer.');
    }

    /** @param  array<string, mixed>  $new */
    private function save(PlatformSettings $settings, AuditLogger $audit, array $new): void
    {
        $old = $settings->all();
        $settings->update($new);
        $changed = array_filter($new, fn ($value, $key) => $old[$key] !== $value, ARRAY_FILTER_USE_BOTH);

        if ($changed) {
            $audit->record('settings.platform_updated', 'Updated platform settings', null, array_intersect_key($old, $changed), $changed);
        }
    }

    public function audit(Request $request): View
    {
        return view('platform.audit', CompanyRecordsController::auditData($request));
    }

    /** Company matches for the quick search box. */
    public function search(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q'));

        return response()->json(mb_strlen($term) < 2 ? [] : Tenant::query()
            ->whereAny(['name', 'slug', 'email'], 'like', '%'.addcslashes($term, '%_\\').'%')
            ->orderBy('name')->limit(8)->get()
            ->map(fn (Tenant $t) => ['label' => $t->name, 'hint' => $t->slug.' · '.$t->status->label(), 'url' => route('platform.tenants.show', $t)]));
    }
}
