@php
	use ArtisanPackUI\VisualEditor\Resources\PresetRegistry;
	use ArtisanPackUI\VisualEditor\Responsive\BreakpointRegistry;
	use ArtisanPackUI\VisualEditorRendererBlade\Services\NavigationOverlayTracker;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\BlockSupports;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\LayoutSupport;
	use ArtisanPackUI\VisualEditorRendererBlade\Support\NavigationCollapseStyles;

	$overlayMenu = isset( $attributes['overlayMenu'] ) && is_string( $attributes['overlayMenu'] ) ? $attributes['overlayMenu'] : 'mobile';

	// `orientation` ships as a top-level attribute on older saves and
	// under `layout.orientation` on newer ones (Gutenberg's flex
	// layout). Check both, preferring the explicit attribute.
	$layout      = is_array( $attributes['layout'] ?? null ) ? $attributes['layout'] : [];
	$orientation = isset( $attributes['orientation'] ) && is_string( $attributes['orientation'] )
		? $attributes['orientation']
		: ( isset( $layout['orientation'] ) && is_string( $layout['orientation'] ) ? $layout['orientation'] : 'horizontal' );

	// Item justification — Gutenberg writes the modern flex-layout
	// path to `layout.justifyContent`. The legacy `itemsJustification`
	// attribute is still emitted by some older saves, so honor both
	// with the modern path winning when both are set (Keystone #52).
	$itemsJustify = isset( $layout['justifyContent'] ) && is_string( $layout['justifyContent'] )
		? $layout['justifyContent']
		: ( isset( $attributes['itemsJustification'] ) && is_string( $attributes['itemsJustification'] ) ? $attributes['itemsJustification'] : '' );

	$ariaLabel = isset( $attributes['ariaLabel'] ) && is_string( $attributes['ariaLabel'] ) ? $attributes['ariaLabel'] : '';

	// F-3 — navigation is always a flex layout (block.json disallows
	// switching), so it carries the layout pair and a `wp-container-*`
	// scope for its orientation, wrap, justification and Block spacing,
	// as in WordPress. Navigation doesn't allow vertical alignment, so
	// that setting is left out of the scoped rule. The legacy top-level
	// `orientation` / `itemsJustification` attributes fill in for the
	// layout values they predate, so an older save keeps its alignment
	// now that the `<nav>` itself is the flex container.
	$navLayout = array_diff_key( $layout, [ 'verticalAlignment' => true ] );

	if ( ! isset( $navLayout['orientation'] ) && isset( $attributes['orientation'] ) && is_string( $attributes['orientation'] ) ) {
		$navLayout['orientation'] = $attributes['orientation'];
	}

	if ( ! isset( $navLayout['justifyContent'] ) && '' !== $itemsJustify ) {
		$navLayout['justifyContent'] = $itemsJustify;
	}

	$navLayoutAttributes = array_merge( $attributes, [ 'layout' => $navLayout ] );

	$baseClasses = array_merge(
		[ 'wp-block-navigation' ],
		LayoutSupport::pair( 'navigation', 'is-layout-flex' ),
		LayoutSupport::containerClasses( $navLayoutAttributes, 'navigation', 'is-layout-flex' )
	);

	// Elements-API link colors (`style.elements.link`, Keystone #56)
	// are compiled by `BlockSupports::wrapperAttrs()` for every block
	// (#852): the `wp-elements-{hash}` class lands on the `<nav>` below
	// and its rules in the shared `<style data-ve-elements>` block.

	if ( 'horizontal' === $orientation ) {
		$baseClasses[] = 'is-horizontal';
	} elseif ( 'vertical' === $orientation ) {
		$baseClasses[] = 'is-vertical';
	}

	if ( '' !== $itemsJustify ) {
		$baseClasses[] = 'items-justified-' . $itemsJustify;
	}

	// The orientation class above already covers the legacy top-level
	// `orientation` attribute, so only the justification and wrap
	// modifiers come from the layout (F-3).
	$baseClasses = array_merge( $baseClasses, LayoutSupport::modifierClasses( $attributes, false ) );

	if ( 'never' !== $overlayMenu ) {
		$baseClasses[] = 'is-responsive';
	}

	// Collapse breakpoint (#977). A `mobile` overlay collapses below the
	// bundled stylesheet's fixed 600px unless `collapseBreakpoint` names a
	// registry device key (`mobile` / `tablet`); then the nav carries
	// `collapses-at-{key}` and the rules for that key are emitted once per
	// response after it. An empty / unknown value keeps the 600px default.
	$collapse = NavigationCollapseStyles::resolve( $attributes, app( BreakpointRegistry::class ) );

	if ( null !== $collapse ) {
		$baseClasses[] = NavigationCollapseStyles::className( $collapse['key'] );
	}

	// Nav-block-specific color attributes (Keystone #53). The shared
	// `BlockSupports::applyColor` handles `textColor` / `backgroundColor`
	// + `style.color.*`, but `core/navigation` uses its own legacy
	// attribute names — `customTextColor` / `customBackgroundColor`
	// for the inline-hex pickers, plus a parallel `overlay*` family
	// for the responsive overlay container. Translate the picks into
	// `has-{slug}-*` classes / inline styles directly so neither the
	// canvas nor the front-end is left with picker choices that
	// visually no-op.
	$navStyles = [];

	// Custom colors land in an inline `style`; drop anything outside the
	// CSS-value whitelist so a stored value can't add declarations
	// (`#000; position:fixed; …`), matching the overlay colors (#804).
	$customTextColor = isset( $attributes['customTextColor'] ) && is_string( $attributes['customTextColor'] )
		? ( BlockSupports::safeCssValue( trim( $attributes['customTextColor'] ) ) ?? '' )
		: '';

	$customBackgroundColor = isset( $attributes['customBackgroundColor'] ) && is_string( $attributes['customBackgroundColor'] )
		? ( BlockSupports::safeCssValue( trim( $attributes['customBackgroundColor'] ) ) ?? '' )
		: '';

	// `textColor` / `backgroundColor` (preset slugs) are already added
	// to the wrapper attrs by `BlockSupports::applyColor`. The block-
	// specific `custom*Color` attributes need inline-style handling
	// here. A preset slug WINS over a custom-hex if both are present
	// — mirrors WP core's nav block serializer.
	$textSlug = isset( $attributes['textColor'] ) && is_string( $attributes['textColor'] ) && '' !== $attributes['textColor'];

	if ( ! $textSlug && '' !== $customTextColor ) {
		$navStyles[]   = 'color: ' . $customTextColor;
		$baseClasses[] = 'has-text-color';
	}

	$backgroundSlug = isset( $attributes['backgroundColor'] ) && is_string( $attributes['backgroundColor'] ) && '' !== $attributes['backgroundColor'];

	if ( ! $backgroundSlug && '' !== $customBackgroundColor ) {
		$navStyles[]   = 'background-color: ' . $customBackgroundColor;
		$baseClasses[] = 'has-background';
	}

	$ariaLabel = isset( $attributes['ariaLabel'] ) && is_string( $attributes['ariaLabel'] ) ? $attributes['ariaLabel'] : '';

	$navAttrs = '';

	if ( '' !== $ariaLabel ) {
		$navAttrs .= sprintf( ' aria-label="%s"', e( $ariaLabel ) );
	}

	if ( [] !== $navStyles ) {
		$navAttrs .= sprintf( ' style="%s"', e( implode( '; ', $navStyles ) ) );
	}

	// Overlay rendering (Keystone #54). When `overlayMenu` is
	// `mobile` (default) or `always`, the nav block ships a
	// hamburger-toggle button + a `wp-block-navigation__responsive-
	// container` wrapper around the items. Renderer-blade's bundled
	// style.css already has the breakpoint media queries, the
	// `is-menu-open` transitions, and the layout rules — the toggle
	// JS at the bottom of this file flips the `is-menu-open` class,
	// the open button's `aria-expanded`, and the dialog semantics. `overlayMenu: "never"` skips the overlay
	// entirely and renders the bare inline `<ul>` for the always-
	// inline case.
	$wantsOverlay = 'never' !== $overlayMenu;

	// Submenu toggles (#1228) are driven by the same once-per-response
	// controller, so a nav without an overlay still emits it when one of
	// its submenus printed a toggle.
	$hasSubmenuToggles = str_contains( $innerBlocksHtml, 'wp-block-navigation-submenu__toggle' );

	$overlayTracker = app( NavigationOverlayTracker::class );
	$overlayId      = $wantsOverlay ? $overlayTracker->nextOverlayId() : '';
	$emitScript     = ( $wantsOverlay || $hasSubmenuToggles ) && ! $overlayTracker->hasEmittedScript();

	if ( $emitScript ) {
		$overlayTracker->markScriptEmitted();
	}

	$collapseCss = '';

	if ( null !== $collapse && ! $overlayTracker->hasEmittedCollapseCss( $collapse['key'] ) ) {
		$overlayTracker->markCollapseCssEmitted( $collapse['key'] );
		$collapseCss = NavigationCollapseStyles::css( $collapse['key'], $collapse['maxWidth'] );
	}

	$overlayClasses = [ 'wp-block-navigation__responsive-container' ];

	// `always` keeps the drawer collapsed behind the open button at every
	// width. The bundled style.css keys that off upstream's
	// `hidden-by-default` (container) + `always-shown` (button) classes;
	// `is-always-overlay` stays for existing theme selectors (#804).
	$openButtonClasses = [ 'wp-block-navigation__responsive-container-open' ];

	if ( 'always' === $overlayMenu ) {
		$overlayClasses[]    = 'is-always-overlay';
		$overlayClasses[]    = 'hidden-by-default';
		$openButtonClasses[] = 'always-shown';
	}

	// Overlay-specific color attributes (Keystone #54). The nav block
	// ships a parallel `overlayTextColor` / `overlayBackgroundColor`
	// (preset slugs) + `customOverlay*` (hex) family that targets the
	// responsive container, NOT the inline nav. Without this the
	// overlay inherits the inline nav's colors — a red nav on
	// desktop renders the mobile overlay red too even when the
	// author picked a dark overlay background.
	$overlayStyles = [];

	// Preset slugs go straight into class names; reduce them to
	// `[a-z0-9-]` so a stored value like `x is-menu-open` can't inject
	// extra classes. An empty result emits no class.
	$overlayBgSlug = isset( $attributes['overlayBackgroundColor'] ) && is_string( $attributes['overlayBackgroundColor'] )
		? BlockSupports::slugify( $attributes['overlayBackgroundColor'] )
		: '';
	// Custom overlay colors land in an inline `style`; drop anything
	// outside the CSS-value whitelist so a stored value can't add
	// declarations (#804).
	$overlayBgCustom = isset( $attributes['customOverlayBackgroundColor'] ) && is_string( $attributes['customOverlayBackgroundColor'] )
		? ( BlockSupports::safeCssValue( trim( $attributes['customOverlayBackgroundColor'] ) ) ?? '' )
		: '';
	$overlayTextSlug = isset( $attributes['overlayTextColor'] ) && is_string( $attributes['overlayTextColor'] )
		? BlockSupports::slugify( $attributes['overlayTextColor'] )
		: '';
	$overlayTextCustom = isset( $attributes['customOverlayTextColor'] ) && is_string( $attributes['customOverlayTextColor'] )
		? ( BlockSupports::safeCssValue( trim( $attributes['customOverlayTextColor'] ) ) ?? '' )
		: '';

	if ( '' !== $overlayBgSlug ) {
		$overlayClasses[] = 'has-' . $overlayBgSlug . '-background-color';
		$overlayClasses[] = 'has-background';
	} elseif ( '' !== $overlayBgCustom ) {
		$overlayStyles[]  = 'background-color: ' . $overlayBgCustom;
		$overlayClasses[] = 'has-background';
	}

	if ( '' !== $overlayTextSlug ) {
		$overlayClasses[] = 'has-' . $overlayTextSlug . '-color';
		$overlayClasses[] = 'has-text-color';

		if ( null !== PresetRegistry::presetPickClass( $overlayTextSlug ) ) {
			$overlayClasses[] = PresetRegistry::presetPickClass( $overlayTextSlug );
		}
	} elseif ( '' !== $overlayTextCustom ) {
		$overlayStyles[]  = 'color: ' . $overlayTextCustom;
		$overlayClasses[] = 'has-text-color';
	}

	$overlayStyleAttr = [] === $overlayStyles ? '' : sprintf( ' style="%s"', e( implode( '; ', $overlayStyles ) ) );

	// Overlay template-part contents (Keystone #58). When the author
	// picks (or creates) an overlay via Gutenberg's overlay-template
	// dropdown, the chosen `template-part` slug lands on
	// `attributes.overlay`. Honor it on the front-end by rendering
	// that part's blocks INSIDE the responsive container instead of
	// the duplicate-of-the-inline-menu fallback — matching WP core's
	// behavior where the mobile drawer can show whatever the author
	// authored in the overlay (custom layout, search, social links,
	// CTA, etc.) rather than a copy of the desktop menu.
	//
	// Resolution goes through cms-framework's TemplatePartResolver
	// (the same path the editor uses), so theme-file overrides and
	// DB rows compose the same way they do in the canvas. Bail
	// gracefully on any of: cms-framework absent, slug unresolvable,
	// resolved record not in the navigation-overlay area, blocks
	// payload missing, or any thrown exception (partial install,
	// missing migrations). Each fallback path lands on the
	// inline-menu duplicate the bundled style.css's mobile rules
	// were already styled against.
	//
	// The part's blocks go through the same template-part, pattern and
	// navigation passes as the page tree (#973), so a navigation inside
	// the overlay that uses a menu location or `ref` renders its items.
	//
	// The tracker's overlay stack guards against recursion: an overlay
	// part whose own nav points back at itself (or an A → B → A cycle)
	// is skipped at the repeat, and nesting stops at
	// NavigationOverlayTracker::MAX_OVERLAY_DEPTH. An overlay whose
	// blocks all render empty (e.g. every block hidden by visibility
	// rules) also falls back to the menu instead of a blank drawer.
	$overlayInnerHtml = null;

	if ( $wantsOverlay ) {
		$overlaySlug = isset( $attributes['overlay'] ) && is_string( $attributes['overlay'] )
			? trim( $attributes['overlay'] )
			: '';

		if ( '' !== $overlaySlug ) {
			$resolverClass = 'ArtisanPackUI\\CMSFramework\\Modules\\SiteEditor\\Resolution\\TemplatePartResolver';

			if ( class_exists( $resolverClass ) && $overlayTracker->enterOverlay( $overlaySlug ) ) {
				try {
					$resolved = app( $resolverClass )->resolve( $overlaySlug );

					if ( null !== $resolved && 'navigation-overlay' === ( $resolved->area ?? null ) ) {
						$overlayBlocks = is_array( $resolved->blocks ?? null ) ? $resolved->blocks : [];

						if ( [] !== $overlayBlocks ) {
							// Run the page's reference passes on the part
							// (#973): nested template parts and synced
							// patterns inline, and a navigation's menu
							// location resolves against the page's theme.
							$overlayBlocks = app( \ArtisanPackUI\VisualEditorRendererBlade\Services\BlockTreeReferenceResolver::class )
								->resolveStandalone( $overlayBlocks );

							$overlayHtml = app( \ArtisanPackUI\VisualEditorRendererBlade\BlockRenderer::class )
								->render( $overlayBlocks );

							if ( '' !== trim( $overlayHtml ) ) {
								$overlayInnerHtml = $overlayHtml;
							}
						}
					}
				} catch ( \Throwable $e ) {
					\Illuminate\Support\Facades\Log::warning( 'Navigation overlay resolution failed', [
						'slug'      => $overlaySlug,
						'exception' => $e->getMessage(),
					] );
				} finally {
					$overlayTracker->leaveOverlay();
				}
			}
		}
	}

	// Open-button label — `openSubmenusOnClick` is an unrelated
	// attribute; the open-menu button label has no dedicated attribute
	// in the block, so use a sensible default. WP core uses "Menu" —
	// matches the dialog's aria-label.
	$openLabel  = '' !== $ariaLabel ? $ariaLabel : 'Menu';
	$closeLabel = 'Close menu';

	// Hamburger icon mirrors the upstream nav block's three-line SVG.
	$hamburgerIcon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><rect x="4" y="7.5" width="16" height="1.5"/><rect x="4" y="15" width="16" height="1.5"/></svg>';
	$closeIcon     = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M13 11.8l6.1-6.3-1-1-6.1 6.2-6.1-6.2-1 1 6.1 6.3-6.5 6.7 1 1 6.5-6.6 6.5 6.6 1-1z"/></svg>';
