<?php

namespace App\Modules\Website;

use App\Core\Support\LocalTime;
use App\Modules\Website\Models\Faq;
use App\Modules\Website\Models\SiteEntry;
use App\Modules\Website\Models\Testimonial;
use App\Modules\Website\Models\WebsiteBanner;
use App\Tenancy\Files\StoredFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** The three short lists of the website. One screen serves them all. */
class SiteLists
{
    /** @return array<string, array{model: class-string<SiteEntry>, title: string, one: string, text: string, main: string, icon: string}> */
    public static function all(): array
    {
        return [
            'banners' => ['model' => WebsiteBanner::class, 'title' => 'Banners', 'one' => 'banner', 'text' => 'Offers and announcements. They show where a page has the Banners section, between the dates you set.', 'main' => 'heading', 'icon' => 'megaphone'],
            'testimonials' => ['model' => Testimonial::class, 'title' => 'Testimonials', 'one' => 'testimonial', 'text' => 'What customers said about you. Ask them before you publish their name.', 'main' => 'author', 'icon' => 'chat-quote'],
            'faqs' => ['model' => Faq::class, 'title' => 'Questions', 'one' => 'question', 'text' => 'Questions and answers for the FAQ page and the Questions section.', 'main' => 'question', 'icon' => 'question-circle'],
        ];
    }

    /** @return array<string, mixed> */
    public static function rules(string $list): array
    {
        $common = ['locale' => ['nullable', Rule::in(array_keys(app(Site::class)->locales()))], 'position' => ['required', 'integer', 'min:0', 'max:999'], 'is_active' => ['nullable', 'boolean']];

        return $common + match ($list) {
            'banners' => [
                'heading' => ['required', 'string', 'max:120'], 'text' => ['nullable', 'string', 'max:300'], 'link_label' => ['nullable', 'string', 'max:60', 'required_with:link'],
                'link' => ['nullable', 'string', 'max:300', fn ($a, $v, $fail) => SafeHtml::link($v) === null ? $fail(__('Enter a full address such as https://example.com, or start with / for a page of this site.')) : null],
                'image' => ['nullable', 'string', Rule::exists('stored_files', 'ulid')->where('tenant_id', app(Site::class)->tenant()->id)->where('kind', 'website')],
                'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'], 'ends_at' => ['nullable', 'date_format:Y-m-d\TH:i', 'after:starts_at'],
            ],
            'testimonials' => ['author' => ['required', 'string', 'max:120'], 'role' => ['nullable', 'string', 'max:120'], 'quote' => ['required', 'string', 'max:600']],
            default => ['topic' => ['nullable', 'string', 'max:80'], 'question' => ['required', 'string', 'max:200'], 'answer' => ['required', 'string', 'max:5000']],
        };
    }

    /**
     * @param  array<string, mixed>  $data  checked by rules()
     * @return array<string, mixed> columns
     */
    public static function columns(string $list, array $data): array
    {
        $data['is_active'] = (bool) ($data['is_active'] ?? false);

        if ($list === 'banners') {
            $data['image_file_id'] = ($data['image'] ?? null) ? StoredFile::query()->where('ulid', $data['image'])->value('id') : null;

            foreach (['starts_at', 'ends_at'] as $key) {
                $data[$key] = ($data[$key] ?? null) ? Carbon::parse($data[$key], LocalTime::timezone())->utc() : null;
            }

            unset($data['image']);
        } elseif ($list === 'faqs') {
            $data['answer'] = SafeHtml::rich($data['answer']);
        }

        return $data;
    }
}
