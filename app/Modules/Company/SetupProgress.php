<?php

namespace App\Modules\Company;

use App\Tenancy\Models\Tenant;

/** First-run setup. A step is done when it is saved or deliberately skipped. */
class SetupProgress
{
    /** @return array<string, array{title: string, text: string, optional: bool}> */
    public static function steps(): array
    {
        return [
            'profile' => ['title' => __('Company profile'), 'text' => __('Contact details for documents and customers'), 'optional' => false],
            'regional' => ['title' => __('Regional settings'), 'text' => __('Currency, time zone and language'), 'optional' => false],
            'branding' => ['title' => __('Branding'), 'text' => __('Logo and colours'), 'optional' => true],
            'team' => ['title' => __('Team'), 'text' => __('Invite the people you work with'), 'optional' => true],
            'data' => ['title' => __('Your data'), 'text' => __('Bring merchants and customers over'), 'optional' => true],
            'sample' => ['title' => __('Try it'), 'text' => __('Book a sample shipment'), 'optional' => true],
        ];
    }

    public static function isDone(Tenant $tenant, string $step): bool
    {
        return isset($tenant->onboarding[$step]);
    }

    public static function next(Tenant $tenant): ?string
    {
        foreach (array_keys(self::steps()) as $step) {
            if (! self::isDone($tenant, $step)) {
                return $step;
            }
        }

        return null;
    }

    public static function complete(Tenant $tenant, string $step): void
    {
        $tenant->onboarding = [...($tenant->onboarding ?? []), $step => now()->toIso8601String()];

        if (self::next($tenant) === null) {
            $tenant->onboarded_at ??= now();
        }

        $tenant->save();
    }
}
