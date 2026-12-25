<?php

namespace App\Modules\Website\Http\Admin;

use App\Core\Audit\AuditLogger;
use App\Modules\Website\Models\ContactMessage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Messages from the contact form. */
class MessageController
{
    public function index(Request $request): View
    {
        $done = $request->query('show') === 'done';

        return view('tenant.website.messages', ['done' => $done, 'open' => ContactMessage::query()->whereNull('handled_at')->count(),
            'messages' => ContactMessage::query()->with('handler')->when($done, fn ($q) => $q->whereNotNull('handled_at')->latest('handled_at'), fn ($q) => $q->whereNull('handled_at')->oldest('id'))->paginate(20)->withQueryString()]);
    }

    public function handle(Request $request, ContactMessage $message, AuditLogger $audit): RedirectResponse
    {
        $done = $message->handled_at === null;
        $message->update($done ? ['handled_at' => now(), 'handled_by' => $request->user()->id] : ['handled_at' => null, 'handled_by' => null]);
        $audit->record($done ? 'website.message_closed' : 'website.message_reopened', ($done ? 'Closed' : 'Reopened')." the message from {$message->name}", $message);

        return back()->with('status', $done ? __('Marked as answered.') : __('Back in the open messages.'));
    }
}
