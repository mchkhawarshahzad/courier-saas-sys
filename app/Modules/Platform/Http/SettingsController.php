<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\PlatformSettings;
use App\Modules\Company\Http\CompanyRecordsController;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController
{
    public function edit(PlatformSettings $settings): View
    {
        return view('platform.settings', ['settings' => $settings->all()]);
    }

    public function update(Request $request, PlatformSettings $settings, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'platform_name' => ['required', 'string', 'max:60'],
            'support_email' => ['required', 'email:rfc', 'max:191'],
            'default_grace_days' => ['required', 'integer', 'between:0,90'],
        ]);
        $new = [
            ...$data,
            'default_grace_days' => (int) $data['default_grace_days'],
            'signups_open' => $request->boolean('signups_open'),
            'auto_approve_signups' => $request->boolean('auto_approve_signups'),
        ];
        $old = $settings->all();
        $settings->update($new);
        $changed = array_filter($new, fn ($value, $key) => $old[$key] !== $value, ARRAY_FILTER_USE_BOTH);

        if ($changed) {
            $audit->record('settings.platform_updated', 'Updated platform settings', null, array_intersect_key($old, $changed), $changed);
        }

        return back()->with('status', 'Settings saved.');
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
