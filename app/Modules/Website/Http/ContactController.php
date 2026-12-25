<?php

namespace App\Modules\Website\Http;

use App\Modules\Website\Models\ContactMessage;
use App\Modules\Website\Site;
use App\Modules\Website\SitePages;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContactController
{
    public function __construct(private readonly Site $site) {}

    public function create(SitePages $pages): View
    {
        return $pages->standard('contact', ['branches' => $pages->branches()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email:rfc', 'max:191'], 'phone' => ['nullable', 'string', 'max:40'],
            'topic' => ['required', Rule::in(array_keys(ContactMessage::TOPICS))], 'tracking_no' => ['nullable', 'string', 'max:40'],
            'message' => ['required', 'string', 'min:10', 'max:4000'],
        ], [], ['tracking_no' => __('tracking number'), 'message' => __('message'), 'topic' => __('topic')]);

        // A filled trap field gets the same thanks, and nothing is kept.
        if (blank($request->input('website'))) {
            ContactMessage::create([...$data, 'locale' => $this->site->locale()]);
        }

        return redirect()->to($this->site->to('contact').'#main')->with('status', __('Thank you. We have your message and answer by email.'));
    }
}
