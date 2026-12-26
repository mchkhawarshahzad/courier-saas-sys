<?php

namespace App\Modules\Onboarding\Http;

use App\Core\Settings\PlatformSettings;
use App\Core\Support\Regions;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Models\Plan;
use App\Modules\Onboarding\Rules\AvailableSlug;
use App\Modules\Onboarding\Signup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SignupController
{
    public function home(PlatformSettings $settings): View
    {
        return view('central.home', [
            'plans' => Plan::query()->forSale()->with(['prices', 'features'])->get(),
            'signupsOpen' => $settings->get('signups_open'),
        ]);
    }

    public function create(Request $request, PlatformSettings $settings): View
    {
        return view('central.signup', [
            'plans' => Plan::query()->forSale()->with('prices')->get(),
            'signupsOpen' => $settings->get('signups_open'),
            'countries' => Regions::countries(),
            'chosenPlan' => $request->query('plan'),
        ]);
    }

    public function store(Request $request, Signup $signup, PlatformSettings $settings): RedirectResponse
    {
        abort_unless($settings->get('signups_open'), 403);

        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:120'],
            'slug' => ['required', new AvailableSlug],
            'country' => ['required', Rule::in(array_keys(Regions::countries()))],
            'owner_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:191'],
            'phone' => ['required', 'string', 'max:40', 'regex:/^[0-9+() .-]{6,}$/'],
            'plan' => ['required', Rule::exists('plans', 'ulid')->where('is_active', true)->where('is_public', true)],
            'interval' => ['required', Rule::enum(BillingInterval::class)],
            'website' => ['prohibited'], // Hidden from people; only bots fill it in.
        ], ['phone.regex' => 'Enter a valid phone number.'], ['slug' => 'web address', 'owner_name' => 'your name']);

        $tenant = $signup->register(
            [...$data, 'email' => strtolower($data['email'])],
            Plan::query()->forSale()->where('ulid', $data['plan'])->firstOrFail(),
            BillingInterval::from($data['interval']),
        );

        return redirect()->route('central.signup.done')->with('signup', [
            'company' => $tenant->name,
            'email' => $tenant->email,
            'approved' => $tenant->approved_at !== null,
        ]);
    }

    public function done(): View|RedirectResponse
    {
        return session()->has('signup') ? view('central.signup-done', session('signup')) : redirect()->route('central.signup');
    }

    public function availability(Request $request): JsonResponse
    {
        $check = Validator::make($request->only('slug'), ['slug' => ['required', new AvailableSlug]]);

        return response()->json(['available' => $check->passes(), 'message' => $check->errors()->first('slug')]);
    }
}
