<?php

namespace App\Modules\Hub\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\ShipmentPiece;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\Files\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $scanned_at
 * @property Carbon|null $settled_at
 */
class ManifestItem extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['scanned_at' => 'datetime', 'settled_at' => 'datetime'];

    public const RESULTS = ['pending' => ['On the way', 'mute'], 'received' => ['Received', 'good'], 'missing' => ['Missing', 'bad'], 'extra' => ['Extra', 'warn'], 'damaged' => ['Damaged', 'bad']];

    /** How a difference can be settled, by result. */
    public const SETTLEMENTS = [
        'missing' => ['not_sent' => 'It never left :from', 'lost' => 'It is lost'],
        'extra' => ['keep' => 'It continues from here'],
        'damaged' => ['continue' => 'It continues its journey', 'stop' => 'Stop it as damaged'],
    ];

    /** @return BelongsTo<Manifest, $this> */
    public function manifest(): BelongsTo
    {
        return $this->belongsTo(Manifest::class);
    }

    /** @return BelongsTo<ShipmentPiece, $this> */
    public function piece(): BelongsTo
    {
        return $this->belongsTo(ShipmentPiece::class, 'piece_id');
    }

    /** @return BelongsTo<Bag, $this> */
    public function bag(): BelongsTo
    {
        return $this->belongsTo(Bag::class);
    }

    /** @return BelongsTo<User, $this> */
    public function settler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }

    public function isOpen(): bool
    {
        return $this->result === 'pending' || ($this->result !== 'received' && $this->settlement === null);
    }
}
