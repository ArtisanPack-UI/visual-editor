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

import { useEffect, useId, useRef, useState } from 'react';
import type { CSSProperties, FocusEvent as ReactFocusEvent, KeyboardEvent as ReactKeyboardEvent, MouseEvent } from 'react';

import { attrBoolean, attrString, classList, phpTrim } from '../../support/attributes';
import { compileBlockSupports } from '../../support/blockSupports';
import { styleProp } from '../../support/styleProp';
import { safeCssValue } from '../../support/cssValue';
import { navigationCollapseClass } from '../../support/navigationCollapseCss';
import { presetPickClass } from '../../support/layoutBaselineCss';
import { layoutModifierClasses } from '../../support/layoutContainer';
import { navigationCurrentClasses } from '../../support/navigationCurrent';
import { stampedNavigationContext, submenuToggleState } from '../../support/navigationSubmenu';
import { safeUrl } from '../../support/urlSanitizer';
import { NAVIGATION_OVERLAY_SLOT } from '../../templateParts';
import type { BlockRendererProps } from '../../types';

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
    style: CSSProperties;
}

/**
 * Resolve the submenu & overlay color attributes onto the responsive
 * container or a submenu container. A preset slug wins over the matching
 * custom hex, mirroring `NavigationOverlayColors` in the Blade renderer.
 */
