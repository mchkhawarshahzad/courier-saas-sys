<?php

namespace Tests\Feature;

use App\Modules\Shipments\OperationsSettings;
use App\Modules\Website\Models\ContactMessage;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKinds;
use App\Tenancy\Files\StoredFile;
use App\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Operations;
use Tests\TestCase;

class WebsiteTest extends TestCase
{
    use Operations, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->platformReady();
        $this->tenant = $this->tenant();
    }

    private function open(string $path, ?Tenant $tenant = null)
    {
        return $this->call_('get', $this->url($tenant ?? $this->tenant, $path));
    }

    private function page(string $kind, string $locale = 'en', ?Tenant $tenant = null): WebsitePage
    {
        return $this->in($tenant ?? $this->tenant, fn () => WebsitePage::query()->where('kind', $kind)->where('locale', $locale)->with('sections')->firstOrFail());
    }

    /** What the page builder sends for a page as it is, with some changes. */
    private function save(WebsitePage $page, array $change = [])
    {
        return $this->call_('putJson', $this->url($this->tenant, "/app/website/pages/{$page->ulid}"), [
            ...$page->only(['title', 'slug', 'intro', 'seo_title', 'seo_description', 'status', 'version']),
            'sections' => $page->sections->map(fn ($s) => $s->only(['type', 'is_visible', 'content']))->all(), ...$change,
        ]);
    }

    private function asOwner(): static
    {
        return $this->signIn($this->tenant, $this->owner($this->tenant));
    }

    private function settings(array $change)
    {
        return $this->asOwner()->call_('put', $this->url($this->tenant, '/app/website/settings'), [
            'switches' => ['booking' => '1', 'rates' => '1', 'accounts' => '1', 'merchant_signup' => '1'], ...$change,
        ])->assertSessionHasNoErrors();
    }

    public function test_every_requested_page_exists_for_a_new_company(): void
    {
        foreach (PageKinds::all() as $kind => $about) {
            $this->open('/'.$about['slug'])->assertOk()->assertSee('<title>', false)->assertSee('Alpha Couriers')->assertDontSee('{company}');
        }

        $this->open('/')->assertSee('name="n"', false)->assertSee('What we carry for you')->assertSee('<link rel="canonical" href="http://alpha.courier.test/">', false)->assertSee('application/ld+json', false);
        $this->open('/no-such-page')->assertNotFound();
    }

    public function test_an_edited_page_shows_on_this_website_only(): void
    {
        $other = $this->tenant('beta');
        $page = $this->page('about');
        $this->asOwner();
        $this->save($page, ['title' => 'Who we are', 'seo_title' => 'Our story', 'seo_description' => 'Since 1998', 'sections' => [
            ['type' => 'text', 'is_visible' => true, 'content' => ['heading' => 'Founded by {company}', 'body' => '<p>Two vans.</p><script>alert(1)</script><a href="javascript:alert(2)" onclick="x()">link</a>']],
            ['type' => 'text', 'is_visible' => false, 'content' => ['heading' => 'Not yet ready', 'body' => '<p>x</p>']],
        ]])->assertOk()->assertJson(['version' => 2]);

        $this->open('/about')->assertSee('Who we are')->assertSee('Our story')->assertSee('content="Since 1998"', false)->assertSee('Founded by Alpha Couriers')->assertSee('Two vans.')
            ->assertDontSee('alert(', false)->assertDontSee('onclick', false)->assertDontSee('Not yet ready');
        $this->open('/about', $other)->assertDontSee('Two vans.')->assertSee('Beta Couriers');
        $this->assertFalse($this->page('about')->is_starter);

        // Someone who opened the page earlier does not overwrite the change.
        $this->save($page, ['title' => 'Old copy'])->assertUnprocessable();
        // The other company's page cannot be reached from here.
        $this->save($this->page('about', 'en', $other))->assertNotFound();
    }

    public function test_page_input_is_checked(): void
    {
        $this->asOwner();
        $page = $this->page('home');
        $hero = fn (array $content) => ['sections' => [['type' => 'hero', 'is_visible' => true, 'content' => $content]]];
        $this->save($page, $hero(['heading' => '']))->assertJsonValidationErrors('sections.0.heading');
        $this->save($page, $hero(['heading' => 'x', 'image' => '01jh0000000000000000000000']))->assertUnprocessable();
        $this->save($page, ['sections' => [['type' => 'nonsense', 'content' => []]]])->assertJsonValidationErrors('sections.0');
        $this->save($page, ['sections' => [['type' => 'cta', 'content' => ['heading' => 'x', 'button' => 'y', 'link' => 'javascript:alert(1)']]]])->assertUnprocessable();
        $this->save($page, ['status' => 'draft'])->assertUnprocessable(); // the home page has to stay
    }

    public function test_own_pages_and_drafts(): void
    {
        $this->asOwner();
        $create = fn (string $slug) => $this->call_('post', $this->url($this->tenant, '/app/website/pages'), ['title' => 'Careers', 'slug' => $slug, 'locale' => 'en']);

        foreach (['app', 'track', 'ar', 'Bad Slug', 'media'] as $bad) {
            $create($bad)->assertSessionHasErrors('slug');
        }

        $create('careers')->assertRedirect();
        $create('careers')->assertSessionHasErrors('slug');
        $page = $this->in($this->tenant, fn () => WebsitePage::query()->where('slug', 'careers')->with('sections')->firstOrFail());
        $this->open('/careers')->assertNotFound();
        $this->call_('get', $this->url($this->tenant, "/app/website/pages/{$page->ulid}/preview"))->assertOk()->assertSee('Preview.');
        $this->save($page, ['status' => 'published'])->assertOk();
        $this->open('/careers')->assertOk();
        $this->open('/sitemap.xml')->assertOk()->assertSee('http://alpha.courier.test/careers');
        $this->open('/robots.txt')->assertSee('Disallow: /app')->assertSee('http://alpha.courier.test/sitemap.xml');
        $this->asOwner()->call_('delete', $this->url($this->tenant, "/app/website/pages/{$page->ulid}"))->assertRedirect();
        $this->open('/careers')->assertNotFound();
        $this->call_('delete', $this->url($this->tenant, "/app/website/pages/{$this->page('about')->ulid}"))->assertSessionHas('error');
    }

    public function test_menus_settings_and_switches_change_the_website(): void
    {
        $this->asOwner();
        $menus = fn (string $link) => $this->call_('putJson', $this->url($this->tenant, '/app/website/menus'), ['locale' => 'en', 'menus' => ['header' => [
            ['label' => 'Our fleet', 'link' => $link, 'children' => []], ['label' => 'Hidden soon', 'link' => 'page:rates', 'children' => []],
        ], 'footer' => [], 'legal' => []]]);
        $menus('javascript:alert(1)')->assertUnprocessable();
        $menus('https://fleet.example/')->assertOk();
        $this->open('/')->assertSee('Our fleet')->assertSee('https://fleet.example/')->assertSee('Hidden soon');

        $this->settings(['contact' => ['phone' => '+92 42 111 222', 'hours' => 'Every day'], 'social' => ['facebook' => 'https://facebook.com/alpha'], 'texts' => ['en' => ['tagline' => 'On the road since 1998', 'footer' => 'Reg. 4711']], 'switches' => ['booking' => '1']]);
        $this->open('/')->assertSee('+92 42 111 222')->assertSee('Every day')->assertSee('https://facebook.com/alpha')->assertSee('On the road since 1998')->assertSee('Reg. 4711')
            ->assertDontSee('Hidden soon')->assertDontSee('id="tab-rates"', false);

        foreach (['/rates', '/merchants'] as $closed) {
            $this->open($closed)->assertNotFound();
        }

        $this->call_('post', $this->url($this->tenant, '/customer-login'), ['name' => 'X', 'email' => 'x@example.com'])->assertNotFound();
    }

    public function test_banners_follow_their_dates_and_lists_are_edited(): void
    {
        $this->asOwner();
        $add = fn (string $list, array $data) => $this->call_('post', $this->url($this->tenant, "/app/website/{$list}"), ['position' => 1, 'is_active' => '1', ...$data]);
        $time = fn (int $days) => now($this->tenant->timezone)->addDays($days)->format('Y-m-d\TH:i');
        $add('banners', ['heading' => 'Running now', 'starts_at' => $time(-1), 'ends_at' => $time(1)])->assertSessionHasNoErrors();
        $add('banners', ['heading' => 'Next week', 'starts_at' => $time(7)])->assertSessionHasNoErrors();
        $add('banners', ['heading' => 'Bad', 'link' => 'javascript:x', 'link_label' => 'x'])->assertSessionHasErrors('link');
        $add('testimonials', ['author' => 'Hira', 'quote' => 'They call before they come.'])->assertSessionHasNoErrors();
        $add('faqs', ['question' => 'Do you deliver on Sunday?', 'answer' => '<p>In Lahore.</p><img src=x onerror=alert(1)>'])->assertSessionHasNoErrors();
        $this->open('/')->assertSee('Running now')->assertDontSee('Next week')->assertSee('They call before they come.');
        $this->open('/faq')->assertSee('Do you deliver on Sunday?')->assertDontSee('onerror', false);
        $this->travel(8)->days();
        $this->open('/')->assertDontSee('Running now')->assertSee('Next week');
    }

    public function test_images_are_public_but_other_files_are_not(): void
    {
        $this->asOwner();
        $upload = fn (UploadedFile $file) => $this->call_('postJson', $this->url($this->tenant, '/app/website/images'), ['file' => $file]);
        $upload(UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'))->assertUnprocessable();
        $image = $upload(UploadedFile::fake()->image('van.jpg', 1200, 600))->assertCreated()->json();
        $this->save($this->page('home'), ['sections' => [['type' => 'hero', 'is_visible' => true, 'content' => ['heading' => 'With a picture', 'image' => $image['id']]]]])->assertOk();
        $this->flushSession();
        $this->open('/')->assertSee($image['id']);
        $this->open("/media/{$image['id']}")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->open("/media/{$image['id']}", $this->tenant('beta'))->assertNotFound();

        $private = $this->in($this->tenant, fn () => StoredFile::create(['kind' => 'proof', 'path' => 'x', 'original_name' => 'x.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]));
        $this->open("/media/{$private->ulid}")->assertNotFound();
        $this->asOwner()->call_('delete', $this->url($this->tenant, "/app/website/images/{$image['id']}"))->assertSessionHas('error'); // still on a page
    }

    public function test_languages_have_their_own_addresses_and_direction(): void
    {
        $this->open('/ar')->assertNotFound();
        $this->asOwner()->call_('post', $this->url($this->tenant, '/app/website/languages'), ['language' => 'ar', 'do' => 'add'])->assertRedirect();
        $this->open('/ar/about')->assertOk()->assertSee('href="http://alpha.courier.test/about"', false); // the first language until it is translated
        $home = $this->page('home', 'ar');
        $this->save($home, ['title' => 'الرئيسية', 'status' => 'published'])->assertOk();
        $this->flushSession();
        $this->open('/ar')->assertOk()->assertSee('dir="rtl"', false)->assertSee('lang="ar"', false)->assertSee('الرئيسية')->assertSee('دخول الموظفين')->assertSee('hreflang="en"', false);
        $this->open('/')->assertSee('dir="ltr"', false);
        $this->open('/en/track?n=1')->assertMovedPermanently()->assertRedirect('/track?n=1');
        $this->open('/ur')->assertNotFound();
        $this->asOwner()->call_('post', $this->url($this->tenant, '/app/website/languages'), ['language' => 'ar', 'do' => 'main'])->assertSessionHas('error'); // pages are still drafts
        $this->call_('post', $this->url($this->tenant, '/app/website/languages'), ['language' => 'ar', 'do' => 'remove'])->assertSessionHasNoErrors();
        $this->open('/ar')->assertNotFound();
    }

    public function test_figures_and_coverage_come_from_records(): void
    {
        $origin = $this->branch($this->tenant, 'LHE');
        $this->rates($this->tenant);
        $this->open('/')->assertSee('Lahore')->assertDontSee('Karachi');
        $to = $this->branch($this->tenant, 'KHI', 'Karachi');
        $this->deliver($this->tenant, $this->book($this->tenant, $origin), $origin, $to);
        $this->travel(2)->hours(); // figures are kept for a while
        $this->open('/')->assertSee('Karachi')->assertSeeInOrder(['<dt>parcels delivered</dt>', '<dd>1</dd>'], false);
        $this->open('/branches')->assertSee('KHI office');
    }

    public function test_contact_form(): void
    {
        $send = fn (array $change = []) => $this->call_('post', $this->url($this->tenant, '/contact'), ['name' => 'Hira', 'email' => 'hira@example.com', 'topic' => 'price', 'message' => 'Forty boxes a month, please.', ...$change]);
        $send(['message' => 'short'])->assertSessionHasErrors('message');
        $send(['website' => 'https://spam.example'])->assertRedirect(); // a program gets the same answer
        $this->assertSame(0, $this->in($this->tenant, fn () => ContactMessage::query()->count()));
        $send()->assertRedirect();
        $message = $this->in($this->tenant, fn () => ContactMessage::query()->sole());
        $this->asOwner()->call_('get', $this->url($this->tenant, '/app/website/messages'))->assertOk()->assertSee('Forty boxes a month');
        $this->call_('post', $this->url($this->tenant, "/app/website/messages/{$message->ulid}"))->assertRedirect();
        $this->assertNotNull($this->in($this->tenant, fn () => $message->refresh()->handled_at));

        for ($i = 0; $i < 12; $i++) {
            $last = $send();
        }

        $last->assertTooManyRequests();
    }

    public function test_public_prices_are_the_companys_own_rates(): void
    {
        $this->rates($this->tenant);
        $this->in($this->tenant, fn () => app(OperationsSettings::class)->saveSettings(['fuel_percent' => '10', 'tax_percent' => '0']));
        $ask = fn (string $weight, string $to = 'PK') => $this->open("/rates?from_country=PK&from_city=Lahore&to_country={$to}&to_city=Karachi&weight={$weight}");
        $ask('0.8')->assertSee('220.00')->assertSee('Fuel surcharge 10%');
        $ask('7')->assertSee('473.00'); // 350 + 2 × 40, plus fuel
        $ask('abc')->assertSee('Enter a number such as 2.5.');
        $ask('1', 'DE')->assertSee('No online price for this parcel');
    }

    public function test_a_suspended_company_has_no_website(): void
    {
        $this->context()->runAsPlatform(fn () => $this->tenant->forceFill(['status' => 'suspended'])->save());
        $this->assertSame(403, $this->open('/')->getStatusCode());
    }
}
