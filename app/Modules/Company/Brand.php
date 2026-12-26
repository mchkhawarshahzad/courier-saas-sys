<?php

namespace App\Modules\Company;

use App\Core\Settings\PlatformSettings;
use App\Core\Support\BrandColor;
use App\Modules\Billing\Entitlements;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;

/** Name, logo and colours for the current host. */
class Brand
{
    public const COLOR = '#0f4c5c';

    public const ACCENT = '#e4572e';

    private const LIGHT_SURFACE = '#ffffff';

    private const DARK_SURFACE = '#151f25';

    public function __construct(
        private readonly TenantContext $context,
        private readonly Entitlements $entitlements,
        private readonly PlatformSettings $settings,
    ) {}

    /** @return array{name: string, logo: ?string, css: string, whiteLabel: bool} */
    public function current(): array
    {
        $tenant = $this->context->tenant();
        $whiteLabel = $tenant !== null && $this->entitlements->allows($tenant, 'white_label');

        return [
            'name' => $tenant->name ?? $this->settings->get('platform_name'),
            'logo' => $tenant?->logo_file_id ? route('tenant.logo', ['v' => $tenant->logo_file_id]) : null,
            'css' => $this->css($whiteLabel ? $tenant : null),
            'whiteLabel' => $whiteLabel,
        ];
    }

    /** Values are validated hex colours, so the result is safe inside a style element. */
    private function css(?Tenant $tenant): string
    {
        $brand = BrandColor::isValid($tenant?->brand_color) ? $tenant->brand_color : self::COLOR;
        $accent = BrandColor::isValid($tenant?->accent_color) ? $tenant->accent_color : self::ACCENT;

        $vars = fn (string $surface) => implode('', [
            '--brand:'.$brand.';',
            '--brand-ink:'.BrandColor::ink($brand).';',
            '--brand-text:'.($text = BrandColor::readableOn($brand, $surface)).';',
            '--brand-text-rgb:'.BrandColor::rgb($text).';',
            '--accent:'.$accent.';',
        ]);

        return ':root{'.$vars(self::LIGHT_SURFACE).'}[data-bs-theme=dark]{'.$vars(self::DARK_SURFACE).'}';
    }
}
