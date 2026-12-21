/**
 * `core/navigation`, `core/navigation-link`, and `core/navigation-submenu`
 * renderers. The container block lays its inner blocks out as the menu
 * `<ul>` so menu trees authored in the site editor render server- and
 * client-side with the same structure.
 *
 * When `overlayMenu` is `mobile` (default) or `always`, the navigation
 * block renders the same responsive overlay as the Blade partial: a
 * hamburger open button plus a `wp-block-navigation__responsive-container`
 * dialog wrapping the menu (#804). When the block's `overlay` template
 * part resolves (see `inlineTemplateParts`), its blocks arrive through
 * the `overlay` slot and replace the menu inside the open drawer.
 */

import { defineComponent, h, onBeforeUnmount, ref, watch } from 'vue';
import type { VNode } from 'vue';
import { attrBoolean, attrString, classList, phpTrim } from '../../support/attributes';
import { compileBlockSupports } from '../../support/blockSupports';
import { safeCssValue } from '../../support/cssValue';
import { navigationCollapseClass } from '../../support/navigationCollapseCss';
import { presetPickClass } from '../../support/layoutBaselineCss';
import { layoutModifierClasses } from '../../support/layoutContainer';
import { navigationCurrentClasses } from '../../support/navigationCurrent';
import { stampedNavigationContext, submenuToggleState } from '../../support/navigationSubmenu';
import { safeUrl } from '../../support/urlSanitizer';
import { NAVIGATION_OVERLAY_SLOT } from '../../templateParts';
import { blockRendererProps, withStyle } from '../shared';

/** Open-button / dialog label. Mirrors the Blade partial's default. */
const OPEN_LABEL = 'Menu';
const CLOSE_LABEL = 'Close menu';

/** Elements that take focus when the overlay opens. */
const FOCUSABLE_SELECTOR = 'button,[href],[tabindex]:not([tabindex="-1"])';

/**
 * The menu `<ul>` the swap CSS hides while an overlay template part is
 * shown in the open drawer; its links are skipped by the focus wrap.
 */
const SWAPPED_MENU_SELECTOR = '.has-overlay-template > .wp-block-navigation__container';

/**
 * Reduce a color preset slug to `[a-z0-9-]` so a stored value can't mint
 * extra class tokens (e.g. `x is-menu-open`). Mirrors the Blade
 * partial's slug sanitizing, lowercasing ASCII only like `strtolower()`.
 */
function presetSlug(value: unknown): string {
    return phpTrim(attrString(value))
        .replace(/[A-Z]/g, (char) => char.toLowerCase())
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

/**
 * Focusable elements of the open dialog, in DOM order, minus the menu
 * links hidden by the overlay-template swap.
 */
function dialogFocusables(dialog: HTMLElement): HTMLElement[] {
    return Array.from(dialog.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR)).filter(
        (element) => element.closest(SWAPPED_MENU_SELECTOR) === null
    );
}

/**
 * Keep Tab / Shift+Tab inside the open dialog: wrap from the last
 * focusable element to the first (and back), and pull focus that has
 * escaped the dialog back in.
 */
function wrapDialogFocus(event: KeyboardEvent, dialog: HTMLElement): void {
    const focusables = dialogFocusables(dialog);

    if (focusables.length === 0) {
        return;
    }

    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    const active = document.activeElement;

    if (active === null || !dialog.contains(active)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
    } else if (event.shiftKey && active === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && active === last) {
        event.preventDefault();
        first.focus();
    }
}

interface OverlayColors {
    classes: string[];
    style: Record<string, string>;
}

/**
 * Resolve the submenu & overlay color attributes onto the responsive
 * container or a submenu container. A preset slug wins over the matching
 * custom hex, mirroring `NavigationOverlayColors` in the Blade renderer.
 */
