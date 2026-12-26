<?php

namespace App\Modules\Platform\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A question of a company to the platform.
 *
 * @property Carbon $created_at
 * @property Carbon $last_message_at
 * @property Carbon|null $answered_at
 * @property Carbon|null $solved_at
 */
class PlatformTicket extends Model
{
    use BelongsToTenant, HasPublicId;

    public const TOPICS = ['billing' => 'Subscription and invoices', 'problem' => 'Something does not work', 'how' => 'How something works', 'integration' => 'Integrations and API', 'idea' => 'An idea', 'other' => 'Something else'];

    public const PRIORITIES = ['high' => ['Work has stopped', 'bad'], 'normal' => ['Normal', 'info'], 'low' => ['Can wait', 'mute']];

    /** For the platform. The company sees "waiting" as a wish for its answer. */
    public const STATES = ['open' => ['Open', 'info'], 'waiting' => ['Waiting for the company', 'warn'], 'solved' => ['Solved', 'good']];

    protected $guarded = [];

    protected $casts = ['last_message_at' => 'datetime', 'answered_at' => 'datetime', 'solved_at' => 'datetime'];

    /** @return HasMany<PlatformTicketMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(PlatformTicketMessage::class, 'ticket_id')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<PlatformAdmin, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(PlatformAdmin::class);
    }
}
