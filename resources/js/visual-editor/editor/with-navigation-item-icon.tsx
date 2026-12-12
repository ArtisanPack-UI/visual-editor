/**
 * Navigation item icon — inspector control + canvas preview (#1229).
 *
 * An `editor.BlockEdit` filter on upstream `core/navigation-link` and
 * `core/navigation-submenu`:
 *
 * - adds an "Icon" panel to the inspector with the Icon block's picker
 *   (choose / change) and a Remove button;
 * - mirrors the front-end markup in the canvas: upstream's edit owns the
 *   item's `.wp-block-navigation-item__content`, so the icon span is
 *   placed into it as its first child, before the label, and kept there
 *   while upstream re-renders. The SVG comes from the same shared,
 *   memoized `icons/svg` lookup the Icon block's canvas uses.
 *
 * Idempotent across the post-editor and site-editor bootstrap paths via
 * a page-global sentinel. The attribute itself is registered by
 * `navigation-item-icon.ts`.
 *
 * @package @artisanpack-ui/visual-editor
 * @since 1.22.0
 */

import { InspectorControls } from '@wordpress/block-editor';
import { Button, PanelBody } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import { useEffect, useState, type ComponentType } from 'react';

import { fetchIconSvg } from '../blocks/icon/fetch-svg';
import IconPicker from '../blocks/icon/icon-picker';
import type { IconRef } from '../blocks/icon/types';
import { findBlockDocument } from '../support/canvas-scoped-styles';
import { TEXT_DOMAIN } from '../vendor/i18n';
import {
    NAVIGATION_ICON_BLOCKS,
    NAVIGATION_ICON_CLASS,
    fillSvgToWrapper,
    navigationItemIconRef,
} from './navigation-item-icon';

const PANEL_NAMESPACE = 'artisanpack-ui/visual-editor/navigation-item-icon-control';

/** Marks the span this module placed in the canvas. */
const PREVIEW_MARKER = 'data-ap-navigation-icon';

const REGISTERED_KEY = Symbol.for('artisanpack-ui.visual-editor.navigation-item-icon.registered');

interface GlobalSentinelHost {
    [REGISTERED_KEY]?: boolean;
}

interface BlockEditProps {
    name: string;
    clientId: string;
    attributes: Record<string, unknown>;
    setAttributes: (updates: Record<string, unknown>) => void;
    [key: string]: unknown;
}

/**
 * The SVG for an icon reference, sized like the front end's, or `''`
 * while it loads / when it doesn't resolve.
 */