function overlayColors(attributes: Record<string, unknown>): OverlayColors {
    const classes: string[] = [];
    const style: Record<string, string> = {};

    // `phpTrim` (not `.trim()`) so NBSP-padded values resolve exactly as
    // they do through PHP `trim()` in the Blade partial.
    const backgroundSlug = presetSlug(attributes.overlayBackgroundColor);
    // Custom colors land in an inline `style`; drop anything outside the
    // CSS-value whitelist so a stored value can't add declarations.
    const backgroundCustom = safeCssValue(phpTrim(attrString(attributes.customOverlayBackgroundColor))) ?? '';
    const textSlug = presetSlug(attributes.overlayTextColor);
    const textCustom = safeCssValue(phpTrim(attrString(attributes.customOverlayTextColor))) ?? '';

    if (backgroundSlug !== '') {
        classes.push(`has-${backgroundSlug}-background-color`, 'has-background');
    } else if (backgroundCustom !== '') {
        style['background-color'] = backgroundCustom;
        classes.push('has-background');
    }

    if (textSlug !== '') {
        classes.push(`has-${textSlug}-color`, 'has-text-color');

        const pickClass = presetPickClass(textSlug);

        if (pickClass !== null) {
            classes.push(pickClass);
        }
    } else if (textCustom !== '') {
        style.color = textCustom;
        classes.push('has-text-color');
    }

    return { classes, style };
}

const SVG_ATTRS = {
    xmlns: 'http://www.w3.org/2000/svg',
    viewBox: '0 0 24 24',
    width: '24',
    height: '24',
    'aria-hidden': 'true',
    focusable: 'false',
};

function hamburgerIcon(): VNode {
    return h('svg', SVG_ATTRS, [
        h('rect', { x: '4', y: '7.5', width: '16', height: '1.5' }),
        h('rect', { x: '4', y: '15', width: '16', height: '1.5' }),
    ]);
}

function closeIcon(): VNode {
    return h('svg', SVG_ATTRS, [
        h('path', { d: 'M13 11.8l6.1-6.3-1-1-6.1 6.2-6.1-6.2-1 1 6.1 6.3-6.5 6.7 1 1 6.5-6.6 6.5 6.6 1-1z' }),
    ]);
}

