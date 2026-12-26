<?php

namespace App\Modules\Customs\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Support\Regions;
use App\Modules\Customs\Customs;
use App\Modules\Customs\Models\DutyRate;
use App\Modules\Customs\Models\RestrictedCommodity;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Restricted goods and duty rates, kept by the company. */
class BorderRulesController
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context, private readonly Customs $customs) {}

    public function index(): View
    {
        return view('tenant.operations.customs', [
            'restricted' => RestrictedCommodity::query()->orderByRaw('country IS NOT NULL')->orderBy('country')->orderBy('id')->get(), 'rates' => DutyRate::query()->orderBy('country')->orderBy('hs_prefix')->get(),
            'countries' => Regions::countries(), 'currency' => $this->context->tenantOrFail()->currency, 'allowed' => $this->customs->allowed(),
        ]);
    }

    public function restrict(Request $request): RedirectResponse
    {
        $this->clean($request, 'hs_prefix');
        $data = $request->validate([
            'country' => ['nullable', Rule::in(array_keys(Regions::countries()))], 'by' => ['required', Rule::in(['word', 'code'])], 'word' => ['exclude_unless:by,word', 'required', 'string', 'min:2', 'max:60', 'regex:/[\p{L}\p{N}]/u'],
            'hs_prefix' => ['exclude_unless:by,code', 'required', 'string', 'regex:/^\d{2,10}\z/'], 'action' => ['required', Rule::in(['refuse', 'document'])], 'document' => ['exclude_unless:action,document', 'required', 'string', 'max:80'], 'note' => ['nullable', 'string', 'max:200'],
        ], ['hs_prefix.regex' => __('Enter 2 to 10 digits.')], ['hs_prefix' => __('HS code')]);
        $rule = RestrictedCommodity::create(collect($data)->except('by', 'action')->all());
        $this->customs->forget();
        $this->audit->record('customs.rule_added', "Added a rule for {$rule->title()}", $rule, [], $rule->only('country', 'hs_prefix', 'word', 'document'));

        return back()->with('status', __('Rule added. It counts from now on.'));
    }

    public function allow(RestrictedCommodity $rule): RedirectResponse
    {
        $rule->delete();
        $this->customs->forget();
        $this->audit->record('customs.rule_removed', "Removed the rule for {$rule->title()}", $rule, $rule->only('country', 'hs_prefix', 'word', 'document'), []);

        return back()->with('status', __('Rule removed.'));
    }

    public function rate(Request $request): RedirectResponse
    {
        $this->clean($request, 'prefix');
        $percent = ['required', 'decimal:0,4', 'between:0,999'];
        $data = $request->validate(['to' => ['required', Rule::in(array_keys(Regions::countries()))], 'prefix' => ['nullable', 'string', 'regex:/^\d{2,10}\z/'], 'duty_percent' => $percent, 'tax_percent' => $percent, 'allowance' => ['nullable', 'decimal:0,4', 'gte:0', 'lt:1000000000'], 'on_freight' => ['nullable', 'boolean']],
            ['prefix.regex' => __('Enter 2 to 10 digits.')], ['to' => __('country'), 'prefix' => __('HS code'), 'duty_percent' => __('duty'), 'tax_percent' => __('tax')]);

        if (DutyRate::query()->where('country', $data['to'])->where('hs_prefix', $data['prefix'] ?? '')->exists()) {
            throw ValidationException::withMessages(['prefix' => __('There is a rate for these goods already. Remove it first.')]);
        }

        $rate = DutyRate::create(['country' => $data['to'], 'hs_prefix' => $data['prefix'] ?? '', 'duty_percent' => $data['duty_percent'], 'tax_percent' => $data['tax_percent'], 'allowance' => $data['allowance'] ?? '0', 'on_freight' => (bool) ($data['on_freight'] ?? false)]);
        $this->audit->record('customs.rate_added', "Added a duty rate for {$rate->country}", $rate, [], $rate->only('country', 'hs_prefix', 'duty_percent', 'tax_percent', 'allowance'));

        return back()->with('status', __('Rate added.'));
    }

    public function dropRate(DutyRate $rate): RedirectResponse
    {
        $rate->delete();
        $this->audit->record('customs.rate_removed', "Removed a duty rate for {$rate->country}", $rate, $rate->only('country', 'hs_prefix', 'duty_percent', 'tax_percent', 'allowance'), []);

        return back()->with('status', __('Rate removed.'));
    }

    private function clean(Request $request, string $key): void
    {
        $request->merge([$key => str_replace(['.', ' ', '-'], '', (string) $request->string($key)) ?: null]);
    }
}