function useNavigationIconSvg(ref: IconRef | null): string {
    const [svg, setSvg] = useState('');
    const key = ref === null ? '' : `${ref.set}:${ref.name}`;

    useEffect(() => {
        if (ref === null) {
            setSvg('');

            return undefined;
        }

        let cancelled = false;

        fetchIconSvg(ref.set, ref.name).then((markup) => {
            if (!cancelled) {
                setSvg(markup === '' ? '' : fillSvgToWrapper(markup.trim()));
            }
        });

        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);

    return svg;
}

/**
 * Put the icon span first in the block's own item content, or remove it
 * when there's no SVG. Only touches the DOM when it differs, so it is
 * safe to call from a mutation observer.
 *
 * @since 1.22.0
 *
 * @param block The block's wrapper element in the canvas.
 * @param svg   The icon's SVG markup, or `''` for none.
 */
export function syncNavigationIconPreview(block: Element, svg: string): void {
    const content = block.querySelector(':scope > .wp-block-navigation-item__content');
    const existing = block.querySelector(`:scope > .wp-block-navigation-item__content > [${PREVIEW_MARKER}]`);

    if (svg === '' || content === null) {
        existing?.remove();

        return;
    }

    let span = existing;

    if (span === null || span.parentElement !== content) {
        existing?.remove();
        span = block.ownerDocument.createElement('span');
        span.className = NAVIGATION_ICON_CLASS;
        span.setAttribute('aria-hidden', 'true');
        span.setAttribute(PREVIEW_MARKER, '');
    }

    if (span.innerHTML !== svg) {
        span.innerHTML = svg;
    }

    if (content.firstChild !== span) {
        content.insertBefore(span, content.firstChild);
    }
}

/**
 * Keep the canvas preview in place for one block while it's mounted.
 */
function useNavigationIconPreview(clientId: string, svg: string): void {
    useEffect(() => {
        if (typeof document === 'undefined' || clientId === '') {
            return undefined;
        }

        const doc = findBlockDocument(clientId);
        const block =
            doc.getElementById(`block-${clientId}`) ??
            doc.querySelector(`[data-block="${clientId.replace(/["\\]/g, '\\$&')}"]`);

        if (block === null) {
            return undefined;
        }

        syncNavigationIconPreview(block, svg);

        if (svg === '') {
            return undefined;
        }

        // Upstream's edit re-renders the content (label edits, the link
        // popover, the placeholder swap); put the icon back if a render
        // drops or moves it.
        const view = doc.defaultView ?? window;
        const observer = new view.MutationObserver(() => syncNavigationIconPreview(block, svg));

        observer.observe(block, { childList: true, subtree: true });

        return () => {
            observer.disconnect();
            syncNavigationIconPreview(block, '');
        };
    }, [clientId, svg]);
}

/**
 * The "Icon" inspector panel.
 */
function NavigationIconPanel({
    iconRef,
    svg,
    onChange,
}: {
    iconRef: IconRef | null;
    svg: string;
    onChange: (next: IconRef | undefined) => void;
}): JSX.Element {
    const [isPickerOpen, setPickerOpen] = useState(false);

    return (
        <PanelBody title={__('Icon', TEXT_DOMAIN)} initialOpen={iconRef !== null}>
            {iconRef !== null ? (
                <p style={{ display: 'flex', alignItems: 'center', gap: '8px', marginTop: 0 }}>
                    {svg !== '' ? (
                        <span
                            aria-hidden="true"
                            style={{ display: 'inline-flex', width: '24px', height: '24px' }}
                            dangerouslySetInnerHTML={{ __html: svg }}
                        />
                    ) : null}
                    <code>
                        {iconRef.set}:{iconRef.name}
                    </code>
                </p>
            ) : (
                <p style={{ marginTop: 0 }}>{__('Show an icon before the label.', TEXT_DOMAIN)}</p>
            )}
            <div style={{ display: 'flex', gap: '8px', flexWrap: 'wrap' }}>
                <Button variant="secondary" onClick={() => setPickerOpen(true)}>
                    {iconRef !== null ? __('Change icon…', TEXT_DOMAIN) : __('Choose icon…', TEXT_DOMAIN)}
                </Button>
                {iconRef !== null ? (
                    <Button variant="tertiary" isDestructive onClick={() => onChange(undefined)}>
                        {__('Remove icon', TEXT_DOMAIN)}
                    </Button>
                ) : null}
            </div>
            {isPickerOpen ? (
                <IconPicker
                    onSelect={(picked) => {
                        onChange({ set: picked.set, name: picked.name });
                        setPickerOpen(false);
                    }}
                    onClose={() => setPickerOpen(false)}
                />
            ) : null}
        </PanelBody>
    );
}

export const withNavigationItemIcon = createHigherOrderComponent(
    (BlockEdit: ComponentType<BlockEditProps>) => {
        function NavigationItemIconBlockEdit(props: BlockEditProps): JSX.Element {
            if (!NAVIGATION_ICON_BLOCKS.includes(props.name)) {
                return <BlockEdit {...props} />;
            }

            return <NavigationItemIconEdit {...props} BlockEdit={BlockEdit} />;
        }

        NavigationItemIconBlockEdit.displayName = 'NavigationItemIconBlockEdit';

        return NavigationItemIconBlockEdit;
    },
    'withNavigationItemIcon'
);

/**
 * The wrapped edit for a navigation item: hooks live here so blocks the
 * filter passes through don't run them.
 */
function NavigationItemIconEdit({
    BlockEdit,
    ...props
}: BlockEditProps & { BlockEdit: ComponentType<BlockEditProps> }): JSX.Element {
    const iconRef = navigationItemIconRef(props.attributes?.icon);
    const svg = useNavigationIconSvg(iconRef);

    useNavigationIconPreview(props.clientId ?? '', svg);

    return (
        <>
            <BlockEdit {...props} />
            <InspectorControls>
                <NavigationIconPanel
                    iconRef={iconRef}
                    svg={svg}
                    onChange={(next) => props.setAttributes({ icon: next })}
                />
            </InspectorControls>
        </>
    );
}

/**
 * Install the inspector control and canvas preview. Idempotent.
 *
 * @since 1.22.0
 */
export function registerNavigationItemIcon(): void {
    const host = globalThis as unknown as GlobalSentinelHost;

    if (host[REGISTERED_KEY] === true) {
        return;
    }

    addFilter('editor.BlockEdit', PANEL_NAMESPACE, withNavigationItemIcon);
    host[REGISTERED_KEY] = true;
}
