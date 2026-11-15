<?php

namespace Proteo\DrupalBackend\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Proteo\DrupalBackend\Http\PageAlternates;

class SearchPageController extends Controller
{
    /**
     * The view hosts the search component; the controller fetches nothing itself.
     */
    public function __invoke(PageAlternates $pages): View
    {
        $alternates = $pages->forRoute();
        $pages->set($alternates);

        return view()->first(['search', 'drupal::search'], ['alternates' => $alternates]);
    }
}
