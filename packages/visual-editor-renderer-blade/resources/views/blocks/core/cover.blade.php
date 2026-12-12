@php
	use ArtisanPackUI\VisualEditorRendererBlade\Animations\AnimationMarkupResolver;
	use ArtisanPackUI\VisualEditorRendererBlade\Services\AnimationCssAccumulator;
	use ArtisanPackUI\VisualEditorRendererBlade\Services\ResponsiveImages;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\BlockSupports;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\DuotoneSupport;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\FocalPoint;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\LayoutSupport;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\UrlSanitizer;

	$url    = (string) ( $attributes['url'] ?? '' );
	$alt    = (string) ( $attributes['alt'] ?? '' );

	// "Use featured image" (#942): the post resolver stamps the current
	// post's featured image; the saved `url` (if any) is ignored, as in
	// WordPress. An `alt` set on the cover still wins over the image's.
	if ( ! empty( $attributes['useFeaturedImage'] ) ) {
		$url = is_string( $attributes['_resolvedImageUrl'] ?? null ) ? $attributes['_resolvedImageUrl'] : '';
		$alt = '' !== $alt ? $alt : ( is_string( $attributes['_resolvedImageAlt'] ?? null ) ? $attributes['_resolvedImageAlt'] : '' );
	}

	$hasParallax = ! empty( $attributes['hasParallax'] );
	$isRepeated  = ! empty( $attributes['isRepeated'] );

	// #1031 — a cover is usually the page's hero. No `<picture>`: duotone
	// and the photo grid target the image as a direct child of the cover.
	// A parallax or repeated cover paints a CSS background instead of an
	// `<img>` (#1241), so it takes no srcset and no `fetchpriority`.
	$responsive = '' !== $url && ! $hasParallax && ! $isRepeated
		? app( ResponsiveImages::class )->forImage(
			$url,
			! empty( $attributes['useFeaturedImage'] ) ? ( $attributes['_resolvedImageId'] ?? null ) : ( $attributes['id'] ?? null ),
			ResponsiveImages::ROLE_HERO,
			fullWidth: true,
		)
		: null;
	$isDark = ! isset( $attributes['isDark'] ) || ! empty( $attributes['isDark'] );

	// block.json defaults dimRatio to 100 and the editor omits defaults (#906).
	$dimRatio = isset( $attributes['dimRatio'] ) ? (int) $attributes['dimRatio'] : 100;
	$dimRatio = max( 0, min( 100, $dimRatio ) );

	$allowedUnits  = [ 'px', 'em', 'rem', 'vh', 'vw', '%' ];
	$minHeight     = null;
	$minHeightUnit = 'px';

	if ( isset( $attributes['minHeight'] ) && is_numeric( $attributes['minHeight'] ) ) {
		$minHeight = max( 0.0, (float) $attributes['minHeight'] );

		if ( isset( $attributes['minHeightUnit'] ) && in_array( $attributes['minHeightUnit'], $allowedUnits, true ) ) {
			$minHeightUnit = (string) $attributes['minHeightUnit'];
		}
	}

	// #1241 — the focal point positions the background image, as in the
	// editor's `save()`: `object-position` on the `<img>`, or, for a
	// parallax or repeated cover, `background-position` on a `<div>` that
	// paints the image as a CSS background (a fixed or tiled background
	// can't be an `<img>`). The `<div>` keeps the image class so duotone
	// and the photo grid still target it.
	$focalPosition  = FocalPoint::position( $attributes['focalPoint'] ?? null );
	$isImgElement   = ! ( $hasParallax || $isRepeated );
	$imageClasses   = implode( ' ', array_filter( [
		'wp-block-cover__image-background',
		$hasParallax ? 'has-parallax' : '',
		$isRepeated ? 'is-repeated' : '',
	] ) );
	$backgroundUrl  = $isImgElement ? '' : UrlSanitizer::safe( $url );
	$backgroundAttr = '' !== $backgroundUrl
		? sprintf(
			'%s class="%s" style="%s"',
			'' !== $alt ? sprintf( ' role="img" aria-label="%s"', e( $alt ) ) : '',
			e( $imageClasses ),
			e( sprintf( "background-position: %s; background-image: url('%s');", $focalPosition ?? '50% 50%', BlockSupports::cssUrl( $backgroundUrl ) ) ),
		)
		: '';
	$focalAttr      = null !== $focalPosition
		? sprintf( ' style="object-position: %1$s;" data-object-fit="cover" data-object-position="%1$s"', e( $focalPosition ) )
		: '';

	// Content-position attribute (e.g. "top left", "bottom right").
	// Whitelisted against the upstream `BACKGROUND_POSITIONS` matrix so
	// arbitrary attribute values can't inject classes.
	$allowedYPositions      = [ 'top', 'center', 'bottom' ];
	$allowedXPositions      = [ 'left', 'center', 'right' ];
	$contentPosition        = isset( $attributes['contentPosition'] ) && is_string( $attributes['contentPosition'] )
		? trim( $attributes['contentPosition'] )
		: '';
	$contentPositionClass   = '';
	$hasCustomContentPos    = false;

	if ( '' !== $contentPosition ) {
		[ $cpY, $cpX ] = array_pad( explode( ' ', $contentPosition, 2 ), 2, '' );

		if (
			in_array( $cpY, $allowedYPositions, true ) &&
			in_array( $cpX, $allowedXPositions, true )
		) {
			$contentPositionClass = sprintf( 'is-position-%s-%s', $cpY, $cpX );
			$hasCustomContentPos  = ! ( 'center' === $cpY && 'center' === $cpX );
		}
	}

	$baseClasses = [
		'wp-block-cover',
		$isDark ? 'is-dark' : 'is-light',
		'is-layout-flex',
		'wp-block-cover-is-layout-flex',
	];

	if ( $hasParallax ) {
		$baseClasses[] = 'has-parallax';
	}

	if ( $isRepeated ) {
		$baseClasses[] = 'is-repeated';
	}

	if ( '' !== $contentPositionClass ) {
		$baseClasses[] = $contentPositionClass;
	}

	if ( $hasCustomContentPos ) {
		$baseClasses[] = 'has-custom-content-position';
	}

	// F-2 — duotone filter on the background image
	// (`selectors.filter.duotone`), only when one renders.
	$duotoneClass = '' !== UrlSanitizer::safe( $url ) ? DuotoneSupport::apply( $attributes, DuotoneSupport::TARGETS['core/cover'] ) : '';

	if ( '' !== $duotoneClass ) {
		$baseClasses[] = $duotoneClass;
	}

	// Merge cover's own `min-height` declaration with whatever
	// block-supports style emerges from compile().
	//
	// #583 — cover paints its background on the overlay span, not the
	// outer wrapper. Route palette / gradient / custom background
	// output (classes + inline declarations) onto the overlay; keep
	// everything else (layout, alignment, text color, anchor, border,
	// spacing, typography, animations) on the wrapper. Cover-specific
	// overlay attributes (`overlayColor`, `customOverlayColor`,
	// `customGradient`) bypass `compile`'s generic color slots, so
	// `compileCoverOverlay` re-emits them straight into the overlay
	// bucket.
	$compiled     = BlockSupports::compile( $attributes );
	$split        = BlockSupports::splitBackgroundOutput( $compiled['classes'], $compiled['style'] );
	$coverOverlay = BlockSupports::compileCoverOverlay( $attributes );

	$overlayBackgroundClasses = array_values( array_unique( array_merge(
		$split['background']['classes'],
		$coverOverlay['classes']
	) ) );

	$overlayBackgroundStyleParts = array_filter(
		[ rtrim( $split['background']['style'], ';' ), rtrim( $coverOverlay['style'], ';' ) ],
		static fn ( string $part ): bool => '' !== $part,
	);
	$overlayBackgroundStyle      = [] === $overlayBackgroundStyleParts
		? ''
		: implode( '; ', $overlayBackgroundStyleParts ) . ';';

	$classes  = array_values( array_unique( array_merge( $baseClasses, $split['wrapper']['classes'] ) ) );
	$style    = '' !== $split['wrapper']['style'] ? rtrim( $split['wrapper']['style'], ';' ) : '';

	// An aspect ratio replaces the cover's own min-height (the dimensions
	// support already emits `min-height: unset`; #906).
	$hasAspectRatio = '' !== trim( (string) ( $attributes['style']['dimensions']['aspectRatio'] ?? '' ) );

	if ( null !== $minHeight && ! $hasAspectRatio ) {
		$style = ( '' !== $style ? $style . '; ' : '' ) . sprintf( 'min-height: %s%s', BlockSupports::cssNumber( $minHeight ), $minHeightUnit );
	}

	$styleAttr = '' !== $style ? sprintf( ' style="%s"', e( $style . ';' ) ) : '';
	$idAttr    = null !== $compiled['id'] ? sprintf( ' id="%s"', e( $compiled['id'] ) ) : '';

	// #583 — assemble the overlay span's class + style attributes
	// from the routed background output. `has-background-dim` and
	// the cover-specific opacity declaration are always present;
	// palette / gradient / custom background classes append after,
	// custom background declarations append to the inline style.
	$overlayClassList = array_values( array_filter(
		array_merge(
			[ 'wp-block-cover__background', 'has-background-dim' ],
			$overlayBackgroundClasses
		),
		static fn ( string $token ): bool => '' !== trim( $token ),
	) );

	$overlayStyleDeclarations = [ sprintf( 'opacity: %s', $dimRatio / 100 ) ];

	if ( '' !== $overlayBackgroundStyle ) {
		$overlayStyleDeclarations[] = rtrim( $overlayBackgroundStyle, ';' );
	}

	$overlayStyle = implode( '; ', $overlayStyleDeclarations ) . ';';

	// F-3 — cover's layout (flow by default; constrained with a content
	// width) applies to its inner container, as in WordPress, which adds
	// the layout classes to the element that wraps the inner blocks. The
	// container's own sizes and the cover's Block spacing (M-15) ride on a
	// `wp-container-*` scope keyed on the inner container class. Cover
	// doesn't allow justification, so no justification class is added.
	$innerLayoutClass      = LayoutSupport::layoutClass( $attributes );
	$innerContainerClasses = array_merge(
		[ 'wp-block-cover__inner-container' ],
		LayoutSupport::pair( 'cover', $innerLayoutClass ),
		LayoutSupport::containerClasses( $attributes, 'cover', $innerLayoutClass, 'wp-block-cover__inner-container' ),
		LayoutSupport::modifierClasses( $attributes, true, false )
	);

	// #489 — resolve any block-animation attribute bag, attach the
	// wrapper classes + data attributes, and push the per-block CSS
	// into the accumulator so the BlocksComponent emits a single
	// `<style data-ve-animations>` block at the top of the response.
	$animationsAttr = is_array( $attributes['artisanpackAnimations'] ?? null )
		? (array) $attributes['artisanpackAnimations']
		: [];
	$animationsString = '';
	if ( [] !== $animationsAttr ) {
		// Scope-hash logic mirrors BlockSupports::resolveAnimations so a
		// block rendered by either path collides on the same scope key
		// and the accumulator dedupes correctly.
		// `serialize()` is the deterministic content-stable fallback —
		// `spl_object_hash()` would key on object identity, which would
		// break dedupe across identical attribute bags rendered in
		// separate passes (e.g. cached fragments).
		$animationsJson   = json_encode( $attributes );
		$animationsSource = false === $animationsJson
			? serialize( $attributes )
			: $animationsJson;
		$animationsSuffix = substr( hash( 'sha1', $animationsSource ), 0, 8 );
		$animationsScope    = '.ap-block-' . $animationsSuffix;
		$animationsResolver = app( AnimationMarkupResolver::class );
		$animationsMarkup   = $animationsResolver->resolve( $animationsScope, $animationsAttr );

		if ( $animationsMarkup['hasAnimations'] ) {
			foreach ( $animationsMarkup['classes'] as $animationsClass ) {
				$classes[] = $animationsClass;
			}
			$classes[] = ltrim( $animationsScope, '.' );

			app( AnimationCssAccumulator::class )->push(
				$animationsScope,
				$animationsMarkup['css'],
				$animationsMarkup['noscriptCss'],
				$animationsMarkup['hasEntrance'],
			);

			$animationsString = $animationsResolver->dataString( $animationsMarkup['data'] );
			if ( '' !== $animationsString ) {
				$animationsString = ' ' . $animationsString;
			}
		}
	}
@endphp
<div class="{{ implode( ' ', $classes ) }}"{!! $styleAttr !!}{!! $idAttr !!}{!! $animationsString !!}>
	<span aria-hidden="true" class="{{ implode( ' ', $overlayClassList ) }}" style="{{ $overlayStyle }}"></span>
	@if ( '' !== $url && $isImgElement )
		<img class="wp-block-cover__image-background" alt="{{ $alt }}" src="{{ $url }}"{!! $focalAttr !!}{!! $responsive?->attributes() ?? '' !!}/>
	@elseif ( '' !== $backgroundAttr )
		<div{!! $backgroundAttr !!}></div>
	@endif
	<div class="{{ implode( ' ', $innerContainerClasses ) }}">
		{!! $innerBlocksHtml !!}
	</div>
</div>
