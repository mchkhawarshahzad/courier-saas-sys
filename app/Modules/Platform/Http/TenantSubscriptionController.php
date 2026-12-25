<?php

namespace App\Modules\Platform\Http;

use App\Modules\Billing\SubscriptionManager;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Manual subscription management by platform staff. */
class TenantSubscriptionController
{
    public function __invoke(Request $request, Tenant $tenant, SubscriptionManager $manager): RedirectResponse
    {
        $subscription = $tenant->subscription()->firstOrFail();
        $action = $request->validate(['action' => ['required', 'in:renew,change,extend,cancel,keep']])['action'];
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        switch ($action) {
            case 'renew':
                $data = $request->validate([
                    'reference' => ['required', 'string', 'max:120'],
                    'expected_period_end' => ['required', 'string', 'max:40'],
                ]);
                $manager->renew($subscription, $data['expected_period_end'], $data['reference'], $note);
                break;
            case 'change':
                [$plan, $interval, $price] = TenantController::terms($request->validate(TenantController::termsRules()));
                $manager->changePlan($subscription, $plan, $interval, $price, $note);
                break;
            case 'extend':
                $manager->extendTrial($subscription, (int) $request->validate(['days' => ['required', 'integer', 'between:1,90']])['days'], $note);
                break;
            case 'cancel':
                $manager->cancel($subscription, $request->validate(['when' => ['required', 'in:now,period_end']])['when'] === 'now', $note);
                break;
            case 'keep':
                $manager->keep($subscription);
        }

        return back()->with('status', 'Subscription updated.');
    }
}
