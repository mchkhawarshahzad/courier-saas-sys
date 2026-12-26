<?php

namespace App\Modules\Privacy\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor;
use App\Modules\Privacy\People;
use App\Modules\Privacy\Retention;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Security and privacy of one company: second step for staff, how long records are kept, and requests of people. */
class PrivacyController
{
    public function __construct(private readonly TenantContext $context, private readonly Retention $retention, private readonly People $people) {}

    public function edit(): View
    {
        $staff = User::query()->where('type', 'staff')->where('is_active', true)->whereNull('platform_admin_id');

        return view('tenant.privacy.edit', [
            'tenant' => $this->context->tenantOrFail(), 'subjects' => Retention::subjects(), 'days' => $this->retention->days(),
            'staff' => (clone $staff)->count(), 'protected' => (clone $staff)->whereNotNull('two_factor_at')->count(),
        ]);
    }

    public function security(Request $request, AuditLogger $audit): RedirectResponse
    {
        $tenant = $this->context->tenantOrFail();
        $required = $request->boolean('require_two_factor');

        // Whoever asks it of everybody has done it, so nobody locks the company out by accident.
        if ($required && ! TwoFactor::isOn($request->user())) {
            throw new DomainRuleViolation(__('Switch on two-factor sign-in for your own account first.'));
        }

        $tenant->update(['require_two_factor' => $required]);
        $audit->recordChanges('privacy.two_factor_rule', $required ? 'Two-factor sign-in is needed by all staff' : 'Two-factor sign-in is up to each person', $tenant);

        return back()->with('status', __('Settings saved.'));
    }

    public function retention(Request $request): RedirectResponse
    {
        $rules = array_map(fn ($s) => ['required', 'integer', "between:{$s['min']},{$s['max']}"], Retention::subjects());
        $this->retention->save(array_map(intval(...), $request->validate(array_combine(array_map(fn ($k) => "days.{$k}", array_keys($rules)), $rules))['days']));

        return back()->with('status', __('Settings saved. The rest is removed tonight.'));
    }

    public function person(Request $request): View
    {
        $data = $this->who($request);
        $person = $data ? $this->people->find($data['phone'] ?? null, $data['email'] ?? null) : null;

        return view('tenant.privacy.person', ['asked' => $data, 'person' => $person, 'counts' => $person ? $this->people->counts($person) : [], 'blockers' => $person ? $this->people->blockers($person) : []]);
    }

    public function export(Request $request): StreamedResponse
    {
        $data = $this->who($request, true);

        return self::download($this->people->export($this->people->find($data['phone'] ?? null, $data['email'] ?? null)));
    }

    public function erase(Request $request): RedirectResponse
    {
        $data = $this->who($request, true);
        $request->validate(['checked' => ['accepted']], ['checked.accepted' => __('Confirm that you checked who is asking.')]);
        $this->people->erase($this->people->find($data['phone'] ?? null, $data['email'] ?? null));

        return redirect()->route('tenant.privacy.person')->with('status', __('The data of this person is erased. Amounts and dates are as before.'));
    }

    /** @param  array<string, mixed>  $data */
    public static function download(array $data): StreamedResponse
    {
        return response()->streamDownload(fn () => print (json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), 'personal-data-'.now()->format('Y-m-d').'.json', ['Content-Type' => 'application/json']);
    }

    /** @return array{phone?: string|null, email?: string|null} */
    private function who(Request $request, bool $needed = false): array
    {
        return array_filter($request->validate([
            'phone' => [$needed ? 'required_without:email' : 'nullable', 'nullable', 'string', 'max:40', 'regex:/^[+0-9][0-9 ()\/.-]{5,}\z/'],
            'email' => [$needed ? 'required_without:phone' : 'nullable', 'nullable', 'email:rfc', 'max:191'],
        ]));
    }
}
