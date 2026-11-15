<?php

namespace Proteo\DrupalBackend\Validation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Cache\DrupalManager;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Source;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalException;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;

/**
 * Live checks of a localized Source, cheapest first: the language roots, then one sample of each localized type per
 * language. A language whose root fails is skipped alone; the caller has already dropped a Source it cannot reach.
 */
final class LocalizationChecks
{
    /** Codes tried as a language the Source does not serve; the first one it does not declare is used. */
    private const array UNKNOWN_PREFIXES = ['zz', 'zy', 'zx'];

    /** Items per sample page, so a stray foreign item in the filtered listing is likely to show. */
    private const int SAMPLE = 5;

    public function __construct(
        private readonly Descriptor $descriptor,
        private readonly DrupalManager $drupal,
    ) {}

    /**
     * @param  array<string, ContentType>  $types  The Source's content types.
     * @return list<CheckResult>
     */
    public function run(Source $source, array $types): array
    {
        $localization = $source->localization;

        if (! $localization->enabled) {
            return [];
        }

        $results = [];
        $usable = [];

        foreach ($localization->languages as $code) {
            $root = $this->languageRoot($source, $code);
            $results[] = $root;

            if ($root->status !== CheckStatus::Fail) {
                $usable[] = $code;
            }
        }

        $results[] = $this->unknownPrefix($source);

        foreach (array_filter($types, fn (ContentType $type): bool => $type->localized) as $type) {
            foreach ($usable as $code) {
                array_push($results, ...$this->sample($source, $type, $code));
            }
        }

        return $results;
    }

    /**
     * The default language is served without its prefix, so its own prefix must be a 404; any other language
     * must answer under its prefix.
     */
    private function languageRoot(Source $source, string $code): CheckResult
    {
        $scope = "source:$source->name";
        $check = "Language root ($code)";
        $default = $source->localization->isDefault($code);
        $url = $source->baseUrl.'/'.$code.$source->jsonapiPath;
        $contract = 'contract section "Sources"';

        try {
            $status = $this->status($source, $url);
        } catch (ConnectionException) {
            return new CheckResult(CheckStatus::Fail, $scope, $check, "$url answers", 'connection failed', "Check the language negotiation of the Source; $contract.");
        }

        if ($default) {
            return $status === 404
                ? new CheckResult(CheckStatus::Pass, $scope, $check, "default language: $url is a 404", 'ok')
                : new CheckResult(CheckStatus::Fail, $scope, $check, "default language `$code` has no prefix: $url is a 404", "HTTP $status", "Drupal serves the default language under its own prefix; set its URL prefix to empty in the language negotiation settings; $contract.");
        }

        return $status === 200
            ? new CheckResult(CheckStatus::Pass, $scope, $check, "$url answers", 'ok')
            : new CheckResult(CheckStatus::Fail, $scope, $check, "$url answers", "HTTP $status", "Enable `$code` in Drupal and set its URL prefix to `$code`; $contract.");
    }

    /**
     * A prefix for a language the Source does not serve should be a 404; anything else means a language is
     * enabled in Drupal that the descriptor does not list.
     */
    private function unknownPrefix(Source $source): CheckResult
    {
        $scope = "source:$source->name";
        $code = array_find(self::UNKNOWN_PREFIXES, fn (string $candidate): bool => ! in_array($candidate, $source->localization->languages, true)) ?? 'zz';
        $url = $source->baseUrl.'/'.$code.$source->jsonapiPath;

        try {
            $status = $this->status($source, $url);
        } catch (ConnectionException) {
            return new CheckResult(CheckStatus::Warn, $scope, 'Unknown language prefix', "$url is a 404", 'connection failed');
        }

        return $status === 404
            ? new CheckResult(CheckStatus::Pass, $scope, 'Unknown language prefix', "$url is a 404", 'ok')
            : new CheckResult(CheckStatus::Warn, $scope, 'Unknown language prefix', "$url is a 404", "HTTP $status", 'Drupal answers under a prefix the descriptor does not list; the configured languages must be exactly the Source\'s `languages`; contract section "Sources".');
    }

    /**
     * One sample of a localized type in a language: the filtered listing, then its first item's language data and alias.
     *
     * @return list<CheckResult>
     */
    private function sample(Source $source, ContentType $type, string $code): array
    {
        $contract = "contract section \"Content type `$type->key`\"";
        $prefix = $source->localization->prefixFor($code);
        $client = $this->drupal->client($source, $prefix);
        $expected = "`filter[langcode]=$code` lists only $code items";

        try {
            $items = $client->collection($type->collectionPath, ['filter[langcode]' => $code], self::SAMPLE)->data();
        } catch (DrupalException $e) {
            return [new CheckResult(CheckStatus::Fail, $type->key, "Language $code: listing", $expected, $this->describe($e), "Expose `langcode` and allow filtering on it, and check the `$code` prefix; $contract.")];
        }

        $items = array_values(array_filter($items, is_array(...)));

        if ($items === []) {
            return [new CheckResult(CheckStatus::Warn, $type->key, "Language $code: listing", 'at least one item to inspect', "no content in $code", "Translate a sample item into $code so its language data can be checked.")];
        }

        $foreign = array_values(array_unique(array_map(fn (array $item): string => (string) ($item['attributes']['langcode'] ?? 'none'), array_filter($items, fn (array $item): bool => ($item['attributes']['langcode'] ?? null) !== $code))));

        $results = [$foreign === []
            ? new CheckResult(CheckStatus::Pass, $type->key, "Language $code: listing", $expected, 'ok')
            : new CheckResult(CheckStatus::Fail, $type->key, "Language $code: listing", $expected, 'items in '.implode(', ', $foreign), "The filter is ignored or `langcode` is not exposed; $contract.")];

        array_push($results, ...$this->translations($source, $type, $code, $items[0]), ...$this->alias($source, $type, $code, $items[0]));

        return $results;
    }