export const NavigationBlock = defineComponent({
    name: 'NavigationBlock',
    props: blockRendererProps,
    setup(props, { slots }) {
        const isOpen = ref(false);
        const openButton = ref<HTMLButtonElement | null>(null);
        const dialog = ref<HTMLDivElement | null>(null);

        let previousOverflow = '';

        const close = (): void => {
            isOpen.value = false;
            openButton.value?.focus();
        };

        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.key === 'Tab') {
                if (dialog.value !== null) {
                    wrapDialogFocus(event, dialog.value);
                }

                return;
            }

            if (event.key !== 'Escape') {
                return;
            }

            event.preventDefault();
            close();
        };

        // While open: lock page scroll, move focus into the dialog, keep
        // Tab inside it, and close on Escape — the same behavior as the
        // Blade partial's script. `flush: 'post'` runs after the dialog
        // is visible.
        watch(
            isOpen,
            (open) => {
                if (open) {
                    previousOverflow = document.body.style.overflow;
                    document.body.style.overflow = 'hidden';
                    dialog.value?.querySelector<HTMLElement>(FOCUSABLE_SELECTOR)?.focus();
                    document.addEventListener('keydown', onKeyDown);

                    return;
                }

                document.removeEventListener('keydown', onKeyDown);
                document.body.style.overflow = previousOverflow;
            },
            { flush: 'post' },
        );

        onBeforeUnmount(() => {
            if (isOpen.value) {
                document.removeEventListener('keydown', onKeyDown);
                document.body.style.overflow = previousOverflow;
            }
        });

        return () => {
            const orientation = attrString(props.attributes.orientation, 'horizontal');
            const itemsJustify = attrString(props.attributes.itemsJustification);
            const overlayMenu = attrString(props.attributes.overlayMenu, 'mobile');
            const ariaLabel = attrString(props.attributes.ariaLabel);
            const className = attrString(props.attributes.className);

            const wantsOverlay = overlayMenu !== 'never';
            const isAlwaysOverlay = overlayMenu === 'always';

            // F-3 — navigation is always a flex layout: the layout pair and
            // per-instance scope right after the block class, the
            // justification / wrap modifiers after `items-justified-*`, as
            // in `navigation.blade.php`.
            const layoutScope = attrString(props.attributes._veLayoutScope);
            const supports = compileBlockSupports(props.attributes);
            const classes = classList([
                'wp-block-navigation',
                'is-layout-flex',
                'wp-block-navigation-is-layout-flex',
                layoutScope !== '' ? layoutScope : null,
                orientation === 'vertical' ? 'is-vertical' : null,
                orientation === 'horizontal' ? 'is-horizontal' : null,
                itemsJustify !== '' ? `items-justified-${itemsJustify}` : null,
                ...layoutModifierClasses(props.attributes, false),
                wantsOverlay ? 'is-responsive' : null,
                navigationCollapseClass(props.attributes),
                ...supports.classNames,
                className,
            ]);

            const navProps: Record<string, unknown> = { class: classes };

            if (ariaLabel !== '') {
                navProps['aria-label'] = ariaLabel;
            }

            // #814 / #920 — the supports, Block spacing among them (the
            // stylesheet turns its custom property into the items' `gap`).
            withStyle(navProps, supports.style);

            const children: VNode[] = slots.default ? (slots.default() as VNode[]) : [];
            const menu = h('ul', { class: 'wp-block-navigation__container' }, children);

            if (!wantsOverlay) {
                return h('nav', navProps, [menu]);
            }

            const overlaySlot = slots[NAVIGATION_OVERLAY_SLOT];
            const overlayContent: VNode[] = overlaySlot ? (overlaySlot() as VNode[]) : [];
            const hasOverlayTemplate = overlayContent.length > 0;

            const openLabel = ariaLabel !== '' ? ariaLabel : OPEN_LABEL;
            const colors = overlayColors(props.attributes);

            // `always` uses upstream's `hidden-by-default` / `always-shown`
            // so the drawer stays collapsed behind the button at every
            // width.
            const containerProps: Record<string, unknown> = {
                class: classList([
                    'wp-block-navigation__responsive-container',
                    isAlwaysOverlay ? 'is-always-overlay' : null,
                    isAlwaysOverlay ? 'hidden-by-default' : null,
                    isOpen.value ? 'is-menu-open' : null,
                    ...colors.classes,
                ]),
            };

            if (Object.keys(colors.style).length > 0) {
                containerProps.style = colors.style;
            }

            // The container stays in the accessibility tree (it is the
            // inline desktop menu above the breakpoint); dialog semantics
            // apply only while the drawer is open. No `aria-controls` on
            // the open button: the `^3.3` peer range has no `useId` for
            // an SSR-stable id.
            const dialogProps: Record<string, string> = isOpen.value
                ? { role: 'dialog', 'aria-modal': 'true', 'aria-label': openLabel }
                : {};

            const contentChildren: VNode[] = [menu];

            if (hasOverlayTemplate) {
                contentChildren.push(
                    h('div', { class: 'wp-block-navigation__overlay-content' }, overlayContent)
                );
            }

            return h('nav', navProps, [
                h(
                    'button',
                    {
                        type: 'button',
                        'aria-haspopup': 'dialog',
                        'aria-label': openLabel,
                        'aria-expanded': isOpen.value ? 'true' : 'false',
                        class: classList([
                            'wp-block-navigation__responsive-container-open',
                            isAlwaysOverlay ? 'always-shown' : null,
                        ]),
                        ref: openButton,
                        onClick: () => {
                            isOpen.value = true;
                        },
                    },
                    [hamburgerIcon()]
                ),
                h('div', containerProps, [
                    h(
                        'div',
                        {
                            class: 'wp-block-navigation__responsive-close',
                            tabindex: '-1',
                            onClick: (event: MouseEvent) => {
                                if (event.target === event.currentTarget) {
                                    close();
                                }
                            },
                        },
                        [
                            h(
                                'div',
                                {
                                    class: 'wp-block-navigation__responsive-dialog',
                                    ...dialogProps,
                                    ref: dialog,
                                    // A followed link (same-page anchor,
                                    // client-side route) closes the drawer;
                                    // the navigation itself is left alone
                                    // and focus isn't moved.
                                    onClick: (event: MouseEvent) => {
                                        if (
                                            isOpen.value &&
                                            event.target instanceof Element &&
                                            event.target.closest('a[href]') !== null
                                        ) {
                                            isOpen.value = false;
                                        }
                                    },
                                },
                                [
                                    h(
                                        'button',
                                        {
                                            type: 'button',
                                            'aria-label': CLOSE_LABEL,
                                            class: 'wp-block-navigation__responsive-container-close',
                                            onClick: close,
                                        },
                                        [closeIcon()]
                                    ),
                                    h(
                                        'div',
                                        {
                                            class: classList([
                                                'wp-block-navigation__responsive-container-content',
                                                hasOverlayTemplate ? 'has-overlay-template' : null,
                                            ]),
                                        },
                                        contentChildren
                                    ),
                                ]
                            ),
                        ]
                    ),
                ]),
            ]);
        };
    },
});

