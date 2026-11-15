<?php

namespace Proteo\DrupalBackend\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Proteo\DrupalBackend\Content\ContentFetcher;
use Proteo\DrupalBackend\Content\ItemPath;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\PageAlternates;
use Proteo\DrupalBackend\Http\SeoFactory;
use Psr\SimpleCache\InvalidArgumentException;

class ContentItemController extends Controller
{
    /**
     * The route carries the content type key as a default; the alias and each wildcard are read from
     * the route by name, since their number varies per type.
     *
     * @throws InvalidArgumentException
     * @throws \JsonException
     */
    public function __invoke(Request $request, ContentFetcher $fetcher, Descriptor $descriptor, SeoFactory $seo, PageAlternates $pages): View|RedirectResponse
    {
        $contentType = (string) $request->route('contentType');
        $type = $descriptor->contentType($contentType);
        $alias = (string) $request->route('alias');

        $wildcards = [];
        foreach ($type->pathStructure->default->wildcards() as $name) {
            $value = (string) $request->route($name);
            // Checked before any Drupal request: the route only guarantees a single non-empty segment.
            abort_unless(preg_match('{^(?:'.$descriptor->routes->aliasPattern.')$}', $value) === 1, 404);
            $wildcards[$name] = $value;
        }

        $entity = $fetcher->item($contentType, $alias, $wildcards);

        // Requested by system path, but the item has since gained an alias: that is its canonical URL.
        if ($wildcards === [] && ItemPath::isSystem($alias) && ! ItemPath::isSystem((string) $entity->path)) {
            return redirect($entity->url(), 301);
        }

        // Package variables come after the bound entities, so they win on a name collision.
        $bound = [];
        foreach (array_keys($wildcards) as $name) {
            $bound[$name] = $entity->bound($name);
        }

        $alternates = $entity->alternates();
        $pages->set($alternates);

        // The project's own view wins over the package default.
        return view()->first(array_values(array_filter([$type->views['item'] ?? null, $contentType.'.item', 'drupal::item'])), [
            ...$bound,
            $contentType => $entity,
            'entity' => $entity,
            'type' => $type,
            'seo' => $seo->for($entity, $type),
            'alternates' => $alternates,
        ]);
    }
}
