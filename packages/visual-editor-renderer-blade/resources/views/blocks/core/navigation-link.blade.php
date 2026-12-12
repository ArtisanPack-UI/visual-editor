@php
	use ArtisanPackUI\VisualEditorRendererBlade\Support\BlockSupports;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\NavigationCurrentState;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\NavigationItemIcon;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\UrlSanitizer;

	$label      = isset( $attributes['label'] ) && is_string( $attributes['label'] ) ? $attributes['label'] : '';
	$url        = UrlSanitizer::safe( isset( $attributes['url'] ) && is_string( $attributes['url'] ) ? $attributes['url'] : '' );
	$opensInNew = ! empty( $attributes['opensInNewTab'] );
	$rel        = isset( $attributes['rel'] ) && is_string( $attributes['rel'] ) ? $attributes['rel'] : '';
	$title      = isset( $attributes['title'] ) && is_string( $attributes['title'] ) ? $attributes['title'] : '';
	$description = isset( $attributes['description'] ) && is_string( $attributes['description'] ) ? $attributes['description'] : '';

	$linkAttrs = '' !== $url ? sprintf( ' href="%s"', e( $url ) ) : '';

	if ( $opensInNew ) {
		$linkAttrs .= sprintf( ' target="_blank" rel="%s"', e( trim( 'noopener noreferrer ' . $rel ) ) );
	} elseif ( '' !== $rel ) {
		$linkAttrs .= sprintf( ' rel="%s"', e( $rel ) );
	}

	if ( '' !== $title ) {
		$linkAttrs .= sprintf( ' title="%s"', e( $title ) );
	}

	// #975 — WordPress parity: the link for the page being viewed gets
	// `current-menu-item` + `aria-current="page"`; a link to one of its
	// parent paths gets `current-menu-ancestor` only.
	$currentState   = NavigationCurrentState::match( $url, NavigationCurrentState::requestUrl() );
	$currentClasses = match ( $currentState ) {
		NavigationCurrentState::CURRENT  => [ 'current-menu-item' ],
		NavigationCurrentState::ANCESTOR => [ 'current-menu-ancestor' ],
		default                          => [],
	};

	if ( NavigationCurrentState::CURRENT === $currentState ) {
		$linkAttrs .= ' aria-current="page"';
	}
@endphp
<li{!! BlockSupports::wrapperAttrs( $attributes, [ 'wp-block-navigation-item', 'wp-block-navigation-link', ...$currentClasses ] ) !!}>
	<a class="wp-block-navigation-item__content"{!! $linkAttrs !!}>{!! NavigationItemIcon::html( $attributes ) !!}<span class="wp-block-navigation-item__label">{{ $label }}</span>@if ( '' !== $description )<span class="wp-block-navigation-item__description">{{ $description }}</span>@endif</a>
</li>
