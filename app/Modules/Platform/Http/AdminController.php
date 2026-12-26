<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\TwoFactor;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\Notifications\AdminInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminController
{
    public function __construct(private readonly AuditLogger $audit, private readonly AccountTokens $tokens, private readonly TwoFactor $twoFactor) {}

    public function index(): View
    {
        return view('platform.admins', ['admins' => PlatformAdmin::query()->orderBy('name')->paginate(25)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => mb_strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:191', Rule::unique('platform_admins')],
        ]);

        DB::transaction(function () use ($data) {
            $admin = PlatformAdmin::create($data);
            $admin->notify(new AdminInvitation($this->tokens->issue($admin, AccountTokens::INVITE)));
            $this->audit->record('admin.invited', "Invited the platform admin {$admin->name}", $admin);
        });

        return back()->with('status', "Invitation sent to {$data['email']}.");
    }

    public function update(Request $request, PlatformAdmin $admin): RedirectResponse
    {
        $action = $request->validate(['action' => ['required', 'in:activate,deactivate,invite,reset']])['action'];

        DB::transaction(function () use ($request, $admin, $action) {
            // Locks every admin so two people cannot deactivate each other at the same moment.
            PlatformAdmin::query()->orderBy('id')->lockForUpdate()->get('id');

            if ($action === 'invite') {
                if ($admin->password !== null || ! $admin->is_active) {
                    throw new DomainRuleViolation('Only active admins who have not joined yet can be invited again.');
                }

                $admin->notify(new AdminInvitation($this->tokens->issue($admin, AccountTokens::INVITE)));
                $this->audit->record('admin.invited', "Sent {$admin->name} a new invitation", $admin);

                return;
            }

            if ($admin->is($request->user('platform')) || ! PlatformAdmin::query()->whereKey($request->user('platform')->id)->value('is_active')) {
                throw new DomainRuleViolation('You cannot change your own access.');
            }

            if ($action === 'reset') {
                $this->twoFactor->off($admin, byPerson: false);

                return;
            }

            $admin->update(['is_active' => $action === 'activate']);
            $this->tokens->revokeAll($admin);
            $this->audit->record("admin.{$action}d", ucfirst($action)."d the platform admin {$admin->name}", $admin);
        });

        return back()->with('status', ['activate' => 'Admin reactivated.', 'deactivate' => 'Admin deactivated and signed out.', 'invite' => 'Invitation sent.', 'reset' => 'Two-factor sign-in is off for this admin.'][$action]);
    }
}
