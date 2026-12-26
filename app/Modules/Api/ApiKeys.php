<?php

namespace App\Modules\Api;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Api\Models\ApiKey;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Keys of merchants. Each has a service account, so that history shows which program did something. */
class ApiKeys
{
    public const PER_MERCHANT = 20;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $scopes
     * @return array{0: ApiKey, 1: string} the key and its secret text, which is shown this once
     */
    public function create(User $actor, Merchant $merchant, string $name, array $scopes, ?Carbon $expires = null): array
    {
        $scopes = array_values(array_intersect(array_keys(ApiKey::SCOPES), $scopes));

        if ($scopes === []) {
            throw new DomainRuleViolation(__('Choose at least one thing the key may do.'));
        }

        return DB::transaction(function () use ($actor, $merchant, $name, $scopes, $expires) {
            Merchant::query()->whereKey($merchant->id)->lockForUpdate()->firstOrFail();

            if (ApiKey::query()->usable()->where('merchant_id', $merchant->id)->count() >= self::PER_MERCHANT) {
                throw new DomainRuleViolation(__('You have :count keys. Revoke one you no longer need.', ['count' => self::PER_MERCHANT]));
            }

            $token = 'ck_'.Str::random(48);
            $user = User::create([
                'type' => UserType::Merchant, 'is_service' => true, 'merchant_id' => $merchant->id, 'name' => 'API: '.$name, 'email' => 'key-'.Str::lower((string) Str::ulid()).'@service.invalid', 'locale' => 'en',
            ]);
            $key = ApiKey::create([
                'merchant_id' => $merchant->id, 'user_id' => $user->id, 'name' => $name, 'prefix' => substr($token, 0, 9), 'key_hash' => $this->hash($token),
                'scopes' => $scopes, 'expires_at' => $expires, 'created_by' => $actor->id,
            ]);
            $this->audit->record('api_key.created', "Created the API key {$name} for {$merchant->business_name}", $key, [], ['scopes' => $scopes]);

            return [$key, $token];
        }, attempts: 3);
    }

    public function revoke(ApiKey $key): void
    {
        DB::transaction(function () use ($key) {
            if (ApiKey::query()->whereKey($key->id)->whereNull('revoked_at')->update(['revoked_at' => now()]) === 1) {
                User::query()->whereKey($key->user_id)->update(['is_active' => false]);
                $this->audit->record('api_key.revoked', "Revoked the API key {$key->name}", $key);
            }
        });
    }

    public function find(string $token): ?ApiKey
    {
        return $token === '' ? null : ApiKey::query()->usable()->with('user', 'merchant')->where('key_hash', $this->hash($token))->first();
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
