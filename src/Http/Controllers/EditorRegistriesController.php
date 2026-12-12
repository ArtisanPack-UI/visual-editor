<?php

/**
 * Editor registries controller.
 *
 * Serves the registries the editor's Blade mounts stamp as `data-*`
 * attributes — content types, Query Loop post types and taxonomies — for
 * hosts that render their own mount element (an Inertia or SPA admin,
 * for one) and don't stamp them. The editor fetches this once before it
 * loads, for whichever of the attributes its mount is missing, so the
 * Single Content variations and the Query Loop's post-type picker and
 * Filters panel list the host's content types either way (#1238).
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.22.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditor\Http\Controllers;

use ArtisanPackUI\VisualEditor\Resources\ContentTypeRegistry;
use ArtisanPackUI\VisualEditor\Resources\QueryPostTypeRegistry;
use ArtisanPackUI\VisualEditor\Resources\TaxonomyRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

class EditorRegistriesController extends Controller
{
	/**
	 * Returns the content-type, query post-type and taxonomy registries.
	 *
	 * @since 1.22.1
	 *
	 * @return JsonResponse `{ contentTypes, queryPostTypes, taxonomies }`, each in
	 *                      the shape its `data-*` attribute carries.
	 */
	public function index(): JsonResponse
	{
		return response()->json( [
			'contentTypes'   => ContentTypeRegistry::resolve(),
			'queryPostTypes' => QueryPostTypeRegistry::resolve(),
			'taxonomies'     => TaxonomyRegistry::fromConfig(),
		] );
	}
}
