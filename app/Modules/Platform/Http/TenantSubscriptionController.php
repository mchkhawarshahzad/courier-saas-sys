<?php

namespace App\Modules\Platform\Http;

use App\Modules\Billing\CompanyBilling;
use App\Modules\Billing\SubscriptionManager;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** What platform staff can do with a subscription. */
class TenantSubscriptionController
{
    public function __invoke(Request $request, Tenant $tenant, SubscriptionManager $manager, CompanyBilling $billing): RedirectResponse
    {
        $subscription = $tenant->subscription()->firstOrFail();
        $action = $request->validate(['action' => ['required', 'in:renew,change,extend,cancel,keep']])['action'];
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        switch ($action) {
            case 'renew':
                $data = $request->validate([
                    'reference' => ['required', 'string', 'max:120'],
                    'expected_period_end' => ['required', 'string', 'max:40'],
                    'method' => ['nullable', 'in:bank,cash,other'],
                ]);
                $billing->renewPaid($tenant, $data['expected_period_end'], $data['method'] ?? 'bank', $data['reference']);
                break;
            case 'change':
                [$plan, $interval, $price] = TenantController::terms($request->validate(TenantController::termsRules()));
                $invoice = $billing->changeNow($tenant, $plan, $interval, $price, $request->boolean('charge'), $note);
                break;
            case 'extend':
                $manager->extendTrial($subscription, (int) $request->validate(['days' => ['required', 'integer', 'between:1,90']])['days'], $note);
                break;
            case 'cancel':
                $billing->cancel($tenant, $request->validate(['when' => ['required', 'in:now,period_end']])['when'] === 'now', $note);
                break;
            case 'keep':
                $manager->keep($subscription);
        }

        return back()->with('status', isset($invoice) ? "Subscription updated. Invoice {$invoice->number}: {$invoice->money('total')}." : 'Subscription updated.');
    }
}
