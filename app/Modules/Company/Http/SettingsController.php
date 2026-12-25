<?php

namespace App\Modules\Company\Http;

use App\Core\Support\Regions;
use App\Modules\Billing\Entitlements;
use App\Modules\Company\CompanySettings;
use App\Modules\Company\SetupProgress;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly CompanySettings $settings,
        private readonly Entitlements $entitlements,
    ) {}

    public function edit(string $section = 'profile'): View
    {
        return view('tenant.settings.edit', ['section' => $section, ...$this->formData()]);
    }

    public function update(Request $request, string $section): RedirectResponse
    {
        $this->settings->update($this->context->tenantOrFail(), $section, $request->validate(CompanySettings::rules($section)));

        return back()->with('status', __('Settings saved.'));
    }

    /** First-run setup shows the same forms one at a time. */
    public function setup(?string $step = null): View|RedirectResponse
    {
        $tenant = $this->context->tenantOrFail();
        $step ??= SetupProgress::next($tenant);

        if ($step === null) {
            return redirect()->route('tenant.dashboard');
        }

        return view('tenant.setup', ['step' => $step, 'steps' => SetupProgress::steps(), ...$this->formData()]);
    }

    public function completeStep(Request $request, string $step): RedirectResponse
    {
        $tenant = $this->context->tenantOrFail();
        $definition = SetupProgress::steps()[$step];
        $skip = $request->boolean('skip') && $definition['optional'];

        if (! $skip && $step !== 'team') {
            $this->settings->update($tenant, $step, $request->validate(CompanySettings::rules($step)));
        }

        SetupProgress::complete($tenant, $step);
        $next = SetupProgress::next($tenant);

        return $next
            ? redirect()->route('tenant.setup', $next)
            : redirect()->route('tenant.dashboard')->with('status', __('Setup complete.'));
    }

    /** @return array<string, mixed> */
    private function formData(): array
    {
        $tenant = $this->context->tenantOrFail();

        return [
            'tenant' => $tenant,
            'countries' => Regions::countries(),
            'currencies' => Regions::currencies(),
            'timezones' => Regions::timezones(),
            'locales' => config('platform.locales'),
            'whiteLabel' => $this->entitlements->allows($tenant, 'white_label'),
        ];
    }
}
