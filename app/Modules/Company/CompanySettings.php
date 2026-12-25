<?php

namespace App\Modules\Company;

use App\Core\Audit\AuditLogger;
use App\Core\Support\Regions;
use App\Modules\Billing\Entitlements;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** The company's own profile, regional settings and brand. Used by Settings and by first-run setup. */
class CompanySettings
{
    public function __construct(private readonly TenantStorage $storage, private readonly AuditLogger $audit, private readonly Entitlements $entitlements) {}

    /** @return array<string, mixed> validation rules for one section */
    public static function rules(string $section): array
    {
        return match ($section) {
            'profile' => [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email:rfc', 'max:191'],
                'phone' => ['required', 'string', 'max:40', 'regex:/^[0-9+() .-]{6,}$/'],
                'address' => ['required', 'string', 'max:255'],
                'city' => ['required', 'string', 'max:120'],
                'country' => ['required', Rule::in(array_keys(Regions::countries()))],
            ],
            'regional' => [
                'currency' => ['required', Rule::in(config('platform.currencies'))],
                'timezone' => ['required', Rule::in(Regions::timezones())],
                'locale' => ['required', Rule::in(array_keys(config('platform.locales')))],
            ],
            'branding' => [
                'brand_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
                'remove_logo' => ['boolean'],
            ],
            default => throw new InvalidArgumentException("Unknown settings section [{$section}]."),
        };
    }

    /** @param  array<string, mixed>  $data  validated against rules() */
    public function update(Tenant $tenant, string $section, array $data): void
    {
        DB::transaction(function () use ($tenant, $section, $data) {
            $oldLogo = null;

            if ($section === 'branding') {
                /** @var UploadedFile|null $upload */
                $upload = $data['logo'] ?? null;

                if ($upload || ($data['remove_logo'] ?? false)) {
                    $oldLogo = $tenant->logo_file_id ? StoredFile::query()->find($tenant->logo_file_id) : null;
                    $tenant->logo_file_id = $upload ? $this->storage->store($upload, 'logo')->id : null;
                }

                $data = $this->entitlements->allows($tenant, 'white_label')
                    ? array_intersect_key($data, ['brand_color' => 1, 'accent_color' => 1])
                    : [];
            }

            // The ledger is kept in this currency, so it is fixed once something is posted.
            if ($section === 'regional' && $data['currency'] !== $tenant->currency && DB::table('ledger_heads')->where('tenant_id', $tenant->id)->lockForUpdate()->value('last_number') > 0) {
                throw ValidationException::withMessages(['currency' => __('Your accounts are kept in :currency. It can no longer change, but prices and invoices can use other currencies.', ['currency' => $tenant->currency])]);
            }

            $tenant->fill($data)->save();
            $this->audit->recordChanges("settings.{$section}_updated", "Updated {$section} settings", $tenant);

            if ($oldLogo) {
                $this->storage->delete($oldLogo);
            }
        });
    }
}