function overlayColors(attributes: Record<string, unknown>): OverlayColors {
    const classes: string[] = [];
    const style: CSSProperties = {};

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
        style.backgroundColor = backgroundCustom;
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

function HamburgerIcon(): JSX.Element {
    return (
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
            <rect x="4" y="7.5" width="16" height="1.5" />
            <rect x="4" y="15" width="16" height="1.5" />
        </svg>
    );
}

function CloseIcon(): JSX.Element {
    return (
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
            <path d="M13 11.8l6.1-6.3-1-1-6.1 6.2-6.1-6.2-1 1 6.1 6.3-6.5 6.7 1 1 6.5-6.6 6.5 6.6 1-1z" />
        </svg>
    );
}

export function NavigationBlock({ attributes, children, slots }: BlockRendererProps): JSX.Element {
    const orientation = attrString(attributes.orientation, 'horizontal');
    const itemsJustify = attrString(attributes.itemsJustification);
    const overlayMenu = attrString(attributes.overlayMenu, 'mobile');
    const ariaLabel = attrString(attributes.ariaLabel);
    const className = attrString(attributes.className);

    const wantsOverlay = overlayMenu !== 'never';
    const isAlwaysOverlay = overlayMenu === 'always';
    const overlayContent = slots?.[NAVIGATION_OVERLAY_SLOT];
    const hasOverlayTemplate = overlayContent !== undefined && overlayContent !== null;

    const [isOpen, setIsOpen] = useState(false);
    // SSR-safe id tying the open button's `aria-controls` to the drawer.
    const containerId = useId();
    const openButtonRef = useRef<HTMLButtonElement>(null);
    const dialogRef = useRef<HTMLDivElement>(null);

    const close = (): void => {
        setIsOpen(false);
        openButtonRef.current?.focus();
    };

    // While open: lock page scroll, move focus into the dialog, keep Tab
    // inside it, and close on Escape — the same behavior as the Blade
    // partial's script.
    useEffect(() => {
        if (!isOpen) {
            return undefined;
        }

        const previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        dialogRef.current?.querySelector<HTMLElement>(FOCUSABLE_SELECTOR)?.focus();

        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.key === 'Tab') {
                if (dialogRef.current !== null) {
                    wrapDialogFocus(event, dialogRef.current);
                }

                return;
            }

            if (event.key !== 'Escape') {
                return;
            }

            event.preventDefault();
            setIsOpen(false);
            openButtonRef.current?.focus();
        };

        document.addEventListener('keydown', onKeyDown);

        return () => {
            document.removeEventListener('keydown', onKeyDown);
            document.body.style.overflow = previousOverflow;
        };
    }, [isOpen]);

    // F-3 — navigation is always a flex layout: the layout pair and
    // per-instance scope right after the block class, the justification /
    // wrap modifiers after `items-justified-*`, as in `navigation.blade.php`.
    const layoutScope = attrString(attributes._veLayoutScope);
    const supports = compileBlockSupports(attributes);
    const classes = classList([
        'wp-block-navigation',
        'is-layout-flex',
        'wp-block-navigation-is-layout-flex',
        layoutScope !== '' ? layoutScope : null,
        orientation === 'vertical' ? 'is-vertical' : null,
        orientation === 'horizontal' ? 'is-horizontal' : null,
        itemsJustify !== '' ? `items-justified-${itemsJustify}` : null,
        ...layoutModifierClasses(attributes, false),
        wantsOverlay ? 'is-responsive' : null,
        navigationCollapseClass(attributes),
        ...supports.classNames,
        className,
    ]);

    const navProps: Record<string, unknown> = { className: classes };

    if (ariaLabel !== '') {
        navProps['aria-label'] = ariaLabel;
    }

    // #814 / #920 — the supports, Block spacing among them (the
    // stylesheet turns its custom property into the items' `gap`).
    navProps.style = styleProp(supports.style);

    const menu = <ul className="wp-block-navigation__container">{children}</ul>;

    if (!wantsOverlay) {
        return <nav {...navProps}>{menu}</nav>;
    }

    const openLabel = ariaLabel !== '' ? ariaLabel : OPEN_LABEL;
    const colors = overlayColors(attributes);

    // `always` uses upstream's `hidden-by-default` / `always-shown` so
    // the drawer stays collapsed behind the button at every width.
    const containerProps: Record<string, unknown> = {
        className: classList([
            'wp-block-navigation__responsive-container',
            isAlwaysOverlay ? 'is-always-overlay' : null,
            isAlwaysOverlay ? 'hidden-by-default' : null,
            isOpen ? 'is-menu-open' : null,
            ...colors.classes,
        ]),
        id: containerId,
    };

    if (Object.keys(colors.style).length > 0) {
        containerProps.style = colors.style;
    }

    const onBackdropClick = (event: MouseEvent<HTMLDivElement>): void => {
        if (event.target === event.currentTarget) {
            close();
        }
    };

    // A followed link (same-page anchor, client-side route) closes the
    // drawer; the navigation itself is left alone and focus isn't moved.
    const onDialogClick = (event: MouseEvent<HTMLDivElement>): void => {
        if (isOpen && event.target instanceof Element && event.target.closest('a[href]') !== null) {
            setIsOpen(false);
        }
    };

    // The container stays in the accessibility tree (it is the inline
    // desktop menu above the breakpoint); dialog semantics apply only
    // while the drawer is open.
    const dialogProps: Record<string, string> = isOpen
        ? { role: 'dialog', 'aria-modal': 'true', 'aria-label': openLabel }
        : {};

    return (
        <nav {...navProps}>
            <button
                type="button"
                aria-haspopup="dialog"
                aria-label={openLabel}
                aria-expanded={isOpen ? 'true' : 'false'}
                aria-controls={containerId}
                className={classList([
                    'wp-block-navigation__responsive-container-open',
                    isAlwaysOverlay ? 'always-shown' : null,
                ])}
                ref={openButtonRef}
                onClick={() => setIsOpen(true)}
            >
                <HamburgerIcon />
            </button>
            <div {...containerProps}>
                <div className="wp-block-navigation__responsive-close" tabIndex={-1} onClick={onBackdropClick}>
                    <div
                        className="wp-block-navigation__responsive-dialog"
                        {...dialogProps}
                        ref={dialogRef}
                        onClick={onDialogClick}
                    >
                        <button
                            type="button"
                            aria-label={CLOSE_LABEL}
                            className="wp-block-navigation__responsive-container-close"
                            onClick={close}
                        >
                            <CloseIcon />
                        </button>
                        <div
                            className={classList([
                                'wp-block-navigation__responsive-container-content',
                                hasOverlayTemplate ? 'has-overlay-template' : null,
                            ])}
                        >
                            {menu}
                            {hasOverlayTemplate ? (
                                <div className="wp-block-navigation__overlay-content">{overlayContent}</div>
                            ) : null}
                        </div>
                    </div>
                </div>
            </div>
        </nav>
    );
}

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
function NavigationItemIcon({ attributes }: { attributes: Record<string, unknown> }): JSX.Element | null {
    const svg = navigationItemIconSvg(attributes);

    if (svg === '') {
        return null;
    }

    return <span className="wp-block-navigation-item__icon" aria-hidden="true" dangerouslySetInnerHTML={{ __html: svg }} />;
}

