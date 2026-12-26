<?php

namespace App\Modules\Dispatch;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Dispatch\Models\DeliveryCode;
use App\Modules\Messaging\MessageWriter;
use App\Modules\Shipments\Models\Shipment;

/** The six-digit code a receiver tells the rider. Only a keyed hash is stored. */
class DeliveryCodes
{
    public const TRIES = 5;

    public function __construct(private readonly MessageWriter $writer) {}

    /** Sends a new code to the receiver. Returns false when no message can reach them. */
    public function send(Shipment $shipment): bool
    {
        $code = $this->newCode();

        // A code that nobody receives must not replace one that somebody has.
        if (! $this->writer->code($shipment, $code)) {
            return false;
        }

        $this->keep($shipment, $code, $shipment->receiver_email ?? $shipment->receiver_phone);

        return true;
    }

    /** A new code for staff to read out by phone. Replaces the one before. */
    public function issue(Shipment $shipment, ?string $sentTo = null): string
    {
        $this->keep($shipment, $code = $this->newCode(), $sentTo);

        return $code;
    }

    private function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function keep(Shipment $shipment, string $code, ?string $sentTo): void
    {
        DeliveryCode::query()->updateOrCreate(['shipment_id' => $shipment->id], ['code_hash' => $this->hash($shipment, $code), 'sent_to' => $sentTo, 'tries' => 0, 'expires_at' => now()->addDay()]);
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
