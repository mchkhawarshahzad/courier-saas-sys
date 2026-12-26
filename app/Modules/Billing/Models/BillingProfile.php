<?php

namespace App\Modules\Billing\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Who the invoices of a company go to, and the card it keeps at the gateway. Only its last digits are known here.
 */
class BillingProfile extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $hidden = ['customer_ref', 'card_ref'];

    protected $attributes = ['auto_pay' => true, 'tax_exempt' => false];

    protected $casts = ['tax_exempt' => 'boolean', 'auto_pay' => 'boolean'];

    public static function of(int $tenantId): self
    {
        return self::query()->where('tenant_id', $tenantId)->first() ?? new self(['tenant_id' => $tenantId]);
    }

    public function card(): ?string
    {
        return $this->card_ref ? ucfirst((string) $this->card_brand).' ending in '.$this->card_last4 : null;
    }
}
