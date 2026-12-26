<?php

/**
 * A small client for the courier API. One file, PHP 7.4 or newer with the curl extension, no packages.
 *
 *     require 'courier.php';
 *     $courier = new Courier('https://COMPANY/api/v1', 'ck_...');
 *     $shipment = $courier->post('/shipments', [...], ['Idempotency-Key' => 'order-1001'])['data'];
 *     file_put_contents('label.pdf', $courier->get("/shipments/{$shipment['number']}/label", [], 'application/pdf'));
 *
 * Requests that change something get an Idempotency-Key if you give none, and keep it when they are repeated, so nothing
 * is booked twice. Give your own (such as the order number) to be safe also when your program itself starts again.
 */
class CourierError extends RuntimeException
{
    /** @var int HTTP status, 0 when no answer came */
    public $status;

    /** @var string|null such as "invalid"; made for programs */
    public $errorCode;

    /** @var array<string, string[]> what is wrong, by field */
    public $errors;

    /** @var string|null tell it to support */
    public $requestId;

    public function __construct(string $message, int $status = 0, array $body = [])
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->errorCode = $body['code'] ?? null;
        $this->errors = $body['errors'] ?? [];
        $this->requestId = $body['request_id'] ?? null;
    }
}

class Courier
{
    private $base;

    private $key;

    private $tries;

    public function __construct(string $base, string $key, int $tries = 4)
    {
        $this->base = rtrim($base, '/');
        $this->key = $key;
        $this->tries = $tries;
    }

    /** @return array|string an array for JSON, the bytes for a file */
    public function get(string $path, array $query = [], string $accept = 'application/json')
    {
        return $this->request('GET', $path.($query ? '?'.http_build_query($query) : ''), null, ['Accept' => $accept]);
    }

    /** @return array */
    public function post(string $path, array $body = [], array $headers = [])
    {
        return $this->request('POST', $path, $body, $headers);
    }

    /** @return array */
    public function delete(string $path)
    {
        return $this->request('DELETE', $path);
    }

    /** All rows of a list, page by page. */
    public function each(string $path, array $query = []): Generator
    {
        do {
            $page = $this->get($path, $query);
            yield from $page['data'];
            $query['cursor'] = $page['next_cursor'] ?? null;
        } while ($query['cursor'] !== null);
    }

    /** @return array|string */
    public function request(string $method, string $path, ?array $body = null, array $headers = [])
    {
        $headers += ['Accept' => 'application/json'];

        if ($method === 'POST') {
            $headers += ['Idempotency-Key' => bin2hex(random_bytes(16))];
        }

        for ($try = 1; ; $try++) {
            $answer = [];
            $curl = curl_init($this->base.$path);
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => array_merge(["Authorization: Bearer {$this->key}", 'Content-Type: application/json'], array_map(function ($name, $value) {
                    return "{$name}: {$value}";
                }, array_keys($headers), $headers)),
                CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$answer) {
                    $parts = explode(':', $line, 2);
                    isset($parts[1]) && $answer[strtolower($parts[0])] = trim($parts[1]);

                    return strlen($line);
                },
            ]);

            if ($body !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body ?: new stdClass, JSON_THROW_ON_ERROR));
            }

            $text = curl_exec($curl);
            $status = $text === false ? 0 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $problem = curl_error($curl);

            if ($status >= 200 && $status < 300) {
                return strpos($answer['content-type'] ?? '', 'application/json') === 0 ? json_decode($text, true, 64, JSON_THROW_ON_ERROR) : $text;
            }

            $json = $status ? json_decode($text, true) : null;
            $json = is_array($json) ? $json : [];
            $busy = $status === 0 || $status === 429 || $status >= 500 || ($json['code'] ?? '') === 'still_running';
            $wait = (int) ($answer['retry-after'] ?? 2 ** ($try - 1));

            // A long wait, such as for the next month, is for you to decide.
            if (! $busy || $try >= $this->tries || $wait > 90) {
                throw new CourierError($json['message'] ?? ($problem ?: "HTTP {$status}"), $status, $json);
            }

            usleep($wait * 1000000 + random_int(0, 250000));
        }
    }

    /**
     * Checks a webhook and gives its event, or throws. $body is the text exactly as it arrived: file_get_contents('php://input').
     * $header is $_SERVER['HTTP_X_COURIER_SIGNATURE'].
     */
    public static function event(string $body, string $header, string $secret, int $tolerance = 300): array
    {
        if (! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) || ! hash_equals(hash_hmac('sha256', "{$m[1]}.{$body}", $secret), $m[2])) {
            throw new CourierError('The signature is wrong');
        }

        if (abs(time() - (int) $m[1]) > $tolerance) {
            throw new CourierError('The event is too old');
        }

        return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    }
}
