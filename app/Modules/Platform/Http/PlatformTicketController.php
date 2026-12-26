<?php

namespace App\Modules\Platform\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\Platform\Models\PlatformTicket;
use App\Modules\Platform\Models\PlatformTicketMessage;
use App\Modules\Platform\PlatformSupport;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What companies ask the platform. */
class PlatformTicketController
{
    public const FILE = ['nullable', 'file', 'max:10240', 'mimes:pdf,png,jpg,jpeg,webp,csv,txt,xlsx', 'extensions:pdf,png,jpg,jpeg,webp,csv,txt,xlsx'];

    public function index(Request $request): View
    {
        $f = $request->validate(['state' => ['nullable', Rule::in(['all', ...array_keys(PlatformTicket::STATES)])], 'topic' => ['nullable', Rule::in(array_keys(PlatformTicket::TOPICS))], 'mine' => ['nullable', 'boolean']]);
        $state = $f['state'] ?? 'open';

        return view('platform.tickets.index', ['filters' => [...$f, 'state' => $state], 'tickets' => PlatformTicket::query()->with(['tenant', 'admin'])->when($state !== 'all', fn ($q) => $q->where('state', $state))->when($f['topic'] ?? null, fn ($q, $t) => $q->where('topic', $t))
            ->when($f['mine'] ?? null, fn ($q) => $q->where('admin_id', Auth::guard('platform')->id()))->orderByRaw("FIELD(priority, 'high', 'normal', 'low')")->orderBy('last_message_at', $state === 'open' ? 'asc' : 'desc')->paginate(30)->withQueryString()]);
    }

    public function show(PlatformTicket $ticket): View
    {
        return view('platform.tickets.show', ['t' => $ticket->load(['tenant.subscription.plan', 'messages.file', 'user', 'admin']), 'admins' => PlatformAdmin::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'), 'operation' => (string) str()->uuid()]);
    }

    public function answer(Request $request, PlatformTicket $ticket, PlatformSupport $support): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:8000'], 'then' => ['required', 'in:waiting,solved,note'], 'operation_id' => ['required', 'uuid'], 'file' => self::FILE], [], ['body' => 'message']);
        /** @var PlatformAdmin $admin */
        $admin = Auth::guard('platform')->user();
        $support->answer($ticket, $admin, $data['body'], $data['then'], $data['operation_id'], $request->file('file'));

        return back()->with('status', $data['then'] === 'note' ? 'Note saved. The company does not see it.' : 'Answer sent.');
    }

    public function update(Request $request, PlatformTicket $ticket, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['admin' => ['nullable', 'integer', 'exists:platform_admins,id'], 'priority' => ['required', Rule::in(array_keys(PlatformTicket::PRIORITIES))]]);
        $old = $ticket->only(['admin_id', 'priority']);
        $ticket->update(['admin_id' => $data['admin'] ?? null, 'priority' => $data['priority']]);
        $audit->record('platform_ticket.updated', "Updated {$ticket->number}", $ticket, $old, $ticket->only(['admin_id', 'priority']), $ticket->tenant);

        return back()->with('status', 'Saved.');
    }

    public function file(PlatformTicket $ticket, PlatformTicketMessage $message, TenantStorage $storage, TenantContext $context): StreamedResponse
    {
        abort_unless($message->ticket_id === $ticket->id && $message->file !== null, 404);

        return $context->run($ticket->tenant, fn () => $storage->download($message->file));
    }
}
