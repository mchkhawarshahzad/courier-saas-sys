<?php

namespace App\Modules\Support\Models;

use App\Core\Support\HasPublicId;
use App\Modules\Branches\BranchAccess;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\Models\Shipment;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A question or complaint, with everything said about it.
 *
 * @property Carbon $created_at
 * @property Carbon $answer_due_at
 * @property Carbon|null $answered_at
 * @property Carbon $solve_due_at
 * @property Carbon|null $solved_at
 * @property Carbon|null $paused_at
 * @property Carbon|null $closed_at
 * @property Carbon $last_message_at
 */
class Ticket extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $guarded = [];

    protected $hidden = ['visitor_key'];

    public const TOPICS = ['shipment' => 'A shipment', 'complaint' => 'A complaint', 'price' => 'Prices and services', 'money' => 'Invoices and payments', 'business' => 'Shipping for my business', 'other' => 'Something else'];

    public const PRIORITIES = ['urgent' => ['Urgent', 'bad'], 'high' => ['High', 'warn'], 'normal' => ['Normal', 'info'], 'low' => ['Low', 'muted']];

    public const STATES = ['open' => ['Open', 'info'], 'waiting' => ['Waiting for the customer', 'warn'], 'solved' => ['Solved', 'good'], 'closed' => ['Closed', 'muted']];

    protected $casts = [
        'visitor_key' => 'encrypted', 'answer_due_at' => 'datetime', 'answered_at' => 'datetime', 'solve_due_at' => 'datetime', 'solved_at' => 'datetime', 'paused_at' => 'datetime', 'closed_at' => 'datetime', 'last_message_at' => 'datetime',
    ];

    /** @return BelongsTo<Merchant, $this> */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<self, $this> */
    public function follows(): BelongsTo
    {
        return $this->belongsTo(self::class, 'follows_id');
    }

    /** @return HasMany<TicketMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class)->orderBy('id');
    }

    /** @return HasMany<TicketEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TicketEvent::class)->orderBy('id');
    }

    /** @return HasMany<Claim, $this> */
    public function claims(): HasMany
    {
        return $this->hasMany(Claim::class)->orderBy('id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->type === UserType::Merchant) {
            $query->where('tickets.merchant_id', $user->merchant_id ?? 0);
        } elseif ($user->type === UserType::Customer) {
            $query->where('tickets.user_id', $user->id);
        } elseif (app(BranchAccess::class)->ids($user) !== null) {
            // People of one branch see what concerns it, and what they were given.
            $query->where(fn ($q) => $q->where('tickets.assignee_id', $user->id)
                ->orWhereHas('shipment', fn ($q) => $q->visibleTo($user))
                ->orWhere(fn ($q) => $q->whereNull('tickets.shipment_id')->whereHas('merchant', fn ($q) => $q->visibleTo($user))));
        }
    }

    /** @param Builder<self> $query */
    public function scopeLate(Builder $query): void
    {
        $query->where('state', 'open')->where(fn ($q) => $q->where('solve_due_at', '<', now())->orWhere(fn ($q) => $q->whereNull('answered_at')->where('answer_due_at', '<', now())));
    }

    public function isOpen(): bool
    {
        return in_array($this->state, ['open', 'waiting'], true);
    }

    /** What is due next, while the clock runs. */
    public function due(): ?Carbon
    {
        return $this->state !== 'open' ? null : ($this->answered_at === null ? $this->answer_due_at->copy()->min($this->solve_due_at) : $this->solve_due_at);
    }
}
