<?php

namespace App\Modules\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Core\Money\Money;
use App\Modules\Branches\Models\Branch;
use App\Modules\Finance\Models\BankAccount;
use App\Modules\Finance\Numbers;
use App\Modules\Finance\Payments;
use App\Modules\Finance\Payouts;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Happenings;
use App\Modules\Pricing\PriceBook;
use App\Modules\Shipments\Enums\StatusCategory as C;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Models\Claim;
use App\Modules\Support\Models\SupportSettings;
use App\Modules\Support\Models\Ticket;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/** Compensation: asked for, decided by one right, paid by another, and paid once. */
class Claims
{
    public function __construct(
        private readonly TenantContext $context, private readonly Tickets $tickets, private readonly Numbers $numbers, private readonly Payments $payments, private readonly Payouts $payouts,
        private readonly PriceBook $book, private readonly AuditLogger $audit, private readonly Happenings $happenings,
    ) {}

    public function submit(Ticket $ticket, User $user, string $kind, string $amount, string $reason): Claim
    {
        return DB::transaction(function () use ($ticket, $user, $kind, $amount, $reason) {
            if ($ticket->shipment_id === null) {
                throw new DomainRuleViolation(__('A claim needs the shipment it is about.'));
            }

            $shipment = Shipment::query()->lockForUpdate()->findOrFail($ticket->shipment_id);

            // Compensation goes to whoever sent it, so nobody else asks for it or reads about it.
            if ($shipment->merchant_id !== $ticket->merchant_id) {
                throw new DomainRuleViolation(__('Only the sender of a parcel can claim for it. Open a ticket for the sender.'));
            }

            $claimed = Money::of($amount, $shipment->currency);

            if ($claimed->isZero() || $claimed->isNegative()) {
                throw new DomainRuleViolation(__('Enter an amount above zero.'));
            }

            if (in_array($shipment->category, [C::Booked, C::Cancelled], true)) {
                throw new DomainRuleViolation(__('We do not have this parcel yet, so nothing can be claimed for it.'));
            }

            if ($kind === 'delay' && ! $shipment->isDelayed() && ! ($shipment->delivered_at !== null && $shipment->expected_delivery_at?->lessThan($shipment->delivered_at))) {
                throw new DomainRuleViolation(__('This parcel is not late.'));
            }

            if (Claim::query()->where('live_claim', "{$shipment->id}-{$kind}")->exists()) {
                throw new DomainRuleViolation(__('There is a claim of this kind for the shipment already.'));
            }

            $claim = Claim::create([
                'number' => $this->numbers->next('claim'), 'ticket_id' => $ticket->id, 'shipment_id' => $shipment->id, 'merchant_id' => $shipment->merchant_id, 'kind' => $kind, 'currency' => $shipment->currency, 'claimed' => $claimed->amount(), 'state' => 'submitted', 'reason' => $reason, 'user_id' => $user->id,
            ]);
            $this->tickets->event($ticket, 'claimed', $user, ['number' => $claim->number, 'amount' => $claimed->format()]);
            $this->audit->record('claim.submitted', "Claim {$claim->number} for {$shipment->tracking_no}", $claim, [], ['amount' => $claimed->format()]);

            return $claim;
        }, attempts: 3);
    }

    /**
     * What the company owes at most for this shipment, less what other claims for it took. Null when nothing limits it.
     * An insured parcel is worth what was declared; any other is limited by the liability of the company too.
     */
    public function limit(Claim $claim): ?Money
    {
        $s = $claim->shipment;
        $declared = $s->money('declared_value');
        $liability = SupportSettings::current()->liability;
        $limits = $declared->isZero() ? [] : [$declared];

        if ($liability !== null && ! ($s->is_insured && ! $declared->isZero())) {
            $limits[] = Money::of((string) BigDecimal::of($liability)->multipliedBy($this->book->factor($this->context->tenantOrFail()->currency, $s->currency))->toScale(4, RoundingMode::HalfUp), $s->currency);
        }

        if ($limits === []) {
            return null;
        }

        $least = array_reduce($limits, fn (?Money $a, Money $b) => $a === null || $a->minus($b)->isNegative() === false ? $b : $a);
        $taken = Money::of((string) (Claim::query()->where('shipment_id', $s->id)->whereKeyNot($claim->id)->whereIn('state', ['approved', 'paid'])->sum('approved') ?: '0'), $s->currency);
        $left = $least->minus($taken);

        return $left->isNegative() ? Money::zero($s->currency) : $left;
    }

