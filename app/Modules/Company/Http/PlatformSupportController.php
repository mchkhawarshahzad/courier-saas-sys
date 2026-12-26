<?php

namespace App\Modules\Company\Http;

use App\Modules\Platform\Http\PlatformTicketController;
use App\Modules\Platform\Models\PlatformTicket;
use App\Modules\Platform\Models\PlatformTicketMessage;
use App\Modules\Platform\PlatformSupport;
use App\Tenancy\Files\TenantStorage;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The company asks the platform for help. It works even when the subscription has ended. */
class PlatformSupportController
{
    public function index(): View
    {
        return view('tenant.platform-support.index', ['tickets' => PlatformTicket::query()->latest('last_message_at')->paginate(20), 'operation' => (string) str()->uuid()]);
    }

    public function store(Request $request, PlatformSupport $support, TenantContext $context): RedirectResponse
    {
        $data = $request->validate(['subject' => ['required', 'string', 'max:160'], 'topic' => ['required', Rule::in(array_keys(PlatformTicket::TOPICS))], 'priority' => ['required', Rule::in(array_keys(PlatformTicket::PRIORITIES))],
            'body' => ['required', 'string', 'max:8000'], 'operation_id' => ['required', 'uuid'], 'file' => PlatformTicketController::FILE], [], ['body' => 'message']);
        $ticket = $support->ask($context->tenantOrFail(), $request->user(), $data, $request->file('file'));

        return to_route('tenant.platform-support.show', $ticket)->with('status', "We have your question. Its number is {$ticket->number}.");
    }

    public function show(PlatformTicket $ticket): View
    {
        return view('tenant.platform-support.show', ['t' => $ticket, 'messages' => $ticket->messages()->with('file')->where('is_internal', false)->get(), 'operation' => (string) str()->uuid()]);
    }

    public function reply(Request $request, PlatformTicket $ticket, PlatformSupport $support): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:8000'], 'operation_id' => ['required', 'uuid'], 'file' => PlatformTicketController::FILE], [], ['body' => 'message']);
        $support->reply($ticket, $request->user(), $data['body'], $data['operation_id'], $request->file('file'));

        return back()->with('status', 'Message sent.');
    }

    public function file(PlatformTicket $ticket, PlatformTicketMessage $message, TenantStorage $storage): StreamedResponse
    {
        abort_unless($message->ticket_id === $ticket->id && ! $message->is_internal && $message->file !== null, 404);

        return $storage->download($message->file);
    }
}
