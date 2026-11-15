<?php

namespace Proteo\DrupalBackend\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\PageAlternates;
use Proteo\DrupalBackend\Http\SeoFactory;
use Psr\SimpleCache\InvalidArgumentException;

class ContentPageController extends Controller
{
    /**
     * A Page is fetched by its slug and rendered by `pages.{slug}`. The route
     * carries the content type key and the slug as defaults.
     *
     * @throws InvalidArgumentException
     * @throws \JsonException
     */
    public function __invoke(Request $request, ContentFetcher $fetcher, Descriptor $descriptor, SeoFactory $seo, PageAlternates $pages): View
    {
        // By name: a localized route also carries a `locale` default, so its parameters are not positional.
        $contentType = (string) $request->route('contentType');
        $slug = (string) $request->route('slug');
        $type = $descriptor->contentType($contentType);
        $entity = $fetcher->item($contentType, $slug);

        // A Page entity's own translations decide; a locale it lacks is omitted, not linked to a 404. Without any
        // (an entity that is not localized, or one without translations) the route in each language is offered.
        $alternates = $entity->alternates() ?: $pages->forRoute($type, typed: true);
        $pages->set($alternates);

        return view()->first(['pages.'.$slug, 'drupal::page'], [
            $contentType => $entity,
            'entity' => $entity,
            'type' => $type,
            'seo' => $seo->for($entity, $type),
            'alternates' => $alternates,
        ]);
    }
}