@endphp
<nav{!! BlockSupports::wrapperAttrs( $attributes, $baseClasses ) !!}{!! $navAttrs !!}>
@if ( $wantsOverlay )
	{{-- The container never carries `aria-hidden`: on desktop (`mobile`)
	     it IS the visible menu, and the closed drawer is already
	     `display:none`. Dialog semantics (`role`, `aria-modal`,
	     `aria-label`) are added by the toggle script only while the
	     drawer is open. --}}
	<button type="button" aria-haspopup="dialog" aria-expanded="false" aria-controls="{{ $overlayId }}" aria-label="{{ $openLabel }}" class="{{ implode( ' ', $openButtonClasses ) }}" data-ap-nav-overlay-open="{{ $overlayId }}">
		{!! $hamburgerIcon !!}
	</button>
	<div class="{{ implode( ' ', $overlayClasses ) }}" id="{{ $overlayId }}"{!! $overlayStyleAttr !!}>
		<div class="wp-block-navigation__responsive-close" tabindex="-1" data-ap-nav-overlay-backdrop>
			<div class="wp-block-navigation__responsive-dialog">
				<button type="button" aria-label="{{ $closeLabel }}" class="wp-block-navigation__responsive-container-close" data-ap-nav-overlay-close>
					{!! $closeIcon !!}
				</button>
				<div class="wp-block-navigation__responsive-container-content{{ null !== $overlayInnerHtml ? ' has-overlay-template' : '' }}" id="{{ $overlayId }}-content">
					{{-- Keystone #58: when an overlay template-part resolves,
					     render BOTH the regular menu (shown inline on
					     desktop / when the drawer is closed) AND the overlay
					     content (shown only while the drawer is open). The
					     `has-overlay-template` marker scopes the emitted
					     toggle CSS so navs WITHOUT an overlay keep their
					     menu visible in the open drawer. --}}
					<ul class="wp-block-navigation__container">{!! $innerBlocksHtml !!}</ul>
					@if ( null !== $overlayInnerHtml )
						<div class="wp-block-navigation__overlay-content">{!! $overlayInnerHtml !!}</div>
					@endif
				</div>
			</div>
		</div>
	</div>
