<?php

namespace App\Modules\Customs\Models;

use App\Core\Support\HasPublicId;
use App\Core\Support\Regions;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Goods that are refused, or that need a document, by country and HS code or word. */
class RestrictedCommodity extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    /** @param  string|null  $hsCode  null when only a text is known */
    public function covers(string $text, ?string $hsCode): bool
    {
        if ($this->hs_prefix !== null) {
            return $hsCode !== null && str_starts_with($hsCode, $this->hs_prefix);
        }

        $open = str_ends_with((string) $this->word, '*');

        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote(rtrim((string) $this->word, '*'), '/').($open ? '' : '(?![\p{L}\p{N}])').'/iu', $text) === 1;
    }

    public function title(): string
    {
        return $this->hs_prefix !== null ? __('HS code :code', ['code' => $this->hs_prefix]) : '“'.$this->word.'”';
    }

    public function place(): string
    {
        return $this->country === null ? __('every country') : (Regions::countries()[$this->country] ?? $this->country);
    }
}
