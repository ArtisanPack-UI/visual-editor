<?php

/**
 * Visual Editor API routes.
 *
 * JSON endpoints consumed by the React editor. Loaded by the service provider
 * under the `/visual-editor/api` prefix with the middleware stack configured
 * at `artisanpack.visual-editor.api.middleware`.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditor
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

use ArtisanPackUI\VisualEditor\Http\Controllers\Adapters\CmsFramework\PageController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Adapters\CmsFramework\PostController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Ai\AiController;
use ArtisanPackUI\VisualEditor\Http\Controllers\AttachmentController;
use ArtisanPackUI\VisualEditor\Http\Controllers\BindingResolveController;
use ArtisanPackUI\VisualEditor\Http\Controllers\BindingSourcesController;
use ArtisanPackUI\VisualEditor\Http\Controllers\BlockPreviewController;
use ArtisanPackUI\VisualEditor\Http\Controllers\BusinessInfoController;
use ArtisanPackUI\VisualEditor\Http\Controllers\DynamicContent\DynamicContentResolveController;
use ArtisanPackUI\VisualEditor\Http\Controllers\DynamicContent\DynamicContentSourcesController;
use ArtisanPackUI\VisualEditor\Http\Controllers\DynamicContent\SnippetController;
use ArtisanPackUI\VisualEditor\Http\Controllers\EditorRegistriesController;
use ArtisanPackUI\VisualEditor\Http\Controllers\EntitySearchController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Fonts\FontLibraryController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Icon\IconSearchController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Icon\IconSetsController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Icon\IconSetsManagementController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Icon\IconSvgController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Icon\IconSvgSanitizeController;
use ArtisanPackUI\VisualEditor\Http\Controllers\MediaImportController;
use ArtisanPackUI\VisualEditor\Http\Controllers\MenuLocationsController;
use ArtisanPackUI\VisualEditor\Http\Controllers\QueryResolveController;
use ArtisanPackUI\VisualEditor\Http\Controllers\ResourceAppliedTemplateController;
use ArtisanPackUI\VisualEditor\Http\Controllers\ResourceContentController;
use ArtisanPackUI\VisualEditor\Http\Controllers\ResourceEntryController;
use ArtisanPackUI\VisualEditor\Http\Controllers\ResourceRecordController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteEditor\GlobalStylesController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteEditor\MenuController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteEditor\MenuItemController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteEditor\PatternController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteEditor\PatternPreviewController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteEditor\TemplateController;
use ArtisanPackUI\VisualEditor\Http\Controllers\SiteEditor\TemplatePartController;
use ArtisanPackUI\VisualEditor\Http\Controllers\TaxonomyTermsController;
use ArtisanPackUI\VisualEditor\Http\Controllers\Visibility\UsersSearchController;
use ArtisanPackUI\VisualEditor\Http\Controllers\VisualEditorBlocksController;
use ArtisanPackUI\VisualEditor\Http\Middleware\EnsureContentEditorAccess;
use ArtisanPackUI\VisualEditor\Http\Middleware\EnsureSiteEditorAccess;
use ArtisanPackUI\VisualEditor\Support\RouteThrottle;
use Illuminate\Support\Facades\Route;

// Generic resource content endpoints (M3). Any model registered in
// `artisanpack.visual-editor.resources` is editable through these routes.
Route::get( '{resource}/{id}/content', [ ResourceContentController::class, 'show' ] )
	->where( 'resource', '[A-Za-z0-9_-]+' )
	->name( 'visual-editor.api.resources.content.show' );

Route::put( '{resource}/{id}/content', [ ResourceContentController::class, 'update' ] )
	->where( 'resource', '[A-Za-z0-9_-]+' )
	->name( 'visual-editor.api.resources.content.update' );

// #992 — title/excerpt saves for resources without a dedicated entity
// adapter (custom content types). Posts/pages keep the G3 routes below.
Route::put( '{resource}/{id}/entry', [ ResourceEntryController::class, 'update' ] )
	->where( 'resource', '[A-Za-z0-9_-]+' )
	->name( 'visual-editor.api.resources.entry.update' );

// #619 — resolve the *applied* template for a content item. Feeds the
// post-editor's composed-view mode, which wraps the raw block list in the
// same template blocks + template-parts that render on the frontend.
// Returns 200 with a discriminated `{ status: 'missing' }` body when the
// model's template attribute is empty or the referenced slug does not
// resolve — the client branches on that payload, and a 200 keeps the
// browser devtools quiet for what is a routine response.
Route::get( '{resource}/{id}/applied-template', [ ResourceAppliedTemplateController::class, 'show' ] )
	->where( 'resource', '[A-Za-z0-9_-]+' )
	->name( 'visual-editor.api.resources.applied-template.show' );

Route::post( 'blocks/preview', [ BlockPreviewController::class, 'preview' ] )
	->name( 'visual-editor.api.blocks.preview' );

// #504 — Bindings inspector: list registered sources + their field
// catalogs so the editor can render the "link to data" picker.
Route::get( 'bindings/sources', [ BindingSourcesController::class, 'index' ] )
	->name( 'visual-editor.api.bindings.sources.index' );

Route::get( 'bindings/sources/{source}/fields', [ BindingSourcesController::class, 'fields' ] )
	->where( 'source', '[a-z][a-z0-9_]*' )
	->name( 'visual-editor.api.bindings.sources.fields' );

// #504 — Canvas live-preview: resolve a block's bindings into
// structured values so the editor's `edit` component can overlay them
// on top of the static attrs without waiting for a server render pass.
Route::post( 'bindings/resolve', [ BindingResolveController::class, 'resolve' ] )
	->name( 'visual-editor.api.bindings.resolve' );

// #650 — Dynamic Content editor UX. Sources listing powers the token
// inserter and `{{` autocomplete; the batched resolve endpoint powers
// live chip previews so a page with dozens of tokens costs one
// request rather than N.
Route::get( 'dynamic-content/sources', [ DynamicContentSourcesController::class, 'index' ] )
	->name( 'visual-editor.api.dynamic-content.sources' );

Route::post( 'dynamic-content/resolve', [ DynamicContentResolveController::class, 'resolve' ] )
	->middleware( 'throttle:60,1,ve-dynamic-content' )
	->name( 'visual-editor.api.dynamic-content.resolve' );

// #650 — Reusable snippet CRUD. Backing store for the
// `artisanpack/snippet` block and the Snippets admin UI.
Route::get( 'snippets', [ SnippetController::class, 'index' ] )
	->name( 'visual-editor.api.snippets.index' );

Route::post( 'snippets', [ SnippetController::class, 'store' ] )
	->name( 'visual-editor.api.snippets.store' );

Route::get( 'snippets/{snippet}', [ SnippetController::class, 'show' ] )
	->whereNumber( 'snippet' )
	->name( 'visual-editor.api.snippets.show' );

Route::put( 'snippets/{snippet}', [ SnippetController::class, 'update' ] )
	->whereNumber( 'snippet' )
	->name( 'visual-editor.api.snippets.update' );

Route::delete( 'snippets/{snippet}', [ SnippetController::class, 'destroy' ] )
	->whereNumber( 'snippet' )
	->name( 'visual-editor.api.snippets.destroy' );

// G4c-2 — `core/query` block resolution. Wraps cms-framework's
// `QueryRuntime` (or any host-bound `QueryResolverContract`
// implementation) and returns paginated WP-shape results in the same
// envelope the entity adapters use. Only the editor canvas calls it
// (the front-end renderers read results `QueryInliner` stamps on the
// block server-side), so it's gated on the `visual-editor.edit-content`
// ability like the other authoring endpoints. A denial is a JSON 403.
Route::post( 'query/resolve', [ QueryResolveController::class, 'resolve' ] )
	->middleware( EnsureContentEditorAccess::class )
	->name( 'visual-editor.api.query.resolve' );

// #1029 — the Query Loop's term picker. Read-only, and gated like
// `query/resolve` because only the same inspector calls it.
Route::get( 'taxonomies/{taxonomy}/terms', [ TaxonomyTermsController::class, 'index' ] )
	->where( 'taxonomy', '[a-z0-9_-]+' )
	->middleware( EnsureContentEditorAccess::class )
	->name( 'visual-editor.api.taxonomies.terms.index' );

// #1238 — the content-type, query post-type and taxonomy registries, for
// hosts whose own mount element doesn't stamp them as `data-*`
// attributes. Gated like `query/resolve`: only the editor reads it.
Route::get( 'editor/registries', [ EditorRegistriesController::class, 'index' ] )
	->middleware( EnsureContentEditorAccess::class )
	->name( 'visual-editor.api.editor.registries' );

Route::get( 'blocks', [ VisualEditorBlocksController::class, 'index' ] )
	->name( 'visual-editor.api.blocks.index' );

// Site-editor data API access model (1.12.0). Every write to site-wide
// data below — templates, template parts, global styles, patterns, menus,
// menu items — runs through `EnsureSiteEditorAccess`, i.e. the same bound
// `SiteEditorAccessGate` that protects the `/visual-editor/site` shell, and
// answers a JSON 403 when denied. Reads stay on the group's `api` + `auth`
// stack: the post editor (not only the site editor) fetches them through
// the core-data shim — `core/navigation` / `core/template-part` blocks,
// the pattern inserter, the composed view, and the canvas global styles.
//
// H6 `wp_template` REST surface — see docs/plans/14-cms-framework-site-editor-integration.md §4.5.
// Slug-keyed (visual-editor's resolver is scoped to the active theme); reads
// come through H5's resolver, writes pass through to cms-framework's
// Template model under a class_exists + binding guard. The `{slug}` segment
// also takes a `<theme>~<slug>` id, which file-only templates and parts with
// an all-digit slug get so it can't match a row id (#1094).
Route::get( 'templates', [ TemplateController::class, 'index' ] )
	->name( 'visual-editor.api.templates.index' );

Route::post( 'templates', [ TemplateController::class, 'store' ] )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.templates.store' );

Route::get( 'templates/{slug}', [ TemplateController::class, 'show' ] )
	->where( 'slug', '(?:[A-Za-z0-9_-]+|[^/]+~[0-9]+)' )
	->name( 'visual-editor.api.templates.show' );

Route::put( 'templates/{slug}', [ TemplateController::class, 'update' ] )
	->where( 'slug', '(?:[A-Za-z0-9_-]+|[^/]+~[0-9]+)' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.templates.update' );

Route::delete( 'templates/{slug}', [ TemplateController::class, 'destroy' ] )
	->where( 'slug', '(?:[A-Za-z0-9_-]+|[^/]+~[0-9]+)' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.templates.destroy' );

// H6 `wp_template_part` REST surface.
Route::get( 'template-parts', [ TemplatePartController::class, 'index' ] )
	->name( 'visual-editor.api.template-parts.index' );

Route::post( 'template-parts', [ TemplatePartController::class, 'store' ] )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.template-parts.store' );

Route::get( 'template-parts/{slug}', [ TemplatePartController::class, 'show' ] )
	->where( 'slug', '(?:[A-Za-z0-9_-]+|[^/]+~[0-9]+)' )
	->name( 'visual-editor.api.template-parts.show' );

Route::put( 'template-parts/{slug}', [ TemplatePartController::class, 'update' ] )
	->where( 'slug', '(?:[A-Za-z0-9_-]+|[^/]+~[0-9]+)' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.template-parts.update' );

Route::delete( 'template-parts/{slug}', [ TemplatePartController::class, 'destroy' ] )
	->where( 'slug', '(?:[A-Za-z0-9_-]+|[^/]+~[0-9]+)' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.template-parts.destroy' );

// H6 `__unstableBase` REST surface — see docs/plans/14-cms-framework-site-editor-integration.md §4.5.
// Singleton-per-theme. The `lookup` and `base` static routes must be
// declared before `{id}` so they are not swallowed by the wildcard.
Route::get( 'global-styles/lookup', [ GlobalStylesController::class, 'lookup' ] )
	->name( 'visual-editor.api.global-styles.lookup' );

Route::get( 'global-styles/base', [ GlobalStylesController::class, 'base' ] )
	->name( 'visual-editor.api.global-styles.base' );

Route::get( 'global-styles/css', [ GlobalStylesController::class, 'css' ] )
	->name( 'visual-editor.api.global-styles.css' );

Route::get( 'global-styles/{id}', [ GlobalStylesController::class, 'show' ] )
	->where( 'id', '[A-Za-z0-9_]+' )
	->name( 'visual-editor.api.global-styles.show' );

Route::put( 'global-styles/{id}', [ GlobalStylesController::class, 'update' ] )
	->where( 'id', '[A-Za-z0-9_]+' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.global-styles.update' );

// H6 `wp_block` REST surface. Slug regex allows `user/<slug>` so
// cms-framework's user-source slug prefix rides through the URL.
Route::get( 'patterns', [ PatternController::class, 'index' ] )
	->name( 'visual-editor.api.patterns.index' );

// #832 — batched front-end render of pattern card previews. It renders
// existing patterns by id or slug and never accepts markup, but every call
// can run a full batch of Blade renders, so it's gated on the
// `visual-editor.edit-content` ability (only content authors browse
// patterns) and throttled in its own rate-limit bucket. Declared before
// `patterns/{slug}` routes; POST has no wildcard sibling.
Route::post( 'patterns/preview', [ PatternPreviewController::class, 'preview' ] )
	->middleware( [ EnsureContentEditorAccess::class, 'throttle:120,1,ve-pattern-preview' ] )
	->name( 'visual-editor.api.patterns.preview' );

Route::post( 'patterns', [ PatternController::class, 'store' ] )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.patterns.store' );

Route::get( 'patterns/{slug}', [ PatternController::class, 'show' ] )
	->where( 'slug', '.+' )
	->name( 'visual-editor.api.patterns.show' );

Route::put( 'patterns/{slug}', [ PatternController::class, 'update' ] )
	->where( 'slug', '.+' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.patterns.update' );

Route::delete( 'patterns/{slug}', [ PatternController::class, 'destroy' ] )
	->where( 'slug', '.+' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.patterns.destroy' );

// H6 `wp_navigation` REST surface — see docs/plans/14-cms-framework-site-editor-integration.md §4.5.
// Id-keyed (cms-framework's `menus.id` is the canonical identifier);
// reads bypass H5's location-keyed resolver and hit the model directly,
// since `wp_navigation` REST expects id-based addressing over the full
// menu set (not just menus assigned to a location).
Route::get( 'menus', [ MenuController::class, 'index' ] )
	->name( 'visual-editor.api.menus.index' );

// #811 — deterministic fallback menu for a freshly inserted
// `core/navigation` block (backs the shim's `getNavigationFallbackId`).
Route::get( 'menus/fallback', [ MenuController::class, 'fallback' ] )
	->name( 'visual-editor.api.menus.fallback' );

Route::post( 'menus', [ MenuController::class, 'store' ] )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.menus.store' );

Route::get( 'menus/{id}', [ MenuController::class, 'show' ] )
	->whereNumber( 'id' )
	->name( 'visual-editor.api.menus.show' );

Route::put( 'menus/{id}', [ MenuController::class, 'update' ] )
	->whereNumber( 'id' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.menus.update' );

Route::delete( 'menus/{id}', [ MenuController::class, 'destroy' ] )
	->whereNumber( 'id' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.menus.destroy' );

// H6 `wp_navigation_link` REST surface. Items belong to a menu; index
// requires `?menu_id=...` so the editor scopes its fetch to a single
// menu's tree without paginating across the table.
Route::get( 'menu-items', [ MenuItemController::class, 'index' ] )
	->name( 'visual-editor.api.menu-items.index' );

Route::post( 'menu-items', [ MenuItemController::class, 'store' ] )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.menu-items.store' );

Route::get( 'menu-items/{id}', [ MenuItemController::class, 'show' ] )
	->whereNumber( 'id' )
	->name( 'visual-editor.api.menu-items.show' );

Route::put( 'menu-items/{id}', [ MenuItemController::class, 'update' ] )
	->whereNumber( 'id' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.menu-items.update' );

Route::delete( 'menu-items/{id}', [ MenuItemController::class, 'destroy' ] )
	->whereNumber( 'id' )
	->middleware( EnsureSiteEditorAccess::class )
	->name( 'visual-editor.api.menu-items.destroy' );

// D4 menu-location read surface — locations are config-driven (V1 plan §8) so
// the editor only reads them; assignment writes live on the navigation
// record's `location` field via the regular `PUT /navigation/{id}` route.
Route::get( 'menu-locations', [ MenuLocationsController::class, 'index' ] )
	->name( 'visual-editor.api.menu-locations.index' );

// D4 entity search — backs the link-control picker in the menu tree
// editor. Sources: registered `resources` config + templates +
// template parts. Read-only.
Route::get( 'search', [ EntitySearchController::class, 'index' ] )
	->name( 'visual-editor.api.search.index' );

// #1042 — all-types search behind the block editor's link selector.
Route::get( 'search/links', [ EntitySearchController::class, 'links' ] )
	->name( 'visual-editor.api.search.links' );

// #492 — user autocomplete for the "Specific User" visibility rule's
// InspectorControls picker. Read-only; short-circuits to an empty
// list when the current session isn't authenticated. Hosts can filter
// results via `ap.visualEditor.visibility.userSearchResults`.
Route::get( 'users/search', [ UsersSearchController::class, 'index' ] )
	->name( 'visual-editor.api.visibility.users.search' );

// Icon Block endpoints are gated on the post-editor-level
// `visual-editor.edit-content` ability (#834), so only users who can
// author content reach them. A denial is a JSON 403.
Route::middleware( EnsureContentEditorAccess::class )->group( function (): void {
	// Icon Block Phase 4 (#555) — picker search + set-family chips.
	// Both routes are read-only; the catalog is backed by the bundled
	// `index.json` manifest and exposes paginated results so the editor
	// never has to ship the full FA Free term index to the browser.
	Route::get( 'icons/sets', [ IconSetsController::class, 'index' ] )
		->name( 'visual-editor.api.icons.sets' );

	Route::get( 'icons/search', [ IconSearchController::class, 'index' ] )
		->name( 'visual-editor.api.icons.search' );

	Route::get( 'icons/svg', [ IconSvgController::class, 'show' ] )
		->name( 'visual-editor.api.icons.svg' );

	// Icon Block Phase 5 (#556) — custom SVG paste/upload sanitization. The
	// editor POSTs the pasted/uploaded markup, gets back the SvgSanitizer
	// output + warnings, and persists the sanitized result into the block's
	// `customSvg` attribute. Authoritative sanitization still runs at render
	// time inside IconBlock; this endpoint is what lets the editor surface
	// warnings inline before save. Throttled per user, in its own bucket,
	// because every call runs the XML parser. An empty `sanitize_throttle`
	// falls back to 60/min; `false` turns the throttle off.
	Route::post( 'icons/svg/sanitize', [ IconSvgSanitizeController::class, 'store' ] )
		->middleware( RouteThrottle::middlewareList(
			config( 'artisanpack.visual-editor.content_access.sanitize_throttle', '60,1' ),
			'60,1',
			've-icon-sanitize',
		) )
		->name( 'visual-editor.api.icons.svg.sanitize' );
} );

// Icon Block Phase 6 (#557) — admin icon-set management endpoints.
// Each action runs through the bound `SiteEditorAccessGate` (the
// package's existing visual-editor management policy) inside the
// controller, so the unauthorised path returns the gate's response
// rather than a flat 403. The prefix route constraint mirrors the
// uploader's allow-list to keep `../`-laced inputs from reaching the
// registry.
Route::get( 'admin/icon-sets', [ IconSetsManagementController::class, 'index' ] )
	->name( 'visual-editor.api.admin.icon-sets.index' );

Route::post( 'admin/icon-sets', [ IconSetsManagementController::class, 'store' ] )
	->name( 'visual-editor.api.admin.icon-sets.store' );

Route::patch( 'admin/icon-sets/{prefix}', [ IconSetsManagementController::class, 'update' ] )
	->where( 'prefix', '[a-z0-9][a-z0-9_-]{1,31}' )
	->name( 'visual-editor.api.admin.icon-sets.update' );

Route::delete( 'admin/icon-sets/{prefix}', [ IconSetsManagementController::class, 'destroy' ] )
	->where( 'prefix', '[a-z0-9][a-z0-9_-]{1,31}' )
	->name( 'visual-editor.api.admin.icon-sets.destroy' );

// #634 — Font Library REST surface. Reads (installed list, provider list,
// provider catalog) stay open to any authenticated user and carry a
// `read_only` flag; the mutating actions (install, upload, bulk/single
// uninstall) run through `FontPolicy`'s `manage_fonts` capability inside the
// controller, returning a shaped JSON 403 when it is missing. Static segments
// are declared before the `{font}` wildcard so `fonts/sources`, `fonts/upload`,
// and `fonts/bulk-uninstall` are not swallowed by it.
Route::get( 'fonts', [ FontLibraryController::class, 'index' ] )
	->name( 'visual-editor.api.fonts.index' );

Route::get( 'fonts/sources', [ FontLibraryController::class, 'sources' ] )
	->name( 'visual-editor.api.fonts.sources.index' );

// Catalog and preview reads reach out to the provider CDN on a cache miss, so
// they are throttled to keep any authenticated user from turning the app into a
// request amplifier; the mutating actions below carry a tighter limit.
Route::get( 'fonts/sources/{provider}/catalog', [ FontLibraryController::class, 'catalog' ] )
	->where( 'provider', '[a-z][a-z0-9_-]*' )
	->middleware( 'throttle:120,1,ve-fonts-catalog' )
	->name( 'visual-editor.api.fonts.sources.catalog' );

// #741 — Same-origin catalog preview. The stylesheet route emits an
// `@font-face` for one representative face; the face route streams that
// face's bytes through the app (reusing the provider's install-time
// `fetchFace()`), so the modal never points a `<link>` at the provider CDN
// and the preview stays CSP-clean.
Route::get( 'fonts/sources/{provider}/preview/{slug}', [ FontLibraryController::class, 'previewStylesheet' ] )
	->where( 'provider', '[a-z][a-z0-9_-]*' )
	->where( 'slug', '[a-z0-9][a-z0-9-]*' )
	->middleware( 'throttle:120,1,ve-fonts-preview' )
	->name( 'visual-editor.api.fonts.sources.preview' );

// The preview-face route streams font bytes from the provider CDN on a cache
// miss, so it carries a tighter throttle than the other catalog reads to blunt
// its use as a request amplifier.
Route::get( 'fonts/sources/{provider}/preview/{slug}/{weight}/{style}', [ FontLibraryController::class, 'previewFace' ] )
	->where( 'provider', '[a-z][a-z0-9_-]*' )
	->where( 'slug', '[a-z0-9][a-z0-9-]*' )
	->where( 'weight', '[1-9][0-9]{0,3}' )
	->where( 'style', 'normal|italic' )
	->middleware( 'throttle:60,1,ve-fonts-preview-face' )
	->name( 'visual-editor.api.fonts.sources.preview-face' );

Route::post( 'fonts', [ FontLibraryController::class, 'store' ] )
	->middleware( 'throttle:30,1,ve-fonts-write' )
	->name( 'visual-editor.api.fonts.store' );

Route::post( 'fonts/upload', [ FontLibraryController::class, 'upload' ] )
	->middleware( 'throttle:30,1,ve-fonts-write' )
	->name( 'visual-editor.api.fonts.upload' );

Route::post( 'fonts/bulk-uninstall', [ FontLibraryController::class, 'bulkUninstall' ] )
	->middleware( 'throttle:30,1,ve-fonts-write' )
	->name( 'visual-editor.api.fonts.bulk-uninstall' );

Route::delete( 'fonts/{font}', [ FontLibraryController::class, 'destroy' ] )
	->whereNumber( 'font' )
	->middleware( 'throttle:30,1,ve-fonts-write' )
	->name( 'visual-editor.api.fonts.destroy' );

// G3 cms-framework Post + Page entity adapters — see plan 12 §4.4.
// Both controllers resolve their model through `ResourceResolver`, so
// the host's `posts` / `pages` slugs (registered statically or via
// the `ap.visualEditor.resources` filter) determine the underlying
// Eloquent class. The legacy `posts/{post}` routes that bound to
// `VisualEditorPost` were removed at this point in the M3→G3
// migration — host apps that still reference that model directly
// should migrate to a `HasBlockContent` model registered in the
// resource map.
Route::get( 'posts', [ PostController::class, 'index' ] )
	->name( 'visual-editor.api.posts.index' );

Route::post( 'posts', [ PostController::class, 'store' ] )
	->name( 'visual-editor.api.posts.store' );

Route::get( 'posts/{id}', [ PostController::class, 'show' ] )
	->name( 'visual-editor.api.posts.show' );

Route::put( 'posts/{id}', [ PostController::class, 'update' ] )
	->name( 'visual-editor.api.posts.update' );

Route::delete( 'posts/{id}', [ PostController::class, 'destroy' ] )
	->name( 'visual-editor.api.posts.destroy' );

Route::get( 'pages', [ PageController::class, 'index' ] )
	->name( 'visual-editor.api.pages.index' );

Route::post( 'pages', [ PageController::class, 'store' ] )
	->name( 'visual-editor.api.pages.store' );

Route::get( 'pages/{id}', [ PageController::class, 'show' ] )
	->name( 'visual-editor.api.pages.show' );

Route::put( 'pages/{id}', [ PageController::class, 'update' ] )
	->name( 'visual-editor.api.pages.update' );

Route::delete( 'pages/{id}', [ PageController::class, 'destroy' ] )
	->name( 'visual-editor.api.pages.destroy' );

// G4a — WP REST attachment shape for `core/post-featured-image` and
// `core/cover` (featured-image option). Both blocks resolve the saved
// `featured_media` id via `getEntityRecord('postType', 'attachment',
// id)`, so the shim's attachment entity registration points here.
// Read-only for V1; uploads still flow through the host's media-library
// picker via the M4 media bridge.
Route::get( 'attachments/{id}', [ AttachmentController::class, 'show' ] )
	->where( 'id', '[0-9]+' )
	->name( 'visual-editor.api.attachments.show' );

// #1066 — imports a pasted external image into the media library. The
// server makes a request to a URL from pasted content, so this has a tight
// throttle on top of the checks in `RemoteImageFetcher`.
Route::post( 'media/import', [ MediaImportController::class, 'store' ] )
	->middleware( [ EnsureContentEditorAccess::class, 'throttle:30,1,ve-media-import' ] )
	->name( 'visual-editor.api.media.import' );

// #481 — singleton site-meta envelope consumed by the editor's
// `artisanpack/site-*` block previews. The shim's URL builder always
// appends an id segment to a single-record fetch, so the route accepts
// any short alphanumeric token and treats it as a sentinel — the
// controller always returns the same record.
Route::get( 'site/{id}', [ SiteController::class, 'show' ] )
	->where( 'id', '[A-Za-z0-9_-]+' )
	->name( 'visual-editor.api.site.show' );

// #761 — singleton business-info envelope consumed by the editor's
// `artisanpack/business-*` block previews. Resolves through the same
// `ap.visualEditor.businessInfo` filter + envelope composition logic the
// front-end BusinessInfoResolver uses, so the canvas preview (including
// the address block's map iframe) matches the rendered front end
// verbatim. Static path — the envelope is a singleton per host, not
// entity-keyed.
Route::get( 'business-info', [ BusinessInfoController::class, 'show' ] )
	->name( 'visual-editor.api.business-info.show' );

// #610-#614 — AI trigger surface. Each POST runs one agent and returns
// its shaped output; enforcement of feature toggles + credentials lives
// inside the ai package's `ArtisanPackAgent`, so this controller is a
// thin JSON wrapper. Guarded by the same middleware stack as the rest
// of the visual-editor API. The whole block is gated on the ai package
// being present because it is a `suggest` (not `require`) dependency —
// without this guard, `composer install --no-dev` in production would
// 500 on every /ai/* endpoint the moment the controller tries to
// resolve `FeatureRegistry` from the container. `FeatureRegistry` is an
// interface, so this must be `interface_exists()` — `class_exists()`
// returns false for interfaces and left every `/ai/*` route
// unregistered.
if ( interface_exists( ArtisanPackUI\Ai\Contracts\FeatureRegistry::class ) ) {
	// Every call spends the site's AI credentials, so the group is gated
	// on the `visual-editor.use-ai` ability (deny by default) and
	// throttled per user in its own rate-limit bucket (#828 hardening).
	Route::middleware( [
		'can:' . ArtisanPackUI\VisualEditor\Ai\Support\AiAccess::ABILITY,
		...RouteThrottle::middlewareList( config( 'artisanpack.visual-editor.ai.throttle', '20,1' ), '20,1', 've-ai' ),
	] )->group( function (): void {
		Route::get( 'ai/features', [ AiController::class, 'features' ] )
			->name( 'visual-editor.api.ai.features' );
		Route::post( 'ai/suggest-next-block', [ AiController::class, 'suggestNextBlock' ] )
			->name( 'visual-editor.api.ai.suggest-next-block' );
		Route::post( 'ai/suggest-layout', [ AiController::class, 'suggestLayout' ] )
			->name( 'visual-editor.api.ai.suggest-layout' );
		Route::post( 'ai/alt-text', [ AiController::class, 'altText' ] )
			->name( 'visual-editor.api.ai.alt-text' );
		Route::post( 'ai/rewrite', [ AiController::class, 'rewrite' ] )
			->name( 'visual-editor.api.ai.rewrite' );
		Route::post( 'ai/heading-hierarchy', [ AiController::class, 'headingHierarchy' ] )
			->name( 'visual-editor.api.ai.heading-hierarchy' );
	} );
}

// #1003 — generic record list + single-record reads for any registered
// resource, in the minimal `{ id, title, slug }` shape record pickers
// need (the single-content block's "Post" dropdown, for one). Resolves
// `{resource}` through `ResourceResolver` with the same `view` policy
// check as `{resource}/{id}/content`. Registered last so every static
// segment above (and the `posts` / `pages` WP-shape adapters) wins.
Route::get( '{resource}', [ ResourceRecordController::class, 'index' ] )
	->where( 'resource', '[A-Za-z0-9_-]+' )
	->name( 'visual-editor.api.resources.index' );

Route::get( '{resource}/{id}', [ ResourceRecordController::class, 'show' ] )
	->where( 'resource', '[A-Za-z0-9_-]+' )
	->where( 'id', '[A-Za-z0-9_-]+' )
	->name( 'visual-editor.api.resources.show' );