@else
	<ul class="wp-block-navigation__container">{!! $innerBlocksHtml !!}</ul>
@endif
</nav>
@if ( '' !== $collapseCss )
<style data-ve-navigation-collapse="{{ $collapse['key'] }}">{!! $collapseCss !!}</style>
@endif
@if ( $emitScript )
<style>
/*! Keystone #54 — nav overlay layout fix-ups. Emitted once per response. */
/* The bundled style.css reads `--navigation-layout-justification-setting`
 * and `--navigation-layout-justify` on the `<ul>`, each `<li>`, and the
 * page-list inside `is-menu-open`. When the parent nav has
 * `items-justified-right`, those vars resolve to `flex-end` and items
 * render flush against the right edge of the overlay (which is wrong —
 * an open mobile overlay should stack items full-width starting from
 * the inline-start edge, regardless of the desktop justification).
 *
 * Override the vars on the responsive container so the bundled rules
 * (whose specificity we don't reliably beat with class selectors)
 * read stretch / start values instead. Vars cascade to all descendants,
 * so a single declaration on the container fixes the `<ul>`, `<li>`,
 * `<a>`, and the page-list at once. */
.wp-block-navigation__responsive-container.is-menu-open{--navigation-layout-justification-setting:stretch;--navigation-layout-justify:flex-start;--navigation-layout-align:stretch;--wp--style--root--padding-top:1.5rem;--wp--style--root--padding-right:1.5rem;--wp--style--root--padding-bottom:1.5rem;--wp--style--root--padding-left:1.5rem;}
/*! Keystone #58 — overlay template-part swap. A nav whose `overlay`
 * attribute resolves renders BOTH the regular menu and the overlay
 * content (marked `has-overlay-template`). The overlay is hidden by
 * default (the inline desktop view shows the menu); once the drawer
 * opens (`is-menu-open`) the menu is swapped out for the overlay's
 * content. Scoped to `.has-overlay-template` so navs without an
 * overlay keep showing their menu in the open drawer, and to its direct
 * children so a menu inside the overlay part isn't swapped out too (#984). */
