@php
	use ArtisanPackUI\VisualEditorRendererBlade\Support\BlockSupports;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\NavigationCurrentState;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\NavigationItemIcon;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\NavigationOverlayColors;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\UrlSanitizer;

	$label      = isset( $attributes['label'] ) && is_string( $attributes['label'] ) ? $attributes['label'] : '';
	$url        = UrlSanitizer::safe( isset( $attributes['url'] ) && is_string( $attributes['url'] ) ? $attributes['url'] : '' );
	$opensInNew = ! empty( $attributes['opensInNewTab'] );
	$rel        = isset( $attributes['rel'] ) && is_string( $attributes['rel'] ) ? $attributes['rel'] : '';

	$linkAttrs = '' !== $url ? sprintf( ' href="%s"', e( $url ) ) : '';

	if ( $opensInNew ) {
		$linkAttrs .= sprintf( ' target="_blank" rel="%s"', e( trim( 'noopener noreferrer ' . $rel ) ) );
	} elseif ( '' !== $rel ) {
		$linkAttrs .= sprintf( ' rel="%s"', e( $rel ) );
	}

	// #975 — WordPress parity: the submenu's own link is marked like a
	// navigation link, and the submenu gets `current-menu-ancestor` when
	// it leads to the page being viewed (its own URL is a parent path, or
	// any link below it is current or a parent path).
	$currentUrl     = NavigationCurrentState::requestUrl();
	$currentState   = NavigationCurrentState::match( $url, $currentUrl );
	$currentClasses = NavigationCurrentState::CURRENT === $currentState ? [ 'current-menu-item' ] : [];

	if ( NavigationCurrentState::ANCESTOR === $currentState || NavigationCurrentState::hasMatchingDescendant( $innerBlocks ?? [], $currentUrl ) ) {
		$currentClasses[] = 'current-menu-ancestor';
	}

	if ( NavigationCurrentState::CURRENT === $currentState ) {
		$linkAttrs .= ' aria-current="page"';
	}

	// #1228 — WordPress parity (`render_block_core_navigation_submenu()`):
	// the parent navigation's `showSubmenuIcon` and submenu visibility
	// arrive as `_veNavigation`, stamped by BlockRenderer. `click` renders
	// the parent item as the toggle button; otherwise the link is followed
	// by a chevron toggle when the icon is on. A submenu outside a
	// navigation has no context and renders the link alone, as in
	// WordPress. The toggle needs something to open, so it's left out
	// when the submenu renders no items.
	$navigationContext = is_array( $attributes['_veNavigation'] ?? null ) ? $attributes['_veNavigation'] : [];
	$showSubmenuIcon   = true === ( $navigationContext['showSubmenuIcon'] ?? false );
	$visibility        = in_array( $navigationContext['submenuVisibility'] ?? null, [ 'hover', 'click', 'always' ], true )
		? $navigationContext['submenuVisibility']
		: 'hover';
	$openOnClick = 'click' === $visibility;
	$hasItems    = '' !== trim( $innerBlocksHtml );

	$modeClasses = match ( true ) {
		$openOnClick                               => [ 'open-on-click' ],
		'hover' === $visibility && $showSubmenuIcon => [ 'open-on-hover-click' ],
		'always' === $visibility                   => [ 'open-always' ],
		default                                    => [],
	};

	// WordPress parity: the navigation's submenu & overlay colors
	// ("Submenu text" / "Submenu background" in the editor) color the
	// submenu container, nested ones included. They arrive in
	// `_veNavigation` with the toggle settings.
	$submenuColors    = NavigationOverlayColors::resolve( $navigationContext );
	$submenuClasses   = implode( ' ', [ 'wp-block-navigation__submenu-container', ...$submenuColors['classes'] ] );
	$submenuStyleAttr = [] === $submenuColors['styles'] ? '' : sprintf( ' style="%s"', e( implode( '; ', $submenuColors['styles'] ) ) );

	$toggleLabel = $label . ' submenu';
	$submenuIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true" focusable="false"><path d="M1.50002 4L6.00002 8L10.5 4" stroke-width="1.5"></path></svg>';
@endphp
<li{!! BlockSupports::wrapperAttrs( $attributes, [ 'wp-block-navigation-item', 'wp-block-navigation-submenu', 'has-child', ...$modeClasses, ...$currentClasses ] ) !!}>
@if ( $openOnClick )
	<button aria-label="{{ $toggleLabel }}" class="wp-block-navigation-item__content wp-block-navigation-submenu__toggle" aria-expanded="false">{!! NavigationItemIcon::html( $attributes ) !!}<span class="wp-block-navigation-item__label">{{ $label }}</span></button>@if ( $hasItems )<span class="wp-block-navigation__submenu-icon">{!! $submenuIcon !!}</span>@endif
@else
	<a class="wp-block-navigation-item__content"{!! $linkAttrs !!}>{!! NavigationItemIcon::html( $attributes ) !!}<span class="wp-block-navigation-item__label">{{ $label }}</span></a>@if ( $showSubmenuIcon && $hasItems )<button aria-label="{{ $toggleLabel }}" class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle" aria-expanded="false">{!! $submenuIcon !!}</button>@endif
@endif
	<ul class="{{ $submenuClasses }}"{!! $submenuStyleAttr !!}>{!! $innerBlocksHtml !!}</ul>
</li>
