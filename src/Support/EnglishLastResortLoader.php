<?php

namespace Proteo\DrupalBackend\Support;

use Illuminate\Contracts\Translation\Loader;

/**
 * Puts the package's English strings under whatever the translator loads for the `drupal` namespace, so a key
 * missing in a locale (and in the application's `fallback_locale`) still reads as English, never as the bare key.
 * The application's `fallback_locale` is not touched.
 *
 * @internal
 */
final class EnglishLastResortLoader implements Loader
{
    public function __construct(private readonly Loader $inner, private readonly string $englishPath) {}

    public function load($locale, $group, $namespace = null): array
    {
        $lines = $this->inner->load($locale, $group, $namespace);

        if ($namespace !== 'drupal' || $locale === 'en' || ! is_file($file = "$this->englishPath/$group.php")) {
            return $lines;
        }

        return array_replace_recursive(require $file, $lines);
    }

    public function addNamespace($namespace, $hint): void
    {
        $this->inner->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path): void
    {
        $this->inner->addJsonPath($path);
    }

    public function namespaces(): array
    {
        return $this->inner->namespaces();
    }
}
