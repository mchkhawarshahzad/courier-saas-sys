<?php

namespace App\Modules\Website\Http;

use App\Modules\Identity\Models\User;
use App\Modules\Website\Site;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** On the website the address decides the language; in the account and the portal the person does. */
class UseLanguage
{
    public function __construct(private readonly Site $site) {}

    public function handle(Request $request, Closure $next, string $by = 'address'): Response
    {
        $before = app()->getLocale();
        $offered = $this->site->locales();
        $main = $this->site->settings()->default_locale;

        if ($by === 'address') {
            $locale = $request->route('locale') ?? $main;
            abort_unless(isset($offered[$locale]), 404);

            // The main language has no prefix, so every page has one address.
            if ($request->route('locale') === $main && $request->isMethodSafe()) {
                $query = $request->getQueryString();

                return redirect()->to(rtrim('/'.ltrim(substr($request->getPathInfo(), strlen($main) + 1), '/'), '/').($query ? "?{$query}" : '') ?: '/', 301);
            }

            $request->route()->forgetParameter('locale');
            $request->session()->put('language', $locale);
        } else {
            $user = $request->user('web');
            $locale = ($user instanceof User ? $user->locale : null) ?? $request->session()->get('language');
            $locale = isset($offered[$locale]) ? $locale : $main;
        }

        try {
            $this->site->useLocale($locale);

            return $next($request);
        } finally {
            app()->setLocale($before);
        }
    }
}
