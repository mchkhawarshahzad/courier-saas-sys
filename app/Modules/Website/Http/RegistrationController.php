<?php

namespace App\Modules\Website\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Identity\AccountTokens;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\PasswordResetLink;
use App\Modules\Merchants\MerchantTeam;
use App\Modules\Merchants\Models\Merchant;
use App\Modules\Shipments\BookingRules;
use App\Modules\Website\Notifications\CustomerWelcome;
use App\Modules\Website\Site;
use App\Modules\Website\SitePages;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * New accounts. The person chooses a password from an email, which also proves
 * the address. Nobody can tell from the answer whether an account exists.
 */
class RegistrationController
{
    public function __construct(private readonly Site $site) {}

    public function merchantForm(SitePages $pages): View
    {
        return $pages->standard('merchants', ['countries' => QuoteController::countries($this->site->tenant()->country), 'country' => $this->site->tenant()->country]);
    }

    public function merchant(Request $request, MerchantTeam $team): RedirectResponse
    {
        abort_unless($this->site->settings()->offers('merchant_signup'), 404);
        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:160'], 'contact_name' => ['required', 'string', 'max:120'],
            ...collect(BookingRules::contact())->except(['name', 'company', 'email'])->all(),
            'email' => ['required', 'email:rfc', 'max:191'], 'tax_number' => ['nullable', 'string', 'max:60'],
            'shop' => ['nullable', 'url:http,https', 'max:191'], 'monthly_volume' => ['required', Rule::in(array_keys(Merchant::VOLUMES))],
            'terms' => ['accepted'],
        ], ['regex' => __('The :attribute is not valid.'), 'terms.accepted' => __('Please accept the terms.')], [
            'business_name' => __('business name'), 'contact_name' => __('contact person'), 'line1' => __('address'), 'shop' => __('website'),
        ]);

        if (blank($request->input('website'))) {
            $team->register([...collect($data)->except(['shop', 'terms', 'email'])->all(), 'website' => $data['shop'] ?? null], mb_strtolower($data['email']), $this->site->locale());
        }

        return $this->thanks('merchants');
    }

    public function customer(Request $request, AccountTokens $tokens, AuditLogger $audit): RedirectResponse
    {
        abort_unless($this->site->settings()->offers('accounts'), 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email:rfc', 'max:191'], 'phone' => ['nullable', 'string', 'max:40']]);
        $email = mb_strtolower($data['email']);

        if (blank($request->input('website'))) {
            $user = User::query()->where('type', UserType::Customer)->where('email', $email)->first();

            try {
                $user ??= DB::transaction(function () use ($data, $email, $audit) {
                    $user = User::create([...$data, 'email' => $email, 'type' => UserType::Customer, 'locale' => $this->site->locale()]);
                    $audit->record('customer.registered', "{$user->name} opened a customer account", $user, actor: $user);

                    return $user;
                });
            } catch (UniqueConstraintViolationException) {
                return $this->thanks('customer-login');
            }

            if ($user->is_active) {
                $user->hasPassword()
                    ? $user->notify(new PasswordResetLink($tokens->issue($user, AccountTokens::RESET)))
                    : $user->notify(new CustomerWelcome($tokens->issue($user, AccountTokens::INVITE)));
            }
        }

        return $this->thanks('customer-login');
    }

    private function thanks(string $kind): RedirectResponse
    {
        return redirect()->to($this->site->to($kind).'#main')->with('sent', true);
    }
}