function buildNavLinkProps(
    url: string,
    opensInNewTab: boolean,
    rel: string,
    isCurrent: boolean
): Record<string, string> {
    const props: Record<string, string> = { className: 'wp-block-navigation-item__content' };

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

export function NavigationLinkBlock({ attributes }: BlockRendererProps): JSX.Element {
    const label = attrString(attributes.label);
    const url = safeUrl(attrString(attributes.url));
    const opensInNewTab = attrBoolean(attributes.opensInNewTab);
    const rel = attrString(attributes.rel);
    const title = attrString(attributes.title);
    const description = attrString(attributes.description);
    const className = attrString(attributes.className);

    const supports = compileBlockSupports(attributes);
    const classes = classList([
        'wp-block-navigation-item',
        'wp-block-navigation-link',
        ...navigationCurrentClasses(attributes, false),
        ...supports.classNames,
        className,
    ]);

    const linkProps = buildNavLinkProps(url, opensInNewTab, rel, attributes._veNavCurrent === 'current');

    if (title !== '') {
        linkProps.title = title;
    }

    return (
        <li className={classes} style={styleProp(supports.style)}>
            <a {...linkProps}>
                <NavigationItemIcon attributes={attributes} />
                <span className="wp-block-navigation-item__label">{label}</span>
                {description !== '' ? (
                    <span className="wp-block-navigation-item__description">{description}</span>
                ) : null}
            </a>
        </li>
    );
}

/**
 * The chevron WordPress prints in a submenu toggle
 * (`block_core_shared_navigation_render_submenu_icon()`).
 */
function SubmenuIcon(): JSX.Element {
    return (
        <svg
            xmlns="http://www.w3.org/2000/svg"
            width="12"
            height="12"
            viewBox="0 0 12 12"
            fill="none"
            aria-hidden="true"
            focusable="false"
        >
            <path d="M1.50002 4L6.00002 8L10.5 4" strokeWidth="1.5" />
        </svg>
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
export function NavigationSubmenuBlock({ attributes, innerBlocks, children }: BlockRendererProps): JSX.Element {
    const label = attrString(attributes.label);
    const url = safeUrl(attrString(attributes.url));
    const opensInNewTab = attrBoolean(attributes.opensInNewTab);
    const rel = attrString(attributes.rel);
    const className = attrString(attributes.className);
    const toggle = submenuToggleState(attributes);
    const hasItems = Array.isArray(innerBlocks) && innerBlocks.length > 0;
    // WordPress parity: the navigation's submenu & overlay colors color
    // the submenu container, nested ones included, as in the Blade partial.
    const submenuColors = overlayColors(stampedNavigationContext(attributes));

    const [isOpen, setIsOpen] = useState(false);
    const itemRef = useRef<HTMLLIElement>(null);
    const toggleRef = useRef<HTMLButtonElement>(null);

    // While open, a click anywhere outside the item closes it.
    useEffect(() => {
        if (!isOpen) {
            return undefined;
        }

        const onDocumentClick = (event: globalThis.MouseEvent): void => {
            if (itemRef.current !== null && event.target instanceof Node && !itemRef.current.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener('click', onDocumentClick);

        return () => document.removeEventListener('click', onDocumentClick);
    }, [isOpen]);

    const onKeyDown = (event: ReactKeyboardEvent<HTMLLIElement>): void => {
        if (event.key !== 'Escape' || !isOpen) {
            return;
        }

        // The innermost open submenu handles Escape; its parents stay open.
        event.preventDefault();
        event.stopPropagation();
        setIsOpen(false);
        toggleRef.current?.focus();
    };

    const onBlur = (event: ReactFocusEvent<HTMLLIElement>): void => {
        const next = event.relatedTarget;

        if (isOpen && next instanceof Node && itemRef.current !== null && !itemRef.current.contains(next)) {
            setIsOpen(false);
        }
    };

    const supports = compileBlockSupports(attributes);
    const classes = classList([
        'wp-block-navigation-item',
        'wp-block-navigation-submenu',
        'has-child',
        toggle.modeClass,
        ...navigationCurrentClasses(attributes, true),
        ...supports.classNames,
        className,
    ]);

    const toggleLabel = `${label} submenu`;
    const toggleProps = {
        'aria-label': toggleLabel,
        'aria-expanded': isOpen ? ('true' as const) : ('false' as const),
        ref: toggleRef,
        onClick: () => setIsOpen((open) => !open),
    };

    let parentItem: JSX.Element;

    if (toggle.openOnClick) {
        parentItem = (
            <>
                <button {...toggleProps} className="wp-block-navigation-item__content wp-block-navigation-submenu__toggle">
                    <NavigationItemIcon attributes={attributes} />
                    <span className="wp-block-navigation-item__label">{label}</span>
                </button>
                {hasItems ? (
                    <span className="wp-block-navigation__submenu-icon">
                        <SubmenuIcon />
                    </span>
                ) : null}
            </>
        );
    } else {
        const linkProps = buildNavLinkProps(url, opensInNewTab, rel, attributes._veNavCurrent === 'current');

        parentItem = (
            <>
                <a {...linkProps}>
                    <NavigationItemIcon attributes={attributes} />
                    <span className="wp-block-navigation-item__label">{label}</span>
                </a>
                {toggle.showToggle && hasItems ? (
                    <button {...toggleProps} className="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle">
                        <SubmenuIcon />
                    </button>
                ) : null}
            </>
        );
    }

    return (
        <li className={classes} style={styleProp(supports.style)} ref={itemRef} onKeyDown={onKeyDown} onBlur={onBlur}>
            {parentItem}
            <ul
                className={classList(['wp-block-navigation__submenu-container', ...submenuColors.classes])}
                style={Object.keys(submenuColors.style).length > 0 ? submenuColors.style : undefined}
            >
                {children}
            </ul>
        </li>
    );
}
