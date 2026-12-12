/**
 * Navigation item icon — attribute + shared helpers (#1229).
 *
 * Adds an optional `icon` attribute to upstream `core/navigation-link`
 * and `core/navigation-submenu`, shaped like the Icon block's `iconRef`
 * (`{ set, name }`). The renderers print it before the item's label as
 *
 *     <span class="wp-block-navigation-item__icon" aria-hidden="true"><svg…/></span>
 *
 * resolving the SVG through the icon registry on the server
 * (`NavigationIconResolver`). Menu items keep it in `block_attributes`,
 * like any other attribute without a column. The inspector control and
 * the canvas preview live in `with-navigation-item-icon.tsx`.
 *
 * @package @artisanpack-ui/visual-editor
 * @since 1.22.0
 */

import { addFilter, hasFilter } from '@wordpress/hooks';

import type { IconRef } from '../blocks/icon/types';

/**
 * Blocks that take an icon.
 *
 * @since 1.22.0
 */
export const NAVIGATION_ICON_BLOCKS: readonly string[] = ['core/navigation-link', 'core/navigation-submenu'];

/** Class of the span the icon renders in. */
export const NAVIGATION_ICON_CLASS = 'wp-block-navigation-item__icon';

const ATTRIBUTE_FILTER = 'artisanpack-ui/visual-editor/navigation-item-icon-attribute';

/**
 * Pure `blocks.registerBlockType` transform: add the `icon` object
 * attribute to the navigation link and submenu. No default, so an
 * untouched item serializes exactly as before. Exported for testing.
 *
 * @since 1.22.0
 *
 * @param settings Block settings being registered.
 * @param name     Fully-qualified block name.
 * @return Settings with the attribute added for the navigation items.
 */
export function addNavigationItemIconAttribute(
    settings: Record<string, unknown>,
    name: string,
): Record<string, unknown> {
    if (!NAVIGATION_ICON_BLOCKS.includes(name)) {
        return settings;
    }

    const attributes = (settings.attributes as Record<string, unknown> | undefined) ?? {};

    if ('icon' in attributes) {
        return settings;
    }

    return {
        ...settings,
        attributes: { ...attributes, icon: { type: 'object' } },
    };
}

/**
 * Install the attribute filter. Must run before the navigation items
 * register; idempotent (guards on the hooks registry).
 *
 * @since 1.22.0
 */
export function registerNavigationItemIconAttribute(): void {
    if (hasFilter('blocks.registerBlockType', ATTRIBUTE_FILTER)) {
        return;
    }

    addFilter('blocks.registerBlockType', ATTRIBUTE_FILTER, addNavigationItemIconAttribute);
}

/**
 * The item's icon reference, or `null` when the attribute is missing or
 * isn't a valid `{ set, name }`. Uses the character classes the server
 * resolver accepts (`NavigationIconResolver::normalizeIconRef()`).
 *
 * @since 1.22.0
 */
export function navigationItemIconRef(value: unknown): IconRef | null {
    if (value === null || typeof value !== 'object') {
        return null;
    }

    const record = value as Record<string, unknown>;
    const set = typeof record.set === 'string' ? record.set.trim() : '';
    const name = typeof record.name === 'string' ? record.name.trim() : '';

    if (!/^[a-z0-9][a-z0-9_-]*$/i.test(set)) {
        return null;
    }

    if (!/^[a-z0-9][a-z0-9_.-]*$/i.test(name) || name.includes('..')) {
        return null;
    }

    return { set, name };
}

/**
 * Size a registered-set SVG to fill its wrapper, as the server does
 * (`IconSvgResolver::fillWrapper()`): drop the root `<svg>`'s own
 * `width` / `height` and prepend `width="100%" height="100%"`.
 *
 * @since 1.22.0
 */
export function fillSvgToWrapper(svg: string): string {
    return svg.replace(/<svg\b([^>]*)>/i, (_match, attrs: string) => {
        const rest = attrs.replace(/\s+(width|height)\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '');

        return `<svg width="100%" height="100%"${rest}>`;
    });
}
