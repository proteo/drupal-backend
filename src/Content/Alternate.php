<?php

namespace Proteo\DrupalBackend\Content;

/**
 * One language version of a page, as a switcher or `hreflang` tag needs it. The site owns labels and markup.
 */
final readonly class Alternate
{
    /**
     * @param  string  $locale  The site's language code, lowercase: Drupal langcode, URL prefix and `lang` attribute.
     * @param  string  $hreflang  The same code in BCP 47 casing (`pt-BR`).
     * @param  string  $url  Query-free: what `hreflang`, `x-default` and the canonical use.
     * @param  string  $switchUrl  The URL a switcher links to: `url` plus the current query minus `page` on search and listing pages.
     * @param  bool  $current  Whether this is the language of the page being served.
     */
    public function __construct(
        public string $locale,
        public string $hreflang,
        public string $url,
        public string $switchUrl,
        public bool $current,
    ) {}

    public static function make(string $locale, string $url, bool $current, ?string $switchUrl = null): self
    {
        return new self($locale, self::bcp47($locale), $url, $switchUrl ?? $url, $current);
    }

    /**
     * `pt-br` becomes `pt-BR`, `zh-hant` `zh-Hant`: language lowercase, a two-letter region upper, a four-letter script title-cased.
     */
    public static function bcp47(string $code): string
    {
        $parts = explode('-', strtolower($code));

        return implode('-', array_map(fn (string $part, int $position): string => match (true) {
            $position === 0 => $part,
            strlen($part) === 2 && ctype_alpha($part) => strtoupper($part),
            strlen($part) === 4 && ctype_alpha($part) => ucfirst($part),
            default => $part,
        }, $parts, array_keys($parts)));
    }
}
