<?php

namespace App\Modules\Website;

use App\Tenancy\Files\StoredFile;
use Illuminate\Validation\ValidationException;

/**
 * The building blocks of a page. The page builder draws its form from this
 * list, saving checks against it, and each type has a template of the same
 * name in resources/views/site/sections.
 */
class SectionCatalogue
{
    public const ICONS = ['box-seam', 'truck', 'globe2', 'lightning-charge', 'cash-coin', 'cart3', 'building', 'shield-check', 'geo-alt', 'clock', 'headset', 'arrow-repeat', 'airplane', 'house-door', 'file-earmark-text', 'people'];

    /** Where a figure comes from. All but "typed" are counted from the company's records. */
    public const FIGURES = ['typed' => 'I type the number', 'delivered' => 'Shipments delivered', 'branches' => 'Open branches', 'cities' => 'Cities we deliver to', 'merchants' => 'Active merchants', 'on_time' => 'Delivered on time, last 90 days'];

    /** @return array<string, array{label: string, icon: string, help: string, fields: array<string, array<string, mixed>>}> */
    public static function all(): array
    {
        $text = fn (string $label, int $max = 120, bool $required = false) => ['type' => 'text', 'label' => $label, 'max' => $max, 'required' => $required];
        $lines = fn (string $label, int $max = 400) => ['type' => 'lines', 'label' => $label, 'max' => $max];
        $link = fn (string $label) => ['type' => 'link', 'label' => $label];
        $heading = $text('Heading');
        $image = ['type' => 'image', 'label' => 'Image'];
        $section = fn (string $label, string $icon, string $help, array $fields) => compact('label', 'icon', 'help', 'fields');

        return [
            'hero' => $section('Opening with tracking', 'window', 'Large heading with the tracking, price and booking panel.', [
                'heading' => $text('Heading', 90, true), 'text' => $lines('Text', 220), 'image' => $image,
            ]),
            'banners' => $section('Banners', 'megaphone', 'The banners that are showing now, from Website, Banners.', ['heading' => $heading]),
            'services' => $section('Service list', 'grid', 'Services with an icon, a short text and a link.', [
                'heading' => $heading, 'text' => $lines('Text'),
                'items' => ['type' => 'items', 'label' => 'Services', 'item' => 'Service', 'max' => 12, 'fields' => [
                    'icon' => ['type' => 'select', 'label' => 'Icon', 'options' => array_combine(self::ICONS, array_map(fn ($i) => ucfirst(str_replace('-', ' ', $i)), self::ICONS))],
                    'title' => $text('Name', 80, true), 'text' => $lines('Text', 240), 'link' => $link('Link'),
                ]],
            ]),
            'steps' => $section('Steps', 'list-ol', 'How something works, in order.', [
                'heading' => $heading, 'text' => $lines('Text'),
                'items' => ['type' => 'items', 'label' => 'Steps', 'item' => 'Step', 'max' => 8, 'fields' => ['title' => $text('Title', 80, true), 'text' => $lines('Text', 300)]],
            ]),
            'text' => $section('Text', 'text-left', 'Paragraphs, headings and lists.', ['heading' => $heading, 'body' => ['type' => 'rich', 'label' => 'Text']]),
            'media' => $section('Text with image', 'layout-split', 'Text beside a picture.', [
                'heading' => $heading, 'body' => ['type' => 'rich', 'label' => 'Text'], 'image' => $image, 'alt' => $text('What the image shows', 160),
                'side' => ['type' => 'select', 'label' => 'Image is', 'options' => ['end' => 'After the text', 'start' => 'Before the text']],
            ]),
            'stats' => $section('Figures', '123', 'Company figures. Counted ones are always true to your records and hide while they are zero.', [
                'heading' => $heading,
                'items' => ['type' => 'items', 'label' => 'Figures', 'item' => 'Figure', 'max' => 6, 'fields' => [
                    'source' => ['type' => 'select', 'label' => 'Number', 'options' => self::FIGURES], 'value' => $text('Typed number', 20), 'label' => $text('What it counts', 60, true),
                ]],
            ]),
            'coverage' => $section('Delivery coverage', 'map', 'Cities you deliver to, from your branches.', ['heading' => $heading, 'text' => $lines('Text')]),
            'testimonials' => $section('Customer voices', 'chat-quote', 'Quotes from Website, Testimonials.', ['heading' => $heading]),
            'faqs' => $section('Questions', 'question-circle', 'Answers from Website, Questions.', ['heading' => $heading, 'topic' => $text('Only this topic', 80)]),
            'contact' => $section('Contact details', 'telephone', 'Phone, email, address and opening hours.', ['heading' => $heading, 'text' => $lines('Text')]),
            'cta' => $section('Call to action', 'hand-index', 'One sentence and a button.', ['heading' => $text('Heading', 120, true), 'text' => $lines('Text', 240), 'button' => $text('Button', 40), 'link' => $link('Link')]),
            'html' => $section('Custom HTML', 'code-slash', 'Your own HTML. Scripts, styles, frames and forms are removed.', ['body' => ['type' => 'html', 'label' => 'HTML']]),
        ];
    }