.wp-block-navigation__responsive-container-content.has-overlay-template > .wp-block-navigation__overlay-content{display:none;}
.wp-block-navigation__responsive-container.is-menu-open .wp-block-navigation__responsive-container-content.has-overlay-template > .wp-block-navigation__container{display:none;}
.wp-block-navigation__responsive-container.is-menu-open .wp-block-navigation__responsive-container-content.has-overlay-template > .wp-block-navigation__overlay-content{display:block;}
</style>
<script>
/*! #1228 — submenu toggles. Registered before the overlay controller so Escape closes an open submenu before the drawer. */
(function(){if(window.__apNavSubmenuInit)return;window.__apNavSubmenuInit=true;
var T='.wp-block-navigation-submenu__toggle',I='.wp-block-navigation-item.has-child';
function toggleOf(li){for(var i=0;i<li.children.length;i++){if(li.children[i].matches(T))return li.children[i];}return null;}
function isOpen(t){return !!t&&t.getAttribute('aria-expanded')==='true';}
/* Closing an item closes every submenu open below it too. */
function close(li){var t=toggleOf(li);if(t)t.setAttribute('aria-expanded','false');
Array.prototype.forEach.call(li.querySelectorAll(T+'[aria-expanded="true"]'),function(x){x.setAttribute('aria-expanded','false');});}
function closeOutside(node){Array.prototype.forEach.call(document.querySelectorAll(T+'[aria-expanded="true"]'),function(x){var li=x.closest(I);if(li&&!li.contains(node))close(li);});}
/* A click closes every open submenu it lands outside of (siblings included), then flips the clicked toggle. */
document.addEventListener('click',function(e){var t=e.target.closest(T),li=t?t.closest(I):null;
closeOutside(e.target);if(!t||!li||toggleOf(li)!==t)return;
if(isOpen(t))close(li);else t.setAttribute('aria-expanded','true');});
/* Escape closes the innermost open submenu around focus and returns focus to its toggle. */
document.addEventListener('keydown',function(e){if(e.key!=='Escape'||!document.activeElement||!document.activeElement.closest)return;
var li=document.activeElement.closest(I);while(li){var t=toggleOf(li);
if(isOpen(t)){e.preventDefault();close(li);t.focus();return;}li=li.parentElement?li.parentElement.closest(I):null;}});
/* Focus moving out of an open submenu item closes it. */
document.addEventListener('focusout',function(e){if(!e.relatedTarget)return;
Array.prototype.forEach.call(document.querySelectorAll(T+'[aria-expanded="true"]'),function(x){var li=x.closest(I);
if(li&&li.contains(e.target)&&!li.contains(e.relatedTarget))close(li);});});})();
/*! Keystone #54 — nav overlay toggle. Tiny inline controller; emitted once per response. */
(function(){if(window.__apNavOverlayInit)return;window.__apNavOverlayInit=true;
var F='a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
function btn(c){return document.querySelector('[data-ap-nav-overlay-open="'+c.id+'"]');}
function dlg(c){return c.querySelector('.wp-block-navigation__responsive-dialog');}
function focusables(d){return Array.prototype.filter.call(d.querySelectorAll(F),function(el){return el.getClientRects().length>0;});}
/* Dialog semantics live only on the OPEN drawer; the closed container doubles as the desktop menu (RN-1). */
function open(c){c.classList.add('is-menu-open');document.body.style.overflow='hidden';var t=btn(c);if(t)t.setAttribute('aria-expanded','true');
var d=dlg(c);if(d){d.setAttribute('role','dialog');d.setAttribute('aria-modal','true');d.setAttribute('aria-label',t&&t.getAttribute('aria-label')||'Menu');
var f=focusables(d)[0]||d.querySelector(F);if(f)f.focus();}}
function close(c,keepFocus){c.classList.remove('is-menu-open');document.body.style.overflow='';
var d=dlg(c);if(d){d.removeAttribute('role');d.removeAttribute('aria-modal');d.removeAttribute('aria-label');}
var t=btn(c);if(t){t.setAttribute('aria-expanded','false');if(!keepFocus)t.focus();}}
document.addEventListener('click',function(e){var o=e.target.closest('[data-ap-nav-overlay-open]');
if(o){e.preventDefault();var t=document.getElementById(o.getAttribute('data-ap-nav-overlay-open'));if(t)open(t);return;}
var x=e.target.closest('[data-ap-nav-overlay-close]');if(x){e.preventDefault();
var c=x.closest('.wp-block-navigation__responsive-container');if(c)close(c);return;}
/* Link click inside an open drawer — close it (same-page anchors, client-side routing) without preventing navigation or stealing focus. */
var a=e.target.closest('a[href]');if(a){var m=a.closest('.wp-block-navigation__responsive-container.is-menu-open');if(m)close(m,true);return;}
/* Backdrop click — only when the click target IS the backdrop itself, not a descendant. Without the identity check, every menu-link click bubbles up to the backdrop and triggers a close + preventDefault, breaking link navigation. */
var b=e.target.closest('[data-ap-nav-overlay-backdrop]');
if(b&&e.target===b){var c=b.closest('.wp-block-navigation__responsive-container');if(c)close(c);}});
document.addEventListener('keydown',function(e){if(e.defaultPrevented||(e.key!=='Escape'&&e.key!=='Tab'))return;
var c=document.querySelector('.wp-block-navigation__responsive-container.is-menu-open');if(!c)return;
if(e.key==='Escape'){e.preventDefault();close(c);return;}
/* Tab / Shift+Tab focus wrap inside the open dialog. */
var d=dlg(c);if(!d)return;var f=focusables(d);if(!f.length)return;
var first=f[0],last=f[f.length-1],cur=document.activeElement,inside=d.contains(cur);
if(e.shiftKey&&(cur===first||!inside)){e.preventDefault();last.focus();}
else if(!e.shiftKey&&(cur===last||!inside)){e.preventDefault();first.focus();}});})();
</script>
@endif