    public function approve(Claim $claim, User $by, string $amount, ?string $note): void
    {
        DB::transaction(function () use ($claim, $by, $amount, $note) {
            $c = $this->locked($claim, ['submitted']);
            $approved = Money::of($amount, $c->currency);

            if ($approved->isZero() || $approved->isNegative()) {
                throw new DomainRuleViolation(__('Enter an amount above zero.'));
            }

            $limit = $this->limit($c);
            $above = $limit !== null && $limit->minus($approved)->isNegative();

            if ($above && ! $by->hasPermission('claims.exceed')) {
                throw new DomainRuleViolation(__('We are liable for :limit at most. More needs somebody with a further right.', ['limit' => $limit->format()]));
            }

            $c->update(['state' => 'approved', 'approved' => $approved->amount(), 'note' => $note, 'decided_by' => $by->id, 'decided_at' => now()]);
            $this->told($c, 'claim_approved', $by, 'approved');
            $this->audit->record('claim.approved', "Accepted claim {$c->number}", $c, [], ['amount' => $approved->format(), ...($above ? ['limit' => $limit->format()] : [])]);
        });
    }

    public function decline(Claim $claim, User $by, string $note): void
    {
        DB::transaction(function () use ($claim, $by, $note) {
            $c = $this->locked($claim, ['submitted', 'approved']);
            $c->update(['state' => 'declined', 'approved' => null, 'note' => $note, 'decided_by' => $by->id, 'decided_at' => now()]);
            $this->told($c, 'claim_declined', $by, 'claimed');
            $this->audit->record('claim.declined', "Declined claim {$c->number}", $c, [], ['reason' => $note]);
        });
    }

    public function withdraw(Claim $claim, User $by): void
    {
        DB::transaction(function () use ($claim, $by) {
            $c = $this->locked($claim, ['submitted']);
            $c->update(['state' => 'withdrawn']);
            $this->tickets->event($c->ticket, 'claim_withdrawn', $by, ['number' => $c->number]);
        });
    }

    /** Merchants get it as credit, which pays their open invoices or is paid back. Everybody else gets the money itself. */
    public function pay(Claim $claim, User $by, Branch|BankAccount|null $from, ?string $payee, ?string $reference, string $operationId): void
    {
        DB::transaction(function () use ($claim, $by, $from, $payee, $reference, $operationId) {
            $c = $this->locked($claim, ['approved']);

            if ($c->decided_by === $by->id && ! $by->isOwner()) {
                throw new DomainRuleViolation(__('You decided this claim, so someone else must pay it.'));
            }

            if ($c->merchant_id !== null) {
                $c->payment_id = $this->payments->compensate($by, $c->merchant, $c->money('approved'), $c->number, $operationId)->id;
            } else {
                $from ?? throw new DomainRuleViolation(__('Choose a till or a bank account.'));
                $c->payout_id = $this->payouts->claim($by, $c->money('approved'), $from, $payee ?: $c->shipment->sender_name, $reference, $c->number, $operationId)->id;
            }

            $c->fill(['state' => 'paid', 'paid_by' => $by->id, 'paid_at' => now()])->save();
            $this->told($c, 'claim_paid', $by, 'approved');
            $this->audit->record('claim.paid', "Paid claim {$c->number}", $c, [], ['amount' => $c->money('approved')->format()]);
        }, attempts: 3);
    }

    /** Takes the payment back in the books. The claim can then be paid again or declined. */
    public function unpay(Claim $claim, User $by, string $reason): void
    {
        DB::transaction(function () use ($claim, $by, $reason) {
            $c = $this->locked($claim, ['paid']);
            $c->payment ? $this->payments->uncompensate($c->payment, $reason) : $this->payouts->unclaim($by, $c->payout, $reason);
            $c->update(['state' => 'approved', 'payment_id' => null, 'payout_id' => null, 'paid_by' => null, 'paid_at' => null]);
            $this->tickets->event($c->ticket, 'claim_reversed', $by, ['number' => $c->number]);
            $this->audit->record('claim.reversed', "Took back the payment of claim {$c->number}", $c, [], ['reason' => $reason]);
        }, attempts: 3);
    }

    private function told(Claim $c, string $event, User $by, string $column): void
    {
        $this->tickets->event($c->ticket, $event, $by, ['number' => $c->number, 'amount' => $c->money($column)->format()]);
        $this->happenings->add(str_replace('_', '.', $event), $c->merchant_id, $c->id);
    }

    /** @param  list<string>  $states */
    private function locked(Claim $claim, array $states): Claim
    {
        // The shipment first: the limit counts all its claims.
        Shipment::query()->lockForUpdate()->findOrFail($claim->shipment_id);
        $c = Claim::query()->with('shipment', 'ticket', 'merchant')->lockForUpdate()->findOrFail($claim->id);

        return in_array($c->state, $states, true) ? $c : throw new DomainRuleViolation(__('Somebody else decided this claim. Load the page again.'));
    }
}
