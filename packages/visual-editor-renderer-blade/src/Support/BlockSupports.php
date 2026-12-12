<?php

/**
 * Block-supports compiler — Keystone #50.
 *
 * Walks a block's attribute tree and produces the canonical wrapper
 * classes + inline style declarations that WordPress core's
 * `apply_block_supports()` would emit server-side. Each Blade block
 * partial calls {@see compile} and merges the result with its own
 * block-specific classes (e.g. `wp-block-group`, `is-layout-flex`).
 *
 * Coverage parity with WordPress core block-supports modules:
 * - `align`        → `align{wide|full|left|center|right}` class
 * - `color`        → `backgroundColor`, `textColor`, `gradient`
 *                    palette slugs as `has-{slug}-*` classes plus the
 *                    `has-background` / `has-text-color` markers;
 *                    custom values from `style.color.*` as inline
 *                    declarations + the same marker classes.
 * - `spacing`      → `style.spacing.padding` / `style.spacing.margin`
 *                    (string or per-side object) and `blockGap`.
 * - `border`       → radius (string or per-corner object), color,
 *                    style, width; plus per-side
 *                    `style.border.{top|right|bottom|left}` objects.
 *                    Palette slugs via `borderColor`.
 * - `background`   → `style.background.*` image, size, position,
 *                    repeat and attachment (#873).
 * - `typography`   → custom values from `style.typography.*`;
 *                    palette slugs from `fontSize` / `fontFamily`.
 * - `align (text)` → `textAlign` attribute → inline `text-align`.
 * - `className`    → user-supplied class string appended verbatim.
 * - `anchor`       → `attributes.anchor` lifted into the `id` slot.
 *
 * Preset references emitted by Gutenberg as `var:preset|{path}` are
 * expanded into CSS `var(--wp--preset--{kebab-path})` so that a
 * `style.color.background = "var:preset|color|primary"` lands in the
 * rendered HTML as `background-color: var(--wp--preset--color--primary)`.
 * That mirrors WordPress core's behavior in
 * `_wp_to_kebab_case`-driven serializers.
 *
 * @package    ArtisanPack_UI
 * @subpackage VisualEditorRendererBlade
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\VisualEditorRendererBlade\Support;

use ArtisanPackUI\VisualEditor\BoxShadow\BoxShadowEmitter;
use ArtisanPackUI\VisualEditor\BoxShadow\BoxShadowResolver;
use ArtisanPackUI\VisualEditor\Effects\EffectsCompiler;
use ArtisanPackUI\VisualEditor\GradientBorder\GradientBorderEmitter;
use ArtisanPackUI\VisualEditor\GradientBorder\GradientBorderResolver;
use ArtisanPackUI\VisualEditor\Position\PositionEmitter;
use ArtisanPackUI\VisualEditor\Position\PositionResolver;
use ArtisanPackUI\VisualEditor\Resources\PresetRegistry;
use ArtisanPackUI\VisualEditor\Responsive\BreakpointRegistry;
use ArtisanPackUI\VisualEditor\States\StateCssEmitter;
use ArtisanPackUI\VisualEditor\States\StateRegistry;
use ArtisanPackUI\VisualEditor\States\StateValueResolver;
use ArtisanPackUI\VisualEditor\Support\CssValue;
use ArtisanPackUI\VisualEditorRendererBlade\Services\BoxShadowCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\ElementsCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\GradientBorderCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\PositionCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\ResponsiveCssAccumulator;
use ArtisanPackUI\VisualEditorRendererBlade\Services\StateCssAccumulator;
use Throwable;

class BlockSupports
{
	/**
	 * Path → CSS property mapping for responsive overrides. Paths
	 * outside this map are ignored by the generic emitter; blocks
	 * with bespoke layout concerns (e.g. `artisanpack/columns` and
	 * its `columnCount`) handle their own responsive paths inside
	 * the partial.
	 */
	protected const RESPONSIVE_CSS_PROPERTY_MAP = [
		'style.spacing.padding'  => 'padding',
		'style.spacing.margin'   => 'margin',
		'style.spacing.blockGap' => 'gap',
		'style.border.radius'    => 'border-radius',
		'style.border.width'     => 'border-width',
		'style.border.style'     => 'border-style',
		'style.border.color'     => 'border-color',
		// #877 — typography, colour and dimension overrides. The bare
		// `fontSize` / `textColor` / `backgroundColor` paths carry a
		// preset slug ({@see self::RESPONSIVE_PRESET_PATHS}); `height`
		// (spacer) and `minHeight` (cover) carry the block's own
		// attribute ({@see self::RESPONSIVE_UNIT_PATHS}).
		'style.typography.fontSize'  => 'font-size',
		'fontSize'                   => 'font-size',
		'style.color.text'           => 'color',
		'textColor'                  => 'color',
		'style.color.background'     => 'background-color',
		'backgroundColor'            => 'background-color',
		'style.dimensions.minHeight' => 'min-height',
		'height'                     => 'height',
		'minHeight'                  => 'min-height',
		// `width` is intentionally absent. The artisanpack/column block
		// translates its `width` attribute to a `flex-basis` declaration
		// (not `width`), and the WP core `.wp-block-columns:not(.is-not-stacked-on-mobile) > .wp-block-column { flex-basis: 100% !important }`
		// stacking rule only loses to another `flex-basis` rule of
		// equal-or-greater specificity. The column partial handles
		// `responsive.width` itself (see column.blade.php) — same
		// pattern as columns.blade.php handles `responsive.columnCount`.
	];

	/**
	 * Per-side longhands for a responsive property whose object value is
	 * not keyed by box side. A per-axis `blockGap` is `{top, left}`, and
	 * `gap-top` / `gap-left` aren't CSS properties, so it maps to
	 * `row-gap` / `column-gap` the way the base style does (#914). A
	 * per-corner radius uses the Gutenberg corner names (#918).
	 */
	protected const RESPONSIVE_AXIS_PROPERTIES = [
		'gap'           => [ 'top' => 'row-gap', 'left' => 'column-gap' ],
		'border-radius' => [
			'topLeft'     => 'border-top-left-radius',
			'topRight'    => 'border-top-right-radius',
			'bottomRight' => 'border-bottom-right-radius',
			'bottomLeft'  => 'border-bottom-left-radius',
		],
	];

	/**
	 * The keys of a responsive path whose value may be a per-side object
	 * (#918). Older editor builds stored one side of such a value under a
	 * deeper key (`style.spacing.blockGap.left`), which
	 * {@see self::foldLegacyResponsivePaths()} folds back in; a scalar
	 * value is spread over these keys when one side is laid over it.
	 *
	 * @since 1.15.2
	 */
	protected const RESPONSIVE_OBJECT_SIDES = [
		'style.spacing.padding'  => [ 'top', 'right', 'bottom', 'left' ],
		'style.spacing.margin'   => [ 'top', 'right', 'bottom', 'left' ],
		'style.spacing.blockGap' => [ 'top', 'left' ],
		'style.border.radius'    => [ 'topLeft', 'topRight', 'bottomRight', 'bottomLeft' ],
	];

	/**
	 * Responsive paths whose value is a preset slug, mapped to the
	 * preset category it expands under (#877): a `fontSize` override of
	 * `small` emits `font-size: var(--wp--preset--font-size--small)`.
	 *
	 * @since 1.15.0
	 */
	protected const RESPONSIVE_PRESET_PATHS = [
		'fontSize'        => 'font-size',
		'textColor'       => 'color',
		'backgroundColor' => 'color',
	];

	/**
	 * Responsive paths whose numeric value takes its unit from a sibling
	 * attribute (#877), with the fallback unit when none resolves. Cover
	 * stores `minHeight: 50` next to `minHeightUnit: 'vh'`; spacer
	 * heights are strings, but a legacy numeric height means pixels.
	 *
	 * @since 1.15.0
	 *
	 * @var array<string, array{0: string|null, 1: string}>
	 */
	protected const RESPONSIVE_UNIT_PATHS = [
		'minHeight' => [ 'minHeightUnit', 'px' ],
		'height'    => [ null, 'px' ],
	];

	/**
	 * Units a numeric {@see self::RESPONSIVE_UNIT_PATHS} value may take.
	 * Mirrors the cover partial's own list.
	 *
	 * @since 1.15.0
	 */
	protected const RESPONSIVE_ALLOWED_UNITS = [ 'px', 'em', 'rem', 'vh', 'vw', '%' ];

	/**
	 * Recognized values for the block-level `align` attribute. Values
	 * outside this set are dropped to keep stored data from injecting
	 * arbitrary class names into the wrapper.
	 */
	protected const ALIGN_VALUES = [ 'wide', 'full', 'left', 'center', 'right' ];

	/**
	 * The longest state `_scopeId` {@see self::compileStates()} accepts.
	 *
	 * @since 1.20.0
	 */
	private const SCOPE_ID_MAX_LENGTH = 64;

	/**
	 * The one grammar for "what characters may appear in a user-authored
	 * CSS value written into a `<style>` block". Everything a length,
	 * percentage, `calc()` expression or CSS custom property needs —
	 * letters, digits, whitespace, and `_ + - * / . , ( ) % #` — and
	 * nothing else. The CSS-structural characters that could close a
	 * declaration, rule, or the `<style>` element itself
	 * (`; { } < > : " ' \ @`) are deliberately absent, so a stored value
	 * can neither inject a sibling declaration/rule nor break out of the
	 * tag.
	 *
	 * Shared by {@see self::sanitizeCssValue()} (strips offending chars)
	 * and {@see self::safeCssValue()} (rejects the whole value). Mirrored
	 * by the `safeCssValue` helper in the React and Vue renderers so all
	 * three drop the same hostile values (kept honest by the
	 * `renderer-markup-parity` suite).
	 *
	 * The whitespace set is spelled out as the ASCII characters
	 * (` \t\n\r\f`) rather than `\s` on purpose: PCRE `\s` (this pattern
	 * carries no `/u`) and ECMAScript `\s` disagree on Unicode whitespace
	 * (e.g. U+00A0), which would let JS keep a value Blade drops. The
	 * literal class keeps all three renderers byte-identical. `/u` is also
	 * deliberately absent so an invalid-UTF-8 value fails the match as a
	 * disallowed byte instead of erroring `preg_match` into a false pass.
	 */
	private const CSS_VALUE_DISALLOWED = '/[^a-zA-Z0-9_+\-*\/.,()%#\t\n\r\f ]/';

	/**
	 * Per-request cache for the position payload produced at the top of
	 * {@see compile()} so {@see compilePosition()} can reuse it without
	 * walking the resolver a second time (#640). Not a permanent cache
	 * — cleared after {@see compilePosition()} reads it so the next
	 * `compile()` invocation captures its own block's payload.
	 *
	 * @var array<string, mixed>|null
	 */
	protected static ?array $positionPayloadCache = null;

	/**
	 * Compile a block's attributes into the wrapper class / style / id
	 * triple every Blade partial merges with its own block-specific
	 * classes.
	 *
	 * @since 1.0.0
	 * @since 1.15.2 Accepts `$columnsGap` (#914).
	 *
	 * @param  array<string, mixed>  $attributes  Raw block attributes from
	 *                                            the persisted block tree.
	 * @param  bool                  $columnsGap  Whether the block is a Columns
	 *                                            block, whose responsive gap
	 *                                            rules also set `--ap-columns-gap`.
	 *
	 * @return array{classes: array<int, string>, style: string, id: ?string}
	 *         `classes` is deduped + ordered. `style` is a
	 *         semicolon-separated declaration list (no leading/trailing
	 *         whitespace; trailing semicolon present iff any declaration
	 *         was emitted). `id` is `null` when no `anchor` attribute is
	 *         set.
	 */
	public static function compile( array $attributes, bool $columnsGap = false ): array
	{
		$classes = [];
		$style   = [];

		// Some legacy block schemas stored `style` as a string variant
		// id (e.g. `core/separator` shipped with `style: "default"`).
		// Normalize: if `style` isn't an associative array, drop it
		// from the compile pass so the per-category resolvers don't
		// trip on `'default'['color']` lookups. The block partial keeps
		// access to the original string attribute through its own
		// `$attributes` variable.
		if ( isset( $attributes['style'] ) && ! is_array( $attributes['style'] ) ) {
			unset( $attributes['style'] );
		}

		self::applyAlign( $attributes, $classes );
		self::applyTextAlign( $attributes, $classes );
		self::applyColor( $attributes, $classes, $style );
		self::applyBackground( $attributes, $style );
		self::applySpacing( $attributes, $style );
		self::applyBorder( $attributes, $classes, $style );
		self::applyTypography( $attributes, $classes, $style );
		self::applyDimensions( $attributes, $classes, $style );
		self::applyClassName( $attributes, $classes );

		$id = self::resolveAnchor( $attributes );

		// Stable order: preserve the insertion order produced by the
		// applier methods. `array_unique` keeps the first occurrence,
		// `array_values` flattens the keys for predictable iteration.
		$classes = array_values( array_unique( array_filter( $classes, static fn ( string $class ): bool => '' !== trim( $class ) ) ) );

		// #640 — resolve the position payload once and thread it through
		// both the inline-style stamp (below) and compilePosition() (via
		// self::$positionPayloadCache). The inline stamp runs BEFORE
		// `$styleString` composition so the base declarations land in
		// the wrapper's `style` attribute; compilePosition emits the
		// scoped `<style>` rules for the same payload later. Guard
		// against `resolve()` returning null so the array offset on
		// line below doesn't trip a PHP 8 warning for every block that
		// has no position attributes (the default path).
		$positionPayload            = PositionResolver::resolve( $attributes );
		self::$positionPayloadCache = $positionPayload;
		// #929 — the inline stamp is `!important`, which no `@media` rule
		// can beat, so a block with breakpoint overrides relies on the
		// scoped rules alone.
		$positionInlineBase = [] === ( $positionPayload['breakpoints'] ?? [] )
			? self::baseInlinePositionStyle( $positionPayload['base'] ?? null )
			: '';

		if ( '' !== $positionInlineBase ) {
			$style[] = $positionInlineBase;
		}

		$styleString = '' === implode( '', $style ) ? '' : implode( '; ', $style ) . ';';

		$responsive = self::compileResponsive( $attributes, null, $columnsGap );

		if ( '' !== $responsive['class'] ) {
			$classes[] = $responsive['class'];

			// Push into the per-request accumulator so a single
			// `<style data-ve-responsive>` block at the top of the
			// render output picks up every block's rules. The push is
			// keyed by scope class so the same payload on N siblings
			// only emits once.
			self::pushResponsive( $responsive['class'], $responsive['rules'] );
		}

		$states = self::compileStates( $attributes );

		if ( '' !== $states['class'] ) {
			$classes[] = $states['class'];

			self::pushStates( $states['class'], $states['rules'] );
		}

		$gradientBorder = self::compileGradientBorder( $attributes );

		if ( '' !== $gradientBorder['class'] ) {
			$classes[] = $gradientBorder['class'];

			self::pushGradientBorder( $gradientBorder['class'], $gradientBorder['rules'] );
		}

		$boxShadow = self::compileBoxShadow( $attributes );

		if ( '' !== $boxShadow['class'] ) {
			$classes[] = $boxShadow['class'];

			self::pushBoxShadow( $boxShadow['class'], $boxShadow['rules'] );
		}

		$position = self::compilePosition( $attributes );

		if ( '' !== $position['class'] ) {
			$classes[] = $position['class'];

			self::pushPosition( $position['class'], $position['rules'] );
		}

		// #852 — per-block Elements API colors (Color → Link, heading /
		// button element colors) for every block, not just navigation.
		$elements = ElementsSupport::compile( $attributes );

		if ( '' !== $elements['class'] ) {
			$classes[] = $elements['class'];

			self::pushElements( $elements['class'], $elements['style'] );
		}

		// #881 — block effects (opacity, overflow, backdrop filter, blend
		// mode, z-index, clip, text clip) and the block's Custom CSS, under
		// one hashed scope class. Pushed with the layout container rules so
		// it lands in the same `<style data-ve-responsive>` block.
		$effects = EffectsCompiler::compile( $attributes );

		if ( null !== $effects ) {
			$classes[] = $effects['class'];

			self::pushResponsive( $effects['class'], $effects['css'] );
		}

		return [
			'classes'             => $classes,
			'style'               => $styleString,
			'id'                  => $id,
			'responsiveCss'       => '',
			'responsiveClass'     => $responsive['class'],
			'responsiveRules'     => $responsive['rules'],
			'statesClass'         => $states['class'],
			'statesRules'         => $states['rules'],
			'gradientBorderClass' => $gradientBorder['class'],
			'gradientBorderRules' => $gradientBorder['rules'],
			'boxShadowClass'      => $boxShadow['class'],
			'boxShadowRules'      => $boxShadow['rules'],
			'positionClass'       => $position['class'],
			'positionRules'       => $position['rules'],
			'elementsClass'       => $elements['class'],
			'elementsRules'       => $elements['style'],
		];
	}

	/**
	 * Push responsive CSS rules into the per-request accumulator.
	 * Called automatically from {@see compile}; the columns/column
	 * partial helpers below call it too for their own bespoke rules
	 * (columnCount, flex-basis).
	 *
	 * @since 1.0.0
	 */
	public static function pushResponsive( string $scope, string $rules ): void
	{
		self::pushToAccumulator( ResponsiveCssAccumulator::class, $scope, $rules );
	}

	/**
	 * Push state design tool CSS rules into the per-request accumulator (#488).
	 *
	 * @since 1.0.0
	 */
	public static function pushStates( string $scope, string $rules ): void
	{
		self::pushToAccumulator( StateCssAccumulator::class, $scope, $rules );
	}

	/**
	 * Push gradient border CSS rules into the per-request accumulator (#490).
	 *
	 * @since 1.1.0
	 */
	public static function pushGradientBorder( string $scope, string $rules ): void
	{
		self::pushToAccumulator( GradientBorderCssAccumulator::class, $scope, $rules );
	}

	/**
	 * Push box shadow CSS rules into the per-request accumulator (#607).
	 *
	 * @since 1.2.0
	 */
	public static function pushBoxShadow( string $scope, string $rules ): void
	{
		self::pushToAccumulator( BoxShadowCssAccumulator::class, $scope, $rules );
	}

	/**
	 * Push Elements API rules into the per-request accumulator (#852).
	 *
	 * @since 1.14.0
	 */
	public static function pushElements( string $scope, string $rules ): void
	{
		self::pushToAccumulator( ElementsCssAccumulator::class, $scope, $rules );
	}

	/**
	 * Push CSS position rules into the per-request accumulator (#640).
	 *
	 * @since 1.4.0
	 */
	public static function pushPosition( string $scope, string $rules ): void
	{
		self::pushToAccumulator( PositionCssAccumulator::class, $scope, $rules );
	}

	/**
	 * Split {@see compile}'s class / style output into a `background`
	 * bucket and a `wrapper` bucket (#583).
	 *
	 * Most blocks paint their background on the same element that
	 * carries the wrapper class — so {@see wrapperAttrs} just merges
	 * everything onto that element and the partial never needs to
	 * worry about routing. The `core/cover` block is the exception:
	 * the painted surface is the `wp-block-cover__background` overlay
	 * span layered on top of the image, not the outer `<div>`. Background
	 * classes / inline declarations applied to the wrapper sit behind
	 * the image and never render. This helper carves the
	 * background-affecting output out of `compile`'s return so the
	 * cover partial can route it onto the overlay while keeping
	 * everything else (layout, alignment, text color, anchor, border,
	 * spacing, typography, animations) on the wrapper.
	 *
	 * Classes routed to the `background` bucket:
	 * - `has-background` marker.
	 * - `has-{slug}-background-color` (palette background slug).
	 * - `has-{slug}-gradient-background` (palette gradient slug).
	 *
	 * Inline declarations routed to the `background` bucket:
	 * - `background: ...` (shorthand / custom gradient).
	 * - every `background-*` longhand — `background-color` and the
	 *   background image with its `background-size`,
	 *   `background-position`, `background-repeat` and
	 *   `background-attachment`, so the image keeps its sizing on the
	 *   element it paints on.
	 *
	 * Every other class / declaration is kept in the `wrapper` bucket
	 * untouched.
	 *
	 * @since 1.1.0
	 * @since 1.15.3 Routes every `background-*` longhand with the image.
	 *
	 * @param  array<int, string>  $classes  `compile`'s `classes` return.
	 * @param  string              $style    `compile`'s `style` return
	 *                                       (semicolon-separated
	 *                                       declaration list).
	 *
	 * @return array{
	 *     background: array{classes: array<int, string>, style: string},
	 *     wrapper:    array{classes: array<int, string>, style: string},
	 * }
	 */
	public static function splitBackgroundOutput( array $classes, string $style ): array
	{
		$backgroundClasses = [];
		$wrapperClasses    = [];

		foreach ( $classes as $class ) {
			if ( ! is_string( $class ) ) {
				continue;
			}

			if ( self::isBackgroundClass( $class ) ) {
				$backgroundClasses[] = $class;

				continue;
			}

			$wrapperClasses[] = $class;
		}

		[ $backgroundStyle, $wrapperStyle ] = self::partitionBackgroundStyle( $style );

		return [
			'background' => [
				'classes' => $backgroundClasses,
				'style'   => $backgroundStyle,
			],
			'wrapper'    => [
				'classes' => $wrapperClasses,
				'style'   => $wrapperStyle,
			],
		];
	}

	/**
	 * Compile the cover block's overlay-specific color / gradient
	 * attributes into a `{classes, style}` bundle the cover partial
	 * merges into the overlay span (#583).
	 *
	 * The cover block stores its overlay color under bespoke top-level
	 * attribute names (`overlayColor`, `customOverlayColor`,
	 * `customGradient`) instead of the generic `backgroundColor` /
	 * `style.color.background` slots that {@see compile} understands.
	 * Without this helper those values land on neither the wrapper nor
	 * the overlay — they're silently dropped — because `compile`
	 * doesn't look at the cover-only attribute names. The `gradient`
	 * palette slug shares its attribute name with the generic block-
	 * supports input, so it already flows through `compile` → split →
	 * overlay and is intentionally NOT re-emitted here.
	 *
	 * Precedence (matches WordPress core's `render_block_core_cover`):
	 * palette `overlayColor` wins over `customOverlayColor`; the
	 * `customGradient` declaration layers on top of either color
	 * because `background` shorthand and `background-color` map to
	 * different cascade slots on the overlay span.
	 *
	 * @since 1.1.0
	 * @since 1.15.3 Drops values {@see self::supportValue()} rejects (#920 review).
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{classes: array<int, string>, style: string}
	 */
	public static function compileCoverOverlay( array $attributes ): array
	{
		$classes = [];
		$style   = [];

		$overlaySlug      = self::stringAttr( $attributes['overlayColor'] ?? null );
		$customOverlay    = self::supportValue( 'background-color', self::stringAttr( $attributes['customOverlayColor'] ?? null ) );
		$customGradient   = self::supportValue( 'background', self::stringAttr( $attributes['customGradient'] ?? null ) );

		if ( '' !== $overlaySlug ) {
			$classes[] = 'has-' . self::slugify( $overlaySlug ) . '-background-color';
			$classes[] = 'has-background';
		} elseif ( null !== $customOverlay ) {
			$style[]   = 'background-color: ' . $customOverlay;
			$classes[] = 'has-background';
		}

		if ( null !== $customGradient ) {
			$style[]   = 'background: ' . $customGradient;
			$classes[] = 'has-background';
		}

		return [
			'classes' => array_values( array_unique( $classes ) ),
			'style'   => [] === $style ? '' : implode( '; ', $style ) . ';',
		];
	}

	/**
	 * Apply the gradient border feature to an already-rendered block's
	 * HTML output (#490).
	 *
	 * Static blocks (Blade partials) get gradient border handling for
	 * free via {@see wrapperAttrs} → {@see compile}. Dynamic blocks
	 * (subclasses of `DynamicBlock`) render their own HTML and never
	 * call into the compile pipeline — so the renderer pipes their
	 * output through this method to push the scope's CSS rule into the
	 * accumulator AND stamp the scope class onto the first opening
	 * tag.
	 *
	 * No-op when the block carries no gradient border configuration at
	 * any cascade level. Idempotent on the class injection — calling
	 * twice with the same scope is harmless (the class is deduped at
	 * the wrapper level by the consumer).
	 *
	 * @since 1.1.0
	 *
	 * @param  string               $html       Block's pre-rendered HTML.
	 * @param  array<string, mixed> $attributes Block's attribute payload
	 *                                          (the same shape `compile`
	 *                                          would receive).
	 */
	public static function applyGradientBorder( string $html, array $attributes ): string
	{
		if ( '' === $html ) {
			return $html;
		}

		$compiled = self::compileGradientBorder( $attributes );

		if ( '' === $compiled['class'] || '' === $compiled['rules'] ) {
			return $html;
		}

		self::pushGradientBorder( $compiled['class'], $compiled['rules'] );

		return self::injectClassIntoFirstTag( $html, $compiled['class'] );
	}

	/**
	 * Merge a block's compiled supports into an already-rendered dynamic
	 * block's wrapper (#874).
	 *
	 * Blade-partial blocks get their supports from {@see wrapperAttrs}.
	 * Dynamic blocks render their own HTML, so the renderer pipes the
	 * output through here instead: {@see compile} (plus animations) runs
	 * against `$attributes` and the result is merged into the wrapper
	 * element of `$html`:
	 * - an element carrying a `data-ve-wrapper` attribute, when the
	 *   handler marks one;
	 * - otherwise the first element, skipping leading whitespace,
	 *   comments, `<style>`, `<script>`, `<template>`, `<noscript>`,
	 *   `<link>` and `<meta>` (so a block that prints its own assets first
	 *   still has its real wrapper targeted) and leading decorative
	 *   elements: any `<svg>` and any element with `aria-hidden="true"`,
	 *   so the classes and anchor `id` never land on a hidden icon.
	 *
	 * The merge never overrides the handler's own output:
	 * - classes are appended and deduped;
	 * - a declaration is added only when the wrapper's `style` doesn't
	 *   already set that property, a shorthand that resets it (an existing
	 *   `padding` blocks `padding-top`), or a longhand it would reset (an
	 *   existing `background-color` blocks `background`);
	 * - `id` and the animation `data-*` attributes are added only when
	 *   absent.
	 *
	 * That keeps the merge idempotent for a handler that already applied
	 * some supports itself. Returns `$html` unchanged when there is no
	 * wrapper element to target or nothing to merge.
	 *
	 * @since 1.15.0
	 *
	 * A dynamic block that applies its supports itself, or renders no
	 * wrapper of its own, opts out with `DynamicBlock::appliesOwnSupports()`.
	 *
	 * @param  string                $html        Block's pre-rendered HTML.
	 * @param  array<string, mixed>  $attributes  Attribute payload to
	 *                                            compile supports from.
	 */
	public static function applyToRenderedHtml( string $html, array $attributes ): string
	{
		$tag = self::locateWrapperTag( $html );

		if ( null === $tag ) {
			return $html;
		}

		$compiled   = self::compile( $attributes );
		$animations = self::resolveAnimations( $attributes );

		$classes = $compiled['classes'];
		$extra   = [];

		if ( null !== $animations ) {
			$classes = array_merge( $classes, $animations['classes'] );

			preg_match_all( '/([a-zA-Z0-9_:.-]+)="([^"]*)"/', $animations['dataString'], $pairs, PREG_SET_ORDER );

			foreach ( $pairs as $pair ) {
				$extra[ strtolower( $pair[1] ) ] = [ $pair[1], $pair[2] ];
			}
		}

		if ( [] === $classes && '' === $compiled['style'] && null === $compiled['id'] && [] === $extra ) {
			return $html;
		}

		$attrs = self::parseTagAttributes( $tag['attributes'] );

		if ( [] !== $classes ) {
			$existing = isset( $attrs['class'] ) ? html_entity_decode( (string) $attrs['class'][1], ENT_QUOTES | ENT_HTML5 ) : '';
			$tokens   = preg_split( '/\s+/', trim( $existing ) ) ?: [];
			$merged   = array_values( array_unique( array_filter(
				array_merge( $tokens, $classes ),
				static fn ( string $class ): bool => '' !== trim( $class ),
			) ) );

			$attrs['class'] = [ $attrs['class'][0] ?? 'class', e( implode( ' ', $merged ) ) ];
		}

		if ( '' !== $compiled['style'] ) {
			$existing = isset( $attrs['style'] ) ? html_entity_decode( (string) $attrs['style'][1], ENT_QUOTES | ENT_HTML5 ) : '';
			$merged   = self::mergeStyleDeclarations( $existing, $compiled['style'] );

			if ( '' !== $merged ) {
				$attrs['style'] = [ $attrs['style'][0] ?? 'style', e( $merged ) ];
			}
		}

		if ( null !== $compiled['id'] && ! isset( $attrs['id'] ) ) {
			$attrs['id'] = [ 'id', e( $compiled['id'] ) ];
		}

		foreach ( $extra as $key => $pair ) {
			if ( ! isset( $attrs[ $key ] ) ) {
				$attrs[ $key ] = $pair;
			}
		}

		$parts = [];

		foreach ( $attrs as $pair ) {
			$parts[] = null === $pair[1]
				? $pair[0]
				: sprintf( '%s="%s"', $pair[0], str_replace( '"', '&quot;', $pair[1] ) );
		}

		$rebuilt = '<' . $tag['name'] . ( [] === $parts ? '' : ' ' . implode( ' ', $parts ) ) . ( $tag['selfClosing'] ? ' />' : '>' );

		return substr( $html, 0, $tag['offset'] ) . $rebuilt . substr( $html, $tag['offset'] + $tag['length'] );
	}

	/**
	 * Walk the `attributes.responsive` payload and emit a scoped
	 * `<style>` block that overrides the base wrapper styles at each
	 * declared breakpoint.
	 *
	 * The payload is path-keyed (`{ "style.spacing.padding": { md: "2rem" } }`
	 * — same shape the `withResponsiveAttributes` editor HOC writes).
	 * Paths in {@see self::RESPONSIVE_CSS_PROPERTY_MAP} are handled by
	 * the generic CSS emitter; everything else (e.g. the columns
	 * block's `columnCount` override) is the partial's responsibility.
	 *
	 * Returns `{class, rules}` — the class merges into the wrapper
	 * class list so the emitted `@media` rules target it; `rules` is
	 * the bare CSS body (no surrounding `<style>` tag) that gets
	 * pushed into the per-request {@see ResponsiveCssAccumulator}.
	 * Both are empty when no actionable overrides are present.
	 *
	 * #509 — consolidated emission. compile() automatically pushes
	 * these rules into the accumulator, and `<x-ve-blocks>` /
	 * `<x-ve-template>` drain the accumulator into one
	 * `<style data-ve-responsive>` block at the top of the render
	 * output. Per-block partials no longer emit their own `<style>`
	 * tags inline.
	 *
	 * @since 1.0.0
	 * @since 1.15.0 Accepts a `$propertyMap` so a partial can emit its
	 *               own paths (spacer `width`) through the same emitter.
	 * @since 1.15.2 Accepts `$columnsGap`: a Columns block's gap rules
	 *               also set `--ap-columns-gap`, so the Column width calc
	 *               follows the breakpoint's gap instead of the base (#914).
	 * @since 1.15.2 Reads overrides older editor builds saved under a
	 *               legacy path ({@see self::foldLegacyResponsivePaths()},
	 *               #918).
	 *
	 * @param  array<string, mixed>         $attributes
	 * @param  array<string, string>|null  $propertyMap  Path → CSS property;
	 *                                                   `null` uses
	 *                                                   {@see self::RESPONSIVE_CSS_PROPERTY_MAP}.
	 * @param  bool                        $columnsGap   Whether the block is a
	 *                                                   Columns block.
	 *
	 * @return array{class: string, rules: string}
	 */
	public static function compileResponsive( array $attributes, ?array $propertyMap = null, bool $columnsGap = false ): array
	{
		$responsive = $attributes['responsive'] ?? null;

		if ( ! is_array( $responsive ) || [] === $responsive ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		$propertyMap ??= self::RESPONSIVE_CSS_PROPERTY_MAP;

		// The scope hashes the payload as stored, so content that only
		// uses the property paths keeps its class (#918).
		$stored     = $responsive;
		$responsive = self::foldLegacyResponsivePaths( $responsive, $propertyMap );
		$columnsGap = $columnsGap && isset( $propertyMap['style.spacing.blockGap'], $responsive['style.spacing.blockGap'] );

		// Pull the request-scoped registry from the container so
		// host-configured breakpoints (theme.json → config) are
		// respected. `fromLayers()` without args only returns the
		// Tailwind defaults — any custom key (e.g. `3xl`) would
		// resolve to null here and the override would be silently
		// dropped at render time. The fallback to defaults preserves
		// the behavior for callers (mostly tests) that hit
		// `compileResponsive` outside the container.
		$registry = function_exists( 'app' )
			? self::resolveRegistry()
			: BreakpointRegistry::fromLayers();
		$rules    = [];
		$scope    = self::generateResponsiveScopeClass( self::responsiveHashInput( $stored, $attributes, $propertyMap, $columnsGap ) );

		// Tripled scope class boosts the rule's specificity to
		// (0,0,3,0), matching WP core's own
		// `.wp-block-columns:not(.is-not-stacked-on-mobile) > .wp-block-column`
		// rule. Both rules then carry `!important`, so source order
		// decides — and this `<style>` block is emitted right before
		// the wrapper, after every WP core stylesheet, so we win.
		$selector = sprintf( '.%1$s.%1$s.%1$s', $scope );

		// A unit-only override still needs its value path walked (#877).
		foreach ( self::RESPONSIVE_UNIT_PATHS as $path => [ $unitPath ] ) {
			if ( null !== $unitPath && isset( $propertyMap[ $path ], $responsive[ $unitPath ] ) && ! isset( $responsive[ $path ] ) ) {
				$responsive[ $path ] = [];
			}
		}

		// Group the overrides by CSS property (#877): a preset path and
		// its custom twin (`fontSize` / `style.typography.fontSize`)
		// write the same property, so each breakpoint keeps one value —
		// the later-stored path when both set the same breakpoint — and
		// the rules come out in breakpoint order, letting the narrower
		// override win whichever path holds it.
		$byProperty = [];

		foreach ( $responsive as $path => $overrides ) {
			if ( ! is_array( $overrides ) ) {
				continue;
			}

			if ( ! isset( $propertyMap[ $path ] ) ) {
				continue;
			}

			$overrides = self::withUnitOnlyOverrides( (string) $path, $overrides, $attributes, $registry );

			foreach ( $overrides as $breakpoint => $value ) {
				// `false` is the editor's tombstone (#887): it only stops
				// the canvas cascade for one half of a preset / custom
				// pair, so it must never displace the other half's value.
				if ( null === $value || '' === $value || false === $value ) {
					continue;
				}

				$byProperty[ $propertyMap[ $path ] ][ $breakpoint ] = [ (string) $path, $value ];
			}
		}

		foreach ( $byProperty as $property => $overrides ) {
			// Registry emission order, not storage order: legacy min-width
			// rules ascending, then desktop-first max-width rules from
			// largest to smallest so the narrower override wins (#820).
			foreach ( $registry->keysWithBase() as $breakpoint ) {
				if ( ! isset( $overrides[ $breakpoint ] ) ) {
					continue;
				}

				[ $path, $value ] = $overrides[ $breakpoint ];

				$value = self::normaliseResponsiveValue( $path, $value, $breakpoint, $attributes, $registry );

				if ( null === $value ) {
					continue;
				}

				$declarations = self::responsiveDeclarations( $property, $value );

				// #914 — keep the Column width calc on this breakpoint's gap.
				if ( $columnsGap && 'style.spacing.blockGap' === $path ) {
					$columnsGapValue = LayoutSupport::columnsGapValue( $value );

					if ( null !== $columnsGapValue ) {
						$declarations .= ( '' === $declarations ? '' : ';' ) . '--ap-columns-gap:' . $columnsGapValue . '!important';
					}
				}

				if ( '' === $declarations ) {
					continue;
				}

				if ( BreakpointRegistry::BASE_KEY === $breakpoint ) {
					$rules[] = sprintf( '%s{%s}', $selector, $declarations );

					continue;
				}

				$query = $registry->mediaQuery( $breakpoint );

				if ( null === $query ) {
					continue;
				}

				$rules[] = sprintf(
					'@media %s{%s{%s}}',
					$query,
					$selector,
					$declarations,
				);
			}
		}

		if ( [] === $rules ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		return [
			'class' => $scope,
			'rules' => implode( '', $rules ),
		];
	}

	/**
	 * Validate a single user-authored CSS value against the shared
	 * whitelist ({@see self::CSS_VALUE_DISALLOWED}) and return it
	 * unchanged when it is safe, or `null` when it is empty or carries a
	 * disallowed character.
	 *
	 * Unlike {@see self::sanitizeCssValue()}, which strips offending
	 * characters and keeps a (possibly mangled) value, this rejects the
	 * whole value so the caller can drop the rule entirely. It backs the
	 * paths that splice a value straight into a `<style>` block without a
	 * downstream escape — the column-width responsive rules and the flex
	 * arbitrary-value emitter — where a mangled fragment is never wanted.
	 *
	 * The slash and asterisk are whitelisted characters (they are legal
	 * `calc()` operators), so the CSS comment-open, comment-close and
	 * double-slash digraphs are rejected explicitly: an unterminated
	 * comment-open would swallow every following rule in the shared
	 * `<style>` block, and a double slash is the protocol-relative prefix
	 * a `url()` would need. No length, percentage or `calc()` value
	 * contains those sequences, so dropping them costs nothing. This
	 * helper is therefore safe only for non-URL properties; do not reuse
	 * it for a value that lands on a fetching property (`background`,
	 * `cursor`, `mask`, …).
	 *
	 * @since 1.7.0
	 */
	public static function safeCssValue( string $value ): ?string
	{
		if ( '' === trim( $value ) ) {
			return null;
		}

		if ( 1 === preg_match( self::CSS_VALUE_DISALLOWED, $value ) ) {
			return null;
		}

		if ( str_contains( $value, '/*' ) || str_contains( $value, '*/' ) || str_contains( $value, '//' ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Percent-encode a sanitized URL so it can't close a `url('…')` token:
	 * whitespace, quotes, parentheses, backslashes, angle brackets and
	 * semicolons become `%XX`, as `rawurlencode()` writes them.
	 *
	 * Run the URL through {@see UrlSanitizer::safe()} first; this only
	 * keeps it inside the token. Mirrored by `encodeBackgroundUrl()` in the
	 * React and Vue renderers' `support/background.ts`.
	 *
	 * @since 1.22.2
	 *
	 * @param  string  $url  A URL that has passed the sanitizer.
	 *
	 * @return string The URL, safe to place between `url('` and `')`.
	 */
	public static function cssUrl( string $url ): string
	{
		return (string) preg_replace_callback(
			'/[\s\'"()\\\\<>;]/',
			static fn ( array $matches ): string => rawurlencode( $matches[0] ),
			$url,
		);
	}

	/**
	 * Validate a custom gradient bound for a `background` declaration
	 * (`style.color.gradient`, the cover's `customGradient`). Returns the
	 * value unchanged when it is safe, or `null` to drop the declaration.
	 *
	 * `background` is a fetching property, so {@see self::safeCssValue()}
	 * alone is not enough: a `url(…)` with a relative path passes its
	 * character whitelist. On top of that whitelist (which still rejects
	 * `;`, `{`, `}`, `:`, quotes and the comment digraphs), a gradient
	 * must be either one `var(--…)` reference (an expanded
	 * `var:preset|gradient|…`) or one
	 * `(repeating-)?(linear|radial|conic)-gradient(…)` call whose
	 * parentheses balance and close at the end of the value, and every
	 * function it calls must be in {@see CssValue::GRADIENT_FUNCTIONS}
	 * ({@see CssValue::isGradient()}).
	 * Commas, parentheses, `%` and `#` stay legal for the colour stops.
	 * Mirrored by `safeGradientValue()` in the React and Vue renderers.
	 *
	 * @since 1.15.3
	 * @since 1.20.0 Shape check moved to {@see CssValue::isGradient()}.
	 *
	 * @param  string  $value  The expanded gradient value.
	 *
	 * @return string|null The value, or `null` when it is rejected.
	 */
	public static function safeGradientValue( string $value ): ?string
	{
		if ( null === self::safeCssValue( $value ) || ! CssValue::isGradient( $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Validate a custom `font-family` value. Returns the value unchanged
	 * when it is safe, or `null` to drop the declaration.
	 *
	 * A font stack legitimately quotes family names
	 * (`"Times New Roman", serif`), which {@see self::safeCssValue()}
	 * rejects. Each complete quoted name made of letters, digits, spaces,
	 * `_`, `.` and `-` is set aside, and the rest of the value must then
	 * pass {@see self::safeCssValue()} — so an unbalanced quote, or one
	 * wrapping `;`, `{`, `}` or another structural character, still
	 * rejects the whole value. Mirrored by `safeFontFamilyValue()` in the
	 * React and Vue renderers.
	 *
	 * @since 1.15.3
	 *
	 * @param  string  $value  The expanded font-family value.
	 *
	 * @return string|null The value, or `null` when it is rejected.
	 */
	public static function safeFontFamilyValue( string $value ): ?string
	{
		$unquoted = (string) preg_replace( '/"[a-zA-Z0-9 _.\-]*"|\'[a-zA-Z0-9 _.\-]*\'/', 'x', $value );

		return null === self::safeCssValue( $unquoted ) ? null : $value;
	}

	/**
	 * Back-compat shim. Previously emitted a per-block `<style>` tag
	 * before the wrapper; now a no-op because compile() pushes the
	 * rules into the per-request accumulator and
	 * `<x-ve-blocks>` / `<x-ve-template>` drain it into one
	 * consolidated `<style data-ve-responsive>` block at the top of
	 * the render output. Kept so partials calling
	 * `{!! BlockSupports::wrapperCss( $attributes ) !!}` continue to
	 * compile — the call becomes harmless.
	 *
	 * Forked or host-app partials that referenced this should drop
	 * the line; nothing else needs to change.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @deprecated 1.0.0 — accumulator-based emission supersedes per-block tags.
	 */
	public static function wrapperCss( array $attributes ): string
	{
		// Trigger the side-effect (accumulator push) for partials
		// that don't go through compile() — though every shipped
		// partial does. Keeps behavior consistent if a host calls
		// wrapperCss() without first calling wrapperAttrs().
		$responsive = self::compileResponsive( $attributes );

		if ( '' !== $responsive['class'] ) {
			self::pushResponsive( $responsive['class'], $responsive['rules'] );
		}

		return '';
	}

	/**
	 * Render the wrapper-element attribute string a Blade partial
	 * splices straight into its opening tag:
	 *
	 *     <{{ $tag }} {!! BlockSupports::wrapperAttrs($attributes, ['wp-block-group']) !!}>
	 *
	 * Outputs a leading space when any attribute is emitted (`class="…"
	 * style="…" id="…"`), or an empty string when none are. `$baseClasses`
	 * are prepended verbatim before the compiled support classes so each
	 * block partial can declare its own `wp-block-{name}` / layout class
	 * list without the compiler knowing about them. `$extraStyles` are
	 * block-specific declarations appended after the compiled support
	 * style, so a partial never needs a second `style` attribute.
	 *
	 * @since 1.0.0
	 * @since 1.15.2 Accepts `$extraStyles` and `$columnsGap` (#914).
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>    $baseClasses
	 * @param  array<int, string>    $extraStyles  Already-sanitised declarations, without a trailing `;`.
	 * @param  bool                  $columnsGap   Whether the block is a Columns block
	 *                                             ({@see self::compileResponsive()}).
	 */
	public static function wrapperAttrs( array $attributes, array $baseClasses = [], array $extraStyles = [], bool $columnsGap = false ): string
	{
		$compiled = self::compile( $attributes, $columnsGap );

		// #914 — block-specific declarations ride after the support ones.
		$extraStyles = array_values( array_filter( $extraStyles, static fn ( string $declaration ): bool => '' !== trim( $declaration ) ) );

		if ( [] !== $extraStyles ) {
			$compiled['style'] = ( '' !== $compiled['style'] ? $compiled['style'] . ' ' : '' ) . implode( '; ', $extraStyles ) . ';';
		}

		$classes = array_values( array_unique( array_filter(
			array_merge( $baseClasses, $compiled['classes'] ),
			static fn ( string $class ): bool => '' !== trim( $class ),
		) ) );

		// #489 — drop the animation wrapper classes, scope class, and
		// data-* attributes onto any block carrying an
		// `artisanpackAnimations` attribute bag. Centralising it here
		// means every block partial that uses `wrapperAttrs` (image,
		// table, navigation, etc.) picks up animations for free; cover
		// builds its attrs by hand and handles this inline.
		$animations = self::resolveAnimations( $attributes );

		if ( null !== $animations ) {
			foreach ( $animations['classes'] as $class ) {
				$classes[] = $class;
			}
		}

		$parts = [];

		if ( [] !== $classes ) {
			$parts[] = sprintf( 'class="%s"', e( implode( ' ', $classes ) ) );
		}

		if ( '' !== $compiled['style'] ) {
			$parts[] = sprintf( 'style="%s"', e( $compiled['style'] ) );
		}

		if ( null !== $compiled['id'] ) {
			$parts[] = sprintf( 'id="%s"', e( $compiled['id'] ) );
		}

		if ( null !== $animations && '' !== $animations['dataString'] ) {
			$parts[] = $animations['dataString'];
		}

		return [] === $parts ? '' : ' ' . implode( ' ', $parts );
	}

	/**
	 * Slugify the user-supplied palette slug so a custom slug like
	 * `Primary Accent` lands as `primary-accent` in the class list.
	 * Mirrors WP core's behavior for class generation. Public since
	 * 1.13.0 so block partials (e.g. the navigation overlay colors) can
	 * reduce stored slugs to `[a-z0-9-]` before building class names.
	 *
	 * @since 1.0.0
	 * @since 1.13.0 Visibility widened to public.
	 */
	public static function slugify( string $value ): string
	{
		$value = strtolower( trim( $value ) );
		$value = preg_replace( '/[^a-z0-9]+/', '-', $value );
		$value = trim( (string) $value, '-' );

		return $value;
	}

	/**
	 * Format a number for a CSS value (R-13). PHP's own float-to-string
	 * conversion is kept, except where it switches to exponent notation
	 * (`1.0E-8`, `1.0E+14`), which CSS doesn't parse: tiny values are
	 * written to four decimals (so `1e-8` becomes `0`) and huge ones as
	 * whole numbers. Mirrored by `cssNumber()` in the React and Vue
	 * renderers' `support/cssNumber.ts`.
	 *
	 * @since 1.15.0
	 *
	 * @param  float  $value  Number to format.
	 */
	public static function cssNumber( float $value ): string
	{
		$string = (string) $value;

		if ( ! str_contains( $string, 'E' ) ) {
			return $string;
		}

		if ( abs( $value ) >= 1 ) {
			return number_format( $value, 0, '.', '' );
		}

		$formatted = rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );

		return '' === $formatted || '-0' === $formatted ? '0' : $formatted;
	}

	/**
	 * The border support's classes and declarations on their own, for a
	 * block whose `block.json` skips border serialization on the wrapper
	 * and paints it on an inner element instead, as core's Avatar does
	 * on its `<img>` (#952).
	 *
	 * @since 1.15.2
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{classes: array<int, string>, style: string}
	 */
	public static function borderAttrs( array $attributes ): array
	{
		$classes = [];
		$style   = [];

		self::applyBorder( $attributes, $classes, $style );

		return [
			'classes' => $classes,
			'style'   => [] !== $style ? implode( '; ', $style ) . ';' : '',
		];
	}

	/**
	 * Split a block's border and shadow supports off its wrapper, for a
	 * block whose `block.json` skips their serialization and paints them
	 * on an inner element, as core's Image does on its `<img>` (#1052).
	 *
	 * `wrapper` goes to {@see self::wrapperAttrs()} and `element` to
	 * {@see self::compile()}. State and responsive overrides of those
	 * supports move too, under their own `-img` state scope, and a state
	 * `transition` is copied so the moved overrides still animate.
	 *
	 * A gradient border or shadow stays on the wrapper: it paints through
	 * `::before` / `::after`, which an `<img>` can't have.
	 *
	 * @since 1.20.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{wrapper: array<string, mixed>, element: array<string, mixed>}
	 */
	public static function splitBorderAndShadow( array $attributes ): array
	{
		$wrapper = $attributes;
		$element = [];
		$style   = is_array( $attributes['style'] ?? null ) ? $attributes['style'] : [];
		$moved   = [];

		if ( null === GradientBorderResolver::resolve( $attributes ) ) {
			$moved[] = 'border';

			if ( isset( $attributes['borderColor'] ) ) {
				$element['borderColor'] = $attributes['borderColor'];
				unset( $wrapper['borderColor'] );
			}

			if ( isset( $style['border'] ) ) {
				$element['style']['border'] = $style['border'];
				unset( $wrapper['style']['border'] );
			}
		}

		if ( ! self::hasGradientShadow( $attributes ) ) {
			$moved[] = 'shadow';

			if ( isset( $style['shadow'] ) ) {
				$element['style']['shadow'] = $style['shadow'];
				unset( $wrapper['style']['shadow'] );
			}
		}

		if ( [] === $moved ) {
			return [ 'wrapper' => $wrapper, 'element' => $element ];
		}

		$pattern = '/^(style\.)?(' . implode( '|', $moved ) . ')(\.|$)/';

		foreach ( [ 'states', 'responsive' ] as $bag ) {
			if ( ! is_array( $attributes[ $bag ] ?? null ) ) {
				continue;
			}

			[ $kept, $overrides ] = self::splitOverrideBag( $attributes[ $bag ], $pattern, 'responsive' === $bag ? $moved : [] );

			if ( [] === $overrides ) {
				continue;
			}

			$wrapper[ $bag ] = $kept;
			$element[ $bag ] = $overrides;
		}

		if ( isset( $element['states'] ) ) {
			$scopeId = $attributes['states']['_scopeId'] ?? null;

			if ( is_string( $scopeId ) ) {
				$element['states']['_scopeId'] = self::imageScopeId( $scopeId );
			}

			foreach ( [ 'transition', 'style.transition' ] as $path ) {
				if ( isset( $attributes['states'][ $path ] ) ) {
					$element['states'][ $path ] = $attributes['states'][ $path ];
				}
			}
		}

		return [ 'wrapper' => $wrapper, 'element' => $element ];
	}

	/**
	 * Split a state or responsive bag into the overrides that move to the
	 * `<img>` and the ones the wrapper keeps. A responsive bag can also hold
	 * the legacy `style` object (`style.<breakpoint>.border`, #918), whose
	 * moved supports become `style.<support>` entries; a breakpoint a flat
	 * key already sets keeps that value, as
	 * {@see self::foldLegacyResponsivePaths()} would. Mirrored by the React
	 * and Vue `splitImageResponsive()`.
	 *
	 * @since 1.20.0
	 *
	 * @param  array<string, mixed>  $bag      The state or responsive bag.
	 * @param  string                $pattern  The moved-path pattern.
	 * @param  list<string>          $legacy   Supports to take out of a legacy `style` object.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} The kept and moved overrides.
	 */
	protected static function splitOverrideBag( array $bag, string $pattern, array $legacy ): array
	{
		$moved = array_filter(
			$bag,
			static fn ( int|string $path ): bool => 1 === preg_match( $pattern, (string) $path ),
			ARRAY_FILTER_USE_KEY,
		);
		$kept  = array_diff_key( $bag, $moved );

		if ( [] === $legacy || ! is_array( $kept['style'] ?? null ) ) {
			return [ $kept, $moved ];
		}

		$changed = false;

		foreach ( $kept['style'] as $breakpoint => $value ) {
			if ( ! is_string( $breakpoint ) || ! is_array( $value ) ) {
				continue;
			}

			foreach ( $legacy as $support ) {
				$path = 'style.' . $support;

				if ( ! array_key_exists( $support, $value ) || ( isset( $moved[ $path ] ) && ! is_array( $moved[ $path ] ) ) ) {
					continue;
				}

				if ( ! isset( $moved[ $path ] ) || ! array_key_exists( $breakpoint, $moved[ $path ] ) ) {
					$moved[ $path ][ $breakpoint ] = $value[ $support ];
				}

				unset( $value[ $support ] );
				$changed = true;
			}

			if ( $value !== $kept['style'][ $breakpoint ] ) {
				if ( [] === $value ) {
					unset( $kept['style'][ $breakpoint ] );
				} else {
					$kept['style'][ $breakpoint ] = $value;
				}
			}
		}

		if ( $changed && [] === $kept['style'] ) {
			unset( $kept['style'] );
		}

		return [ $kept, $moved ];
	}

	/**
	 * The state scope ID for the `<img>` of a block whose border and
	 * shadow move off its wrapper (#1052): the block's ID plus `-img`.
	 *
	 * A valid ID over 60 characters would pass the 64-character limit
	 * once suffixed and lose its state rules (#1085), so it's cut to 51
	 * characters plus a hash of the whole ID, which keeps two long IDs
	 * that share a prefix apart. Editor-minted IDs are far shorter and
	 * keep the plain suffix. An invalid ID stays invalid, so it still
	 * produces nothing.
	 *
	 * @since 1.20.0
	 */
	protected static function imageScopeId( string $scopeId ): string
	{
		$suffixed = $scopeId . '-img';

		if ( strlen( $suffixed ) <= self::SCOPE_ID_MAX_LENGTH || ! self::isValidScopeId( $scopeId ) ) {
			return $suffixed;
		}

		return substr( $scopeId, 0, 51 ) . '-' . substr( hash( 'sha256', $scopeId ), 0, 8 ) . '-img';
	}

	/**
	 * Whether a state `_scopeId` is safe to print into a class attribute
	 * and a `<style>` selector: an identifier-style token of at most
	 * {@see self::SCOPE_ID_MAX_LENGTH} characters.
	 *
	 * @since 1.20.0
	 */
	protected static function isValidScopeId( string $scopeId ): bool
	{
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/iD', $scopeId ) && strlen( $scopeId ) <= self::SCOPE_ID_MAX_LENGTH;
	}

	/**
	 * Validate an expanded block-support value for the CSS property it
	 * lands on (#920 review): a gradient `background` goes through
	 * {@see self::safeGradientValue()}, a `font-family` through
	 * {@see self::safeFontFamilyValue()}, and everything else through
	 * {@see self::safeCssValue()}. A stored value carrying `;`, `{`, `}`
	 * or a comment can therefore never append declarations to the inline
	 * style — which would otherwise sidestep the Custom CSS ability gate
	 * (#881). Callers treat `null` as "value unset".
	 *
	 * @since 1.15.3
	 *
	 * @param  string  $property  The CSS property the value is bound for.
	 * @param  string  $value     The raw (pre-expansion) attribute value.
	 *
	 * @return string|null The expanded value, or `null` when it is rejected.
	 */
	protected static function supportValue( string $property, string $value ): ?string
	{
		$expanded = self::expandPresetReference( $value );

		return match ( $property ) {
			'background'  => self::safeGradientValue( $expanded ),
			'font-family' => self::safeFontFamilyValue( $expanded ),
			default       => self::safeCssValue( $expanded ),
		};
	}

	/**
	 * Turn a stored responsive override into the CSS value the generic
	 * emitter writes (#877). Preset paths expand their slug into the
	 * `var:preset|…` shorthand {@see self::responsiveDeclarations()}
	 * resolves; unit paths append the unit that applies at the
	 * breakpoint to a numeric value. Every other value passes through.
	 * Returns `null` to drop the override.
	 *
	 * @since 1.15.0
	 *
	 * @param  array<string, mixed>  $attributes
	 */
	protected static function normaliseResponsiveValue( string $path, mixed $value, string $breakpoint, array $attributes, BreakpointRegistry $registry ): mixed
	{
		if ( isset( self::RESPONSIVE_PRESET_PATHS[ $path ] ) ) {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				return null;
			}

			return 'var:preset|' . self::RESPONSIVE_PRESET_PATHS[ $path ] . '|' . trim( $value );
		}

		if ( ! isset( self::RESPONSIVE_UNIT_PATHS[ $path ] ) ) {
			return $value;
		}

		if ( is_string( $value ) && ! is_numeric( $value ) ) {
			return $value;
		}

		if ( ! is_int( $value ) && ! is_float( $value ) && ! is_numeric( $value ) ) {
			return null;
		}

		[ $unitPath, $fallbackUnit ] = self::RESPONSIVE_UNIT_PATHS[ $path ];

		$unit = null === $unitPath
			? $fallbackUnit
			: self::cascadeResponsiveValue( $attributes, $unitPath, $breakpoint, $registry );

		if ( ! is_string( $unit ) || ! in_array( $unit, self::RESPONSIVE_ALLOWED_UNITS, true ) ) {
			$unit = $fallbackUnit;
		}

		return self::cssNumber( max( 0.0, (float) $value ) ) . $unit;
	}

	/**
	 * Fold overrides saved under a legacy path into the path this map
	 * reads (#918). Before 1.15.2 the editor stored a breakpoint edit
	 * under whichever leaf changed, so the key depended on the block's
	 * base value:
	 *
	 * - one side deeper than a per-side path, when the base value was
	 *   already per-side (`style.spacing.blockGap.left`,
	 *   `style.spacing.padding.top`);
	 * - a shallower object, when the block had no value yet
	 *   (`style.spacing` holding `{padding, blockGap}`).
	 *
	 * Both contribute to the mapped path's per-breakpoint value, later
	 * keys over earlier ones. A breakpoint the mapped path already sets
	 * keeps its own value. The payload comes back untouched when it has
	 * no legacy key.
	 *
	 * @since 1.15.2
	 *
	 * @param  array<mixed>           $responsive
	 * @param  array<string, string>  $propertyMap
	 *
	 * @return array<mixed>
	 */
	protected static function foldLegacyResponsivePaths( array $responsive, array $propertyMap ): array
	{
		$out    = [];
		$legacy = [];
		$folded = false;

		foreach ( $responsive as $key => $overrides ) {
			$key = (string) $key;

			if ( isset( $propertyMap[ $key ] ) || ! is_array( $overrides ) ) {
				$out[ $key ] = $overrides;

				continue;
			}

			$side = self::responsiveSideOf( $key, $propertyMap );

			if ( null !== $side ) {
				[ $path, $sideKey ] = $side;
				$folded             = true;

				foreach ( $overrides as $breakpoint => $value ) {
					if ( ! is_scalar( $value ) || '' === $value ) {
						continue;
					}

					$legacy[ $path ][ $breakpoint ] = self::withResponsiveSide( $path, $legacy[ $path ][ $breakpoint ] ?? null, $sideKey, $value );
				}

				continue;
			}

			$nested = array_values( array_filter(
				array_map( 'strval', array_keys( $propertyMap ) ),
				static fn ( string $path ): bool => str_starts_with( $path, $key . '.' ),
			) );

			if ( [] === $nested ) {
				$out[ $key ] = $overrides;

				continue;
			}

			$folded = true;

			foreach ( $overrides as $breakpoint => $value ) {
				if ( ! is_array( $value ) ) {
					continue;
				}

				foreach ( $nested as $path ) {
					$nestedValue = self::readResponsivePath( $value, substr( $path, strlen( $key ) + 1 ) );

					if ( null === $nestedValue ) {
						continue;
					}

					$legacy[ $path ][ $breakpoint ] = self::mergeResponsiveValue( $path, $legacy[ $path ][ $breakpoint ] ?? null, $nestedValue );
				}
			}
		}

		if ( ! $folded ) {
			return $responsive;
		}

		foreach ( $legacy as $path => $byBreakpoint ) {
			$canonical = isset( $out[ $path ] ) && is_array( $out[ $path ] ) ? $out[ $path ] : [];

			foreach ( $byBreakpoint as $breakpoint => $value ) {
				if ( ! isset( $canonical[ $breakpoint ] ) ) {
					$canonical[ $breakpoint ] = $value;
				}
			}

			$out[ $path ] = $canonical;
		}

		return $out;
	}

	/**
	 * The mapped per-side path and side a key one side deeper names
	 * (`style.spacing.blockGap.left` → `[style.spacing.blockGap, left]`),
	 * or null (#918).
	 *
	 * @since 1.15.2
	 *
	 * @param  array<string, string>  $propertyMap
	 *
	 * @return array{0: string, 1: string}|null
	 */
	protected static function responsiveSideOf( string $key, array $propertyMap ): ?array
	{
		foreach ( self::RESPONSIVE_OBJECT_SIDES as $path => $sides ) {
			if ( ! isset( $propertyMap[ $path ] ) || ! str_starts_with( $key, $path . '.' ) ) {
				continue;
			}

			$side = substr( $key, strlen( $path ) + 1 );

			return in_array( $side, $sides, true ) ? [ $path, $side ] : null;
		}

		return null;
	}

	/**
	 * `$existing` with one side set; a scalar is spread over every side
	 * first so the others survive (#918).
	 *
	 * @since 1.15.2
	 *
	 * @return array<string, mixed>
	 */
	protected static function withResponsiveSide( string $path, mixed $existing, string $side, mixed $value ): array
	{
		$next          = is_array( $existing ) ? $existing : self::spreadResponsiveScalar( $path, $existing );
		$next[ $side ] = $value;

		return $next;
	}

	/**
	 * Lay a later legacy value over an earlier one for the same path:
	 * objects merge side by side, a scalar replaces (#918).
	 *
	 * @since 1.15.2
	 */
	protected static function mergeResponsiveValue( string $path, mixed $existing, mixed $value ): mixed
	{
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$base = is_array( $existing ) ? $existing : self::spreadResponsiveScalar( $path, $existing );

		foreach ( $value as $side => $sideValue ) {
			$base[ $side ] = $sideValue;
		}

		return $base;
	}

	/**
	 * A scalar spread over every side of a per-side path, or `[]` (#918).
	 *
	 * @since 1.15.2
	 *
	 * @return array<string, mixed>
	 */
	protected static function spreadResponsiveScalar( string $path, mixed $value ): array
	{
		if ( ! isset( self::RESPONSIVE_OBJECT_SIDES[ $path ] ) || '' === $value || ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) ) {
			return [];
		}

		return array_fill_keys( self::RESPONSIVE_OBJECT_SIDES[ $path ], $value );
	}

	/**
	 * The value at a dotted path inside a legacy override, or null.
	 *
	 * @since 1.15.2
	 *
	 * @param  array<mixed>  $value
	 */
	protected static function readResponsivePath( array $value, string $path ): mixed
	{
		$cursor = $value;

		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
				return null;
			}

			$cursor = $cursor[ $segment ];
		}

		return $cursor;
	}

	/**
	 * The payload the responsive scope class is hashed from. Normally
	 * just `attributes.responsive`, but a unit path's rules also read the
	 * block's base value and unit (#877), so those join the hash
	 * whenever a unit path is overridden — otherwise two covers with the
	 * same overrides but different base heights would share a scope and
	 * the accumulator would keep only the first one's rules.
	 *
	 * @since 1.15.0
	 * @since 1.15.2 A Columns block's gap overrides also mark the hash
	 *               (#914): they add `--ap-columns-gap`, so a Group with
	 *               the same overrides must not share the scope.
	 *
	 * @param  array<mixed>           $responsive
	 * @param  array<string, mixed>   $attributes
	 * @param  array<string, string>  $propertyMap
	 *
	 * @return array<mixed>
	 */
	protected static function responsiveHashInput( array $responsive, array $attributes, array $propertyMap, bool $columnsGap = false ): array
	{
		$base = [];

		foreach ( self::RESPONSIVE_UNIT_PATHS as $path => [ $unitPath ] ) {
			if ( null === $unitPath || ! isset( $propertyMap[ $path ] ) ) {
				continue;
			}

			if ( ! isset( $responsive[ $path ] ) && ! isset( $responsive[ $unitPath ] ) ) {
				continue;
			}

			$base[ $path ]     = $attributes[ $path ] ?? null;
			$base[ $unitPath ] = $attributes[ $unitPath ] ?? null;
		}

		$input = [] === $base ? $responsive : [ 'responsive' => $responsive, 'base' => $base ];

		return $columnsGap ? [ 'responsive' => $input, 'columnsGap' => true ] : $input;
	}

	/**
	 * Fill in a value override at every breakpoint that overrides only
	 * the unit (#877): a cover whose Mobile override switches
	 * `minHeightUnit` to `vh` but keeps the inherited `minHeight` still
	 * needs a Mobile `min-height` rule.
	 *
	 * @since 1.15.0
	 *
	 * @param  array<mixed>          $overrides
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array<mixed>
	 */
	protected static function withUnitOnlyOverrides( string $path, array $overrides, array $attributes, BreakpointRegistry $registry ): array
	{
		$unitPath = self::RESPONSIVE_UNIT_PATHS[ $path ][0] ?? null;

		if ( null === $unitPath ) {
			return $overrides;
		}

		$unitOverrides = $attributes['responsive'][ $unitPath ] ?? null;

		if ( ! is_array( $unitOverrides ) ) {
			return $overrides;
		}

		foreach ( $unitOverrides as $breakpoint => $unit ) {
			if ( ! is_string( $breakpoint ) || null === $unit || '' === $unit || isset( $overrides[ $breakpoint ] ) ) {
				continue;
			}

			$value = self::cascadeResponsiveValue( $attributes, $path, $breakpoint, $registry );

			if ( null !== $value && '' !== $value ) {
				$overrides[ $breakpoint ] = $value;
			}
		}

		return $overrides;
	}

	/**
	 * The value of a top-level attribute that applies at a breakpoint:
	 * the first override along the registry cascade, then the base
	 * attribute. Mirrors the editor's read view.
	 *
	 * @since 1.15.0
	 *
	 * @param  array<string, mixed>  $attributes
	 */
	protected static function cascadeResponsiveValue( array $attributes, string $path, string $breakpoint, BreakpointRegistry $registry ): mixed
	{
		$overrides = $attributes['responsive'][ $path ] ?? null;

		if ( is_array( $overrides ) ) {
			foreach ( $registry->cascade( $breakpoint ) as $key ) {
				if ( BreakpointRegistry::BASE_KEY === $key ) {
					break;
				}

				if ( isset( $overrides[ $key ] ) && '' !== $overrides[ $key ] ) {
					return $overrides[ $key ];
				}
			}

			if ( isset( $overrides[ BreakpointRegistry::BASE_KEY ] ) && '' !== $overrides[ BreakpointRegistry::BASE_KEY ] ) {
				return $overrides[ BreakpointRegistry::BASE_KEY ];
			}
		}

		return $attributes[ $path ] ?? null;
	}

	/**
	 * Resolve the request-scoped breakpoint registry from the
	 * container, falling back to package defaults when the container
	 * isn't booted (very-early call path / unit-test isolation).
	 *
	 * @since 1.0.0
	 */
	protected static function resolveRegistry(): BreakpointRegistry
	{
		try {
			return app( BreakpointRegistry::class );
		} catch ( Throwable $e ) {
			return BreakpointRegistry::fromLayers();
		}
	}

	/**
	 * Push a scope's rules into a request-scoped accumulator (#640
	 * consolidation of the previously copy-pasted per-feature push*
	 * methods).
	 *
	 * Container-not-booted paths (very-early call sites, unit tests
	 * that exercise BlockSupports without the package service
	 * provider) silently drop — the call is idempotent and the
	 * accumulator is a side channel, not the data path.
	 *
	 * @since 1.4.0
	 *
	 * @param  class-string  $accumulator  Fully-qualified accumulator class.
	 */
	/**
	 * Compose a `ve-<prefix>-<id>` scope class from an
	 * editor-minted id or a content-derived hash fallback (#640
	 * consolidation of the previously copy-pasted per-feature
	 * `resolve*ScopeClass` helpers).
	 *
	 * The editor-minted id has to pass a strict allowlist regex + a
	 * length cap — it lands unescaped in the wrapper's `class`
	 * attribute, so its content has to be a safe identifier-style
	 * token.
	 *
	 * @since 1.4.0
	 *
	 * @param  string                $prefix      Class prefix without the trailing dash (e.g. `ve-bs`).
	 * @param  string|null           $candidate   Editor-minted id or null.
	 * @param  array<string, mixed>  $payload     Fallback hash source when the candidate is absent or invalid.
	 */
	protected static function composeScopeClass( string $prefix, ?string $candidate, array $payload ): string
	{
		if ( is_string( $candidate ) && 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/i', $candidate ) && strlen( $candidate ) <= 64 ) {
			return $prefix . '-' . $candidate;
		}

		$hash = substr(
			hash( 'xxh3', (string) json_encode( $payload ) ),
			0,
			10,
		);

		return $prefix . '-' . $hash;
	}

	protected static function pushToAccumulator( string $accumulator, string $scope, string $rules ): void
	{
		if ( '' === $scope || '' === $rules ) {
			return;
		}

		if ( ! function_exists( 'app' ) ) {
			return;
		}

		try {
			app( $accumulator )->push( $scope, $rules );
		} catch ( Throwable $e ) {
			// Silently drop — see method docblock.
		}
	}

	/**
	 * Identify the class tokens emitted by {@see applyColor} that
	 * correspond to background painting — the `has-background` marker
	 * and the slug-derived `has-{slug}-background-color` /
	 * `has-{slug}-gradient-background` classes. Text-color classes
	 * (`has-text-color`, `has-{slug}-color`) and every non-color class
	 * fall through to `false` so they stay on the wrapper.
	 *
	 * @since 1.1.0
	 */
	protected static function isBackgroundClass( string $class ): bool
	{
		if ( 'has-background' === $class ) {
			return true;
		}

		return 1 === preg_match(
			'/^has-[a-z0-9](?:[a-z0-9-]*[a-z0-9])?-(?:background-color|gradient-background)$/',
			$class,
		);
	}

	/**
	 * Carve the shorthand `background` and every `background-*`
	 * longhand declaration out of a semicolon-separated style
	 * string, returning `[backgroundStyle, wrapperStyle]`. Each output
	 * string is `;`-suffixed iff non-empty so callers can splice them
	 * back into a wrapper attribute without re-checking emptiness.
	 *
	 * Declarations with a leading custom-property name (e.g.
	 * `--wp--style--block-gap`) are NOT background output and stay on
	 * the wrapper.
	 *
	 * @since 1.1.0
	 *
	 * @return array{0: string, 1: string}
	 */
	protected static function partitionBackgroundStyle( string $style ): array
	{
		if ( '' === $style ) {
			return [ '', '' ];
		}

		$background = [];
		$wrapper    = [];

		foreach ( explode( ';', rtrim( $style, ';' ) ) as $declaration ) {
			$declaration = trim( $declaration );

			if ( '' === $declaration ) {
				continue;
			}

			if ( self::isBackgroundDeclaration( $declaration ) ) {
				$background[] = $declaration;

				continue;
			}

			$wrapper[] = $declaration;
		}

		$backgroundString = [] === $background ? '' : implode( '; ', $background ) . ';';
		$wrapperString    = [] === $wrapper    ? '' : implode( '; ', $wrapper ) . ';';

		return [ $backgroundString, $wrapperString ];
	}

	/**
	 * Check a single trimmed CSS declaration for the shorthand
	 * `background` or a `background-*` longhand property name. The
	 * match is anchored to the property — declarations with a value
	 * containing the literal `background` keyword (e.g.
	 * `transition: background 200ms`) are left on the wrapper.
	 *
	 * @since 1.1.0
	 * @since 1.15.3 Matches every `background-*` longhand, not just colour and image.
	 */
	protected static function isBackgroundDeclaration( string $declaration ): bool
	{
		$colonPosition = strpos( $declaration, ':' );

		if ( false === $colonPosition ) {
			return false;
		}

		$property = strtolower( rtrim( substr( $declaration, 0, $colonPosition ) ) );

		return 'background' === $property || str_starts_with( $property, 'background-' );
	}

	/**
	 * Merge a single class token into the `class` attribute of the
	 * first opening tag in `$html`. Adds the attribute when missing.
	 * Returns the input unchanged when no opening tag is found (broken
	 * markup, comment-only output, etc.).
	 *
	 * @since 1.1.0
	 */
	protected static function injectClassIntoFirstTag( string $html, string $class ): string
	{
		// Existing class attribute on the first opening tag — append.
		// Case-insensitive (`/i`) so `CLASS` / `Class` variants are
		// still detected, and the quote-style is captured as a back-
		// reference so single AND double quotes are merged (instead of
		// either being missed → the injector falls through to the
		// add-new-attribute branch and writes a SECOND `class`
		// attribute, which is invalid HTML).
		if ( 1 === preg_match( '/^(\s*<[a-zA-Z][^>]*?)\bclass\s*=\s*(["\'])(.*?)\2([^>]*>)/is', $html, $matches ) ) {
			$existing = trim( $matches[3] );
			$tokens   = '' === $existing ? [] : ( preg_split( '/\s+/', $existing ) ?: [] );

			if ( in_array( $class, $tokens, true ) ) {
				return $html;
			}

			$nextClass = '' === $existing ? $class : $existing . ' ' . $class;
			$prefix    = $matches[1] . 'class="' . $nextClass . '"' . $matches[4];

			return $prefix . substr( $html, strlen( $matches[0] ) );
		}

		// No `class` attribute — add one to the first opening tag.
		if ( 1 === preg_match( '/^(\s*<[a-zA-Z][^>]*?)(\/?>)/s', $html, $matches ) ) {
			$prefix = $matches[1] . ' class="' . $class . '"' . $matches[2];

			return $prefix . substr( $html, strlen( $matches[0] ) );
		}

		return $html;
	}

	/**
	 * Find the wrapper element in rendered HTML: the first element with a
	 * `data-ve-wrapper` attribute, else the first element after leading
	 * whitespace, comments, non-visual asset elements and decorative
	 * elements (`<svg>`, `aria-hidden="true"`). Returns the opening tag's
	 * byte offset / length, element name, raw attribute string and whether
	 * it was written self-closing — or `null` when there is no element to
	 * target.
	 *
	 * @since 1.15.0
	 *
	 * @return array{offset: int, length: int, name: string, attributes: string, selfClosing: bool}|null
	 */
	protected static function locateWrapperTag( string $html ): ?array
	{
		if ( 1 === preg_match( '/<[a-zA-Z][a-zA-Z0-9-]*\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*?(?<=[\s"\'])data-ve-wrapper(?=[\s=\/>])/', $html, $marker, PREG_OFFSET_CAPTURE ) ) {
			$tag = self::openingTagAt( $html, (int) $marker[0][1] );

			if ( null !== $tag ) {
				return $tag;
			}
		}

		$offset = 0;
		$length = strlen( $html );

		while ( $offset < $length ) {
			if ( 1 === preg_match( '/\G\s+/', $html, $match, 0, $offset ) ) {
				$offset += strlen( $match[0] );

				continue;
			}

			if ( 1 === preg_match( '/\G<!--.*?-->/s', $html, $match, 0, $offset )
				|| 1 === preg_match( '/\G<(style|script|template|noscript)\b[^>]*>.*?<\/\1\s*>/is', $html, $match, 0, $offset )
				|| 1 === preg_match( '/\G<(?:link|meta)\b[^>]*>/i', $html, $match, 0, $offset )
			) {
				$offset += strlen( $match[0] );

				continue;
			}

			$tag = self::openingTagAt( $html, $offset );

			if ( null === $tag || ! self::isDecorativeTag( $tag ) ) {
				return $tag;
			}

			$end = self::elementEnd( $html, $tag );

			if ( null === $end ) {
				return null;
			}

			$offset = $end;
		}

		return null;
	}

	/**
	 * Parse the opening tag that starts at `$offset`, or null.
	 *
	 * @since 1.15.0
	 *
	 * @return array{offset: int, length: int, name: string, attributes: string, selfClosing: bool}|null
	 */
	protected static function openingTagAt( string $html, int $offset ): ?array
	{
		$pattern = '/\G<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=\/>"\']+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*(\/?)>/';

		if ( 1 !== preg_match( $pattern, $html, $match, 0, $offset ) ) {
			return null;
		}

		return [
			'offset'      => $offset,
			'length'      => strlen( $match[0] ),
			'name'        => $match[1],
			'attributes'  => $match[2],
			'selfClosing' => '/' === $match[3],
		];
	}

	/**
	 * Whether a leading element is decorative — an `<svg>` icon or any
	 * element hidden from assistive technology with `aria-hidden="true"`
	 * — and so never the block's wrapper.
	 *
	 * @since 1.15.0
	 *
	 * @param  array{offset: int, length: int, name: string, attributes: string, selfClosing: bool}  $tag
	 */
	protected static function isDecorativeTag( array $tag ): bool
	{
		if ( 'svg' === strtolower( $tag['name'] ) ) {
			return true;
		}

		$attrs = self::parseTagAttributes( $tag['attributes'] );

		return isset( $attrs['aria-hidden'] )
			&& 'true' === strtolower( trim( html_entity_decode( (string) $attrs['aria-hidden'][1], ENT_QUOTES | ENT_HTML5 ) ) );
	}

	/**
	 * Byte offset just past the element whose opening tag is `$tag`:
	 * past the tag itself for a void or self-closing element, else past
	 * its matching closing tag (same-name nesting counted). Null when the
	 * element is never closed.
	 *
	 * @since 1.15.0
	 *
	 * @param  array{offset: int, length: int, name: string, attributes: string, selfClosing: bool}  $tag
	 */
	protected static function elementEnd( string $html, array $tag ): ?int
	{
		$end  = $tag['offset'] + $tag['length'];
		$name = strtolower( $tag['name'] );

		if ( $tag['selfClosing'] || in_array( $name, [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'source', 'track', 'wbr' ], true ) ) {
			return $end;
		}

		$depth   = 1;
		$pattern = '/<(\/?)' . preg_quote( $tag['name'], '/' ) . '\b[^>]*?(\/?)>/i';

		while ( 1 === preg_match( $pattern, $html, $match, PREG_OFFSET_CAPTURE, $end ) ) {
			$end = (int) $match[0][1] + strlen( $match[0][0] );

			if ( '/' === $match[1][0] ) {
				--$depth;
			} elseif ( '/' !== $match[2][0] ) {
				++$depth;
			}

			if ( 0 === $depth ) {
				return $end;
			}
		}

		return null;
	}

	/**
	 * Parse an opening tag's raw attribute string into an ordered map
	 * keyed by lowercased name. Each entry is `[name, rawValue]`, where
	 * `rawValue` is the still-escaped source text (or `null` for a bare
	 * boolean attribute). The first occurrence of a duplicate wins, as
	 * it does in the browser.
	 *
	 * @since 1.15.0
	 *
	 * @return array<string, array{0: string, 1: ?string}>
	 */
	protected static function parseTagAttributes( string $attributes ): array
	{
		preg_match_all(
			'/([^\s=\/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/',
			$attributes,
			$matches,
			PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
		);

		$parsed = [];

		foreach ( $matches as $match ) {
			$key = strtolower( (string) $match[1] );

			if ( isset( $parsed[ $key ] ) ) {
				continue;
			}

			$parsed[ $key ] = [ (string) $match[1], $match[2] ?? $match[3] ?? $match[4] ?? null ];
		}

		return $parsed;
	}

	/**
	 * Append the compiled declarations that wouldn't override anything
	 * the existing inline style sets (R-7). A compiled declaration is
	 * skipped when the existing style sets the same property, a shorthand
	 * that resets it, or a longhand it would reset — so `padding: 4px`
	 * keeps a compiled `padding-top`, and `background-color` keeps a
	 * compiled `background`. The existing style is kept verbatim — it is
	 * only scanned for property names — so a value holding a `;` (e.g. a
	 * `data:` URI) survives untouched. Returns the merged declaration list.
	 *
	 * @since 1.15.0
	 */
	protected static function mergeStyleDeclarations( string $existing, string $compiled ): string
	{
		$existing = trim( $existing );

		preg_match_all( '/(?:^|;)\s*([a-zA-Z-]+)\s*:/', $existing, $matches );

		$properties = array_values( array_unique( array_map( 'strtolower', $matches[1] ) ) );
		$additions  = [];

		foreach ( explode( ';', $compiled ) as $declaration ) {
			$declaration = trim( $declaration );
			$colon       = strpos( $declaration, ':' );

			if ( '' === $declaration || false === $colon ) {
				continue;
			}

			$property = strtolower( trim( substr( $declaration, 0, $colon ) ) );

			if ( self::overlapsAnyProperty( $property, $properties ) ) {
				continue;
			}

			$properties[] = $property;
			$additions[]  = $declaration;
		}

		if ( [] === $additions ) {
			return $existing;
		}

		$prefix = '' === $existing ? '' : rtrim( $existing, '; ' ) . '; ';

		return $prefix . implode( '; ', $additions ) . ';';
	}

	/**
	 * Whether `$property` is, resets, or is reset by any of `$properties`.
	 *
	 * @since 1.15.0
	 *
	 * @param  string              $property    Lower-cased property name.
	 * @param  array<int, string>  $properties  Lower-cased property names.
	 */
	protected static function overlapsAnyProperty( string $property, array $properties ): bool
	{
		foreach ( $properties as $other ) {
			if ( $other === $property || self::shorthandResets( $other, $property ) || self::shorthandResets( $property, $other ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the shorthand `$shorthand` resets the property `$longhand`.
	 * Covers the families block supports write: `padding`, `margin`,
	 * `background`, `font` (plus `line-height`), `border` and its side,
	 * width, style, color and radius shorthands, `inset`, `gap`,
	 * `outline` and `text-decoration`. Custom properties are never
	 * shorthands.
	 *
	 * @since 1.15.0
	 */
	protected static function shorthandResets( string $shorthand, string $longhand ): bool
	{
		if ( str_starts_with( $shorthand, '--' ) || str_starts_with( $longhand, '--' ) ) {
			return false;
		}

		if ( 'border' === $shorthand ) {
			return str_starts_with( $longhand, 'border-' )
				&& ! str_contains( $longhand, 'radius' )
				&& ! in_array( $longhand, [ 'border-collapse', 'border-spacing' ], true );
		}

		if ( 1 === preg_match( '/^border-(width|style|color|radius)$/', $shorthand, $part ) ) {
			return 1 === preg_match( '/^border-[a-z]+(?:-[a-z]+)?-' . $part[1] . '$/', $longhand );
		}

		$extra = [
			'font'  => [ 'line-height' ],
			'inset' => [ 'top', 'right', 'bottom', 'left' ],
			'gap'   => [ 'row-gap', 'column-gap' ],
		];

		if ( in_array( $longhand, $extra[ $shorthand ] ?? [], true ) ) {
			return true;
		}

		$prefixed = [ 'padding', 'margin', 'background', 'font', 'inset', 'outline', 'text-decoration', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-block', 'border-inline', 'border-block-start', 'border-block-end', 'border-inline-start', 'border-inline-end' ];

		return in_array( $shorthand, $prefixed, true )
			&& str_starts_with( $longhand, $shorthand . '-' )
			&& ! ( str_starts_with( $shorthand, 'border-' ) && str_contains( $longhand, 'radius' ) );
	}

	/**
	 * Compile the `attributes.states` payload into a `{class, rules}`
	 * pair the wrapper can merge in and the accumulator can dedupe (#488).
	 *
	 * The payload shape is path-keyed
	 * (`{ "backgroundColor": { idle: 'a', hover: 'b' }, "_scopeId": 'abc' }` —
	 * same shape `withStateAttributes` writes from the editor). The
	 * `_scopeId` key is reserved for the unique-class housekeeping field
	 * minted by `withStateStyles`.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{class: string, rules: string}
	 */
	protected static function compileStates( array $attributes ): array
	{
		$bag = $attributes['states'] ?? null;
		if ( ! is_array( $bag ) || [] === $bag ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		// `_scopeId` is interpolated raw into the emitted `<style>` block
		// and into the wrapper's class attribute, so its content has to
		// be a safe identifier-style token. A crafted value containing
		// `<`, `>`, `"`, `'`, whitespace, or other CSS punctuation could
		// otherwise break out of the `<style>` context (XSS) or out of
		// the selector (rule injection). The JS minter only ever produces
		// alphanumeric base-36 strings; anything else is treated as
		// hostile / corrupted and dropped.
		$scopeId = isset( $bag['_scopeId'] ) && is_string( $bag['_scopeId'] ) && self::isValidScopeId( $bag['_scopeId'] )
			? $bag['_scopeId']
			: null;

		if ( null === $scopeId ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		$paths = $bag;
		unset( $paths['_scopeId'] );

		if ( [] === $paths ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		$bucket = self::normaliseStatePaths( $paths );

		if ( [] === $bucket ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		try {
			$registry = self::resolveStateRegistry();
			$resolver = new StateValueResolver( $registry );
			$emitter  = new StateCssEmitter( $registry, $resolver );

			$scope = '.ap-state-' . $scopeId;
			$css   = $emitter->emit( $scope, $bucket );

			if ( '' === $css ) {
				return [ 'class' => '', 'rules' => '' ];
			}

			// Mirror the JS-side selector cascade so server-rendered
			// markup matches the editor preview: re-emit each rule
			// against descendant interactive elements
			// (`.scope :is(a, button)`).
			$css = self::expandStateSelectors( $css, $scope );

			return [
				'class' => 'ap-state-' . $scopeId,
				'rules' => $css,
			];
		} catch ( Throwable $e ) {
			return [ 'class' => '', 'rules' => '' ];
		}
	}

	/**
	 * Map the state path → CSS property mapping the JS emitter uses
	 * back to a `{ cssProperty => stateful-value }` bag that the PHP
	 * {@see StateCssEmitter} consumes.
	 *
	 * Palette slugs are translated to `var(--wp--preset--{kind}--{slug})`
	 * so server output matches the editor canvas.
	 *
	 * @param  array<string, mixed>  $paths
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected static function normaliseStatePaths( array $paths ): array
	{
		$config = self::statePathConfig();
		$out    = [];

		foreach ( $paths as $path => $value ) {
			if ( ! is_string( $path ) || ! is_array( $value ) ) {
				continue;
			}

			$normalised = str_starts_with( $path, 'style.' ) ? substr( $path, 6 ) : $path;

			if ( ! isset( $config[ $normalised ] ) ) {
				continue;
			}

			$entry = $config[ $normalised ];

			$converted = [];
			foreach ( $value as $state => $raw ) {
				if ( ! is_string( $state ) ) {
					continue;
				}

				$converted[ $state ] = self::convertStateValue( $raw, $entry );
			}

			if ( [] === $converted ) {
				continue;
			}

			// Two paths can share a property (`textColor` / `color.text`
			// → `color`). Merge per state like the JS emitter's
			// `bucketByState()` so a palette hover color and a custom
			// focus color both survive; a null never erases a value an
			// earlier path set (#852).
			$property = $entry['property'];

			foreach ( $converted as $state => $stateValue ) {
				if ( null === $stateValue && isset( $out[ $property ][ $state ] ) ) {
					continue;
				}

				$out[ $property ][ $state ] = $stateValue;
			}
		}

		return $out;
	}

	/**
	 * @return array<string, array{property: string, preset?: string}>
	 */
	protected static function statePathConfig(): array
	{
		return [
			'backgroundColor'           => [ 'property' => 'background-color', 'preset' => 'color' ],
			'textColor'                 => [ 'property' => 'color',            'preset' => 'color' ],
			'gradient'                  => [ 'property' => 'background',       'preset' => 'gradient' ],
			'color.background'          => [ 'property' => 'background-color' ],
			'color.text'                => [ 'property' => 'color' ],
			'color.gradient'            => [ 'property' => 'background' ],
			'border.color'              => [ 'property' => 'border-color' ],
			'border.width'              => [ 'property' => 'border-width' ],
			'border.style'              => [ 'property' => 'border-style' ],
			'border.radius'             => [ 'property' => 'border-radius' ],
			'shadow'                    => [ 'property' => 'box-shadow' ],
			'typography.textDecoration' => [ 'property' => 'text-decoration' ],
			'dimensions.transform'      => [ 'property' => 'transform' ],
			'transition'                => [ 'property' => 'transition' ],
		];
	}

	/**
	 * Convert one stored state value into its CSS form. A Gutenberg
	 * `var:preset|{kind}|{slug}` reference is expanded on every path
	 * (#875) — palette swatches picked for `color.background`,
	 * `border.color`, `shadow`, … are stored that way — before the
	 * bare-slug expansion the `preset`-flagged paths apply.
	 *
	 * @since 1.0.0
	 * @since 1.15.0 Expands `var:preset|…` references on every path and
	 *               drops values that fail {@see self::safeCssValue()}.
	 *
	 * @param  array{property: string, preset?: string}  $entry
	 */
	protected static function convertStateValue( mixed $raw, array $entry ): mixed
	{
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_string( $raw ) ) {
			return $raw;
		}

		if ( '' === $raw ) {
			return null;
		}

		if ( str_starts_with( $raw, 'var:preset|' ) ) {
			return self::expandPresetReference( $raw );
		}

		if ( isset( $entry['preset'] ) && 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/i', $raw ) ) {
			return sprintf( 'var(--wp--preset--%s--%s)', $entry['preset'], $raw );
		}

		// State rules are spliced raw into `<style data-ve-states>`, so a
		// value carrying CSS-structural characters (`;`, braces, `<`,
		// quotes, `:` …) could inject rules or close the tag. Drop it,
		// like the responsive emitter does (#875).
		return self::safeCssValue( $raw );
	}

	protected static function resolveStateRegistry(): StateRegistry
	{
		try {
			return app( StateRegistry::class );
		} catch ( Throwable $e ) {
			return StateRegistry::fromLayers();
		}
	}

	/**
	 * Append descendant-element selectors (`scope :is(a, button)`) to
	 * each pseudo-state selector in the emitted CSS so the rules apply
	 * to inner interactive elements (e.g. `wp-block-button__link`).
	 *
	 * The emitter outputs rules in the form
	 * `selector { props } @media (hover: hover) { selector { props } }`.
	 * This rewrite re-emits each pseudo selector as
	 * `selector, selector :is(a, button)`.
	 *
	 * Idle (bare scope) selectors are LEFT UNCHANGED — mirroring there
	 * would leak the block-level idle color into every descendant
	 * link, which is wrong for container blocks like cover and
	 * media-text. The WP `has-{slug}-*` utility classes plus the
	 * block's own root selector already handle the idle case.
	 *
	 * Kept conservative: only matches selectors that start with the
	 * known scope class to avoid mangling unrelated CSS literals.
	 */
	protected static function expandStateSelectors( string $css, string $scope ): string
	{
		$escaped = preg_quote( $scope, '/' );

		return (string) preg_replace_callback(
			'/(' . $escaped . '[^{,]*?)\s*(\{|,)/',
			static function ( array $matches ) use ( $scope ): string {
				$selector = trim( $matches[1] );
				$delim    = $matches[2];

				if ( '' === $selector || str_contains( $selector, ':is(a, button)' ) ) {
					return $selector . ' ' . $delim;
				}

				// Bare-scope (idle) selectors get no descendant mirror;
				// only pseudo / attribute-extended state selectors do.
				if ( $selector === $scope ) {
					return $selector . ' ' . $delim;
				}

				return $selector . ', ' . $selector . ' :is(a, button) ' . $delim;
			},
			$css,
		);
	}

	/**
	 * Compile the `style.border` gradient payload into a `{class, rules}`
	 * pair the wrapper merges in and the accumulator dedupes (#490).
	 *
	 * Returns `{class: '', rules: ''}` when no gradient configuration
	 * is present at any cascade level — callers should treat empty as
	 * a signal to skip both wrapper merge and accumulator push.
	 *
	 * @since 1.1.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{class: string, rules: string}
	 */
	protected static function compileGradientBorder( array $attributes ): array
	{
		$payload = GradientBorderResolver::resolve( $attributes );

		if ( null === $payload ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		try {
			$states      = self::resolveStateRegistry();
			$breakpoints = function_exists( 'app' )
				? self::resolveRegistry()
				: BreakpointRegistry::fromLayers();

			$emitter = new GradientBorderEmitter( $states, $breakpoints );

			$scopeClass = self::resolveGradientBorderScopeClass( $attributes, $payload );
			$scope      = '.' . $scopeClass;
			$css        = $emitter->emit( $scope, $payload );

			if ( '' === $css ) {
				return [ 'class' => '', 'rules' => '' ];
			}

			return [
				'class' => $scopeClass,
				'rules' => $css,
			];
		} catch ( Throwable $e ) {
			return [ 'class' => '', 'rules' => '' ];
		}
	}

	/**
	 * Prefer the editor-minted `style.border._gradientScopeId` so the
	 * editor preview and the server-rendered output target the same
	 * scope class. Falls back to a content-derived hash when no id was
	 * stamped (legacy content, hand-authored blocks, server-only
	 * pipelines).
	 *
	 * The minted id is interpolated into both the `<style>` block and
	 * the wrapper's `class` attribute, so its content has to be a
	 * safe identifier-style token — same defense-in-depth check the
	 * state pipeline runs on its `_scopeId`.
	 *
	 * @since 1.1.0
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<string, mixed>  $payload
	 */
	protected static function resolveGradientBorderScopeClass( array $attributes, array $payload ): string
	{
		$border    = $attributes['style']['border'] ?? null;
		$candidate = is_array( $border ) && isset( $border['_gradientScopeId'] ) && is_string( $border['_gradientScopeId'] )
			? $border['_gradientScopeId']
			: null;

		return self::composeScopeClass( 've-gb', $candidate, $payload );
	}

	/**
	 * Compile the `style.shadow` payload into a `{class, rules}` pair
	 * the wrapper merges in and the accumulator dedupes (#607).
	 *
	 * Returns `{class: '', rules: ''}` when no shadow configuration
	 * is present at any cascade level — callers should treat empty as
	 * a signal to skip both wrapper merge and accumulator push.
	 *
	 * @since 1.2.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{class: string, rules: string}
	 */
	protected static function compileBoxShadow( array $attributes ): array
	{
		$payload = BoxShadowResolver::resolve( $attributes );

		if ( null === $payload ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		try {
			$states      = self::resolveStateRegistry();
			$breakpoints = function_exists( 'app' )
				? self::resolveRegistry()
				: BreakpointRegistry::fromLayers();

			$emitter = new BoxShadowEmitter( $states, $breakpoints );

			$scopeClass = self::resolveBoxShadowScopeClass( $attributes, $payload );
			$scope      = '.' . $scopeClass;
			$css        = $emitter->emit( $scope, $payload );

			if ( '' === $css ) {
				return [ 'class' => '', 'rules' => '' ];
			}

			return [
				'class' => $scopeClass,
				'rules' => $css,
			];
		} catch ( Throwable $e ) {
			return [ 'class' => '', 'rules' => '' ];
		}
	}

	/**
	 * Prefer the editor-minted `style.shadow._shadowScopeId` so the
	 * editor preview and the server-rendered output target the same
	 * scope class. Falls back to a content-derived hash when no id was
	 * stamped (legacy content, hand-authored blocks, server-only
	 * pipelines).
	 *
	 * @since 1.2.0
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<string, mixed>  $payload
	 */
	protected static function resolveBoxShadowScopeClass( array $attributes, array $payload ): string
	{
		$shadow    = $attributes['style']['shadow'] ?? null;
		$candidate = is_array( $shadow ) && isset( $shadow['_shadowScopeId'] ) && is_string( $shadow['_shadowScopeId'] )
			? $shadow['_shadowScopeId']
			: null;

		return self::composeScopeClass( 've-bs', $candidate, $payload );
	}

	/**
	 * Whether any cascade level of a block's shadow is a gradient (#1052).
	 *
	 * @since 1.20.0
	 *
	 * @param  array<string, mixed>  $attributes
	 */
	protected static function hasGradientShadow( array $attributes ): bool
	{
		$payload = BoxShadowResolver::resolve( $attributes );

		if ( null === $payload ) {
			return false;
		}

		$layers = array_filter( [ $payload['idle'], ...array_values( $payload['states'] ), ...array_values( $payload['breakpoints'] ) ] );

		return [] !== array_filter( $layers, static fn ( array $layer ): bool => BoxShadowEmitter::isGradient( $layer ) );
	}

	/**
	 * Compile the CSS positioning payload into a `{class, rules}` pair
	 * that {@see compile} merges into the wrapper class list and pushes
	 * into the per-request {@see PositionCssAccumulator} (#640).
	 *
	 * @since 1.4.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{class: string, rules: string}
	 */
	protected static function compilePosition( array $attributes ): array
	{
		// Prefer the payload cached at the top of compile() (#640) so a
		// single resolver walk feeds both the inline stamp and the
		// scoped `<style>` rules. Fall back to a fresh resolve when
		// called from a code path that didn't seed the cache (tests,
		// direct callers).
		$payload                    = self::$positionPayloadCache ?? PositionResolver::resolve( $attributes );
		self::$positionPayloadCache = null;

		if ( null === $payload ) {
			return [ 'class' => '', 'rules' => '' ];
		}

		try {
			$breakpoints = function_exists( 'app' )
				? self::resolveRegistry()
				: BreakpointRegistry::fromLayers();

			$emitter = new PositionEmitter( $breakpoints );

			$scopeClass = self::resolvePositionScopeClass( $attributes, $payload );
			$scope      = '.' . $scopeClass;
			$css        = $emitter->emit( $scope, $payload );

			if ( '' === $css ) {
				return [ 'class' => '', 'rules' => '' ];
			}

			return [
				'class' => $scopeClass,
				'rules' => $css,
			];
		} catch ( Throwable $e ) {
			return [ 'class' => '', 'rules' => '' ];
		}
	}

	/**
	 * Build the semicolon-joined declaration list for the base layer.
	 * Skips a `static` value (matches emitter semantics — no CSS while
	 * static). Returns an empty string when the layer contributes
	 * nothing.
	 *
	 * @param  array<string, mixed>|null  $base
	 */
	protected static function baseInlinePositionStyle( ?array $base ): string
	{
		if ( null === $base ) {
			return '';
		}

		$value = $base['value'] ?? null;
		if ( null === $value || 'static' === $value ) {
			return '';
		}

		// `!important` mirrors PositionEmitter's scoped rules so the
		// inline stamp survives theme resets that use `!important` on
		// wrapper classes (e.g. `.wp-block-cover { position: relative
		// !important }`). Without it, the inline fallback loses in
		// exactly the sanitizer scenario it was added for.
		$parts = [ 'position: ' . $value . ' !important' ];

		$offsets = $base['offsets'] ?? [];
		foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
			$offset = $offsets[ $side ] ?? null;
			if ( null === $offset || ! is_array( $offset ) ) {
				continue;
			}

			$unit = $offset['unit'] ?? '';
			if ( 'auto' === $unit ) {
				$parts[] = $side . ': auto !important';
				continue;
			}

			$offsetValue = $offset['value'] ?? null;
			if ( ! is_int( $offsetValue ) && ! is_float( $offsetValue ) ) {
				continue;
			}

			$parts[] = $side . ': ' . $offsetValue . $unit . ' !important';
		}

		if ( isset( $base['zIndex'] ) && null !== $base['zIndex'] ) {
			$parts[] = 'z-index: ' . (int) $base['zIndex'] . ' !important';
		}

		return implode( '; ', $parts );
	}

	/**
	 * Prefer the editor-minted `style.position._positionScopeId` so the
	 * editor preview and the server-rendered output target the same
	 * scope class. Falls back to a content-derived hash otherwise.
	 *
	 * @since 1.4.0
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<string, mixed>  $payload
	 */
	protected static function resolvePositionScopeClass( array $attributes, array $payload ): string
	{
		$position  = $attributes['style']['position'] ?? null;
		$candidate = is_array( $position ) && isset( $position['_positionScopeId'] ) && is_string( $position['_positionScopeId'] )
			? $position['_positionScopeId']
			: null;

		return self::composeScopeClass( 've-pos', $candidate, $payload );
	}

	/**
	 * Turn a single override value into one or more CSS declarations.
	 * Scalars become `property: value`. Per-side objects (the shape
	 * Gutenberg uses for spacing/border: `{top, right, bottom, left}`)
	 * become per-side declarations (`padding-top: ...`, etc.); a per-axis
	 * `gap` object becomes `row-gap` / `column-gap`
	 * ({@see self::RESPONSIVE_AXIS_PROPERTIES}). The resulting declaration list is `;`-joined with no trailing
	 * semicolon — callers add the wrapping `{}` and any trailing `;`
	 * they need.
	 *
	 * Every declaration is suffixed with `!important` because the
	 * block-supports compiler also writes scalar values into the
	 * wrapper's inline `style="…"` attribute (Gutenberg's default
	 * shape for padding/margin/border). Inline styles always beat
	 * class-based rules on specificity, so without `!important` the
	 * per-breakpoint overrides emit but never apply on the front end.
	 * #509 (consolidated emission) will keep the same suffix.
	 *
	 * A value with a comment delimiter or unbalanced parentheses is
	 * dropped (#877): every block's rules share one `<style>` block, so
	 * a stray `/*` or `calc(` would swallow every rule after it.
	 */
	protected static function responsiveDeclarations( string $property, $value ): string
	{
		if ( is_scalar( $value ) ) {
			$resolved = self::sanitizeCssValue( self::resolvePresetVar( (string) $value ) );

			if ( '' === $resolved || ! CssValue::isBalanced( $resolved ) ) {
				return '';
			}

			return $property . ':' . $resolved . '!important';
		}

		if ( ! is_array( $value ) ) {
			return '';
		}

		$pieces = [];
		$sides  = self::RESPONSIVE_AXIS_PROPERTIES[ $property ] ?? [
			'top'    => $property . '-top',
			'right'  => $property . '-right',
			'bottom' => $property . '-bottom',
			'left'   => $property . '-left',
		];

		foreach ( $sides as $side => $longhand ) {
			if ( ! isset( $value[ $side ] ) || null === $value[ $side ] || '' === $value[ $side ] ) {
				continue;
			}

			$resolved = self::sanitizeCssValue( self::resolvePresetVar( (string) $value[ $side ] ) );

			if ( '' === $resolved || ! CssValue::isBalanced( $resolved ) ) {
				continue;
			}

			$pieces[] = sprintf( '%s:%s!important', $longhand, $resolved );
		}

		return implode( ';', $pieces );
	}

	/**
	 * `var:preset|color|primary` → `var(--wp--preset--color--primary)`,
	 * mirroring Gutenberg's serializer. Plain values pass through.
	 */
	protected static function resolvePresetVar( string $value ): string
	{
		if ( ! str_starts_with( $value, 'var:preset|' ) ) {
			return $value;
		}

		$segments = explode( '|', substr( $value, strlen( 'var:preset|' ) ) );
		$slug     = implode( '--', array_map(
			static fn ( string $segment ): string => self::presetSlug( $segment ),
			$segments,
		) );

		return sprintf( 'var(--wp--preset--%s)', $slug );
	}

	/**
	 * Whitelists characters legal in a CSS value expression — letters,
	 * digits, units, calc() operators (`+`, `-`, `*`, `/`), CSS var
	 * punctuation, whitespace. Drops everything else so a stored block
	 * tree with a hostile value (e.g. `</style><script>…`) can never
	 * close the `<style data-ve-responsive>` block we emit it inside.
	 *
	 * Defense-in-depth: block-tree JSON is editor-authored content that
	 * WordPress treats as trusted, but the responsive payload reaches
	 * the renderer via `{!! !!}` (raw output) inside a `<style>` tag,
	 * so an escaping bypass anywhere upstream would land directly in
	 * the DOM. The whitelist is the last line of defense.
	 *
	 * @since 1.0.0
	 */
	protected static function sanitizeCssValue( string $value ): string
	{
		return (string) preg_replace( self::CSS_VALUE_DISALLOWED, '', $value );
	}

	/**
	 * Generates a stable, content-derived class so the same responsive
	 * payload re-renders to the same scope (cache-friendly + idempotent).
	 */
	protected static function generateResponsiveScopeClass( array $responsive ): string
	{
		$hash = substr(
			hash( 'xxh3', (string) json_encode( $responsive ) ),
			0,
			10,
		);

		return 've-r-' . $hash;
	}

	/**
	 * Resolves the animation markup pieces for a block scope and pushes
	 * the per-block CSS into the request-scoped accumulator. Returns
	 * `null` when the block has no animations configured.
	 *
	 * The scope class is derived from a stable hash of the block's
	 * attribute bag so identical render passes (e.g. the same block
	 * inside a query loop) collide on key, letting the accumulator
	 * dedupe.
	 *
	 * @since 1.1.0
	 *
	 * @param  array<string, mixed>  $attributes
	 *
	 * @return array{classes: array<int, string>, dataString: string}|null
	 */
	protected static function resolveAnimations( array $attributes ): ?array
	{
		$bag = $attributes['artisanpackAnimations'] ?? null;
		if ( ! is_array( $bag ) || [] === $bag ) {
			return null;
		}

		if ( ! function_exists( 'app' ) ) {
			return null;
		}

		try {
			$resolver    = app( \ArtisanPackUI\VisualEditorRendererBlade\Animations\AnimationMarkupResolver::class );
			$accumulator = app( \ArtisanPackUI\VisualEditorRendererBlade\Services\AnimationCssAccumulator::class );
		} catch ( Throwable $e ) {
			return null;
		}

		// `serialize()` is the deterministic content-stable fallback —
		// `spl_object_hash()` keys on object identity, which would
		// break dedupe across identical bags rendered in separate
		// passes (e.g. cached fragments).
		$hashSource  = json_encode( $attributes );
		$source      = false === $hashSource ? serialize( $attributes ) : $hashSource;
		$scopeSuffix = substr( hash( 'sha1', $source ), 0, 8 );
		$scope       = '.ap-block-' . $scopeSuffix;

		$markup = $resolver->resolve( $scope, $bag );

		if ( ! $markup['hasAnimations'] ) {
			return null;
		}

		$accumulator->push(
			$scope,
			$markup['css'],
			$markup['noscriptCss'],
			$markup['hasEntrance'],
		);

		$classes   = $markup['classes'];
		$classes[] = ltrim( $scope, '.' );

		return [
			'classes'    => $classes,
			'dataString' => $resolver->dataString( $markup['data'] ),
		];
	}

	/**
	 * Block-level alignment → `align{value}` class. For the left /
	 * center / right values we ALSO emit `has-text-align-{value}` so
	 * text blocks (paragraph, heading) that key their styling off
	 * Gutenberg's text-alignment class are covered too — WP core
	 * emits both and lets the consuming stylesheet pick the
	 * semantically relevant one based on block type.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$classes
	 */
	protected static function applyAlign( array $attributes, array &$classes ): void
	{
		$align = $attributes['align'] ?? null;

		if ( ! is_string( $align ) || ! in_array( $align, self::ALIGN_VALUES, true ) ) {
			return;
		}

		$classes[] = 'align' . $align;

		if ( in_array( $align, [ 'left', 'center', 'right' ], true ) ) {
			$classes[] = 'has-text-align-' . $align;
		}
	}

	/**
	 * Heading / paragraph-style `textAlign` attribute → the canonical
	 * `has-text-align-{value}` class. WP core emits a class — not an
	 * inline `text-align: …` rule — so the theme's stylesheet can
	 * pick it up the same way it does on the front-end. `justify` is
	 * allowed alongside left/center/right (matches WP's attribute
	 * enum).
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$classes
	 */
	protected static function applyTextAlign( array $attributes, array &$classes ): void
	{
		// Pre-`supports.typography.textAlign` blocks stored the value
		// at the top level. Newer blocks (paragraph, heading, list,
		// quote, …) declare the support via block.json typography and
		// the editor stores it under `style.typography.textAlign`.
		// Check both — top-level wins if both are present (matches the
		// editor's serialization precedence).
		$value = $attributes['textAlign']
			?? ( $attributes['style']['typography']['textAlign'] ?? null );

		if ( ! is_string( $value ) || ! in_array( $value, [ 'left', 'center', 'right', 'justify' ], true ) ) {
			return;
		}

		$classes[] = 'has-text-align-' . $value;
	}

	/**
	 * Color support: palette-slug references (`backgroundColor`,
	 * `textColor`, `gradient`) become `has-{slug}-*` classes; custom
	 * values under `style.color.*` become inline declarations. In
	 * either case the marker class (`has-background`, `has-text-color`)
	 * is added so theme stylesheets can target the parent without
	 * caring whether the value came from a slug or a custom picker.
	 *
	 * @since 1.0.0
	 * @since 1.14.1 Adds `has-{slug}-color-preset` for the `text` / `link` / `border` text-color slugs.
	 * @since 1.15.3 Drops values {@see self::supportValue()} rejects (#920 review).
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$classes
	 * @param  array<int, string>   &$style
	 */
	protected static function applyColor( array $attributes, array &$classes, array &$style ): void
	{
		$backgroundSlug = self::stringAttr( $attributes['backgroundColor'] ?? null );
		$textSlug       = self::stringAttr( $attributes['textColor'] ?? null );
		$gradientSlug   = self::stringAttr( $attributes['gradient'] ?? null );

		// #920 review — a custom value is validated for its property and
		// treated as unset (no declaration, no marker class) when rejected.
		$customBackground = self::supportValue( 'background-color', self::stringAttr( $attributes['style']['color']['background'] ?? null ) );
		$customText       = self::supportValue( 'color', self::stringAttr( $attributes['style']['color']['text'] ?? null ) );
		$customGradient   = self::supportValue( 'background', self::stringAttr( $attributes['style']['color']['gradient'] ?? null ) );

		// Background — slug wins over custom when both are set (mirrors
		// WP core, which serializes slug first and uses the custom
		// value as a fallback when no slug is present).
		if ( '' !== $backgroundSlug ) {
			$classes[] = 'has-' . self::slugify( $backgroundSlug ) . '-background-color';
			$classes[] = 'has-background';
		} elseif ( null !== $customBackground ) {
			$style[]   = 'background-color: ' . $customBackground;
			$classes[] = 'has-background';
		}

		// Gradient — same priority story; gradient marker reuses
		// `has-background` because WP groups them.
		if ( '' !== $gradientSlug ) {
			$classes[] = 'has-' . self::slugify( $gradientSlug ) . '-gradient-background';
			$classes[] = 'has-background';
		} elseif ( null !== $customGradient ) {
			$style[]   = 'background: ' . $customGradient;
			$classes[] = 'has-background';
		}

		// Text color. A `text` / `link` / `border` slug's class doubles as
		// a block-support marker, so those picks also carry the exact
		// `has-{slug}-color-preset` class (see PresetRegistry::colorUtilityRules()).
		if ( '' !== $textSlug ) {
			$classes[] = 'has-' . self::slugify( $textSlug ) . '-color';
			$classes[] = 'has-text-color';

			$pickClass = PresetRegistry::presetPickClass( self::slugify( $textSlug ) );

			if ( null !== $pickClass ) {
				$classes[] = $pickClass;
			}
		} elseif ( null !== $customText ) {
			$style[]   = 'color: ' . $customText;
			$classes[] = 'has-text-color';
		}
	}

	/**
	 * Background support (#873): `style.background.backgroundImage`
	 * (an `{url, id, source, title}` object or a bare URL string) plus
	 * `backgroundSize`, `backgroundPosition`, `backgroundRepeat` and
	 * `backgroundAttachment` become inline declarations.
	 *
	 * Mirrors WordPress core's `wp_render_background_support()` defaults:
	 * an image with no size is `cover`, and a `contain` image with no
	 * position is centred. The URL runs through {@see UrlSanitizer} and
	 * is percent-encoded so it can't close the `url('…')` token; the
	 * other values must pass {@see self::safeCssValue()}. Without an image
	 * the size / position / repeat / attachment keys emit nothing, again
	 * matching core.
	 *
	 * @since 1.15.0
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$style
	 */
	protected static function applyBackground( array $attributes, array &$style ): void
	{
		$background = $attributes['style']['background'] ?? null;

		if ( ! is_array( $background ) ) {
			return;
		}

		$image = $background['backgroundImage'] ?? null;
		$url   = is_array( $image ) ? ( $image['url'] ?? null ) : $image;
		$url   = is_string( $url ) ? UrlSanitizer::safe( $url ) : '';

		if ( '' === $url ) {
			return;
		}

		$style[] = "background-image: url('" . self::cssUrl( $url ) . "')";

		$size     = self::safeCssValue( self::stringAttr( $background['backgroundSize'] ?? null ) ) ?? 'cover';
		$position = self::safeCssValue( self::stringAttr( $background['backgroundPosition'] ?? null ) );

		if ( null === $position && 'contain' === $size ) {
			$position = '50% 50%';
		}

		$style[] = 'background-size: ' . $size;

		if ( null !== $position ) {
			$style[] = 'background-position: ' . $position;
		}

		$repeat = self::safeCssValue( self::stringAttr( $background['backgroundRepeat'] ?? null ) );

		if ( null !== $repeat ) {
			$style[] = 'background-repeat: ' . $repeat;
		}

		$attachment = self::stringAttr( $background['backgroundAttachment'] ?? null );

		if ( in_array( $attachment, [ 'scroll', 'fixed', 'local' ], true ) ) {
			$style[] = 'background-attachment: ' . $attachment;
		}
	}

	/**
	 * Spacing support: padding / margin (string or per-side object) +
	 * `blockGap` (string or per-axis object → `--wp--style--block-gap`
	 * custom property). Gap values go through
	 * {@see LayoutSupport::blockGapValue()}.
	 *
	 * @since 1.0.0
	 * @since 1.15.0 Drops unsafe `blockGap` values (F-10).
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$style
	 */
	protected static function applySpacing( array $attributes, array &$style ): void
	{
		$spacing = $attributes['style']['spacing'] ?? null;

		if ( ! is_array( $spacing ) ) {
			return;
		}

		foreach ( [ 'padding', 'margin' ] as $box ) {
			self::applyBoxModel( $box, $spacing[ $box ] ?? null, $style );
		}

		// F-10 — a gap value lands in the inline style unescaped as CSS,
		// so one that could add declarations (`1rem;position:fixed`) is
		// dropped rather than printed.
		$blockGap = $spacing['blockGap'] ?? null;

		if ( is_string( $blockGap ) ) {
			$gap = LayoutSupport::blockGapValue( $blockGap );

			if ( null !== $gap ) {
				$style[] = '--wp--style--block-gap: ' . $gap;
			}
		} elseif ( is_array( $blockGap ) ) {
			$top  = LayoutSupport::blockGapValue( $blockGap['top'] ?? null );
			$left = LayoutSupport::blockGapValue( $blockGap['left'] ?? null );

			if ( null !== $top ) {
				$style[] = 'row-gap: ' . $top;
			}

			if ( null !== $left ) {
				$style[] = 'column-gap: ' . $left;
			}
		}
	}

	/**
	 * Emit `padding-*` or `margin-*` declarations from either a
	 * single-string value (all four sides) or a per-side associative
	 * array.
	 *
	 * @since 1.0.0
	 * @since 1.15.3 Drops values {@see self::supportValue()} rejects (#920 review).
	 *
	 * @param  array<int, string>  &$style
	 */
	protected static function applyBoxModel( string $box, mixed $value, array &$style ): void
	{
		if ( is_string( $value ) && '' !== $value ) {
			$safe = self::supportValue( $box, $value );

			if ( null !== $safe ) {
				$style[] = $box . ': ' . $safe;
			}

			return;
		}

		if ( ! is_array( $value ) ) {
			return;
		}

		foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
			$side_value = self::stringAttr( $value[ $side ] ?? null );
			$safe       = self::supportValue( $box . '-' . $side, $side_value );

			if ( null === $safe ) {
				continue;
			}

			$style[] = sprintf( '%s-%s: %s', $box, $side, $safe );
		}
	}

	/**
	 * Border support — radius (string or per-corner object), per-side
	 * style/width/color (object), and the palette slug
	 * `borderColor` → `has-{slug}-border-color has-border-color`.
	 *
	 * Border `style` / `width` declared at the root force an explicit
	 * `border-style: solid` baseline so that a width-only value (e.g.
	 * `style.border.width = "2px"`) actually renders the border —
	 * matching WP core which adds the same fallback when serializing.
	 *
	 * @since 1.0.0
	 * @since 1.15.3 Drops values {@see self::supportValue()} rejects (#920 review).
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$classes
	 * @param  array<int, string>   &$style
	 */
	protected static function applyBorder( array $attributes, array &$classes, array &$style ): void
	{
		$borderColorSlug = self::stringAttr( $attributes['borderColor'] ?? null );

		if ( '' !== $borderColorSlug ) {
			$classes[] = 'has-border-color';
			$classes[] = 'has-' . self::slugify( $borderColorSlug ) . '-border-color';
		}

		$border = $attributes['style']['border'] ?? null;

		if ( ! is_array( $border ) ) {
			return;
		}

		// Radius can be a single value (all corners) or an object
		// with per-corner keys.
		$radius = $border['radius'] ?? null;

		if ( is_string( $radius ) && '' !== $radius ) {
			$safe = self::supportValue( 'border-radius', $radius );

			if ( null !== $safe ) {
				$style[] = 'border-radius: ' . $safe;
			}
		} elseif ( is_array( $radius ) ) {
			foreach ( [ 'topLeft', 'topRight', 'bottomLeft', 'bottomRight' ] as $corner ) {
				$value    = self::stringAttr( $radius[ $corner ] ?? null );
				$property = sprintf( 'border-%s-radius', self::kebabCase( $corner ) );
				$safe     = self::supportValue( $property, $value );

				if ( null === $safe ) {
					continue;
				}

				$style[] = $property . ': ' . $safe;
			}
		}

		$hasRootWidthOrStyle = false;

		foreach ( [ 'color', 'style', 'width' ] as $property ) {
			$value = self::stringAttr( $border[ $property ] ?? null );
			$safe  = self::supportValue( 'border-' . $property, $value );

			if ( null === $safe ) {
				continue;
			}

			$style[] = 'border-' . $property . ': ' . $safe;

			if ( 'width' === $property || 'style' === $property ) {
				$hasRootWidthOrStyle = true;
			}
		}

		// Per-side overrides. Track which sides need a per-side
		// style fallback so a side-only `width` doesn't end up
		// triggering a global `border-style: solid` that turns on
		// the untouched edges with browser-default widths
		// (CodeRabbit on PR #457: `style.border.top.width: 2px`
		// should produce a single top border, not a full box).
		$sideNeedsStyleFallback = [];

		foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
			$sideValues = $border[ $side ] ?? null;

			if ( ! is_array( $sideValues ) ) {
				continue;
			}

			$sideHasWidth         = false;
			$sideHasExplicitStyle = false;

			foreach ( [ 'color', 'style', 'width' ] as $property ) {
				$value = self::stringAttr( $sideValues[ $property ] ?? null );
				$safe  = self::supportValue( sprintf( 'border-%s-%s', $side, $property ), $value );

				if ( null === $safe ) {
					continue;
				}

				$style[] = sprintf( 'border-%s-%s: %s', $side, $property, $safe );

				if ( 'width' === $property ) {
					$sideHasWidth = true;
				}

				if ( 'style' === $property ) {
					$sideHasExplicitStyle = true;
				}
			}

			if ( $sideHasWidth && ! $sideHasExplicitStyle ) {
				$sideNeedsStyleFallback[] = $side;
			}
		}

		// Root-level fallback only when the ROOT declaration set a
		// width or style. Width without an explicit style would
		// render nothing in some browsers, so default to `solid` —
		// matches WP core.
		if ( $hasRootWidthOrStyle && ! self::styleListContains( $style, 'border-style:' ) ) {
			$style[] = 'border-style: solid';
		}

		// Side-specific fallbacks — only the sides that actually
		// have a `width` without a matching `style` get a per-side
		// `border-{side}-style: solid`. Doesn't touch the other
		// three edges.
		foreach ( $sideNeedsStyleFallback as $side ) {
			if ( ! self::styleListContains( $style, 'border-' . $side . '-style:' ) ) {
				$style[] = 'border-' . $side . '-style: solid';
			}
		}
	}

	/**
	 * Typography support: palette slugs (`fontSize`, `fontFamily`)
	 * become `has-*` classes; custom values under `style.typography.*`
	 * become inline declarations covering font size, family, weight,
	 * style, line height, letter spacing, text transform, and text
	 * decoration.
	 *
	 * @since 1.0.0
	 * @since 1.15.3 Drops values {@see self::supportValue()} rejects (#920 review).
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$classes
	 * @param  array<int, string>   &$style
	 */
	protected static function applyTypography( array $attributes, array &$classes, array &$style ): void
	{
		$fontSizeSlug = self::stringAttr( $attributes['fontSize'] ?? null );

		if ( '' !== $fontSizeSlug ) {
			$classes[] = 'has-' . self::slugify( $fontSizeSlug ) . '-font-size';
			$classes[] = 'has-defined-font-size';
		}

		$fontFamilySlug = self::stringAttr( $attributes['fontFamily'] ?? null );

		if ( '' !== $fontFamilySlug ) {
			$classes[] = 'has-' . self::slugify( $fontFamilySlug ) . '-font-family';
		}

		$typography = $attributes['style']['typography'] ?? null;

		if ( ! is_array( $typography ) ) {
			return;
		}

		$mappings = [
			'fontSize'       => 'font-size',
			'fontFamily'     => 'font-family',
			'fontWeight'     => 'font-weight',
			'fontStyle'      => 'font-style',
			'lineHeight'     => 'line-height',
			'letterSpacing'  => 'letter-spacing',
			'textTransform'  => 'text-transform',
			'textDecoration' => 'text-decoration',
		];

		foreach ( $mappings as $attrKey => $cssProperty ) {
			// Slug-over-custom precedence — matches the color path's
			// behavior (CodeRabbit on PR #457). When `fontSize` /
			// `fontFamily` slugs are set, the `has-{slug}-*` class is
			// authoritative and the inline `style.typography.{key}`
			// value is ignored. Without this guard both would emit;
			// the inline style would win the cascade, contradicting
			// the documented priority.
			if ( 'fontSize' === $attrKey && '' !== $fontSizeSlug ) {
				continue;
			}

			if ( 'fontFamily' === $attrKey && '' !== $fontFamilySlug ) {
				continue;
			}

			$value = self::stringAttr( $typography[ $attrKey ] ?? null );
			$safe  = self::supportValue( $cssProperty, $value );

			if ( null === $safe ) {
				continue;
			}

			$style[] = $cssProperty . ': ' . $safe;
		}
	}

	/**
	 * Dimensions support (#776) — read `style.dimensions.*` values and
	 * emit the matching inline declarations on the wrapper.
	 *
	 * Covers the standard WP core dimensions block-support keys that map
	 * cleanly to a single inline CSS property:
	 * - `minHeight`   → `min-height`
	 * - `aspectRatio` → `aspect-ratio`, plus `min-height: unset` (it wins
	 *   over `minHeight`) and the `has-aspect-ratio` class, as WordPress's
	 *   dimensions support does (#906)
	 *
	 * A block only opts into a given key via its `block.json`
	 * (`supports.dimensions.minHeight: true` etc.). The compiler runs
	 * unconditionally against every block's attribute tree, but if the
	 * editor never wrote the key the payload isn't present and this
	 * method emits nothing. `dimensions.transform` is intentionally NOT
	 * handled here — it flows through the states pipeline (see
	 * {@see statePathConfig}) where each stateful transform value gets a
	 * scoped rule instead of a base declaration.
	 *
	 * @since 1.9.0
	 * @since 1.15.3 Drops values {@see self::supportValue()} rejects (#920 review).
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$classes
	 * @param  array<int, string>   &$style
	 */
	protected static function applyDimensions( array $attributes, array &$classes, array &$style ): void
	{
		$dimensions = $attributes['style']['dimensions'] ?? null;

		if ( ! is_array( $dimensions ) ) {
			return;
		}

		$aspectRatio = self::stringAttr( $dimensions['aspectRatio'] ?? null );
		$aspectRatio = self::supportValue( 'aspect-ratio', $aspectRatio );

		// An aspect ratio wins over min-height, as in WordPress's
		// dimensions support: `min-height: unset` keeps a block's default
		// min-height (cover's 430px) from overriding the ratio (#906).
		// A rejected ratio counts as unset.
		if ( null !== $aspectRatio ) {
			$classes[] = 'has-aspect-ratio';
			$style[]   = 'aspect-ratio: ' . $aspectRatio;
			$style[]   = 'min-height: unset';

			return;
		}

		$minHeight = self::stringAttr( $dimensions['minHeight'] ?? null );
		$minHeight = self::supportValue( 'min-height', $minHeight );

		if ( null !== $minHeight ) {
			$style[] = 'min-height: ' . $minHeight;
		}
	}

	/**
	 * Append the user-supplied `className` attribute verbatim. Each
	 * whitespace-separated token is added as its own class so the
	 * deduplication pass {@see compile} runs covers them.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 * @param  array<int, string>   &$classes
	 */
	protected static function applyClassName( array $attributes, array &$classes ): void
	{
		$value = self::stringAttr( $attributes['className'] ?? null );

		if ( '' === $value ) {
			return;
		}

		foreach ( preg_split( '/\s+/', $value ) ?: [] as $token ) {
			$token = trim( $token );

			if ( '' === $token ) {
				continue;
			}

			$classes[] = $token;
		}
	}

	/**
	 * Resolve the `anchor` attribute into the `id` slot. Filter out
	 * characters that would let an authored anchor break out of the
	 * attribute (`"`, `'`, `<`, `>`, whitespace) — server-side trust
	 * is on the editor not to write bad values, but cheap to enforce
	 * at the boundary.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $attributes
	 */
	protected static function resolveAnchor( array $attributes ): ?string
	{
		$anchor = self::stringAttr( $attributes['anchor'] ?? null );

		if ( '' === $anchor ) {
			return null;
		}

		$sanitized = preg_replace( '/[^A-Za-z0-9_:.\-]/', '', $anchor );

		return ( null === $sanitized || '' === $sanitized ) ? null : $sanitized;
	}

	/**
	 * Expand Gutenberg's `var:preset|{taxonomy}|{slug}` shorthand into
	 * a real CSS `var(--wp--preset--{taxonomy}--{slug})` reference. A
	 * non-preset value passes through untouched.
	 *
	 * @since 1.0.0
	 */
	protected static function expandPresetReference( string $value ): string
	{
		if ( ! str_starts_with( $value, 'var:preset|' ) ) {
			return $value;
		}

		$parts = explode( '|', substr( $value, strlen( 'var:preset|' ) ) );
		$parts = array_map( static fn ( string $segment ): string => self::presetSlug( $segment ), $parts );

		return 'var(--wp--preset--' . implode( '--', $parts ) . ')';
	}

	/**
	 * Coerce an arbitrary attribute value to a trimmed string. `null`,
	 * arrays, and non-scalar types collapse to `''` so callers can
	 * treat the result as "value is unset".
	 *
	 * @since 1.0.0
	 */
	protected static function stringAttr( mixed $value ): string
	{
		if ( is_string( $value ) ) {
			return trim( $value );
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * Normalise one `var:preset|…` segment into its custom-property form.
	 * Mirrors {@see PresetRegistry::presetSlug()}:
	 * split camelCase boundaries, lowercase, then every character outside
	 * `[a-z0-9-]` becomes `-` (`big_gap` → `big-gap`). Runs of `-` are kept
	 * and nothing is trimmed, so the result matches the declaration sites
	 * byte for byte.
	 *
	 * @since 1.12.0
	 */
	protected static function presetSlug( string $value ): string
	{
		$value = (string) preg_replace( '/([a-z])([A-Z])/', '$1-$2', $value );

		return (string) preg_replace( '/[^a-z0-9\-]/', '-', strtolower( $value ) );
	}

	/**
	 * Convert `topLeft` → `top-left` for border-corner CSS property
	 * names. Single-pass regex; no need to handle leading caps because
	 * the input is always a fixed enum.
	 *
	 * @since 1.0.0
	 */
	protected static function kebabCase( string $value ): string
	{
		$converted = preg_replace( '/([a-z])([A-Z])/', '$1-$2', $value );

		return strtolower( (string) $converted );
	}

	/**
	 * Check the accumulated style list for an existing declaration
	 * starting with `$prefix`. Used by the border applier to avoid
	 * stomping a user-supplied `border-style` with the automatic
	 * `solid` fallback.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<int, string>  $style
	 */
	protected static function styleListContains( array $style, string $prefix): bool
	{
		foreach ( $style as $declaration ) {
			if ( str_starts_with( $declaration, $prefix ) ) {
				return true;
			}
		}

		return false;
	}
}
