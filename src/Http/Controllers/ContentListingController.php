<?php

namespace Proteo\DrupalBackend\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Http\PageAlternates;

class ContentListingController extends Controller
{
    /**
     * The view hosts the paging component; the controller fetches nothing itself.
     */
    public function __invoke(Request $request, Descriptor $descriptor, PageAlternates $pages): View
    {
        // By name: a localized route also carries a `locale` default, so its parameters are not positional.
        $contentType = (string) $request->route('contentType');
        $type = $descriptor->contentType($contentType);

        $alternates = $pages->forRoute($type, typed: true);
        $pages->set($alternates);

        return view()->first(array_values(array_filter([$type->views['index'] ?? null, $contentType.'.index', 'drupal::index'])), [
            'type' => $type,
            'alternates' => $alternates,
        ]);
    }
}