/**
 * The resolved SVG a navigation link or submenu prints before its label
 * (#1229), or `''` when it has none. The server resolves the item's
 * `icon` reference through the icon registry and stamps the markup on
 * `_resolvedIconSvg` (`NavigationIconResolver::stampTree()`); only a value
 * that is an `<svg>` element is used. Mirrors the Blade renderer's
 * `NavigationItemIcon::svg()`.
 */
function navigationItemIconSvg(attributes: Record<string, unknown>): string {
    const svg = phpTrim(attrString(attributes._resolvedIconSvg));

    return /^<svg[\x09-\x0D\x20/>]/i.test(svg) ? svg : '';
}

/** The icon span, or `null` when the item has no icon. */
function navigationItemIcon(attributes: Record<string, unknown>): VNode | null {
    const svg = navigationItemIconSvg(attributes);

    return svg === '' ? null : h('span', { class: 'wp-block-navigation-item__icon', 'aria-hidden': 'true', innerHTML: svg });
}

function buildNavLinkProps(
    url: string,
    opensInNewTab: boolean,
    rel: string,
    isCurrent: boolean
): Record<string, string> {
    const props: Record<string, string> = { class: 'wp-block-navigation-item__content' };

    if (url !== '') {
        props.href = url;
    }

    if (opensInNewTab) {
        props.target = '_blank';
        props.rel = `noopener noreferrer${rel === '' ? '' : ` ${rel}`}`.trim();
    } else if (rel !== '') {
        props.rel = rel;
    }

    // #975 — the link for the page being viewed, as Blade marks it.
    if (isCurrent) {
        props['aria-current'] = 'page';
    }

    return props;
}

export const NavigationLinkBlock = defineComponent({
    name: 'NavigationLinkBlock',
    props: blockRendererProps,
    setup(props) {
        return () => {
            const label = attrString(props.attributes.label);
            const url = safeUrl(props.attributes.url);
            const opensInNewTab = attrBoolean(props.attributes.opensInNewTab);
            const rel = attrString(props.attributes.rel);
            const title = attrString(props.attributes.title);
            const description = attrString(props.attributes.description);
            const className = attrString(props.attributes.className);

            const supports = compileBlockSupports(props.attributes);
            const classes = classList([
                'wp-block-navigation-item',
                'wp-block-navigation-link',
                ...navigationCurrentClasses(props.attributes, false),
                ...supports.classNames,
                className,
            ]);

            const linkProps = buildNavLinkProps(url, opensInNewTab, rel, props.attributes._veNavCurrent === 'current');

            if (title !== '') {
                linkProps.title = title;
            }

            const icon = navigationItemIcon(props.attributes);
            const linkChildren: VNode[] = [
                ...(icon === null ? [] : [icon]),
                h('span', { class: 'wp-block-navigation-item__label' }, label),
            ];

            if (description !== '') {
                linkChildren.push(
                    h('span', { class: 'wp-block-navigation-item__description' }, description)
                );
            }

            return h('li', withStyle({ class: classes }, supports.style), [h('a', linkProps, linkChildren)]);
        };
    },
});

/**
 * The chevron WordPress prints in a submenu toggle
 * (`block_core_shared_navigation_render_submenu_icon()`).
 */
function submenuIcon(): VNode {
    return h(
        'svg',
        {
            xmlns: 'http://www.w3.org/2000/svg',
            width: '12',
            height: '12',
            viewBox: '0 0 12 12',
            fill: 'none',
            'aria-hidden': 'true',
            focusable: 'false',
        },
        [h('path', { d: 'M1.50002 4L6.00002 8L10.5 4', 'stroke-width': '1.5' })]
    );
}

/**
 * #1228 — WordPress parity (`render_block_core_navigation_submenu()`):
 * with `click` visibility the parent item is the toggle button; otherwise
 * the link is followed by a chevron toggle when the navigation shows
 * submenu icons. The toggle flips `aria-expanded`, which the block-library
 * stylesheet reads to show the submenu. A click outside the item (a
 * sibling's toggle included) or focus leaving it closes the submenu, and
 * Escape closes it and returns focus to the toggle — the same behavior as
 * the Blade partial's script.
 */
