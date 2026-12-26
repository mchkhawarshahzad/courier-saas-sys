<?php

namespace App\Modules\Support\Http;

use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Finance\Places;
use App\Modules\Identity\Models\User;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Claims;
use App\Modules\Support\Models\Claim;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketFile;
use App\Modules\Support\Tickets;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The desk of support. */
class TicketController
{
    public const FILES = ['files' => ['nullable', 'array', 'max:5'], 'files.*' => ['file', 'max:5120', 'mimes:pdf,jpg,jpeg,png,webp', 'extensions:pdf,jpg,jpeg,png,webp']];

    private const VIEWS = ['mine' => 'Mine', 'free' => 'Nobody’s', 'open' => 'All open', 'late' => 'Late', 'waiting' => 'Waiting for the customer', 'done' => 'Solved and closed'];

    public function __construct(private readonly Tickets $tickets) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $f = $request->validate(['view' => ['nullable', Rule::in(array_keys(self::VIEWS))], 'q' => ['nullable', 'string', 'max:100'], 'priority' => ['nullable', Rule::in(array_keys(Ticket::PRIORITIES))], 'topic' => ['nullable', Rule::in(array_keys(Ticket::TOPICS))], 'assignee' => ['nullable', 'string', 'size:26']]);
        $view = $f['view'] ?? 'open';
        $seen = fn () => Ticket::query()->visibleTo($user);
        $rows = $seen()->with('assignee', 'merchant', 'shipment')
            ->when($f['priority'] ?? null, fn ($q, $p) => $q->where('priority', $p))->when($f['topic'] ?? null, fn ($q, $t) => $q->where('topic', $t))->when($f['assignee'] ?? null, fn ($q, $a) => $q->whereHas('assignee', fn ($q) => $q->where('ulid', $a)))
            ->when($f['q'] ?? null, function ($q, $text) {
                $like = '%'.addcslashes($text, '%_\\').'%';
                $q->where(fn ($q) => $q->where('number', $text)->orWhere('subject', 'like', $like)->orWhere('name', 'like', $like)->orWhere('email', $text)->orWhereHas('shipment', fn ($q) => $q->where('tracking_no', $text)));
            });
        match ($view) {
            'mine' => $rows->where('assignee_id', $user->id)->whereIn('state', ['open', 'waiting']),
            'free' => $rows->whereNull('assignee_id')->whereIn('state', ['open', 'waiting']),
            'late' => $rows->late(),
            'waiting' => $rows->where('state', 'waiting'),
            'done' => $rows->whereIn('state', ['solved', 'closed']),
            default => $rows->whereIn('state', ['open', 'waiting']),
        };
        $view === 'done' ? $rows->orderByDesc('id') : $rows->orderByRaw("state = 'waiting'")->orderByRaw('IF(answered_at IS NULL, LEAST(answer_due_at, solve_due_at), solve_due_at)');

