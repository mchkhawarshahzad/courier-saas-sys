<?php

namespace App\Modules\Website\Http;

use App\Modules\Shipments\Models\Shipment;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Tickets;
use App\Modules\Website\Site;
use App\Modules\Website\SitePages;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ContactController
{
    public function __construct(private readonly Site $site, private readonly Tickets $tickets) {}

    public function create(SitePages $pages): View
    {
        return $pages->standard('contact', ['branches' => $pages->branches()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email:rfc', 'max:191'], 'phone' => ['nullable', 'string', 'max:40'],
            'topic' => ['required', Rule::in(array_keys(Ticket::TOPICS))], 'tracking_no' => ['nullable', 'string', 'max:40'],
            'message' => ['required', 'string', 'min:10', 'max:4000'],
        ], [], ['tracking_no' => __('tracking number'), 'message' => __('message'), 'topic' => __('topic')]);

        // A filled trap field gets the same thanks, and nothing is kept.
        if (blank($request->input('website'))) {
            $shipment = filled($data['tracking_no'] ?? null) ? Shipment::query()->where('tracking_no', trim($data['tracking_no']))->first() : null;
            // The number may be mistyped, so the words the visitor used are kept.
            $body = $data['message'].(filled($data['tracking_no'] ?? null) && ! $shipment ? "\n\n".$data['tracking_no'] : '');
            $this->tickets->open([...collect($data)->only('topic', 'name', 'email', 'phone')->all(), 'subject' => Str::limit((string) preg_replace('/\s+/', ' ', trim($data['message'])), 100), 'body' => $body, 'source' => 'website', 'locale' => $this->site->locale()], null, $shipment);
        }

        return redirect()->to($this->site->to('contact').'#main')->with('status', __('Thank you. We have your message and answer by email.'));
    }
}
