<?php

namespace App\Modules\Website;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** The one allow-list for text and HTML that a company types in. Applied when saving, and again when showing. */
class SafeHtml
{
    private const TEXT = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote'];

    private const BLOCKS = ['div', 'span', 'section', 'hr', 'small', 'sub', 'sup', 'table', 'caption', 'thead', 'tbody', 'tr', 'dl', 'dt', 'dd', 'figure', 'figcaption', 'details', 'summary'];

    private static ?HtmlSanitizer $rich = null;

    private static ?HtmlSanitizer $custom = null;

    /** What the text editor produces. */
    public static function rich(string $html): string
    {
        self::$rich ??= new HtmlSanitizer(self::base());

        return self::$rich->sanitize($html);
    }

    /** The custom HTML section: more structure, still no scripts, styles, frames or forms. */
    public static function custom(string $html): string
    {
        if (self::$custom === null) {
            $config = self::base();

            foreach (self::BLOCKS as $tag) {
                $config = $config->allowElement($tag);
            }

            $config = $config->allowElement('th', ['scope', 'colspan', 'rowspan'])->allowElement('td', ['colspan', 'rowspan'])
                ->allowElement('img', ['src', 'alt', 'width', 'height'])->allowRelativeMedias()->allowMediaSchemes([]);
            self::$custom = new HtmlSanitizer($config);
        }

        return self::$custom->sanitize($html);
    }

    /** An address on this site, a "page:kind" reference, or a web, mail or phone link. Everything else becomes null. */
    public static function link(?string $link): ?string
    {
        $link = trim((string) $link);

        return match (true) {
            preg_match('/^page:[a-z-]+\z/', $link) === 1 => $link,
            preg_match('#^/(?![/\\\\])[^\s<>"\\\\]*\z#', $link) === 1 => $link,
            preg_match('#^https?://[^\s<>"\\\\]+\z#i', $link) === 1 => $link,
            preg_match('/^(mailto|tel):[^\s<>"]+\z/i', $link) === 1 => $link,
            default => null,
        };
    }

    private static function base(): HtmlSanitizerConfig
    {
        $config = (new HtmlSanitizerConfig)->allowRelativeLinks()->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
            ->allowElement('a', ['href', 'title'])->withMaxInputLength(100000);

        foreach (self::TEXT as $tag) {
            $config = $config->allowElement($tag);
        }

        return $config;
    }
}
