<?php

namespace App\Modules\Messaging;

/**
 * What people are told, who and how, unless the company or the person decides otherwise. Texts are the
 * keys of the language files; words in braces are filled in, and each event has its own list of them.
 */
class EventCatalogue
{
    public const AUDIENCES = ['merchant' => 'Merchant', 'sender' => 'Sender without a merchant account', 'receiver' => 'Receiver', 'visitor' => 'Person without an account'];

    public const CHANNELS = ['inbox' => 'In the system', 'email' => 'Email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp', 'push' => 'Push'];

    private const SHIPMENT = ['name', 'number', 'reference', 'sender', 'receiver', 'city', 'amount', 'company', 'link'];

    private const MONEY = ['name', 'number', 'amount', 'date', 'company', 'link'];

    private const TICKET = ['name', 'number', 'subject', 'text', 'company', 'link'];

    /** @return array<string, array{label: string, fields: list<string>, to: array<string, array{on: list<string>, subject: string, body: string}>, permission?: string}> */
    public static function all(): array
    {
        $to = fn (array $on, string $subject, string $body) => compact('on', 'subject', 'body');
        $finance = fn (string $label, string $subject, string $body) => ['label' => $label, 'fields' => self::MONEY, 'permission' => 'portal.finance', 'to' => ['merchant' => $to(['inbox', 'email', 'push'], $subject, $body)]];

        $claim = fn (string $label, string $subject, string $body) => ['label' => $label, 'fields' => ['name', 'number', 'amount', 'text', 'company', 'link'], 'permission' => 'portal.support', 'to' => array_fill_keys(['merchant', 'sender'], $to(['inbox', 'email', 'push'], $subject, $body)) + ['visitor' => $to(['email'], $subject, $body)]];

        return [
            'booking.confirmed' => ['label' => 'Booking confirmation', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to(['inbox'], '{number} is booked', 'The shipment to {receiver} in {city} is booked.'),
                'sender' => $to(['inbox', 'email'], 'Your booking {number}', 'We have your booking for a parcel to {receiver} in {city}. Follow it here: {link}'),
            ]],
            'pickup.confirmed' => ['label' => 'Pickup confirmation', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to(['inbox'], '{number} is collected', 'We collected the parcel to {receiver} in {city}.'),
                'sender' => $to(['inbox', 'email', 'sms'], '{number} is collected', 'We collected your parcel to {receiver} in {city}. Follow it here: {link}'),
            ]],
            'shipment.dispatched' => ['label' => 'Shipment dispatched', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to([], '{number} is on its way', 'The parcel to {receiver} has left for {city}.'),
                'sender' => $to(['inbox'], '{number} is on its way', 'Your parcel to {receiver} has left for {city}. Follow it here: {link}'),
                'receiver' => $to([], 'A parcel for you is on its way', 'The parcel {number} from {sender} is on its way to you. Follow it here: {link}'),
            ]],
            'shipment.in_transit' => ['label' => 'In transit', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to([], '{number} is in transit', 'The parcel to {receiver} is on its way to {city}.'),
                'sender' => $to([], '{number} is in transit', 'Your parcel to {receiver} is on its way to {city}. Follow it here: {link}'),
                'receiver' => $to([], 'Your parcel {number} is in transit', 'The parcel from {sender} is on its way to you. Follow it here: {link}'),
            ]],
            'shipment.out_for_delivery' => ['label' => 'Out for delivery', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to([], '{number} is out for delivery', 'The parcel to {receiver} in {city} is with the rider.'),
                'receiver' => $to(['email', 'sms', 'whatsapp'], 'Your parcel {number} arrives today', '{company} brings your parcel {number} from {sender} today. To pay on delivery: {amount}. Follow it here: {link}'),
            ]],
            'shipment.late' => ['label' => 'Delivery later than planned', 'fields' => [...self::SHIPMENT, 'time'], 'to' => [
                'merchant' => $to(['inbox'], '{number} will be late', 'The rider reaches {receiver} in {city} at about {time}, later than planned.'),
                'receiver' => $to(['email', 'sms', 'whatsapp'], 'Your parcel {number} comes later', '{company} is sorry: your parcel {number} from {sender} arrives at about {time}, later than planned. Follow it here: {link}'),
            ]],
            'delivery.code' => ['label' => 'Delivery code', 'fields' => ['name', 'number', 'sender', 'company', 'code'], 'to' => [
                'receiver' => $to(['email', 'sms', 'whatsapp'], 'Delivery code for {number}', '{code} is the code for your parcel {number} from {company}. Give it to the rider only when you have the parcel in your hands. Nobody will ask you for it by phone or message.'),
            ]],
            'shipment.delivered' => ['label' => 'Delivered', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to(['inbox'], '{number} is delivered', 'The parcel to {receiver} in {city} is delivered.'),
                'sender' => $to(['inbox', 'email', 'sms'], '{number} is delivered', 'Your parcel to {receiver} in {city} is delivered. Details: {link}'),
                'receiver' => $to(['email'], 'Your parcel {number} is delivered', 'The parcel from {sender} is delivered. If you did not receive it, tell {company}. Details: {link}'),
            ]],
            'shipment.failed' => ['label' => 'Failed delivery', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to(['inbox', 'push'], '{number} could not be delivered', 'We could not hand over the parcel to {receiver} in {city}. We will try again or contact you.'),
                'sender' => $to(['inbox', 'email'], '{number} could not be delivered', 'We could not hand over your parcel to {receiver} in {city}. Details: {link}'),
                'receiver' => $to(['email', 'sms'], 'We could not deliver your parcel {number}', '{company} could not hand over your parcel {number} from {sender}. See what happens next: {link}'),
            ]],
            'return.started' => ['label' => 'Return initiated', 'fields' => self::SHIPMENT, 'to' => [
                'merchant' => $to(['inbox', 'email', 'push'], '{number} is coming back', 'The parcel to {receiver} in {city} is on its way back to you.'),
                'sender' => $to(['inbox', 'email'], '{number} is coming back', 'Your parcel to {receiver} in {city} is on its way back to you. Details: {link}'),
            ]],
            'ticket.received' => ['label' => 'Question received', 'fields' => self::TICKET, 'to' => [
                'visitor' => $to(['email'], 'We have your message {number}', 'Thank you for writing to {company}. We answer as soon as we can. Read the answer and write more here: {link}'),
            ]],
            'ticket.answered' => ['label' => 'Answer from support', 'fields' => self::TICKET, 'permission' => 'portal.support', 'to' => [
                'merchant' => $to(['inbox', 'email', 'push'], 'Answer to {number}: {subject}', '{text}'),
                'sender' => $to(['inbox', 'email'], 'Answer to {number}: {subject}', '{text}'),
                'visitor' => $to(['email'], 'Answer to {number}: {subject}', '{text}'),
            ]],
            'claim.approved' => $claim('Claim accepted', 'Your claim {number} is accepted', 'We accept your claim {number} with {amount} and will pay it soon.'),
            'claim.declined' => $claim('Claim declined', 'Your claim {number} is declined', 'We cannot accept your claim {number}. The reason: {text}'),
            'claim.paid' => $claim('Claim paid', 'Your claim {number} is paid', 'We paid {amount} for your claim {number}.'),
            'settlement.completed' => $finance('COD settlement completed', 'We paid out {amount}', 'Settlement {number} over {amount} was paid on {date}.'),
            'invoice.issued' => $finance('Invoice generated', 'Invoice {number}', 'Your invoice {number} over {amount} is ready.'),
            'payment.received' => $finance('Payment received', 'We received {amount}', 'Your payment {number} over {amount} arrived on {date}. Thank you.'),
        ];
    }

    /** @param  array<string, string|null>  $values */
    public static function fill(string $text, array $values): string
    {
        // Filled in one pass, so that a name containing "{code}" is not filled again.
        return preg_replace_callback('/\{([a-z]+)\}/', fn ($m) => array_key_exists($m[1], $values) ? (string) $values[$m[1]] : $m[0], $text) ?? $text;
    }

    /** @return list<string> placeholders in the order they first appear: the order of WhatsApp's {{1}}, {{2}} */
    public static function fields(string $text): array
    {
        preg_match_all('/\{([a-z]+)\}/', $text, $m);

        return array_values(array_unique($m[1]));
    }
}
