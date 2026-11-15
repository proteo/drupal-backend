<?php

namespace Proteo\DrupalBackend\Client;

use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Descriptor\Source;
use Proteo\DrupalBackend\Exceptions\DrupalBadResponse;
use Proteo\DrupalBackend\Exceptions\DrupalNotFound;

/**
 * The Decoupled Router protocol: how an alias is asked for and how Drupal's answer reads.
 *
 * The client builds the request and parses the answer; test fakes recognise the request and compose the
 * answer. Both sides are defined here, so they cannot drift apart.
 */
final class DecoupledRouter
{
    private const string ENDPOINT = '/router/translate-path';

    /**
     * The request that asks where an alias leads. A language prefix goes before the endpoint and never inside
     * `path`: Drupal resolves an alias only through the prefix of its own language.
     *
     * @param  string  $prefix  The fetch prefix, empty for the Source's default language.
     */
    public static function translateUrl(string $baseUrl, string $alias, string $prefix = ''): string
    {
        return $baseUrl.($prefix === '' ? '' : '/'.$prefix).self::ENDPOINT.'?path='.str_replace('%2F', '/', rawurlencode($alias));
    }

    /**
     * Whether a request URL is a path translation.
     */
    public static function isTranslation(string $url): bool
    {
        return str_contains(urldecode($url), 'translate-path');
    }

    /**
     * The alias a path translation asks about.
     */
    public static function aliasIn(string $url): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query['path']) && is_string($query['path']) ? $query['path'] : null;
    }

    /**
     * What an answer says its alias points to.
     *
     * @param  array<string, mixed>  $payload  The decoded answer.
     * @param  string  $url  The request, for the error context.
     * @param  string  $jsonapiPath  The Source's JSON:API root, which the individual link is relative to.
     * @param  string  $prefix  The fetch prefix the request went through; Drupal's link repeats it before the root.
     *
     * @throws DrupalNotFound When the alias leads to no resource.
     * @throws DrupalBadResponse When the answer is not what the protocol says.
     */
    public static function parse(array $payload, string $url, string $jsonapiPath, string $prefix = ''): ResolvedPath
    {
        $individual = $payload['jsonapi']['individual'] ?? null;
        if (! is_string($individual) || $individual === '') {
            throw new DrupalNotFound(['url' => $url, 'reason' => 'no resource for path']);
        }

        // The link is absolute; only its path under the JSON:API root matters.
        $path = (string) parse_url($individual, PHP_URL_PATH);
        $root = $prefix === '' || str_starts_with($path, $jsonapiPath.'/') ? $jsonapiPath.'/' : '/'.$prefix.$jsonapiPath.'/';
        $resourceName = $payload['jsonapi']['resourceName'] ?? null;
        $bundle = $payload['entity']['bundle'] ?? null;

        if (! str_starts_with($path, $root) || ! is_string($resourceName) || ! is_string($bundle)) {
            throw new DrupalBadResponse(['url' => $url, 'reason' => 'unexpected path translation']);
        }

        return new ResolvedPath(substr($path, strlen($root)), $resourceName, $bundle);
    }

    /**
     * What Drupal answers when an alias leads to an entity of the type.
     *
     * @return array<string, mixed>
     */
    public static function answer(ContentType $type, Source $source, string $uuid): array
    {
        return [
            'resolved' => $source->baseUrl.'/'.$type->key,
            'entity' => ['type' => $type->entityType, 'bundle' => $type->bundle, 'id' => $uuid],
            'jsonapi' => [
                'individual' => $source->baseUrl.$source->jsonapiPath.'/'.$type->collectionPath.'/'.$uuid,
                'resourceName' => $type->resourceType(),
            ],
        ];
    }
}
