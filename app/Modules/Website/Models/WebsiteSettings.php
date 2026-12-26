<?php

namespace App\Modules\Website\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row for each company.
 *
 * @property list<string> $locales
 * @property array<string, ?string> $contact
 * @property array<string, ?string> $social
 * @property array<string, array<string, ?string>> $texts by language
 * @property array<string, bool> $switches
 */
class WebsiteSettings extends Model
{
    use BelongsToTenant;

    public const CONTACT = ['phone', 'email', 'whatsapp', 'address', 'hours'];

    public const SOCIAL = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'x' => 'X', 'youtube' => 'YouTube', 'tiktok' => 'TikTok'];

    /** What the website offers: key => [label, explanation]. */
    public const SWITCHES = [
        'booking' => ['Online booking', 'Visitors and customers book a shipment themselves'],
        'rates' => ['Rate calculator', 'Prices from your own rates are shown to everyone'],
        'accounts' => ['Customer accounts', 'Customers can sign up to see their shipments and save addresses'],
        'merchant_signup' => ['Merchant registration', 'Businesses can apply for a merchant account'],
    ];

    protected $guarded = [];

    protected $casts = ['locales' => 'array', 'contact' => 'array', 'social' => 'array', 'texts' => 'array', 'switches' => 'array'];

    /** @return BelongsTo<StoredFile, $this> */
    public function favicon(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'favicon_file_id');
    }

    public function offers(string $switch): bool
    {
        return (bool) ($this->switches[$switch] ?? true);
    }
}
