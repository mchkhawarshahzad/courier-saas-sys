<?php

namespace App\Modules\Billing\Http;

use App\Modules\Billing\Cards;
use App\Modules\Billing\Gateways\Stripe;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Messages of Stripe. Only its signature opens this door. Any answer but 2xx makes Stripe send the message again. */
class StripeHookController
{
    public function __invoke(Request $request, Cards $cards, TenantContext $context): JsonResponse
    {
        $gateway = Stripe::account();
        $message = $gateway ? Stripe::message($request->getContent(), (string) $request->header('Stripe-Signature'), (string) ($gateway->credentials['webhook_secret'] ?? '')) : null;

        if ($message === null || ! is_string($message['id'] ?? null)) {
            return response()->json(['error' => 'Not signed by Stripe.'], 400);
        }

        DB::table('gateway_events')->insertOrIgnore(['gateway' => 'stripe', 'event_id' => $message['id'], 'type' => mb_substr((string) ($message['type'] ?? ''), 0, 80), 'created_at' => now()]);
        $row = DB::table('gateway_events')->where('gateway', 'stripe')->where('event_id', $message['id']);

        // Handled before. What follows is safe to repeat anyway, since each payment has one key.
        if ($row->value('handled_at') === null) {
            $result = $context->runAsPlatform(fn () => $cards->hear($message));
            $row->update(['result' => $result, 'handled_at' => now()]);
        }

        return response()->json(['received' => true]);
    }
}
