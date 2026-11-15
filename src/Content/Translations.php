<?php

namespace Proteo\DrupalBackend\Content;

/**
 * The `translations` attribute of an item: the languages it exists in, with each translation's path. Drupal's
 * module may key it by language code (`{es: {path: '/es/hola'}}`, or the bare path) or list entries carrying
 * `langcode`; both read the same here.
 */
final readonly class Translations
{
    /**
     * @param  array<string, ?string>  $paths  Language code to the path as Drupal sent it, null when it sent none.
     */
    private function __construct(private array $paths) {}

    public static function from(mixed $attribute): self
    {
        $paths = [];

        foreach (is_array($attribute) ? $attribute : [] as $key => $entry) {
            $code = is_string($key) ? $key : (is_array($entry) ? ($entry['langcode'] ?? null) : $entry);

            if (! is_string($code) || $code === '') {
                continue;
            }

            $path = is_array($entry) ? ($entry['path'] ?? null) : (is_string($key) ? $entry : null);
            $paths[strtolower($code)] = is_string($path) && $path !== '' ? $path : null;
        }

        return new self($paths);
    }

    /**
     * @return list<string>
     */
    public function codes(): array
    {
        return array_keys($this->paths);
    }

    /**
     * Language code to the translation's path without Drupal's `/{code}` prefix; a translation without a path is left out.
     *
     * @return array<string, string>
     */
    public function paths(): array
    {
        $paths = [];

        foreach ($this->paths as $code => $path) {
            if ($path === null) {
                continue;
            }

            $path = '/'.ltrim($path, '/');
            $lower = strtolower($path);
            $paths[$code] = $lower === "/$code" ? '/' : (str_starts_with($lower, "/$code/") ? substr($path, strlen($code) + 1) : $path);
        }

        return $paths;
    }
}
