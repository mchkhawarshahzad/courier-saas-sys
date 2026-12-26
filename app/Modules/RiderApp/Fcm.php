<?php

namespace App\Modules\RiderApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Firebase Cloud Messaging, HTTP v1, for Android and iOS. Needs the service account
 * file of the Firebase project (FCM_CREDENTIALS); without it nothing is sent.
 */
class Fcm
{
    /** @var array{project_id: string, client_email: string, private_key: string}|null */
    private ?array $account = null;

    public function isSetUp(): bool
    {
        return filled(config('services.fcm.credentials'));
    }

    /**
     * @param  array<string, string>  $data
     * @return bool false when the phone no longer has this address
     */
    public function send(string $to, string $title, string $body, array $data = []): bool
    {
        $response = Http::withToken($this->token())->timeout(15)->post("https://fcm.googleapis.com/v1/projects/{$this->account()['project_id']}/messages:send", ['message' => [
            'token' => $to, 'notification' => ['title' => $title, 'body' => $body], 'data' => $data,
            'android' => ['priority' => 'high', 'collapse_key' => 'work', 'notification' => ['channel_id' => 'work', 'tag' => 'work']],
            'apns' => ['headers' => ['apns-collapse-id' => 'work'], 'payload' => ['aps' => ['sound' => 'default']]],
        ]]);

        if ($response->status() === 404 || in_array('UNREGISTERED', array_column((array) $response->json('error.details'), 'errorCode'), true)) {
            return false;
        }

        if ($response->status() === 401) {
            Cache::forget('fcm:token');
        }

        $response->throw();

        return true;
    }

    /** A signed statement of who we are, exchanged for an access token that lasts an hour. */
    private function token(): string
    {
        return Cache::remember('fcm:token', now()->addMinutes(50), function () {
            $account = $this->account();
            $encode = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $claim = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$encode((string) json_encode([
                'iss' => $account['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => now()->timestamp, 'exp' => now()->addHour()->timestamp,
            ]));

            if (! openssl_sign($claim, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('The private key in FCM_CREDENTIALS cannot be used.');
            }

            return (string) Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $claim.'.'.$encode($signature)])->throw()->json('access_token');
        });
    }

    /** @return array{project_id: string, client_email: string, private_key: string} */
    private function account(): array
    {
        if ($this->account === null) {
            $path = (string) config('services.fcm.credentials');
            $account = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

            if (! isset($account['project_id'], $account['client_email'], $account['private_key'])) {
                throw new RuntimeException('FCM_CREDENTIALS does not name a service account file.');
            }

            $this->account = $account;
        }

        return $this->account;
    }
}
