<?php

namespace App\Modules\Support\Models;

use App\Modules\Identity\Models\User;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What changed about a ticket. Never edited.
 *
 * @property array<string, string|null>|null $data
 */
class TicketEvent extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['data' => 'array'];

    /** The customer sees these. All others stay inside the company. */
    public const SHOWN = ['solved', 'reopened', 'closed', 'claimed', 'claim_approved', 'claim_declined', 'claim_paid', 'claim_withdrawn'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function text(): string
    {
        $d = [...array_fill_keys(['to', 'from', 'number', 'amount', 'what', 'who'], ''), ...array_map(strval(...), $this->data ?? [])];

        return match ($this->kind) {
            'solved' => __('Marked as solved'),
            'reopened' => __('Opened again'),
            'closed' => __('Closed'),
            'claimed' => __('Claim :number over :amount', $d),
            'claim_approved' => __('Claim :number accepted: :amount', $d),
            'claim_declined' => __('Claim :number declined', $d),
            'claim_paid' => __('Claim :number paid: :amount', $d),
            'claim_withdrawn' => __('Claim :number withdrawn', $d),
            'assigned' => $d['to'] === '' ? __('Given back to everyone') : __('Given to :to', $d),
            'priority' => __('Priority changed to :to', ['to' => __(Ticket::PRIORITIES[$d['to']][0] ?? $d['to'])]),
            'escalated' => __('Late: :what. Told :who', ['what' => __(TicketStep::ABOUT[$d['what']] ?? $d['what']), 'who' => $d['who']]),
            'claim_reversed' => __('Payment of claim :number taken back', $d),
            default => $this->kind,
        };
    }
}