export const NavigationSubmenuBlock = defineComponent({
    name: 'NavigationSubmenuBlock',
    props: blockRendererProps,
    setup(props, { slots }) {
        const isOpen = ref(false);
        const item = ref<HTMLLIElement | null>(null);
        const toggleButton = ref<HTMLButtonElement | null>(null);

        const onDocumentClick = (event: MouseEvent): void => {
            if (item.value !== null && event.target instanceof Node && !item.value.contains(event.target)) {
                isOpen.value = false;
            }
        };

        // While open, a click anywhere outside the item closes it.
        watch(isOpen, (open) => {
            if (open) {
                document.addEventListener('click', onDocumentClick);
            } else {
                document.removeEventListener('click', onDocumentClick);
            }
        });

        onBeforeUnmount(() => {
            document.removeEventListener('click', onDocumentClick);
        });

        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.key !== 'Escape' || !isOpen.value) {
                return;
            }

            // The innermost open submenu handles Escape; its parents stay open.
            event.preventDefault();
            event.stopPropagation();
            isOpen.value = false;
            toggleButton.value?.focus();
        };

        const onFocusOut = (event: FocusEvent): void => {
            const next = event.relatedTarget;

            if (isOpen.value && next instanceof Node && item.value !== null && !item.value.contains(next)) {
                isOpen.value = false;
            }
        };

        return () => {
            const label = attrString(props.attributes.label);
            const url = safeUrl(props.attributes.url);
            const opensInNewTab = attrBoolean(props.attributes.opensInNewTab);
            const rel = attrString(props.attributes.rel);
            const className = attrString(props.attributes.className);
            const toggle = submenuToggleState(props.attributes);
            const hasItems = Array.isArray(props.innerBlocks) && props.innerBlocks.length > 0;

            const supports = compileBlockSupports(props.attributes);
            const classes = classList([
                'wp-block-navigation-item',
                'wp-block-navigation-submenu',
                'has-child',
                toggle.modeClass,
                ...navigationCurrentClasses(props.attributes, true),
                ...supports.classNames,
                className,
            ]);

            const toggleProps = {
                'aria-label': `${label} submenu`,
                'aria-expanded': isOpen.value ? 'true' : 'false',
                ref: toggleButton,
                onClick: () => {
                    isOpen.value = !isOpen.value;
                },
            };

            const itemChildren: VNode[] = [];
            const icon = navigationItemIcon(props.attributes);

            if (toggle.openOnClick) {
                itemChildren.push(
                    h(
                        'button',
                        { ...toggleProps, class: 'wp-block-navigation-item__content wp-block-navigation-submenu__toggle' },
                        [...(icon === null ? [] : [icon]), h('span', { class: 'wp-block-navigation-item__label' }, label)]
                    )
                );

                if (hasItems) {
                    itemChildren.push(h('span', { class: 'wp-block-navigation__submenu-icon' }, [submenuIcon()]));
                }
            } else {
                const linkProps = buildNavLinkProps(url, opensInNewTab, rel, props.attributes._veNavCurrent === 'current');

                itemChildren.push(h('a', linkProps, [...(icon === null ? [] : [icon]), h('span', { class: 'wp-block-navigation-item__label' }, label)]));

                if (toggle.showToggle && hasItems) {
                    itemChildren.push(
                        h(
                            'button',
                            { ...toggleProps, class: 'wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle' },
                            [submenuIcon()]
                        )
                    );
                }
            }

            const children: VNode[] = slots.default ? (slots.default() as VNode[]) : [];

            // WordPress parity: the navigation's submenu & overlay colors
            // color the submenu container, nested ones included, as in the
            // Blade partial.
            const submenuColors = overlayColors(stampedNavigationContext(props.attributes));

            itemChildren.push(
                h(
                    'ul',
                    withStyle(
                        { class: classList(['wp-block-navigation__submenu-container', ...submenuColors.classes]) },
                        submenuColors.style
                    ),
                    children
                )
            );

            return h(
                'li',
                withStyle({ class: classes, ref: item, onKeydown: onKeyDown, onFocusout: onFocusOut }, supports.style),
                itemChildren
            );
        };
    },
});