    /**
     * The item carries `langcode` and a `translations` list with its own language and every language it is served
     * in. Drupal serves a language it has no translation for in another one, so the language an item answers in
     * under each other prefix says whether it exists there.
     *
     * @param  array<string, mixed>  $item
     * @return list<CheckResult>
     */
    private function translations(Source $source, ContentType $type, string $code, array $item): array
    {
        $check = "Language $code: translations";
        $expected = '`langcode` and `translations` listing every language of the item';
        $hint = "Expose `translations` with every translation including the original, and `langcode`; contract section \"Content type `$type->key`\".";
        $attributes = $item['attributes'] ?? [];

        if (! array_key_exists('langcode', $attributes) || ! array_key_exists('translations', $attributes)) {
            return [new CheckResult(CheckStatus::Fail, $type->key, $check, $expected, 'missing '.implode(' and ', array_keys(array_diff_key(['langcode' => 1, 'translations' => 1], $attributes))), $hint)];
        }

        $listed = $this->listed($attributes['translations']);

        $existsIn = [$code];

        foreach ($source->localization->languages as $other) {
            if ($other !== $code && $this->servedIn($source, $type, (string) ($item['id'] ?? ''), $other)) {
                $existsIn[] = $other;
            }
        }

        $missing = array_values(array_diff($existsIn, $listed));

        return [$missing === []
            ? new CheckResult(CheckStatus::Pass, $type->key, $check, $expected, 'ok ('.implode(', ', $existsIn).')')
            : new CheckResult(CheckStatus::Fail, $type->key, $check, $expected, 'translations lack '.implode(', ', $missing), $hint)];
    }

    /**
     * The language codes a `translations` attribute names, whether it is keyed by code or lists them.
     *
     * @return list<string>
     */
    private function listed(mixed $translations): array
    {
        $codes = [];

        foreach ((array) $translations as $key => $value) {
            $codes[] = strtolower((string) (is_string($key) ? $key : (is_array($value) ? ($value['langcode'] ?? '') : $value)));
        }

        return $codes;
    }

    /**
     * Whether Drupal answers the item in the language under that language's prefix.
     */
    private function servedIn(Source $source, ContentType $type, string $id, string $code): bool
    {
        if ($id === '') {
            return false;
        }

        try {
            $resource = $this->drupal->client($source, $source->localization->prefixFor($code))->item($type->collectionPath, $id)->data();
        } catch (DrupalException) {
            return false;
        }

        return strtolower((string) ($resource['attributes']['langcode'] ?? '')) === $code;
    }

    /**
     * The sample's alias, without any language prefix, must resolve at the prefixed router to the type.
     *
     * @param  array<string, mixed>  $item
     * @return list<CheckResult>
     */
    private function alias(Source $source, ContentType $type, string $code, array $item): array
    {
        if (! $type->hasAlias()) {
            return [];
        }

        $itemPath = $type->itemPath();

        try {
            $alias = $itemPath->alias($item);
            $internalId = $itemPath->internalId($item);
        } catch (DrupalBadResponse) {
            return [];
        }

        $path = $alias ?? ($internalId === null ? null : $itemPath->systemPath($internalId));

        if ($path === null) {
            return [];
        }

        // Drupal's path field is unprefixed, but a prefixed alias must not be sent through the prefixed router twice.
        $prefix = $source->localization->prefixFor($code);
        $path = $prefix !== '' && str_starts_with(strtolower($path), "/$prefix/") ? substr($path, strlen($prefix) + 1) : $path;
        $check = "Language $code: Decoupled Router";
        $expected = "`$path` resolves at the `$code` router";

        try {
            $resolved = $this->drupal->client($source, $prefix)->resolvePath($path);
        } catch (DrupalNotFound) {
            return [new CheckResult(CheckStatus::Fail, $type->key, $check, $expected, 'not found', "Resolve aliases through the prefixed endpoint `/<prefix>/router/translate-path`; contract section \"Content type `$type->key`\".")];
        } catch (DrupalException $e) {
            return [new CheckResult(CheckStatus::Fail, $type->key, $check, $expected, $this->describe($e), "Enable Decoupled Router and check the `$code` prefix; contract section \"Required modules\".")];
        }

        return [$resolved->resourceName === $type->resourceType() && $resolved->bundle === $type->bundle
            ? new CheckResult(CheckStatus::Pass, $type->key, $check, $expected, 'resolved')
            : new CheckResult(CheckStatus::Fail, $type->key, $check, $type->resourceType(), "$resolved->resourceName ($resolved->bundle)", 'The alias resolved to another resource type under this language.')];
    }

    /**
     * @throws ConnectionException
     */
    private function status(Source $source, string $url): int
    {
        $http = $this->descriptor->http->with($source->overrides, "sources.$source->name");

        return Http::timeout($http->timeout)->connectTimeout($http->connectTimeout)->get($url)->status();
    }

    private function describe(DrupalException $e): string
    {
        return match (true) {
            $e instanceof DrupalNotFound => 'not found or forbidden',
            $e instanceof DrupalBadResponse => 'rejected by Drupal',
            default => 'unavailable',
        };
    }
}
