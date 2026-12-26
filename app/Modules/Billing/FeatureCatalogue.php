<?php

namespace App\Modules\Billing;

/**
 * Everything a plan can limit or switch on. The amounts live in the database;
 * this list exists in code because code enforces it. "phase" names the roadmap
 * phase that starts enforcing the limit, and null means it is enforced now.
 */
class FeatureCatalogue
{
    /** @return array<string, array{label: string, type: 'limit'|'switch', unit: string|null, phase: int|null}> */
    public static function all(): array
    {
        return [
            'staff_users' => ['label' => 'Staff accounts', 'type' => 'limit', 'unit' => null, 'phase' => null],
            'storage_mb' => ['label' => 'File storage', 'type' => 'limit', 'unit' => 'MB', 'phase' => null],
            'white_label' => ['label' => 'White-label branding', 'type' => 'switch', 'unit' => null, 'phase' => null],
            'monthly_shipments' => ['label' => 'Shipments per month', 'type' => 'limit', 'unit' => null, 'phase' => null],
            'branches' => ['label' => 'Branches', 'type' => 'limit', 'unit' => null, 'phase' => null],
            'merchants' => ['label' => 'Merchant accounts', 'type' => 'limit', 'unit' => null, 'phase' => null],
            'custom_domains' => ['label' => 'Custom domains', 'type' => 'limit', 'unit' => null, 'phase' => null],
            'riders' => ['label' => 'Riders', 'type' => 'limit', 'unit' => null, 'phase' => null],
            'mobile_app' => ['label' => 'Rider mobile app', 'type' => 'switch', 'unit' => null, 'phase' => null],
            'api_requests' => ['label' => 'API requests per month', 'type' => 'limit', 'unit' => null, 'phase' => null],
            'ecommerce' => ['label' => 'E-commerce integrations', 'type' => 'switch', 'unit' => null, 'phase' => null],
            'international' => ['label' => 'International shipping', 'type' => 'switch', 'unit' => null, 'phase' => null],
            'advanced_reports' => ['label' => 'Advanced reports', 'type' => 'switch', 'unit' => null, 'phase' => null],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function isSwitch(string $key): bool
    {
        return self::all()[$key]['type'] === 'switch';
    }

    public static function describe(string $key, ?int $value): string
    {
        $feature = self::all()[$key];

        if ($feature['type'] === 'switch') {
            return $value === 0 ? 'No' : 'Yes';
        }

        if ($value === null) {
            return 'Unlimited';
        }

        return $key === 'storage_mb' && $value >= 1024 && $value % 1024 === 0
            ? number_format($value / 1024).' GB'
            : number_format($value).($feature['unit'] ? ' '.$feature['unit'] : '');
    }
}
