<?php

namespace App\Modules\Support\Http;

use App\Modules\Identity\Http\AuthArea;
use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Claims;
use App\Modules\Support\Models\Claim;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketEvent;
use App\Modules\Support\Models\TicketFile;
use App\Modules\Support\Tickets;
use App\Tenancy\Files\TenantStorage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Tickets as the one who asked sees them: merchants, customers, and visitors with their link. Never an internal note. */
class CustomerTicketController
{
    public function __construct(private readonly Tickets $tickets, private readonly AuthArea $area) {}

    public function index(Request $request): View
    {
        return view('support.index', ['rows' => Ticket::query()->visibleTo($request->user())->with('shipment', 'user')->orderByDesc('last_message_at')->orderByDesc('id')->paginate(20)]);
    }

    public function create(Request $request): View
    {
        $shipment = $request->filled('shipment') ? Shipment::query()->visibleTo($request->user())->where('ulid', $request->string('shipment'))->first() : null;

        return view('support.create', ['shipment' => $shipment]);
    }

    public function store(Request $request, Claims $claims): RedirectResponse
    {
        $data = $request->validate([
            'tracking_no' => ['nullable', 'required_with:kind', 'string', 'max:40'], 'topic' => ['required', Rule::in(array_keys(Ticket::TOPICS))], 'subject' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:8000'],
            'kind' => ['nullable', Rule::in(array_keys(Claim::KINDS))], 'amount' => ['nullable', 'required_with:kind', 'decimal:0,4', 'gt:0', 'lt:1000000000'], ...TicketController::FILES,
        ], ['tracking_no.required_with' => __('A claim needs the shipment it is about.'), 'amount.required_with' => __('Enter the amount you ask for.')], ['body' => __('message'), 'amount' => __('amount')]);
        $shipment = filled($data['tracking_no'] ?? null) ? Shipment::query()->visibleTo($request->user())->where('tracking_no', trim($data['tracking_no']))->first() : null;

        if (filled($data['tracking_no'] ?? null) && ! $shipment) {
            return back()->withInput()->withErrors(['tracking_no' => __('This number is not among your shipments.')]);
        }

        // A claim that is refused leaves no ticket behind.
        $ticket = DB::transaction(function () use ($request, $data, $shipment, $claims) {
            $ticket = $this->tickets->open([...collect($data)->only('topic', 'subject', 'body')->all(), 'files' => $data['files'] ?? [], 'source' => $this->area->type()->value === 'merchant' ? 'portal' : 'account'], $request->user(), $shipment);
            isset($data['kind']) && $claims->submit($ticket, $request->user(), $data['kind'], $data['amount'], $data['body']);

            return $ticket;
        });

        return redirect()->to($this->area->route('support.show', $ticket))->with('status', __('We have your message and answer here.'));
    }

    public function show(Request $request, Ticket $ticket): View
    {
        $this->authorizeSight($request, $ticket);

        return $this->page($ticket, $this->area->layout(), fn (string $name, mixed $more = []) => $this->area->route("support.{$name}", [$ticket, ...Arr::wrap($more)]));
    }

    public function write(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorizeSight($request, $ticket);

        return redirect()->to($this->area->route('support.show', $this->answer($request, $ticket)))->with('status', __('Sent.'));
    }

    public function withdraw(Request $request, Ticket $ticket, Claim $claim, Claims $claims): RedirectResponse
    {
        $this->authorizeSight($request, $ticket);
        abort_unless($claim->ticket_id === $ticket->id, 404);
        $claims->withdraw($claim, $request->user());

        return back()->with('status', __('The claim is withdrawn.'));
    }

    public function file(Request $request, Ticket $ticket, TicketFile $file, TenantStorage $storage): StreamedResponse
    {
        $this->authorizeSight($request, $ticket);

        return $this->send($ticket, $file, $storage);
    }

    public function visit(Ticket $ticket, string $key): View
    {
        $this->authorizeKey($ticket, $key);

        return $this->page($ticket, 'layouts.website', fn (string $name, mixed $more = []) => route("tenant.ticket.{$name}", [$ticket, $key, ...Arr::wrap($more)]));
    }

    public function visitorWrites(Request $request, Ticket $ticket, string $key): RedirectResponse
    {
        $this->authorizeKey($ticket, $key);
        $answered = $this->answer($request, $ticket);

        return redirect()->route('tenant.ticket.show', [$answered, $answered->visitor_key])->with('status', __('Sent.'));
    }

    public function visitorFile(Ticket $ticket, string $key, TicketFile $file, TenantStorage $storage): StreamedResponse
    {
        $this->authorizeKey($ticket, $key);

        return $this->send($ticket, $file, $storage);
    }

    private function page(Ticket $ticket, string $layout, \Closure $to): View
    {
        $ticket->load(['messages' => fn ($q) => $q->where('is_internal', false)->with('files.file'), 'events' => fn ($q) => $q->whereIn('kind', TicketEvent::SHOWN), 'claims', 'shipment', 'follows']);

        return view('support.show', ['t' => $ticket, 'layout' => $layout, 'to' => $to, 'own' => $layout !== 'layouts.website']);
    }

    private function answer(Request $request, Ticket $ticket): Ticket
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:8000'], ...TicketController::FILES], [], ['body' => __('message')]);

        return $this->tickets->customerAnswers($ticket, $ticket->visitor_key === null ? $request->user() : null, $data['body'], $data['files'] ?? []);
    }

    private function send(Ticket $ticket, TicketFile $file, TenantStorage $storage): StreamedResponse
    {
        abort_unless($file->message->ticket_id === $ticket->id && ! $file->message->is_internal, 404);

        return $storage->download($file->file);
    }

    private function authorizeSight(Request $request, Ticket $ticket): void
    {
        abort_unless(Ticket::query()->visibleTo($request->user())->whereKey($ticket->id)->exists(), 404);
    }

    private function authorizeKey(Ticket $ticket, string $key): void
    {
        abort_unless($ticket->visitor_key !== null && hash_equals($ticket->visitor_key, $key), 404);
    }
}