        return view('tenant.support.index', [
            'rows' => $rows->paginate(30)->withQueryString(), 'view' => $view, 'views' => self::VIEWS, 'filters' => $f, 'people' => $this->people()->pluck('name', 'ulid'),
            'counts' => ['mine' => $seen()->where('assignee_id', $user->id)->whereIn('state', ['open', 'waiting'])->count(), 'free' => $seen()->whereNull('assignee_id')->whereIn('state', ['open', 'waiting'])->count(), 'late' => $seen()->late()->count()],
            'month' => self::kept($seen()->where('created_at', '>=', now()->subDays(30))->toBase()),
        ]);
    }

    /**
     * How often answers and solutions came in time. What is not due yet counts for nothing.
     *
     * @return array{answered: int, answered_due: int, solved: int, solved_due: int}
     */
    public static function kept(Builder $tickets): array
    {
        $r = $tickets->selectRaw("SUM(answered_at <= answer_due_at) AS answered, SUM(answered_at IS NOT NULL OR (answer_due_at < ? AND state = 'open')) AS answered_due, SUM(COALESCE(solved_at, closed_at) <= solve_due_at) AS solved, SUM(solved_at IS NOT NULL OR closed_at IS NOT NULL OR (solve_due_at < ? AND state = 'open')) AS solved_due", [now(), now()])->first();

        return ['answered' => (int) $r?->answered, 'answered_due' => (int) $r?->answered_due, 'solved' => (int) $r?->solved, 'solved_due' => (int) $r?->solved_due];
    }

    public function create(Request $request): View
    {
        return view('tenant.support.create', ['number' => (string) $request->string('shipment')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'tracking_no' => ['nullable', 'string', 'max:40'], 'name' => ['nullable', 'string', 'max:160'], 'email' => ['nullable', 'email:rfc', 'max:191'], 'phone' => ['nullable', 'string', 'max:40'],
            'topic' => ['required', Rule::in(array_keys(Ticket::TOPICS))], 'priority' => ['required', Rule::in(array_keys(Ticket::PRIORITIES))], 'subject' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:8000'], ...self::FILES,
        ], [], ['body' => __('message')]);
        $shipment = filled($data['tracking_no'] ?? null) ? (Shipment::query()->visibleTo($request->user())->where('tracking_no', trim($data['tracking_no']))->first() ?? throw new DomainRuleViolation(__('We do not know this tracking number.'))) : null;
        // Without a name it is for the merchant who sent the parcel.
        $merchant = blank($data['name'] ?? null) ? $shipment?->merchant : null;

        if (! $merchant && blank($data['name'] ?? null)) {
            throw new DomainRuleViolation(__('Enter who it is about: a name, or the number of a merchant’s shipment.'));
        }

        $ticket = $this->tickets->open([...collect($data)->only('topic', 'priority', 'subject', 'body', 'email', 'phone')->all(), 'files' => $data['files'] ?? [], 'source' => 'staff', 'name' => $merchant->business_name ?? $data['name'], 'merchant_id' => $merchant?->id], null, $shipment, $request->user());

        return redirect()->route('tenant.support.show', $ticket)->with('status', __('The ticket is open.'));
    }

    public function show(Request $request, Ticket $ticket, Claims $claims, Places $places): View
    {
        $this->authorizeSight($request, $ticket);
        $ticket->load('messages.files.file', 'events.user', 'claims.decider', 'claims.payment', 'claims.payout', 'claims.shipment', 'assignee', 'merchant', 'user', 'follows', 'shipment');
        $limits = [];

        foreach ($ticket->claims->whereIn('state', ['submitted', 'approved']) as $claim) {
            try {
                $limits[$claim->id] = $claims->limit($claim)?->format();
            } catch (DomainRuleViolation $e) {
                $limits[$claim->id] = $e->getMessage();
            }
        }

        return view('tenant.support.show', [
            't' => $ticket, 'people' => $this->people(), 'limits' => $limits, 'operation' => (string) Str::uuid(),
            'others' => $ticket->shipment_id ? Ticket::query()->visibleTo($request->user())->where('shipment_id', $ticket->shipment_id)->whereKeyNot($ticket->id)->latest('id')->limit(5)->get() : collect(),
            'sources' => $request->user()->hasPermission('claims.pay') ? $places->options($request->user()) : [],
        ]);
    }

    public function write(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorizeSight($request, $ticket);
        $data = $request->validate(['body' => ['required', 'string', 'max:8000'], 'then' => ['required', Rule::in(['note', 'waiting', 'solved', 'open'])], ...self::FILES], [], ['body' => __('message')]);
        $data['then'] === 'note'
            ? $this->tickets->note($ticket, $request->user(), $data['body'], $data['files'] ?? [])
            : $this->tickets->staffAnswers($ticket, $request->user(), $data['body'], $data['files'] ?? [], $data['then']);

        return back()->with('status', $data['then'] === 'note' ? __('Note saved. The customer does not see it.') : __('Sent.'));
    }

    public function update(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorizeSight($request, $ticket);
        $user = $request->user();
        $data = $request->validate(['assignee' => ['sometimes', 'nullable', 'string', 'max:26'], 'priority' => ['sometimes', Rule::in(array_keys(Ticket::PRIORITIES))], 'state' => ['sometimes', Rule::in(['open', 'waiting', 'solved'])]]);

        if (array_key_exists('assignee', $data)) {
            $this->tickets->assign($ticket, $user, $data['assignee'] === null ? null : User::query()->staff()->where('ulid', $data['assignee'])->firstOrFail());
        }

        isset($data['priority']) && $this->tickets->prioritise($ticket, $user, $data['priority']);
        isset($data['state']) && $this->tickets->move($ticket, $user, $data['state']);

        // Whoever gives a ticket away may not see it any more.
        return Ticket::query()->visibleTo($user)->whereKey($ticket->id)->exists() ? back()->with('status', __('Saved.')) : redirect()->route('tenant.support.index')->with('status', __('Saved.'));
    }

    public function claim(Request $request, Ticket $ticket, Claims $claims): RedirectResponse
    {
        $this->authorizeSight($request, $ticket);
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(Claim::KINDS))], 'amount' => ['required', 'decimal:0,4', 'gt:0', 'lt:1000000000'], 'reason' => ['required', 'string', 'max:2000']]);
        $claims->submit($ticket, $request->user(), $data['kind'], $data['amount'], $data['reason']);

        return back()->with('status', __('The claim waits for a decision.'));
    }

    public function file(Request $request, Ticket $ticket, TicketFile $file, TenantStorage $storage): StreamedResponse
    {
        $this->authorizeSight($request, $ticket);
        abort_unless($file->message->ticket_id === $ticket->id, 404);

        return $storage->download($file->file);
    }

    private function authorizeSight(Request $request, Ticket $ticket): void
    {
        abort_unless(Ticket::query()->visibleTo($request->user())->whereKey($ticket->id)->exists(), 404);
    }

    /** @return Collection<int, User> who can answer */
    private function people(): Collection
    {
        return User::query()->staff()->with('roles.permissions')->where('is_active', true)->orderBy('name')->get()->toBase()->filter(fn (User $u) => $u->hasPermission('tickets.answer'))->values();
    }
}
