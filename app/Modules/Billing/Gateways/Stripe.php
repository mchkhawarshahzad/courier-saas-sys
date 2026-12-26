<?php

namespace App\Modules\Billing\Gateways;

use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Billing\Models\PaymentGateway;
use Brick\Math\BigDecimal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The parts of Stripe's API that we use. Card numbers never pass through this server: they are typed in on
 * Stripe's own page. https://docs.stripe.com/api
 */
class Stripe
{
    /** Not yet tried with a real account. Remove this only after its test mode has paid, saved a card, charged it and refunded. */
    public const UNTRIED = true;

    /** The version our requests and the reading of answers were checked with. */
    private const VERSION = '2026-09-30.endive';

    /** Without decimals. Currencies with three decimals, and UGX, have rules of their own at Stripe and are paid by bank. */
    private const WHOLE = ['JPY', 'VND'];

    private const NOT_HERE = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND', 'UGX', 'ISK', 'HUF', 'TWD'];

    /** Seconds that a signed message stays valid. */
    private const TOLERANCE = 300;

    public static function account(): ?PaymentGateway
    {
        return PaymentGateway::query()->where('gateway', 'stripe')->first();
    }

    public static function isOpen(string $currency): bool
    {
        return ! in_array($currency, self::NOT_HERE, true) && self::account()?->is_active;
    }

    /** @return array{name: string, test: bool} */
    public function check(PaymentGateway $gateway): array
    {
        $account = $this->ask('get', '/v1/account', [], null, $gateway);

        return ['name' => (string) (data_get($account, 'business_profile.name') ?? data_get($account, 'settings.dashboard.display_name') ?? data_get($account, 'id')), 'test' => str_contains($gateway->credentials['secret_key'], '_test_')];
    }

    /** @return array<string, mixed> */
    public function customer(string $name, string $email, string $company): array
    {
        return $this->ask('post', '/v1/customers', ['name' => $name, 'email' => $email, 'metadata' => ['company' => $company]], "customer-{$company}");
    }

    /**
     * A page of Stripe on which one invoice is paid.
     *
     * @return array<string, mixed>
     */
    public function checkout(string $customer, Money $amount, string $title, string $invoice, bool $keepCard, string $success, string $cancel): array
    {
        return $this->ask('post', '/v1/checkout/sessions', [
            'mode' => 'payment', 'customer' => $customer, 'client_reference_id' => $invoice, 'success_url' => $success, 'cancel_url' => $cancel, 'expires_at' => now()->addHour()->timestamp,
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($amount->currency), 'unit_amount' => self::units($amount), 'product_data' => ['name' => $title]]]],
            'payment_intent_data' => ['description' => $title, 'metadata' => ['invoice' => $invoice], ...($keepCard ? ['setup_future_usage' => 'off_session'] : [])],
        ]);
    }

    /** @return array<string, mixed> */
    public function session(string $id): array
    {
        return $this->ask('get', '/v1/checkout/sessions/'.rawurlencode($id));
    }

    /** @return array<string, mixed> with the card in it */
    public function intent(string $id): array
    {
        return $this->ask('get', '/v1/payment_intents/'.rawurlencode($id), ['expand' => ['payment_method']]);
    }

    /** @return array<string, mixed>|null the payment that belongs to this attempt, if Stripe knows one */
    public function intentOf(string $customer, string $attempt): ?array
    {
        return collect((array) ($this->ask('get', '/v1/payment_intents', ['customer' => $customer, 'limit' => 100])['data'] ?? []))->first(fn ($i) => data_get($i, 'metadata.attempt') === $attempt);
    }

    /** @return array<string, mixed> */
    public function charge(string $customer, string $card, Money $amount, string $title, string $invoice, string $attempt): array
    {
        return $this->ask('post', '/v1/payment_intents', [
            'amount' => self::units($amount), 'currency' => strtolower($amount->currency), 'customer' => $customer, 'payment_method' => $card, 'off_session' => 'true', 'confirm' => 'true',
            'description' => $title, 'metadata' => ['invoice' => $invoice, 'attempt' => $attempt],
        ], "attempt-{$attempt}");
    }

    /** @return array<string, mixed> */
    public function refund(string $intent, Money $amount, string $refund): array
    {
        return $this->ask('post', '/v1/refunds', ['payment_intent' => $intent, 'amount' => self::units($amount), 'metadata' => ['refund' => $refund]], "refund-{$refund}");
    }

    /** @return array<string, mixed> */
    public function refunded(string $id): array
    {
        return $this->ask('get', '/v1/refunds/'.rawurlencode($id));
    }

    /** @return array<string, mixed>|null what Stripe made of this refund of ours, if it got the question */
    public function refundOf(string $intent, string $refund): ?array
    {
        return collect((array) ($this->ask('get', '/v1/refunds', ['payment_intent' => $intent, 'limit' => 100])['data'] ?? []))->first(fn ($r) => data_get($r, 'metadata.refund') === $refund);
    }

    public function forget(string $card): void
    {
        $this->ask('post', '/v1/payment_methods/'.rawurlencode($card).'/detach');
    }

    /** @return array<string, mixed>|null the message, if Stripe signed it a short time ago */
    public static function message(string $body, string $header, string $secret): ?array
    {
        $parts = array_map(fn (string $p) => array_pad(explode('=', trim($p), 2), 2, ''), explode(',', $header));
        $time = collect($parts)->first(fn (array $p) => $p[0] === 't')[1] ?? '';

        if ($secret === '' || ! ctype_digit($time) || abs(now()->timestamp - (int) $time) > self::TOLERANCE) {
            return null;
        }

        $expected = hash_hmac('sha256', "{$time}.{$body}", $secret);
        $signed = collect($parts)->contains(fn (array $p) => $p[0] === 'v1' && hash_equals($expected, $p[1]));
        $message = $signed ? json_decode($body, true) : null;

        return is_array($message) ? $message : null;
    }

    public static function units(Money $amount): int
    {
        $digits = in_array($amount->currency, self::WHOLE, true) ? 0 : 2;

        return BigDecimal::of($amount->rounded()->amount())->withPointMovedRight($digits)->toScale(0)->toInt();
    }

    public static function money(int $units, string $currency): Money
    {
        $currency = strtoupper($currency);

        return Money::of(BigDecimal::ofUnscaledValue($units, in_array($currency, self::WHOLE, true) ? 0 : 2), $currency);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ask(string $method, string $path, array $data = [], ?string $key = null, ?PaymentGateway $gateway = null): array
    {
        $gateway ??= self::account() ?? throw new DomainRuleViolation('Card payments are not set up.');

        try {
            $answer = Http::baseUrl((string) config('services.stripe.url'))->withToken($gateway->credentials['secret_key'])->asForm()->acceptJson()->timeout(30)->connectTimeout(8)
                ->withOptions(['allow_redirects' => false])->withHeaders(['Stripe-Version' => self::VERSION, ...($key ? ['Idempotency-Key' => $key] : [])])->{$method}($path, $data);
        } catch (ConnectionException) {
            throw new Unreachable('Stripe did not answer.');
        }

        if ($answer->successful() && is_array($answer->json())) {
            return $answer->json();
        }

        $words = (string) ($answer->json('error.message') ?? "Stripe answered with {$answer->status()}.");

        // 409 and 429 mean later; from 500 on, nobody knows what happened.
        if ($answer->status() >= 500 || in_array($answer->status(), [409, 429], true) || $answer->successful()) {
            throw new Unreachable($words);
        }

        throw new Declined($answer->status() === 401 ? 'Stripe does not accept the secret key.' : $words);
    }
}
