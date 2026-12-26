<?php

namespace App\Modules\Shops;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Http\PublicAddress;
use App\Modules\Billing\Entitlements;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shops\Models\Integration;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Adding, changing and removing shops. */
class Shops
{
    public const PER_MERCHANT = 20;

    public function __construct(private readonly AuditLogger $audit, private readonly Entitlements $entitlements, private readonly TenantContext $context) {}

    public function allowed(): bool
    {
        return $this->entitlements->allows($this->context->tenantOrFail(), 'ecommerce');
    }

    /**
     * @param  array<string, string>  $credentials
     * @param  array<string, mixed>  $settings
     */
    public function add(User $actor, Merchant $merchant, string $provider, string $name, ?string $url, array $credentials, array $settings): Integration
    {
        if (! $this->allowed()) {
            throw new DomainRuleViolation(__('The plan of this company does not include connections to shops.'));
        }

        $url = $this->address($provider, $url);

        // The extension has no keys to give us, so we make the secret both sides sign with.
        if ($provider === 'opencart') {
            $credentials['secret'] = 'oc_'.Str::random(40);
        }

        return DB::transaction(function () use ($actor, $merchant, $provider, $name, $url, $credentials, $settings) {
            Merchant::query()->whereKey($merchant->id)->lockForUpdate()->firstOrFail();
            $mine = Integration::query()->where('merchant_id', $merchant->id)->whereNull('removed_at');

            if ((clone $mine)->count() >= self::PER_MERCHANT) {
                throw new DomainRuleViolation(__('You have :count shops. Remove one you no longer need.', ['count' => self::PER_MERCHANT]));
            }

            // Two connections to one shop would book everything twice.
            if ((clone $mine)->where('provider', $provider)->when($provider === 'custom', fn ($q) => $q->where('name', $name), fn ($q) => $q->where('store_url', $url))->exists()) {
                throw new DomainRuleViolation(__('This shop is already in your list.'));
            }

            $user = User::create(['type' => UserType::Merchant, 'is_service' => true, 'merchant_id' => $merchant->id, 'name' => ShopCatalogue::ALL[$provider]::LABEL.': '.$name, 'email' => 'shop-'.Str::lower((string) Str::ulid()).'@service.invalid', 'locale' => 'en']);
            $shop = Integration::create(['merchant_id' => $merchant->id, 'user_id' => $user->id, 'provider' => $provider, 'name' => $name, 'store_url' => $url, 'credentials' => $credentials, 'settings' => $settings, 'is_active' => $provider === 'custom', 'created_by' => $actor->id]);
            $this->audit->record('shop.added', "Added the shop {$name}", $shop);

            return $shop;
        }, attempts: 3);
    }

    /** @throws DomainRuleViolation when the shop does not answer as it should; it stays off then */
    public function verify(Integration $shop): string
    {
        try {
            $name = $shop->adapter()->check($shop);
            $shop->save();
            $shop->adapter()->connect($shop);
        } catch (ShopError $e) {
            $shop->update(['is_active' => false, 'error' => mb_substr($e->getMessage(), 0, 500), 'failing_since' => $shop->failing_since ?? now()]);
            throw new DomainRuleViolation(__('It does not work yet: :reason', ['reason' => $e->getMessage()]));
        }

        $shop->update(['is_active' => true, 'error' => null, 'failing_since' => null]);

        return $name;
    }

    /**
     * @param  array<string, ?string>  $credentials  empty secrets keep what is there
     * @param  array<string, mixed>  $settings
     */
    public function change(Integration $shop, string $name, ?string $url, array $credentials, array $settings): void
    {
        $url = $this->address($shop->provider, $url);
        $fields = $shop->adapter()::FIELDS;
        $moved = $url !== $shop->store_url;

        // A secret must not follow to another address.
        if ($moved && array_filter($fields, fn ($f, $k) => $f[1] && blank($credentials[$k] ?? null), ARRAY_FILTER_USE_BOTH) !== []) {
            throw new DomainRuleViolation(__('Enter the secrets again, because the address has changed.'));
        }

        $kept = $moved ? array_diff_key($shop->credentials, ['hooks' => 1, 'hook_secret' => 1]) : $shop->credentials;
        $shop->update(['name' => $name, 'store_url' => $url, 'credentials' => [...$kept, ...array_filter($credentials, filled(...))], 'settings' => [...$shop->settings, ...$settings]]);
        $this->audit->record('shop.updated', "Changed the shop {$name}", $shop);
    }

    public function pause(Integration $shop, bool $active): void
    {
        $shop->update(['is_active' => $active]);
        $this->audit->record('shop.updated', ($active ? 'Continued' : 'Paused')." the shop {$shop->name}", $shop);
    }

    /** Orders and shipments stay; the credentials go. */
    public function remove(Integration $shop): void
    {
        try {
            $shop->adapter()->disconnect($shop);
        } catch (ShopError) {
            // The shop may be gone. Its webhooks reach nothing any more.
        }

        DB::transaction(function () use ($shop) {
            $shop->update(['removed_at' => now(), 'is_active' => false, 'credentials' => []]);
            User::query()->whereKey($shop->user_id)->update(['is_active' => false]);
            $this->audit->record('shop.removed', "Removed the shop {$shop->name}", $shop);
        });
    }

    private function address(string $provider, ?string $url): ?string
    {
        if (! ShopCatalogue::ALL[$provider]::HAS_URL) {
            return null;
        }

        $url = rtrim(trim((string) $url), '/');
        PublicAddress::check($url);

        return Str::lower(Str::before($url, parse_url($url, PHP_URL_PATH) ?: '#none')).(parse_url($url, PHP_URL_PATH) ?: '');
    }
}
