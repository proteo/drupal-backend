<?php

namespace Proteo\DrupalBackend\Http;

use Proteo\DrupalBackend\Content\Alternate;
use Proteo\DrupalBackend\Content\Entity;
use Proteo\DrupalBackend\Content\ProvidesSeo;
use Proteo\DrupalBackend\Descriptor\ContentType;
use Proteo\DrupalBackend\Search\PlainText;
use RalphJSmit\Laravel\SEO\Support\AlternateTag;
use RalphJSmit\Laravel\SEO\Support\SEOData;

/**
 * Page metadata for an item: the entity's own, else from the type's `seo` map.
 */
class SeoFactory
{
    public function for(Entity $entity, ContentType $type): ?object
    {
        if ($entity instanceof ProvidesSeo) {
            return $this->fillLanguage($entity->seo(), $entity, $type);
        }

        // ralphjsmit/laravel-seo is suggested, not required.
        if ($type->seo === null || ! class_exists(SEOData::class)) {
            return null;
        }

        $seo = $type->seo;

        return $this->fillLanguage(new SEOData(
            title: $this->text($entity, $seo->title),
            description: ($description = $this->text($entity, $seo->description)) === null
                ? null
                : PlainText::excerpt($description, $seo->descriptionMax),
            author: $this->text($entity, $seo->author),
            image: $this->text($entity, $seo->image),
            url: $entity->url(),
        ), $entity, $type);
    }

    /**
     * Fills `locale`, `canonical_url` and `alternates` where the metadata leaves them null, so an entity's own
     * `seo()` wins. The canonical is the page's own URL in its served language, never another language's.
     * `alternates` has every language version, itself included, and `x-default` for the site's default language.
     */
    private function fillLanguage(?object $seo, Entity $entity, ContentType $type): ?object
    {
        if (! $seo instanceof SEOData || ! class_exists(AlternateTag::class)) {
            return $seo;
        }

        $seo->locale ??= $entity->language();

        if ($entity->path !== null) {
            $seo->canonical_url ??= $entity->url();
        }

        $versions = $entity->alternates();

        if ($seo->alternates === null && $versions !== []) {
            $tags = array_map(fn (Alternate $version): AlternateTag => new AlternateTag($version->hreflang, $version->url), $versions);
            $default = array_find($versions, fn (Alternate $version): bool => $type->siteLocalization->isDefault($version->locale));

            if ($default !== null) {
                $tags[] = new AlternateTag('x-default', $default->url);
            }

            $seo->alternates = $tags;
        }

        return $seo;
    }

    /**
     * Only plain strings feed the metadata; a relation or missing field is left out.
     */
    private function text(Entity $entity, ?string $name): ?string
    {
        if ($name === null || ! $entity->has($name)) {
            return null;
        }

        $value = $entity->get($name);

        return is_string($value) && $value !== '' ? html_entity_decode($value) : null;
    }
}
