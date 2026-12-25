<?php

namespace App\Core\Settings;

use Illuminate\Support\Facades\Cache;

/** Platform-wide settings edited by super admins. Not tenant data. */
class PlatformSettings
{
    private const CACHE_KEY = 'platform:settings';

    /** @var array<string, mixed>|null read once per request or job */
    private ?array $loaded = null;

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        return [
            'platform_name' => config('platform.name'),
            'support_email' => config('mail.from.address'),
            'signups_open' => true,
            'auto_approve_signups' => false,
            'default_grace_days' => 7,
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->loaded ??= $this->load();
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        $stored = Cache::rememberForever(
            self::CACHE_KEY,
            fn () => PlatformSetting::query()->pluck('value', 'key')->all(),
        );

        return array_merge($this->defaults(), array_intersect_key($stored, $this->defaults()));
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /** @param  array<string, mixed>  $values */
    public function update(array $values): void
    {
        foreach (array_intersect_key($values, $this->defaults()) as $key => $value) {
            PlatformSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }

        Cache::forget(self::CACHE_KEY);
        $this->loaded = null;
    }
}
