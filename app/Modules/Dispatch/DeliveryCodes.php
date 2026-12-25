<?php

namespace App\Modules\Dispatch;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Dispatch\Models\DeliveryCode;
use App\Modules\Dispatch\Notifications\DeliveryCodeMail;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification;

/** The six-digit code a receiver tells the rider. Only a keyed hash is stored. */
class DeliveryCodes
{
    public const TRIES = 5;

    public function __construct(private readonly TenantContext $context) {}

    /** Sends a new code to the receiver. Returns false when there is no address to send it to. */
    public function send(Shipment $shipment): bool
    {
        if (! $shipment->receiver_email) {
            return false;
        }

        $code = $this->issue($shipment, $shipment->receiver_email);
        Notification::route('mail', $shipment->receiver_email)->notify(new DeliveryCodeMail($code, $shipment->tracking_no, $shipment->receiver_name, $this->context->tenantOrFail()->name));

        return true;
    }

    /** A new code for staff to read out by phone. Replaces the one before. */
    public function issue(Shipment $shipment, ?string $sentTo = null): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DeliveryCode::query()->updateOrCreate(['shipment_id' => $shipment->id], ['code_hash' => $this->hash($shipment, $code), 'sent_to' => $sentTo, 'tries' => 0, 'expires_at' => now()->addDay()]);

        return $code;
    }

    /** Counts the try first, in one statement, so parallel guesses cannot pass the limit. Call it outside the delivery's own transaction. */
    public function verify(Shipment $shipment, string $code): void
    {
        $counted = DeliveryCode::query()->where('shipment_id', $shipment->id)->where('expires_at', '>', now())->where('tries', '<', self::TRIES)->increment('tries');

        if ($counted === 0) {
            throw new DomainRuleViolation(__('There is no valid code. Ask your branch for a new one.'));
        }

        $row = DeliveryCode::query()->where('shipment_id', $shipment->id)->firstOrFail();

        if (! hash_equals($row->code_hash, $this->hash($shipment, preg_replace('/\D/', '', $code) ?? ''))) {
            throw new DomainRuleViolation(__('This code is not right. Tries left: :count.', ['count' => max(0, self::TRIES - $row->tries)]));
        }
    }

    private function hash(Shipment $shipment, string $code): string
    {
        return hash_hmac('sha256', "{$shipment->ulid}:{$code}", (string) config('app.key'));
    }
}
