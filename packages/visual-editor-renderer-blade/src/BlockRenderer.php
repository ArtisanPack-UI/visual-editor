<?php

/**
 * Server-side Blade renderer for visual editor block trees.
 *
 * Walks a `{ clientId, name, attributes, innerBlocks[] }` block tree and
 * produces HTML by looking up per-block Blade partials or invoking the
 * registered {@see \ArtisanPackUI\VisualEditor\Blocks\DynamicBlock::render()}
 * for dynamic blocks. Partials receive the block attributes plus a pre-rendered
 * `$innerBlocksHtml` string so containers can splice children into place.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditorRendererBlade
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditorRendererBlade;

use ArtisanPackUI\VisualEditor\Blocks\DynamicContent\DynamicLoopBlock;
use ArtisanPackUI\VisualEditor\Registries\DynamicBlockRegistry;
use ArtisanPackUI\VisualEditor\Responsive\BreakpointRegistry;
use ArtisanPackUI\VisualEditor\Services\Bindings\BindingContext;
use ArtisanPackUI\VisualEditor\Services\Bindings\BindingResolver;
use ArtisanPackUI\VisualEditor\Services\Icon\NavigationIconResolver;
use ArtisanPackUI\VisualEditor\Support\BlockMarkupHydrator;
use ArtisanPackUI\VisualEditor\Support\BlockShape;
use ArtisanPackUI\VisualEditor\Support\ResolvedAttributes;
use ArtisanPackUI\VisualEditor\Visibility\VisibilityContext;
use ArtisanPackUI\VisualEditor\Visibility\VisibilityDecision;
use ArtisanPackUI\VisualEditor\Visibility\VisibilityEvaluator;
use ArtisanPackUI\VisualEditorRendererBlade\Resolvers\LoginoutResolver;
use ArtisanPackUI\VisualEditorRendererBlade\Resolvers\SiteMetaResolver;
use ArtisanPackUI\VisualEditorRendererBlade\Services\AnimationCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\BlockTreeReferenceResolver;
use ArtisanPackUI\VisualEditorRendererBlade\Services\BoxShadowCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\DuotoneCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\ElementsCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\FaqSchemaAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\GradientBorderCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\PositionCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\ResponsiveCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\ResponsiveImages;
use ArtisanPackUI\VisualEditorRendererBlade\Services\StateCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\TabIdStamper;
use ArtisanPackUI\VisualEditorRendererBlade\Support\BlockSupports;
use ArtisanPackUI\VisualEditorRendererBlade\Support\NavigationOverlayColors;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use RuntimeException;
use Stringable;
use Throwable;

class BlockRenderer
{
	/**
	 * Hard cap on inner-block recursion depth. A persisted tree
	 * deeper than this is treated as malformed — the walker stops
	 * recursing and rendering the subtree, and the incident is
	 * `report()`-ed so ops can find the offending content. Prevents
	 * a compromised import or a pathological block payload from
	 * stack-overflowing the PHP process on every subsequent visit.
	 *
	 * @since 1.4.0
	 */
	public const MAX_INNER_DEPTH = 128;

	/**
	 * Block-support attribute keys a dynamic block's supports merge reads
	 * from the stored attributes when the block's `validateAttrs()` doesn't
	 * return them (R-9). Validators are usually allowlist schemas of the
	 * block's own settings, so without this overlay `anchor`, `style`,
	 * `className`… would never reach the merge. Any other key a validator
	 * drops stays dropped, and a key the validator returns (even as `''`
	 * or `null`) wins over the stored value.
	 *
	 * @since 1.15.0
	 *
	 * @var array<int, string>
	 */
	public const SUPPORT_ATTRIBUTE_KEYS = [
		'anchor',
		'className',
		'align',
		'textAlign',
		'style',
		'backgroundColor',
		'textColor',
		'gradient',
		'fontSize',
		'fontFamily',
		'borderColor',
		'layout',
		'responsive',
		'states',
		'artisanpackStates',
		'artisanpackEffects',
		'artisanpackAnimations',
		'animation',
	];

	/**
	 * Block names that consume site-meta `_resolved*` attributes.
	 *
	 * @var array<int, string>
	 */
	protected const SITE_META_BLOCKS = [
		'core/site-title',
		'core/site-tagline',
		'core/site-logo',
		// Phase I5 forks (#413) — same `_resolved*` contract, new namespace.
		'artisanpack/site-title',
		'artisanpack/site-tagline',
		'artisanpack/site-logo',
	];

	/**
	 * Block names that consume loginout `_resolved*` attributes (#522).
	 *
	 * @var array<int, string>
	 */
	protected const LOGINOUT_BLOCKS = [
		'core/loginout',
		'artisanpack/loginout',
	];

	/**
	 * Blocks that repeat their children per post. An image inside one is a
	 * card, not the page's hero (#1031).
	 *
	 * @since 1.19.0
	 *
	 * @var array<int, string>
	 */
	protected const LOOP_BLOCKS = [
		'core/post-template',
		'artisanpack/post-template',
		'artisanpack/related-posts',
		DynamicLoopBlock::BLOCK_NAME,
	];

	/**
	 * Attributes that hold a media id, by block name suffix (#1031).
	 *
	 * @since 1.19.0
	 *
	 * @var array<string, array<int, string>>
	 */
	protected const MEDIA_ID_ATTRIBUTES = [
		'image'               => [ 'id' ],
		'cover'               => [ 'id', '_resolvedImageId' ],
		'media-text'          => [ 'mediaId' ],
		'post-featured-image' => [ '_resolvedImageId' ],
	];

	/**
	 * Per-render counter exposed to Blade partials as `$renderIndex`
	 * so templates that need a per-instance suffix (e.g. form-control
	 * `id` ↔ `for` bindings on `artisanpack/search-field` /
	 * `search-filters-taxonomy`) can stay unique even when two
	 * instances carry identical attributes.
	 *
	 * Resets on every outermost {@see render} call so each request gets a
	 * stable, monotonically-increasing per-tree sequence. Nested
	 * `render()` calls continue the outer sequence.
	 *
	 * @since 1.1.0
	 */
	protected int $renderIndex = 0;

	/**
	 * Current depth into `innerBlocks` for the ongoing render call.
	 * Incremented by {@see renderInner()}, reset to 0 by the outermost {@see render()}.
	 * Read by {@see renderInner()} to short-circuit past {@see MAX_INNER_DEPTH}.
	 */
	protected int $innerDepth = 0;

	/**
	 * Re-entrancy counter for {@see render()}. Some block partials
	 * (tabs, accordion, navigation-overlay) resolve this renderer and
	 * call `render()` again on an inner sub-tree mid-render, so the
	 * whole-content `ap.visualEditor.renderedContent` filter must only
	 * fire once the outermost call unwinds — otherwise it would run per
	 * nested fragment as well as over the full document.
	 */
	protected int $renderDepth = 0;

	/**
	 * Request-scoped {@see VisibilityContext}, cached for the length of
	 * a single {@see render()} call so a large tree only pays the
	 * user-agent parse + role lookup once. Rebuilt on every top-level
	 * `render()` so long-lived workers (Octane / RoadRunner / queues)
	 * pick up fresh request state.
	 */
	protected ?VisibilityContext $visibilityContext = null;

	/**
	 * {@see BindingContext} supplied to the outermost {@see render()} call
	 * (#848). Nested renders (navigation overlay, tabs, accordion) reuse
	 * it so their sub-trees resolve bindings against the same host model
	 * instead of a model-less default context, which would otherwise
	 * re-apply the `hide` / `placeholder` empty policies over values the
	 * outer pass already resolved. Cleared once the outermost call
	 * unwinds so long-lived workers don't hold the model between renders.
	 */
	protected ?BindingContext $bindingContext = null;

	/**
	 * Monotonically-increasing counter used to mint unique CSS scope
	 * classes for CSS-hidden blocks, keeping the emitted `@media`
	 * rules from bleeding into other blocks that share a wrapper tag.
	 */
	protected int $visibilityScopeCounter = 0;

	public function __construct(
		protected ViewFactory $views,
		protected DynamicBlockRegistry $dynamicBlocks,
		protected ?SiteMetaResolver $siteMeta = null,
		protected ?LoginoutResolver $loginout = null,
		protected ?VisibilityEvaluator $visibility = null,
		protected ?BindingResolver $bindingResolver = null,
	) {
	}

	/**
	 * Walk the tree resolving `{{token}}` occurrences in every string /
	 * numeric-string attribute via cms-framework's DynamicContentResolver.
	 * Attributes that don't contain a `{{` are left untouched so the pass
	 * is a fast pre-filter — the resolver is invoked at most once per
	 * bearing attribute.
	 *
	 * @param  array<int, array<string, mixed>>  $tree
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @since 1.4.0
	 */
	public function resolveInlineTokens( array $tree ): array
	{
		if ( [] === $tree ) {
			return $tree;
		}

		// Callers that reach this method directly (public helper,
		// isolated unit tests) may hand us a non-normalized tree;
		// canonicalize first so the internal walker only has to reason
		// about the `attributes` shape. Normalization runs before the
		// resolver availability check so a host without cms-framework
		// on the classpath still gets a canonical tree back.
		$tree = BlockShape::normalizeTree( $tree );

		$resolverClass = 'ArtisanPackUI\\CMSFramework\\Modules\\DynamicContent\\Services\\DynamicContentResolver';

		// Accept either a real cms-framework autoload OR a
		// container-bound test fake keyed by the class string. Without
		// the second branch, `class_exists()` short-circuits in a CI
		// environment that installs cms-framework below the 2.4
		// baseline that introduced the resolver — the fake wired via
		// `app()->instance($resolverClass, …)` would never be consulted
		// and the tree ships back unresolved.
		if ( ! class_exists( $resolverClass ) && ! app()->bound( $resolverClass ) ) {
			return $tree;
		}

		try {
			$resolver = app( $resolverClass );
		} catch ( Throwable $e ) {
			report( $e );

			return $tree;
		}

		return array_values( array_map(
			fn ( $block ) => is_array( $block ) ? $this->resolveInlineTokensInBlock( $block, $resolver ) : $block,
			$tree,
		) );
	}

	/**
	 * Resolve block bindings for the given tree before it hits the
	 * renderer's main loop. When a BindingResolver is wired, the tree is
	 * walked once so every block's `bindings` sidecar is folded into the
	 * static `attrs` — the downstream walker then renders as if the
	 * values had been persisted. Silent no-op when the resolver isn't
	 * bound (VE renderer-blade is installable without the bindings
	 * layer).
	 *
	 * A dynamic loop's own bindings resolve here, but its inner-block
	 * template is left alone: the loop resolves it once per row with
	 * that row's index. Resolving it here, with no index, would write
	 * the collection's first record into the template's static attrs,
	 * and a row whose field is empty would then show that value under
	 * the `fallback` policy instead of the authored text (#854, #861).
	 *
	 * @param  array<int, array<string, mixed>>  $tree
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @since 1.4.0
	 * @since 1.14.0 Leaves dynamic-loop templates for the loop to resolve per row.
	 */
	public function resolveBindings( array $tree, ?BindingContext $context = null ): array
	{
		if ( null === $this->bindingResolver || [] === $tree ) {
			return $tree;
		}

		try {
			return $this->bindingResolver->resolve( $tree, $context, [ DynamicLoopBlock::BLOCK_NAME ] );
		} catch ( Throwable $e ) {
			report( $e );

			return $tree;
		}
	}

	/**
	 * Render raw WP block markup to an HTML string.
	 *
	 * The server-side counterpart to opening a template in the editor:
	 * markup goes through {@see BlockMarkupHydrator}, which parses the
	 * delimiters AND recovers each block's saved-shape attributes from
	 * its inner HTML, then straight into {@see render()}. Without the
	 * recovery step a block theme's `templates/*.html` renders as
	 * structurally-correct but completely textless output, because
	 * Gutenberg persists paragraph/heading text in the saved HTML
	 * rather than in the delimiter JSON (#688).
	 *
	 * Structural resolution runs too: `template-part` and synced-pattern
	 * references are inlined before the walk, so a template's
	 * `parts/header.html` and its patterns render as real content rather
	 * than empty wrappers, and with a `$defaultTheme` a `core/navigation`
	 * block's menu location resolves to its items. These passes are
	 * entity-independent, which is what lets them run from a plain string
	 * entry point.
	 *
	 * SCOPE: what this canNOT do is resolve blocks that need an entity in
	 * scope — `post-*`, `core/query` loops, comments, breadcrumbs — because
	 * a `string` input carries no post. For a full-fidelity render, hydrate
	 * to a tree with {@see BlockMarkupHydrator::hydrate()} and hand it to
	 * `<x-ve-blocks :tree="$tree" :post="$post" />`, which runs the complete
	 * pipeline. This method is the standalone-template shortcut.
	 *
	 * Returns an empty string when the markup is blank or when
	 * cms-framework — which owns the markup parser — is not installed.
	 *
	 * SECURITY: `$markup` must already be trusted to render. Block
	 * partials emit recovered rich-text unescaped, so this method is for
	 * theme files, patterns, and editor-authored content — never for
	 * visitor-submitted markup. See {@see BlockMarkupHydrator}'s
	 * "Trust boundary" note.
	 *
	 * @since 1.5.5
	 * @since 1.15.2 Resolves navigation menus and records the theme for nested overlay renders (#973).
	 * @since 1.20.0 Strips saved `_resolved*` attributes (#1096).
	 *
	 * @param  string   $markup        Raw block markup, e.g. the contents of a theme `templates/*.html` file.
	 * @param  ?string  $defaultTheme  Theme assumed for `template-part` blocks that omit a `theme` attribute.
	 */
	public function renderMarkup( string $markup, ?string $defaultTheme = null ): string
	{
		if ( '' === trim( $markup ) ) {
			return '';
		}

		try {
			$tree = app( BlockMarkupHydrator::class )->hydrate( $markup );

			// The same reference passes `BlocksComponent` runs: parts,
			// then synced patterns, then navigation menus (#973). The
			// markup is saved content, so its `_resolved*` attributes are
			// stripped before the renderer stamps its own (#1096).
			$references = app( BlockTreeReferenceResolver::class );
			$tree       = $references->resolveNavigation(
				ResolvedAttributes::strip( $references->inlineReferences( $tree, $defaultTheme ) ),
				$defaultTheme,
			);
		} catch ( Throwable $e ) {
			report( $e );

			return '';
		}

		return $references->withTheme( $defaultTheme, fn (): string => $this->render( $tree ) );
	}

	/**
	 * Render the given block tree to an HTML string.
	 *
	 * @since 1.0.0
	 * @since 1.14.0 Accepts an optional `$bindingContext` (#848).
	 *
	 * @param  array<int, array<string, mixed>>  $tree            Block tree produced by the editor.
	 * @param  ?BindingContext                   $bindingContext  Context bindings resolve against. Only
	 *                                                            read on the outermost call; nested
	 *                                                            calls without one reuse the outer
	 *                                                            call's context.
	 */
	public function render( array $tree, ?BindingContext $bindingContext = null ): string
	{
		// Track re-entrancy so the whole-content filter fires only once,
		// when the outermost call unwinds. `try`/`finally` keeps the
		// counter balanced even if a block render throws.
		$this->renderDepth++;

		try {
			// Only the outermost call starts a fresh document. A nested
			// `render()` (navigation overlay, tabs, accordion) continues
			// the outer call's sequence so `renderIndex` keeps minting
			// unique ids and `innerDepth` stays balanced, which keeps the
			// MAX_INNER_DEPTH cap in force across nested renders (RN-11).
			if ( 1 === $this->renderDepth ) {
				$this->renderIndex       = 0;
				$this->innerDepth        = 0;
				$this->visibilityContext = null;
				$this->bindingContext    = $bindingContext;

				// Drop anything a render that threw partway left queued.
				app( FaqSchemaAccumulator::class )->flush();

				if ( null !== $this->visibility && $this->visibility->enabled() ) {
					$this->visibilityContext = $this->visibility->contextFromRequest();
				}
			}

			// #650 — normalize the tree to Gutenberg's canonical shape
			// (`attributes` bag, bindings under `attributes.bindings`) so
			// every downstream pipeline stage reads one shape. Without this
			// pass, each stage has to re-implement the attributes-vs-attrs
			// sniff and one that forgets (see the SnippetCycleGuard bug
			// caught in code review) silently misses editor-persisted
			// trees.
			$tree = BlockShape::normalizeTree( $tree );

			// #650 — resolve bindings (Dynamic Content, custom fields,
			// post_core, relation) once before the walker runs. The
			// resolver only mutates blocks with a `bindings` sidecar; trees
			// without bindings round-trip byte-identically.
			$tree = $this->resolveBindings( $tree, $bindingContext ?? $this->bindingContext );

			// #650 — inline token pass. Walks every block's string /
			// rich-text attribute looking for `{{token}}` occurrences and
			// runs them through cms-framework's DynamicContentResolver so
			// authored inline tokens (typed via `{{` autocomplete or the
			// Token Inserter) resolve at render time. Silent no-op when
			// cms-framework is not on the classpath.
			$tree = $this->resolveInlineTokens( $tree );

			// #1057 — unique tab ids across the page. A nested render keeps
			// the ids the outer call stamped, because a partial re-rendering
			// its children must print the same ids.
			$tree = app( TabIdStamper::class )->stamp( $tree, 1 === $this->renderDepth );

			// #1031 — one query for every image in the tree.
			if ( 1 === $this->renderDepth ) {
				app( ResponsiveImages::class )->prime( $this->collectMediaIds( $tree ) );
			}

			$out = '';

			foreach ( $tree as $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}

				$out .= $this->renderBlock( $block );
			}
		} finally {
			$this->renderDepth--;

			if ( 0 === $this->renderDepth ) {
				$this->bindingContext = null;
			}
		}

		// #1034 — every FAQ in the tree has queued its questions by now, so
		// the outermost call prints them as one `FAQPage` script.
		return 0 === $this->renderDepth
			? $this->applyRenderedContentFilter( $out . app( FaqSchemaAccumulator::class )->flush() )
			: $out;
	}

	/**
	 * Drain the per-request support CSS the last render collected.
	 *
	 * Block supports (responsive overrides, states, animations, gradient
	 * borders, box shadows, position, Elements API link / heading /
	 * button colors) don't print inline styles. They push their rules
	 * into request-scoped accumulators, and `<x-ve-blocks>` /
	 * `<x-ve-template>` drain those around their output. Hosts that call
	 * {@see render()} or {@see renderMarkup()} directly call this after
	 * rendering and print `css` before the HTML and `scripts` after it.
	 * Without it, classes such as `wp-elements-{hash}` render with no
	 * rules behind them.
	 *
	 * Draining clears the accumulators, so a later component render in
	 * the same request doesn't repeat these rules.
	 *
	 * @since 1.14.0
	 *
	 * @return array{css: string, scripts: string}
	 */
	public function flushSupportAssets(): array
	{
		$animations = $this->drainAccumulator( AnimationCssAccumulator::class );
		$animations = is_array( $animations ) ? $animations : [];

		$css = implode( '', array_filter( [
			$this->drainAccumulator( ResponsiveCssAccumulator::class ),
			$this->drainAccumulator( StateCssAccumulator::class ),
			$animations['styleTag'] ?? '',
			$animations['noscriptTag'] ?? '',
			$this->drainAccumulator( GradientBorderCssAccumulator::class ),
			$this->drainAccumulator( BoxShadowCssAccumulator::class ),
			$this->drainAccumulator( PositionCssAccumulator::class ),
			$this->drainAccumulator( ElementsCssAccumulator::class ),
			$this->drainAccumulator( DuotoneCssAccumulator::class ),
		], static fn ( mixed $chunk ): bool => is_string( $chunk ) && '' !== $chunk ) );

		$scripts = true === ( $animations['runtimeNeeded'] ?? false )
			? $this->views->make( 'visual-editor-renderer-blade::partials.animations-runtime' )->render()
			: '';

		return [
			'css'     => $css,
			'scripts' => $scripts,
		];
	}

	/**
	 * Render a single block, recursing through `innerBlocks` as needed.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $block  A single block node.
	 */
	public function renderBlock( array $block ): string
	{
		$name = isset( $block['name'] ) && is_string( $block['name'] ) ? trim( $block['name'] ) : '';

		if ( '' === $name ) {
			return '';
		}

		// #491 · #492 · #493 — Block Visibility gate. Server-side drop
		// so hidden blocks never emit markup and there is no flash of
		// hidden content. The visibility context is cached per-render
		// call, so a large tree only pays the user-agent parse + role
		// lookup once. Hidden blocks skip the render index bump because
		// they never reach the partial that would consume it, keeping
		// the per-instance suffix stable across visitors.
		//
		// The decision is a LOCAL variable rather than instance state
		// because `renderStatic()` / `renderDynamic()` (below) walk
		// `innerBlocks` recursively via {@see renderInner()} —
		// stashing the decision on `$this` would let each child
		// overwrite its parent's decision before line
		// wrapWithScreenSizeCss reads it.
		$cssHiddenDecision = null;

		if ( null !== $this->visibility && null !== $this->visibilityContext ) {
			$decision = $this->visibility->evaluate( array_merge( $block, [ 'name' => $name ] ), $this->visibilityContext );

			if ( $decision->isHidden() ) {
				return '';
			}

			if ( $decision->isCssHidden() ) {
				$cssHiddenDecision = $decision;
			}
		}

		// Take this block's render index BEFORE walking innerBlocks so
		// the parent's index is stable even though child blocks bump
		// the counter recursively. Partials receive this value via the
		// `$renderIndex` Blade variable so they can mint per-instance
		// IDs without colliding when two blocks share attributes.
		$renderIndex = $this->renderIndex++;

		$attributes      = $this->normalizeAttributes( $block['attributes'] ?? [] );
		$attributes      = $this->stampSiteMeta( $name, $attributes );
		$attributes      = $this->stampLoginout( $name, $attributes );
		$attributes      = $this->stampNavigationIcon( $name, $attributes );

		// `ap.visualEditor.beforeRender` — last chance for hosts and
		// extension packages to mutate the attributes a block will render
		// with. Fires after site-meta / loginout stamping so the resolved
		// `_resolved*` side-channel keys are already present, giving the
		// filter access to both the raw attributes and their resolved
		// values. Callbacks must return an array; non-array returns are
		// ignored so a mistaken `null` / `false` return doesn't blank the
		// block.
		$filteredAttributes = applyFilters( 'ap.visualEditor.beforeRender', $attributes, $name );

		if ( is_array( $filteredAttributes ) ) {
			$attributes = $filteredAttributes;
		}

		$innerBlocks     = $this->normalizeInnerBlocks( $block['innerBlocks'] ?? [] );
		$innerBlocks     = $this->stampSocialLinksContext( $name, $attributes, $innerBlocks );
		$innerBlocks     = $this->stampNavigationContext( $name, $attributes, $innerBlocks );
		$isLoop          = in_array( $name, self::LOOP_BLOCKS, true );

		[ $attributes, $innerBlocks ] = $this->stampCarouselSlides( $name, $attributes, $innerBlocks );

		if ( $isLoop ) {
			app( ResponsiveImages::class )->enterLoop();
		}

		try {
			$innerBlocksHtml = $this->renderInner( $innerBlocks );

			$html = $this->dynamicBlocks->has( $name )
				? $this->renderDynamic( $name, $attributes, $innerBlocksHtml, $innerBlocks, $renderIndex )
				: $this->renderStatic( $name, $attributes, $innerBlocksHtml, $innerBlocks, $renderIndex );
		} finally {
			if ( $isLoop ) {
				app( ResponsiveImages::class )->leaveLoop();
			}
		}

		// If the screen-size rule flagged this block as CSS-hidden at
		// certain breakpoints, wrap its markup in a scope class + emit
		// the matching `@media` rules so the client hides it at those
		// widths without any runtime JS. Zero-cost when the rule is
		// inactive.
		if ( null !== $cssHiddenDecision && [] !== $cssHiddenDecision->hiddenBreakpoints ) {
			$html = $this->wrapWithScreenSizeCss( $html, $cssHiddenDecision );
		}

		// `ap.visualEditor.renderedBlock` — last-mile hook for packages
		// that need to post-process a rendered block. Runs on every block
		// (static or dynamic) so cross-cutting effects (frosted glass,
		// motion wrappers, contrast overlays, etc.) can decorate output
		// without each host having to modify the renderer. Callbacks
		// receive the final HTML, the block name, and the normalized
		// attributes; they must return an HTML string.
		//
		// RECURSION: `renderInner` walks `innerBlocks` through this same
		// method, so the filter fires once per block AT EVERY LEVEL of
		// the tree — a callback that wraps `$html` on a container block
		// (e.g. `core/group`) will ALSO wrap every descendant block
		// unless it gates on `$name` / `$attributes`. Decorators that
		// mean "wrap the outer container only" should branch on the
		// block name before mutating the HTML.
		//
		// ATTRIBUTES SHAPE: `$attributes` is the post-normalization
		// array, which for site-meta and loginout blocks already carries
		// the internal `_resolved*` keys stamped by {@see stampSiteMeta}
		// / {@see stampLoginout} (`_resolvedSiteTitle`,
		// `_resolvedIsUserLoggedIn`, `_resolvedLoginFormHtml`, etc.).
		// Those keys are a package-internal contract and may change
		// without notice — callbacks should treat them as read-only
		// side-channel data, not stable public attributes.
		$filtered = applyFilters( 'ap.visualEditor.renderedBlock', $html, $name, $attributes );

		if ( is_string( $filtered ) ) {
			$html = $filtered;
		}

		// #1034 — a host calling this directly has no `render()` to print
		// the block's queued FAQ questions.
		if ( 0 === $this->renderDepth && 0 === $this->innerDepth ) {
			$html .= app( FaqSchemaAccumulator::class )->flush();
		}

		return $html;
	}

	/**
	 * The placeholder a carousel slide prints as its aria-label until the
	 * carousel numbers it (#1127).
	 *
	 * @since 1.22.0
	 *
	 * @param  string  $nonce  The carousel's `_veCarouselSlides` nonce.
	 * @param  int     $index  The slide's position among its siblings.
	 */
	public static function carouselSlideToken( string $nonce, int $index ): string
	{
		return 'ap-carousel-slide-' . $nonce . '-' . $index;
	}

	/**
	 * Media ids of every image block in a tree.
	 *
	 * @since 1.19.0
	 *
	 * @param  array<int, mixed>  $tree  Normalized block tree.
	 *
	 * @return array<int, int>
	 */
	protected function collectMediaIds( array $tree ): array
	{
		$ids = [];

		foreach ( $tree as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name       = (string) ( $block['name'] ?? '' );
			$attributes = is_array( $block['attributes'] ?? null ) ? $block['attributes'] : [];
			$suffix     = substr( $name, (int) strrpos( $name, '/' ) + 1 );

			foreach ( self::MEDIA_ID_ATTRIBUTES[ $suffix ] ?? [] as $key ) {
				if ( is_numeric( $attributes[ $key ] ?? null ) && (int) $attributes[ $key ] > 0 ) {
					$ids[] = (int) $attributes[ $key ];
				}
			}

			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				$ids = [ ...$ids, ...$this->collectMediaIds( $block['innerBlocks'] ) ];
			}
		}

		return $ids;
	}

	/**
	 * @param  array<string, mixed>  $block
	 *
	 * @return array<string, mixed>
	 *
	 * @since 1.4.0
	 */
	protected function resolveInlineTokensInBlock( array $block, object $resolver ): array
	{
		// Tree has already been normalized to Gutenberg shape at the top
		// of render(), so `attributes` is the canonical key. Reading
		// through BlockShape keeps this call site robust when the
		// method is invoked from a caller that skipped normalization
		// (e.g. via public resolveInlineTokens on a raw tree).
		[ $attrKey, $attrs ] = BlockShape::readAttrs( $block );

		foreach ( $attrs as $key => $value ) {
			if ( is_string( $value ) && str_contains( $value, '{{' ) ) {
				try {
					$attrs[ $key ] = (string) $resolver->render( $value );
				} catch ( Throwable $e ) {
					report( $e );
				}
			}
		}

		$block[ $attrKey ] = $attrs;

		if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && [] !== $block['innerBlocks'] ) {
			$block['innerBlocks'] = array_values( array_map(
				fn ( $inner ) => is_array( $inner ) ? $this->resolveInlineTokensInBlock( $inner, $resolver ) : $inner,
				$block['innerBlocks'],
			) );
		}

		return $block;
	}

	/**
	 * Run the fully assembled document through the
	 * `ap.visualEditor.renderedContent` filter.
	 *
	 * This is the one seam every document-level render funnels through
	 * ({@see \ArtisanPackUI\VisualEditorRendererBlade\View\Components\BlocksComponent},
	 * {@see \ArtisanPackUI\VisualEditorRendererBlade\View\Components\TemplateComponent},
	 * and {@see self::renderMarkup}), so whole-content passes — most
	 * notably the inline-icon hydrator (#717) that resolves
	 * `span.ap-inline-icon` reference spans into SVG — run over the
	 * complete markup, after every block has emitted its HTML. Because a
	 * few partials (tabs, accordion, navigation-overlay) re-enter
	 * {@see self::render} on inner sub-trees, the caller gates this on
	 * `renderDepth === 0` so it runs exactly once per document.
	 *
	 * No-ops cleanly when `artisanpack-ui/hooks` isn't installed.
	 *
	 * @since 1.7.0
	 */
	protected function applyRenderedContentFilter( string $html ): string
	{
		if ( ! function_exists( 'applyFilters' ) ) {
			return $html;
		}

		$filtered = applyFilters( 'ap.visualEditor.renderedContent', $html );

		return is_string( $filtered ) ? $filtered : $html;
	}

	/**
	 * Recursive sibling of {@see render} that walks `innerBlocks`
	 * without resetting the per-tree {@see $renderIndex} counter.
	 *
	 * @since 1.1.0
	 *
	 * @param  array<int, array<string, mixed>>  $tree
	 */
	protected function renderInner( array $tree ): string
	{
		if ( $this->innerDepth >= self::MAX_INNER_DEPTH ) {
			report( new RuntimeException( sprintf(
				'BlockRenderer inner-block depth cap (%d) exceeded — skipping remaining subtree. Likely a malformed or attacker-crafted block payload.',
				self::MAX_INNER_DEPTH,
			) ) );

			return '';
		}

		$this->innerDepth++;

		$out = '';

		try {
			foreach ( $tree as $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}

				$out .= $this->renderBlock( $block );
			}
		} finally {
			$this->innerDepth--;
		}

		return $out;
	}

	/**
	 * Hands a Social Icons block's settings to its `social-link` children
	 * as a `_veSocialLinks` attribute (#1023).
	 *
	 * The editor passes them through block context (`providesContext`),
	 * but children render before their parent here, so the parent's
	 * settings are stamped onto each child up front instead. A child's
	 * own `_veSocialLinks` is always overwritten, so stored content can't
	 * forge one.
	 *
	 * @since 1.18.0
	 *
	 * @param  string                            $name         The block name.
	 * @param  array<string, mixed>              $attributes   The parent's attributes.
	 * @param  array<int, array<string, mixed>>  $innerBlocks  The parent's inner blocks.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function stampSocialLinksContext( string $name, array $attributes, array $innerBlocks ): array
	{
		if ( 'artisanpack/social-links' !== $name ) {
			return $innerBlocks;
		}

		$context = [
			'openInNewTab' => true === ( $attributes['openInNewTab'] ?? false ),
			'showLabels'   => true === ( $attributes['showLabels'] ?? false ),
		];

		foreach ( $innerBlocks as $index => $innerBlock ) {
			if ( ! is_array( $innerBlock ) || 'artisanpack/social-link' !== ( $innerBlock['name'] ?? null ) ) {
				continue;
			}

			$innerAttributes                     = is_array( $innerBlock['attributes'] ?? null ) ? $innerBlock['attributes'] : [];
			$innerAttributes['_veSocialLinks']   = $context;
			$innerBlocks[ $index ]['attributes'] = $innerAttributes;
		}

		return $innerBlocks;
	}

	/**
	 * Hands a Navigation block's submenu settings to every Navigation
	 * Submenu below it as a `_veNavigation` attribute (#1228).
	 *
	 * WordPress passes `showSubmenuIcon` and the submenu visibility through
	 * block context (`providesContext`), but children render before their
	 * parent here, so the navigation stamps its settings onto its
	 * submenus, nested ones included, up front instead. The walk stops at
	 * a nested navigation, which stamps its own subtree when it renders.
	 * A submenu's own `_veNavigation` is always overwritten, so stored
	 * content can't forge one.
	 *
	 * The visibility follows WordPress's
	 * `block_core_navigation_submenu_get_submenu_visibility()`: a legacy
	 * `openSubmenusOnClick` wins when present (`true` → `click`, otherwise
	 * `hover`), then `submenuVisibility` (`hover`, `click` or `always`),
	 * then `hover`.
	 *
	 * @since 1.22.0
	 *
	 * @param  string                            $name         The block name.
	 * @param  array<string, mixed>              $attributes   The navigation's attributes.
	 * @param  array<int, array<string, mixed>>  $innerBlocks  The navigation's inner blocks.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function stampNavigationContext( string $name, array $attributes, array $innerBlocks ): array
	{
		if ( 'core/navigation' !== $name ) {
			return $innerBlocks;
		}

		return $this->stampNavigationDescendants( $innerBlocks, $this->navigationSubmenuContext( $attributes ) );
	}

	/**
	 * The submenu settings a Navigation block hands to its submenus (#1228):
	 * the toggle settings, plus the submenu & overlay colors it sets
	 * (`overlayBackgroundColor` and friends), which color each submenu
	 * container as in WordPress.
	 *
	 * @since 1.22.0
	 * @since 1.22.3 Carries the submenu & overlay colors.
	 *
	 * @param  array<string, mixed>  $attributes  The navigation's attributes.
	 *
	 * @return array<string, bool|string>
	 */
	protected function navigationSubmenuContext( array $attributes ): array
	{
		$showSubmenuIcon = $attributes['showSubmenuIcon'] ?? null;
		$openOnClick     = $attributes['openSubmenusOnClick'] ?? null;
		$visibility      = $attributes['submenuVisibility'] ?? null;

		if ( null !== $openOnClick ) {
			$visibility = true === $openOnClick ? 'click' : 'hover';
		} elseif ( ! in_array( $visibility, [ 'hover', 'click', 'always' ], true ) ) {
			$visibility = 'hover';
		}

		return [
			'showSubmenuIcon'   => null === $showSubmenuIcon || true === $showSubmenuIcon,
			'submenuVisibility' => $visibility,
			...NavigationOverlayColors::contextFrom( $attributes ),
		];
	}

	/**
	 * Stamps `_veNavigation` onto every Navigation Submenu in a subtree,
	 * stopping at nested navigations (#1228).
	 *
	 * @since 1.22.0
	 *
	 * @param  array<int, array<string, mixed>>  $blocks   The subtree.
	 * @param  array<string, bool|string>        $context  The navigation's submenu settings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function stampNavigationDescendants( array $blocks, array $context ): array
	{
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$blockName = $block['name'] ?? null;

			if ( 'core/navigation' === $blockName ) {
				continue;
			}

			if ( 'core/navigation-submenu' === $blockName ) {
				$blockAttributes                  = is_array( $block['attributes'] ?? null ) ? $block['attributes'] : [];
				$blockAttributes['_veNavigation'] = $context;
				$block['attributes']              = $blockAttributes;
			}

			if ( is_array( $block['innerBlocks'] ?? null ) && [] !== $block['innerBlocks'] ) {
				$block['innerBlocks'] = $this->stampNavigationDescendants( $block['innerBlocks'], $context );
			}

			$blocks[ $index ] = $block;
		}

		return $blocks;
	}

	/**
	 * Prepares a Carousel's slides so they render through the normal
	 * pipeline (#1127).
	 *
	 * Only `carousel-slide` children are kept. Each one gets a
	 * `_veCarouselSlide` token, which `carousel-slide.blade.php` prints as
	 * its aria-label, and the carousel gets the token's nonce as
	 * `_veCarouselSlides`. Once the slides have rendered, the carousel
	 * replaces each token with the slide's "n of N" label. Rendering the
	 * slides here, not in the partial, means Block Visibility drops a
	 * hidden slide (so N counts only the slides on the page), a
	 * screen-size rule scopes the slide itself, and each slide renders
	 * once. Both attributes are always overwritten, so stored content
	 * can't forge them.
	 *
	 * @since 1.22.0
	 *
	 * @param  string                            $name         The block name.
	 * @param  array<string, mixed>              $attributes   The carousel's attributes.
	 * @param  array<int, array<string, mixed>>  $innerBlocks  The carousel's inner blocks.
	 *
	 * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}
	 */
	protected function stampCarouselSlides( string $name, array $attributes, array $innerBlocks ): array
	{
		if ( 'artisanpack/carousel' !== $name ) {
			return [ $attributes, $innerBlocks ];
		}

		$nonce                           = bin2hex( random_bytes( 6 ) );
		$attributes['_veCarouselSlides'] = $nonce;
		$slides                          = [];

		foreach ( $innerBlocks as $innerBlock ) {
			if ( 'artisanpack/carousel-slide' !== ( $innerBlock['name'] ?? null ) ) {
				continue;
			}

			$innerAttributes                     = is_array( $innerBlock['attributes'] ?? null ) ? $innerBlock['attributes'] : [];
			$innerAttributes['_veCarouselSlide'] = self::carouselSlideToken( $nonce, count( $slides ) );
			$innerBlock['attributes']            = $innerAttributes;
			$slides[]                            = $innerBlock;
		}

		return [ $attributes, $slides ];
	}

	/**
	 * Stamps `_resolvedSite*` attributes onto `core/site-*` blocks so the
	 * block partials can read site title / tagline / URL / logo without
	 * each one knowing about cms-framework's settings helper.
	 *
	 * Pre-existing `_resolved*` keys win — a host that has already
	 * resolved values upstream (custom Inertia payload, theme
	 * customizer, etc.) keeps full control. The resolver acts as the
	 * default fallback, not an override. Saved trees reach this pass
	 * with their `_resolved*` keys stripped, so only a host that passes
	 * `trust-resolved` gets that control (#1096).
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array<string, mixed>
	 */
	protected function stampSiteMeta( string $name, array $attributes ): array
	{
		if ( null === $this->siteMeta || ! in_array( $name, self::SITE_META_BLOCKS, true ) ) {
			return $attributes;
		}

		$meta = $this->siteMeta->resolve();

		$stamped = [
			'_resolvedSiteTitle'   => $meta['title'],
			'_resolvedSiteTagline' => $meta['description'],
			'_resolvedSiteUrl'     => $meta['url'],
			'_resolvedLogoUrl'     => $meta['logoUrl'],
		];

		// Existing values win — array_merge with the resolver defaults
		// first, host-supplied attributes layered on top.
		return array_merge( $stamped, $attributes );
	}

	/**
	 * Stamps `_resolved*` attributes onto `loginout` blocks so the
	 * partial can emit the right link / form for the current viewer
	 * without each renderer reaching into Laravel's auth stack. The
	 * loggedIn flag, URL, label, wrapper classes, and pre-rendered
	 * login form (when opted in) come from {@see LoginoutResolver}.
	 *
	 * Pre-existing `_resolved*` keys win — hosts that have already
	 * resolved the envelope upstream (Inertia payload, custom auth
	 * middleware, etc.) keep control. The resolver is the default
	 * fallback, not an override. Mirrors {@see stampSiteMeta}, including
	 * the strip that keeps saved values out (#1096).
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array<string, mixed>
	 */
	protected function stampLoginout( string $name, array $attributes ): array
	{
		if ( null === $this->loginout || ! in_array( $name, self::LOGINOUT_BLOCKS, true ) ) {
			return $attributes;
		}

		$envelope = $this->loginout->resolve( $attributes );

		$stamped = [
			'_resolvedIsUserLoggedIn' => $envelope['isUserLoggedIn'],
			'_resolvedLoginoutUrl'    => $envelope['url'],
			'_resolvedLoginoutLabel'  => $envelope['label'],
			'_resolvedLoginoutClass'  => $envelope['classes'],
			'_resolvedLoginFormHtml'  => $envelope['loginFormHtml'],
		];

		return array_merge( $stamped, $attributes );
	}

	/**
	 * Stamps `_resolvedIconSvg` onto navigation links and submenus that
	 * carry an `icon` (#1229), resolved through the icon registry by
	 * {@see NavigationIconResolver}. The partials print it before the
	 * item's label.
	 *
	 * A pre-existing value wins, as with {@see stampSiteMeta}: saved
	 * trees reach this pass with their `_resolved*` keys stripped, so only
	 * a host that passes `trust-resolved` supplies its own (#1096).
	 *
	 * @since 1.22.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array<string, mixed>
	 */
	protected function stampNavigationIcon( string $name, array $attributes ): array
	{
		if (
			! in_array( $name, NavigationIconResolver::BLOCKS, true )
			|| ! isset( $attributes['icon'] )
			|| array_key_exists( NavigationIconResolver::ATTRIBUTE, $attributes )
		) {
			return $attributes;
		}

		$svg = app( NavigationIconResolver::class )->resolve( $attributes['icon'] );

		if ( '' !== $svg ) {
			$attributes[ NavigationIconResolver::ATTRIBUTE ] = $svg;
		}

		return $attributes;
	}

	/**
	 * Resolve the registered {@see DynamicBlock} and coerce its return value
	 * to an HTML string.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>             $attributes
	 * @param  array<int, array<string, mixed>> $innerBlocks  Normalized child tree forwarded to the static
	 *                                                        fallback so partials can read `$innerBlocks` even
	 *                                                        when the dynamic handler is missing or throws.
	 * @param  int                              $renderIndex  Per-tree visit counter forwarded to the static
	 *                                                        fallback so partials still see a stable
	 *                                                        `$renderIndex` value.
	 */
	protected function renderDynamic( string $name, array $attributes, string $innerBlocksHtml, array $innerBlocks = [], int $renderIndex = 0 ): string
	{
		$block = $this->dynamicBlocks->get( $name );

		if ( null === $block ) {
			return $this->renderStatic( $name, $attributes, $innerBlocksHtml, $innerBlocks, $renderIndex );
		}

		try {
			$validated = $block->validateAttrs( $attributes );

			// #650 — dynamic blocks that need their inner tree at render
			// time (e.g. `artisanpack/dynamic-loop` iterating a template)
			// implement WantsInnerBlocks; the renderer forwards the
			// unrendered innerBlocks tree so the block can walk or
			// duplicate it per iteration.
			if ( $block instanceof \ArtisanPackUI\VisualEditor\Blocks\WantsInnerBlocks ) {
				$result = $block->renderWithInner( $validated, $innerBlocks );
			} else {
				$result = $block->render( $validated );
			}

			$html = $this->coerceToString( $result );

			// #874 — dynamic blocks build their own wrapper HTML and
			// don't go through `BlockSupports::wrapperAttrs`, so merge
			// the compiled supports (color, spacing, border, anchor,
			// className, states, responsive, shadow, position, …) into
			// the first opening tag, exactly as a Blade-partial block
			// gets them. The validated attributes win; only the support
			// keys the handler doesn't model (e.g. `anchor`) are taken
			// from the stored attributes, so nothing else it dropped
			// comes back (R-9).
			//
			// Blocks that apply supports themselves (or render no
			// wrapper of their own) opt out; they keep the #490
			// gradient-border post-process, which stamps only the
			// scope class and stays aligned with `$validated`.
			if ( $block->appliesOwnSupports() ) {
				$html = BlockSupports::applyGradientBorder( $html, $validated );
			} else {
				$html = BlockSupports::applyToRenderedHtml(
					$html,
					$block->supportAttributes( array_merge(
						array_intersect_key( $attributes, array_flip( self::SUPPORT_ATTRIBUTE_KEYS ) ),
						$validated,
					) ),
				);
			}

			return $html;
		} catch ( Throwable $e ) {
			report( $e );

			return $this->renderStatic( $name, $attributes, $innerBlocksHtml, $innerBlocks, $renderIndex );
		}
	}

	/**
	 * Resolve the block's Blade partial and render it with the block's
	 * attributes + pre-rendered children.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>             $attributes
	 * @param  array<int, array<string, mixed>> $innerBlocks
	 * @param  int                              $renderIndex  Per-tree visit counter exposed to the partial
	 *                                                        as `$renderIndex`. Templates that need a
	 *                                                        per-instance suffix (e.g. form-control ids)
	 *                                                        should mix it into their id strings to keep
	 *                                                        identical-attribute siblings unique.
	 */
	protected function renderStatic( string $name, array $attributes, string $innerBlocksHtml, array $innerBlocks = [], int $renderIndex = 0 ): string
	{
		$partial = $this->resolvePartial( $name );

		if ( null === $partial ) {
			return $this->renderFallback( $name, $innerBlocksHtml );
		}

		$data = [
			'blockName'       => $name,
			'attributes'      => $attributes,
			'attrs'           => $attributes,
			'innerBlocks'     => $innerBlocks,
			'innerBlocksHtml' => $innerBlocksHtml,
			'renderIndex'     => $renderIndex,
		];

		try {
			return $this->coerceToString( $this->views->make( $partial, $data ) );
		} catch ( Throwable $e ) {
			report( $e );

			return $this->renderFallback( $name, $innerBlocksHtml );
		}
	}

	/**
	 * Resolve the Blade view name for a block.
	 *
	 * Tries `visual-editor-renderer-blade::blocks.{namespace}.{block}` first
	 * so host apps can override individual partials via
	 * `resources/views/vendor/visual-editor-renderer-blade/blocks/`.
	 *
	 * @since 1.0.0
	 */
	protected function resolvePartial( string $name ): ?string
	{
		[ $namespace, $block ] = $this->splitBlockName( $name );

		if ( '' === $namespace || '' === $block ) {
			return null;
		}

		$view = sprintf( 'visual-editor-renderer-blade::blocks.%s.%s', $namespace, $block );

		return $this->views->exists( $view ) ? $view : null;
	}

	/**
	 * Fallback markup for blocks that have no registered partial. Wraps the
	 * rendered children in a comment-bracketed `<div>` so editors can tell
	 * which block type is unknown without breaking the surrounding layout.
	 *
	 * @since 1.0.0
	 */
	protected function renderFallback( string $name, string $innerBlocksHtml ): string
	{
		$safeName = htmlspecialchars( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return sprintf(
			'<!-- visual-editor: no partial for %1$s --><div data-ve-unknown-block="%1$s">%2$s</div>',
			$safeName,
			$innerBlocksHtml,
		);
	}

	/**
	 * Wrap a rendered block in a CSS scope class + emit `@media`
	 * `display:none` rules so the screen-size visibility rule can hide
	 * a block at named breakpoints without any runtime JavaScript.
	 *
	 * The wrapper is a single `<div>` that inherits its parent's flow
	 * so container styles still apply — the block's own root tag stays
	 * intact for CSS selectors already targeting it. The scope class
	 * is per-block so two blocks hidden at different breakpoints don't
	 * accidentally share their rules.
	 *
	 * Legacy min-width keys each emit a width range; desktop-first
	 * device keys emit `@media (max-width:Npx)` (#974).
	 *
	 * @since 1.4.0
	 */
	protected function wrapWithScreenSizeCss( string $html, VisibilityDecision $decision ): string
	{
		$breakpointRegistry = null;

		try {
			$breakpointRegistry = app( BreakpointRegistry::class );
		} catch ( Throwable $e ) {
			// Container binding missing — fall back to a no-op wrap.
			return $html;
		}

		$this->visibilityScopeCounter++;
		$scopeClass = sprintf( 've-vis-%d', $this->visibilityScopeCounter );

		$minWidths = $breakpointRegistry->all();

		// Sort breakpoints ascending by min-width so we can pair each
		// key with the NEXT breakpoint's min-width — 1 as its upper
		// bound. The last (widest) breakpoint has no upper bound and
		// emits a plain `min-width` query. This turns each checkbox
		// into an independent RANGE ("hide at md" = hide 768–1023 only,
		// not "hide from 768 and up forever"), matching the checkbox UI
		// paradigm and letting editors pick non-contiguous ranges.
		asort( $minWidths );
		$orderedKeys      = array_keys( $minWidths );
		$orderedMinWidths = array_values( $minWidths );

		$css = '';

		foreach ( $decision->hiddenBreakpoints as $key ) {
			// Desktop-first device keys (`mobile`, `tablet`) hide at
			// their max-width and below (#974) — the only way to reach
			// phone widths under the first legacy min-width.
			$maxWidth = $breakpointRegistry->maxWidth( $key );

			if ( is_int( $maxWidth ) && $maxWidth > 0 ) {
				$css .= sprintf(
					'@media (max-width:%dpx){.%s{display:none !important;}}',
					$maxWidth,
					$scopeClass,
				);

				continue;
			}

			$position = array_search( $key, $orderedKeys, true );

			if ( false === $position ) {
				continue;
			}

			$min = $orderedMinWidths[ $position ];

			if ( ! is_int( $min ) || $min <= 0 ) {
				continue;
			}

			$nextMin = $orderedMinWidths[ $position + 1 ] ?? null;

			$css .= is_int( $nextMin ) && $nextMin > $min
				? sprintf(
					'@media (min-width:%dpx) and (max-width:%dpx){.%s{display:none !important;}}',
					$min,
					$nextMin - 1,
					$scopeClass,
				)
				: sprintf(
					'@media (min-width:%dpx){.%s{display:none !important;}}',
					$min,
					$scopeClass,
				);
		}

		if ( '' === $css ) {
			return $html;
		}

		$mergedListItem = $this->mergeScopeIntoListItem( $html, $scopeClass, $css )
			?? $this->mergeScopeIntoCarouselSlide( $html, $scopeClass, $css );

		if ( null !== $mergedListItem ) {
			return $mergedListItem;
		}

		return sprintf(
			'<div class="%s" data-ve-vis-scope>%s<style>%s</style></div>',
			$scopeClass,
			$html,
			$css,
		);
	}

	/**
	 * Stamp the visibility scope onto a block whose markup is a single
	 * `<li>` root instead of wrapping it in a `<div>`.
	 *
	 * List-item blocks (`core/navigation-link`, `core/navigation-submenu`,
	 * `core/list-item`, …) render inside a `<ul>` / `<ol>`, where a
	 * `<div>` wrapper is non-conforming and breaks list semantics for
	 * assistive tech. The scope class and `data-ve-vis-scope` marker are
	 * merged onto the `<li>`'s opening tag, and the `<style>` rules are
	 * placed inside it as its last child.
	 *
	 * @since 1.12.0
	 *
	 * @param  string  $html        The rendered block markup.
	 * @param  string  $scopeClass  The per-block `ve-vis-N` scope class.
	 * @param  string  $css         The `@media` rules targeting the scope class.
	 *
	 * @return string|null The merged markup, or null when the markup is not a single `<li>` root.
	 */
	protected function mergeScopeIntoListItem( string $html, string $scopeClass, string $css ): ?string
	{
		return $this->mergeScopeIntoRoot( $html, 'li', $scopeClass, $css );
	}

	/**
	 * Stamp the visibility scope onto a carousel slide's own `<div>` root
	 * (#1127). The carousel's track lays out and steps through its direct
	 * slide children, so a `<div>` wrapper would hide the slide from it.
	 *
	 * @since 1.22.0
	 *
	 * @param  string  $html        The rendered block markup.
	 * @param  string  $scopeClass  The per-block `ve-vis-N` scope class.
	 * @param  string  $css         The `@media` rules targeting the scope class.
	 *
	 * @return string|null The merged markup, or null when the markup is not a single slide root.
	 */
	protected function mergeScopeIntoCarouselSlide( string $html, string $scopeClass, string $css ): ?string
	{
		if ( 1 !== preg_match( '/^<div\b[^>]*\bclass="[^"]*\bwp-block-artisanpack-carousel-slide\b/i', trim( $html ) ) ) {
			return null;
		}

		return $this->mergeScopeIntoRoot( $html, 'div', $scopeClass, $css );
	}

	/**
	 * Merge the visibility scope onto a block's single `<{$tag}>` root:
	 * the scope class joins the root's first `class` attribute, the
	 * `data-ve-vis-scope` marker is added, and the `<style>` rules become
	 * the root's last child.
	 *
	 * @since 1.22.0 Extracted from {@see self::mergeScopeIntoListItem()}.
	 *
	 * @param  string  $html        The rendered block markup.
	 * @param  string  $tag         The root element's tag name (`li`, `div`).
	 * @param  string  $scopeClass  The per-block `ve-vis-N` scope class.
	 * @param  string  $css         The `@media` rules targeting the scope class.
	 *
	 * @return string|null The merged markup, or null when the markup is not a single `<{$tag}>` root.
	 */
	protected function mergeScopeIntoRoot( string $html, string $tag, string $scopeClass, string $css ): ?string
	{
		$trimmed = trim( $html );
		$quoted  = preg_quote( $tag, '/' );

		if ( 1 !== preg_match( '/^<' . $quoted . '(?=[\s>\/])/i', $trimmed ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/<\/' . $quoted . '\s*>$/i', $trimmed, $closeTag ) ) {
			return null;
		}

		// Walk every opening / closing tag token so a run of siblings
		// (`<li>a</li><li>b</li>`) is rejected: the depth may only
		// return to zero on the final closing tag.
		preg_match_all( '/<(\/?)' . $quoted . '(?=[\s>\/])/i', $trimmed, $tokens, PREG_SET_ORDER );

		$depth     = 0;
		$lastIndex = count( $tokens ) - 1;

		foreach ( $tokens as $index => $token ) {
			$depth += '/' === $token[1] ? -1 : 1;

			if ( 0 === $depth && $index !== $lastIndex ) {
				return null;
			}
		}

		if ( 0 !== $depth ) {
			return null;
		}

		$openTag = $this->parseOpeningTagAttributes( $trimmed, 1 + strlen( $tag ) );

		if ( null === $openTag ) {
			return null;
		}

		$attributes = '';
		$classFound = false;

		foreach ( $openTag['attributes'] as $attribute ) {
			// Browsers keep only the first `class` attribute, so the scope
			// is merged into that one and any duplicates pass through.
			if ( ! $classFound && 'class' === strtolower( $attribute['name'] ) ) {
				$classFound  = true;
				$attributes .= sprintf(
					' class="%s"',
					str_replace( '"', '&quot;', trim( $attribute['value'] . ' ' . $scopeClass ) ),
				);

				continue;
			}

			$attributes .= ' ' . $attribute['raw'];
		}

		if ( ! $classFound ) {
			$attributes .= sprintf( ' class="%s"', $scopeClass );
		}

		$inner = substr( $trimmed, $openTag['end'] + 1, -strlen( $closeTag[0] ) );

		return sprintf(
			'<%s%s data-ve-vis-scope>%s<style>%s</style>%s',
			$tag,
			$attributes,
			$inner,
			$css,
			$closeTag[0],
		);
	}

	/**
	 * Tokenize the attributes of an opening tag, starting just after
	 * its tag name. Quoted values may contain `>` and whitespace, and
	 * unquoted values are supported, per the HTML attribute syntax.
	 *
	 * @since 1.12.0
	 *
	 * @param  string  $html    Markup that starts with the opening tag.
	 * @param  int     $offset  Offset of the first byte after the tag name.
	 *
	 * @return array{attributes: array<int, array{name: string, value: string, raw: string}>, end: int}|null
	 *         The attributes in source order and the offset of the tag's closing `>`, or null when the tag is malformed.
	 */
	protected function parseOpeningTagAttributes( string $html, int $offset ): ?array
	{
		$attributes = [];
		$length     = strlen( $html );
		$position   = $offset;

		while ( $position < $length ) {
			$position += strspn( $html, " \t\n\r\f/", $position );

			if ( $position >= $length ) {
				return null;
			}

			if ( '>' === $html[ $position ] ) {
				return [
					'attributes' => $attributes,
					'end'        => $position,
				];
			}

			$matched = preg_match(
				'/\G([^\s"\'>\/=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/',
				$html,
				$match,
				0,
				$position,
			);

			if ( 1 !== $matched ) {
				return null;
			}

			$rawValue = $match[2] ?? '';
			$quote    = '' === $rawValue ? '' : $rawValue[0];

			$attributes[] = [
				'name'  => $match[1],
				'value' => '"' === $quote || "'" === $quote ? substr( $rawValue, 1, -1 ) : $rawValue,
				'raw'   => $match[0],
			];

			$position += strlen( $match[0] );
		}

		return null;
	}

	/**
	 * Split a block name into [namespace, block] suitable for view resolution.
	 *
	 * @since 1.0.0
	 *
	 * @return array{0: string, 1: string}
	 */
	protected function splitBlockName( string $name ): array
	{
		$parts = explode( '/', $name, 2 );

		if ( 2 !== count( $parts ) ) {
			return [ '', '' ];
		}

		return [ trim( $parts[0] ), trim( $parts[1] ) ];
	}

	/**
	 * Coerce whatever a render callback returned to a string.
	 *
	 * @since 1.0.0
	 */
	protected function coerceToString( mixed $value ): string
	{
		if ( $value instanceof View ) {
			try {
				return $value->render();
			} catch ( BindingResolutionException $e ) {
				report( $e );

				return '';
			}
		}

		if ( $value instanceof Htmlable ) {
			return $value->toHtml();
		}

		if ( is_string( $value ) ) {
			return $value;
		}

		if ( $value instanceof Stringable || ( is_object( $value ) && method_exists( $value, '__toString' ) ) ) {
			return (string) $value;
		}

		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * Normalize a block's `attributes` value into an array.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	protected function normalizeAttributes( mixed $attributes ): array
	{
		if ( ! is_array( $attributes ) ) {
			return [];
		}

		/** @var array<string, mixed> $attributes */
		return $attributes;
	}

	/**
	 * Normalize a block's `innerBlocks` value into a list of block arrays.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function normalizeInnerBlocks( mixed $innerBlocks ): array
	{
		if ( ! is_array( $innerBlocks ) ) {
			return [];
		}

		$list = [];

		foreach ( $innerBlocks as $child ) {
			if ( is_array( $child ) ) {
				$list[] = $child;
			}
		}

		return $list;
	}

	/**
	 * Flush one request-scoped accumulator, or null when it isn't bound.
	 *
	 * @since 1.14.0
	 *
	 * @param  class-string  $accumulator
	 */
	protected function drainAccumulator( string $accumulator ): mixed
	{
		if ( ! app()->bound( $accumulator ) ) {
			return null;
		}

		return app( $accumulator )->flush();
	}
}
