<?php

namespace App\Modules\RiderApp\Models;

use App\Core\Support\SeenByViewer;
use App\Modules\Dispatch\Models\Run;
use App\Modules\Dispatch\Models\RunStop;
use App\Modules\Identity\Models\User;
use App\Modules\Riders\Models\Rider;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something a rider did in the app, recorded once. Refused ones wait for staff.
 *
 * @property array<string, mixed> $payload
 * @property Carbon $happened_at
 * @property Carbon $received_at
 * @property Carbon|null $settled_at
 */
class RiderAction extends Model
{
    use BelongsToTenant, SeenByViewer;

    public const KINDS = [
        'duty.in' => 'Start of shift', 'duty.out' => 'End of shift', 'break.start' => 'Start of break', 'break.end' => 'End of break',
        'run.load' => 'Parcel loaded', 'run.start' => 'Run started', 'run.finish' => 'Run finished',
        'stop.collect' => 'Parcel collected', 'stop.collect_unbooked' => 'Pickup without labels', 'stop.deliver' => 'Handed over', 'stop.fail' => 'Not handed over',
    ];

    public const STATES = ['done' => ['Recorded', 'good'], 'refused' => ['Refused', 'bad'], 'settled' => ['Settled', 'mute']];

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'happened_at' => 'datetime', 'received_at' => 'datetime', 'settled_at' => 'datetime'];

    /** @return BelongsTo<Rider, $this> */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class);
    }

    /** @return BelongsTo<Run, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /** @return BelongsTo<RunStop, $this> */
    public function stop(): BelongsTo
    {
        return $this->belongsTo(RunStop::class, 'run_stop_id');
    }

    /** @return BelongsTo<User, $this> */
    public function settler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereHas('rider', fn ($q) => $q->visibleTo($user));
    }
}
