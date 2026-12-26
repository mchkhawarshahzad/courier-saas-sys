<?php

namespace App\Modules\Onboarding\Rules;

use App\Tenancy\Models\Tenant;
use App\Tenancy\Models\TenantDomain;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AvailableSlug implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^[a-z0-9](?:[a-z0-9-]{1,38})[a-z0-9]$/', $value) || str_contains($value, '--')) {
            $fail('Use 3 to 40 lowercase letters, numbers and single hyphens. Start and end with a letter or number.');

            return;
        }

        $reserved = [...config('platform.reserved_slugs'), config('platform.admin_subdomain')];
        $taken = in_array($value, $reserved, true)
            || Tenant::query()->where('slug', $value)->exists()
            || TenantDomain::query()->where('host', $value.'.'.config('platform.central_domain'))->exists();

        if ($taken) {
            $fail('This address is taken. Try another.');
        }
    }
}
