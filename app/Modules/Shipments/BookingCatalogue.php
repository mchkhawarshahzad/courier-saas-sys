<?php

namespace App\Modules\Shipments;

use App\Modules\Branches\Models\Branch;
use App\Modules\Branches\Models\BranchCoverage;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Pricing\BasicRate;
use App\Modules\Shipments\Models\ParcelCategory;
use App\Modules\Shipments\Models\ServiceType;
use App\Modules\Shipments\Models\ShippingSettings;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/** Everything a booking is checked against, read once and shared by all rows of an import chunk. */
class BookingCatalogue
{
    public readonly Tenant $tenant;

    public readonly ShippingSettings $settings;

    /** @var Collection<int, ServiceType> */
    public readonly Collection $services;

    /** @var Collection<int, ParcelCategory> */
    public readonly Collection $categories;

    /** @var Collection<int, Branch> */
    public readonly Collection $branches;

    /** @var Collection<int, BasicRate> */
    public readonly Collection $rates;

    /** @var Collection<string, Collection<int, BranchCoverage>> */
    private readonly Collection $coverage;

    /** @var array<string, Merchant|null> */
    private array $merchants = [];

    public function __construct(TenantContext $context)
    {
        $this->tenant = $context->tenantOrFail();
        $this->settings = ShippingSettings::current();
        $this->services = ServiceType::query()->where('is_active', true)->orderBy('transit_hours')->get();
        $this->categories = ParcelCategory::query()->where('is_active', true)->orderBy('id')->get();
        $this->branches = Branch::query()->where('is_active', true)->orderBy('name')->get();
        $this->rates = BasicRate::query()->where('currency', $this->tenant->currency)->get();
        $this->coverage = BranchCoverage::query()->get()->toBase()->groupBy(fn (BranchCoverage $c) => $this->place($c->country, $c->city));
    }

    public function merchant(string $ulid): ?Merchant
    {
        return $this->merchants[$ulid] ??= Merchant::query()->where('ulid', $ulid)->first();
    }

    /** The branch that delivers to this address: the longest matching postcode start wins, then a rule for the whole city. */
    public function branchFor(string $country, string $city, ?string $postalCode): ?Branch
    {
        return $this->covering('delivery', $country, $city, $postalCode);
    }

    /** The branch that collects from this address. */
    public function collectorFor(string $country, string $city, ?string $postalCode): ?Branch
    {
        return $this->covering('pickup', $country, $city, $postalCode);
    }

    /** Visitors, customers and merchants can book while the company's subscription runs. */
    public function acceptsOnline(): bool
    {
        return (bool) $this->tenant->subscription()->first()?->status->givesAccess();
    }

    private function covering(string $what, string $country, string $city, ?string $postalCode): ?Branch
    {
        $code = $this->code((string) $postalCode);
        $match = $this->coverage->get($this->place($country, $city), collect())
            ->filter(fn (BranchCoverage $c) => $c->getAttribute($what) && $this->branches->contains('id', $c->branch_id)
                && ($c->postal_prefix === null || str_starts_with($code, $this->code($c->postal_prefix))))
            ->sortByDesc(fn (BranchCoverage $c) => strlen((string) $c->postal_prefix))->first();

        return $match ? $this->branches->firstWhere('id', $match->branch_id) : null;
    }

    private function place(string $country, string $city): string
    {
        return $country.'|'.mb_strtolower(trim($city));
    }

    private function code(string $postal): string
    {
        return strtoupper(str_replace([' ', '-'], '', $postal));
    }
}