    /**
     * Checks and cleans what the builder sent. Unknown keys disappear.
     *
     * @param  array<int, mixed>  $sections
     * @return list<array{type: string, is_visible: bool, content: array<string, mixed>}>
     */
    public static function clean(array $sections): array
    {
        $errors = [];
        $images = [];
        $clean = [];

        foreach (array_values($sections) as $i => $section) {
            $definition = is_array($section) && is_string($section['type'] ?? null) ? (self::all()[$section['type']] ?? null) : null;

            if ($definition === null) {
                $errors["sections.{$i}"] = __('This kind of section does not exist.');

                continue;
            }

            $clean[] = [
                'type' => $section['type'], 'is_visible' => (bool) ($section['is_visible'] ?? true),
                'content' => self::fields($definition['fields'], (array) ($section['content'] ?? []), "sections.{$i}", $errors, $images),
            ];
        }

        $known = $images === [] ? [] : StoredFile::query()->where('kind', 'website')->whereIn('ulid', $images)->pluck('ulid')->all();

        foreach (array_diff($images, $known) as $key => $gone) {
            $errors[$key] = __('This image no longer exists. Choose another.');
        }

        return $errors === [] ? $clean : throw ValidationException::withMessages($errors);
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $given
     * @param  array<string, mixed>  $errors
     * @param  array<string, string>  $images
     * @return array<string, mixed>
     */
    private static function fields(array $fields, array $given, string $path, array &$errors, array &$images): array
    {
        $clean = [];

        foreach ($fields as $name => $field) {
            $value = $given[$name] ?? null;
            $key = "{$path}.{$name}";

            if ($field['type'] === 'items') {
                $clean[$name] = [];

                foreach (array_slice(array_values(is_array($value) ? $value : []), 0, $field['max']) as $n => $item) {
                    $clean[$name][] = self::fields($field['fields'], is_array($item) ? $item : [], "{$key}.{$n}", $errors, $images);
                }

                continue;
            }

            $value = is_scalar($value) ? trim((string) $value) : '';
            $max = $field['max'] ?? ($field['type'] === 'rich' || $field['type'] === 'html' ? 40000 : 300);

            if (mb_strlen($value) > $max) {
                $errors[$key] = __('This text is too long. Up to :max characters fit.', ['max' => number_format($max)]);
            } elseif ($value === '' && ($field['required'] ?? false)) {
                $errors[$key] = __('":field" cannot be empty.', ['field' => __($field['label'])]);
            }

            $clean[$name] = match ($field['type']) {
                'rich' => SafeHtml::rich($value),
                'html' => SafeHtml::custom($value),
                'select' => array_key_exists($value, $field['options']) ? $value : array_key_first($field['options']),
                default => $value === '' ? null : $value,
            };

            if ($field['type'] === 'link' && $value !== '' && ($clean[$name] = SafeHtml::link($value)) === null) {
                $errors[$key] = __('Enter a full address such as https://example.com, or start with / for a page of this site.');
            }

            if ($field['type'] === 'image' && $value !== '') {
                $images[$key] = $value;
            }
        }

        return $clean;
    }
}
