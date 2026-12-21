/**
 * Navigation submenu context stamp — Vue renderer (#1228).
 *
 * WordPress hands a Navigation block's `showSubmenuIcon` and submenu
 * visibility to every Navigation Submenu below it through block context;
 * the renderer has no context, so the navigation's settings are stamped
 * onto its submenus, nested ones included, as a `_veNavigation`
 * attribute before rendering. Mirrors
 * `BlockRenderer::stampNavigationContext()` in the Blade renderer:
 *
 * - a submenu's own `_veNavigation` is always overwritten, so stored
 *   content can't forge one;
 * - a nested navigation stamps its own subtree;
 * - an overlay template part renders outside its navigation in Blade, so
 *   the walk hands it no context (a navigation inside it stamps its own).
 *
 * The mirror lives at the matching path in the React renderer.
 *
 * @since 1.22.0
 */

import { NAVIGATION_OVERLAY_CONTENT_BLOCK } from '../templateParts';
import type { Block } from '../types';

export type SubmenuVisibility = 'hover' | 'click' | 'always';

export interface NavigationSubmenuContext {
    readonly showSubmenuIcon: boolean;
    readonly submenuVisibility: SubmenuVisibility;
    /** The navigation's submenu & overlay colors, when it sets them. */
    readonly overlayBackgroundColor?: string;
    readonly customOverlayBackgroundColor?: string;
    readonly overlayTextColor?: string;
    readonly customOverlayTextColor?: string;
}

/**
 * The navigation attributes that carry its submenu & overlay colors
 * ("Submenu background" / "Submenu text" in the editor). As in WordPress
 * they color every submenu container, so the navigation hands them down
 * with its toggle settings. Mirrors `NavigationOverlayColors::ATTRIBUTES`.
 */
const OVERLAY_COLOR_ATTRIBUTES = [
    'overlayBackgroundColor',
    'customOverlayBackgroundColor',
    'overlayTextColor',
    'customOverlayTextColor',
] as const;

const VISIBILITIES: readonly SubmenuVisibility[] = ['hover', 'click', 'always'];

function isVisibility(value: unknown): value is SubmenuVisibility {
    return typeof value === 'string' && (VISIBILITIES as readonly string[]).includes(value);
}

/**
 * The submenu settings a navigation hands to its submenus. A legacy
 * `openSubmenusOnClick` wins when present (`true` → `click`, otherwise
 * `hover`), then `submenuVisibility`, then `hover`, as in WordPress's
 * `block_core_navigation_submenu_get_submenu_visibility()`. The submenu &
 * overlay colors the navigation sets ride along.
 */
export function navigationSubmenuContext(attributes: Record<string, unknown>): NavigationSubmenuContext {
    const showSubmenuIcon = attributes.showSubmenuIcon;
    const openOnClick = attributes.openSubmenusOnClick;
    let submenuVisibility: SubmenuVisibility = isVisibility(attributes.submenuVisibility)
        ? attributes.submenuVisibility
        : 'hover';

    if (openOnClick !== undefined && openOnClick !== null) {
        submenuVisibility = openOnClick === true ? 'click' : 'hover';
    }

    const colors: Record<string, string> = {};

    for (const key of OVERLAY_COLOR_ATTRIBUTES) {
        const value = attributes[key];

        if (typeof value === 'string') {
            colors[key] = value;
        }
    }

    return {
        showSubmenuIcon: showSubmenuIcon === undefined || showSubmenuIcon === null || showSubmenuIcon === true,
        submenuVisibility,
        ...colors,
    };
}

/**
 * A submenu's stamped `_veNavigation`, or an empty object when it has
 * none (a submenu outside a navigation).
 */
export function stampedNavigationContext(attributes: Record<string, unknown>): Record<string, unknown> {
    const stamped = attributes._veNavigation;

    return stamped !== null && typeof stamped === 'object' && !Array.isArray(stamped)
        ? (stamped as Record<string, unknown>)
        : {};
}

export interface SubmenuToggleState {
    /** `click` renders the parent item as the toggle button. */
    readonly openOnClick: boolean;
    /** Hover submenus print a chevron toggle after the link. */
    readonly showToggle: boolean;
    /** The `<li>` mode class, or `null`. */
    readonly modeClass: string | null;
}

/**
 * How a submenu renders from its stamped `_veNavigation`. Without one (a
 * submenu outside a navigation) it renders the link alone, as in
 * WordPress. Mirrors `navigation-submenu.blade.php`.
 */
export function submenuToggleState(attributes: Record<string, unknown>): SubmenuToggleState {
    const context = stampedNavigationContext(attributes);
    const showSubmenuIcon = context.showSubmenuIcon === true;
    const visibility = isVisibility(context.submenuVisibility) ? context.submenuVisibility : 'hover';
    const openOnClick = visibility === 'click';

    let modeClass: string | null = null;

    if (openOnClick) {
        modeClass = 'open-on-click';
    } else if (visibility === 'hover' && showSubmenuIcon) {
        modeClass = 'open-on-hover-click';
    } else if (visibility === 'always') {
        modeClass = 'open-always';
    }

    return { openOnClick, showToggle: !openOnClick && showSubmenuIcon, modeClass };
}

function attributesOf(block: Block): Record<string, unknown> {
    return block.attributes !== null && typeof block.attributes === 'object' && !Array.isArray(block.attributes)
        ? block.attributes
        : {};
}

// Returns the same array when nothing changed, so blocks outside a
// navigation keep their identity.
function stampChildren(children: Block[], context: NavigationSubmenuContext | null): Block[] {
    const stamped = children.map((child) => stampBlock(child, context));

    return stamped.every((child, index) => child === children[index]) ? children : stamped;
}

function stampBlock(block: Block, context: NavigationSubmenuContext | null): Block {
    let childContext = context;

    if (block.name === 'core/navigation') {
        childContext = navigationSubmenuContext(attributesOf(block));
    } else if (block.name === NAVIGATION_OVERLAY_CONTENT_BLOCK) {
        childContext = null;
    }

    const innerBlocks = Array.isArray(block.innerBlocks)
        ? stampChildren(block.innerBlocks, childContext)
        : block.innerBlocks;

    if (block.name === 'core/navigation-submenu' && context !== null) {
        return {
            ...block,
            attributes: { ...attributesOf(block), _veNavigation: context },
            ...(innerBlocks === undefined ? {} : { innerBlocks }),
        };
    }

    return innerBlocks === block.innerBlocks ? block : { ...block, innerBlocks };
}

export function stampNavigationContext(tree: Block[]): Block[] {
    return stampChildren(tree, null);
}
