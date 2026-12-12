/**
 * Public React component for rendering a saved block tree.
 *
 * Walks a `{ clientId, name, attributes, innerBlocks }` block tree the visual
 * editor persists and renders it to React elements. Each block name is looked
 * up in the shared block registry; anything unregistered falls through to the
 * {@link DynamicBlock} component, which fetches the server-rendered HTML from
 * the visual-editor preview endpoint.
 *
 * `tree` accepts the array form the editor persists, a JSON-encoded string of
 * that shape, or `null`/`undefined` for an empty render.
 *
 * Optionally accepts a `templateParts` map. When provided, every
 * `core/template-part` block in the tree is replaced (pre-walk) with
 * its referenced part's blocks via {@link inlineTemplateParts}. The
 * registered `core/template-part` renderer wraps the resolved blocks in
 * a semantic element so the surrounding layout still gets the part's
 * regions.
 */

import { Fragment, useMemo } from 'react';
import type { ReactElement, ReactNode } from 'react';
import { DynamicBlock } from './DynamicBlock';
import { GlobalStyles } from './GlobalStyles';
import { UnknownBlock } from './blocks/unknownBlock';
import {
    buildArbitraryStyles,
    serializeFlex,
    keywordOverrideRules,
    type ArbitraryRule,
} from './support/flex-serializer';
import { stampColumnWidthScopes } from './support/columnWidth';
import {
    NAVIGATION_OVERLAY_CSS,
    treeHasNavigationOverlay,
} from './support/navigationOverlayCss';
import { treeNavigationCollapseCss } from './support/navigationCollapseCss';
import { stampDuotoneScopes } from './support/duotone';
import { stampLightboxDefault } from './support/lightbox';
import type { DuotonePresets } from './support/duotone';
import { stampEffectsScopes } from './support/effects';
import { stampHeadingAnchors } from './support/headingAnchors';
import { stampLayoutScopes } from './support/layoutContainer';
import { stampNavigationCurrent } from './support/navigationCurrent';
import { stampPhotoGridScopes } from './support/photoGrid';
import { stampResponsiveScopes } from './support/responsive';
import { stampNavigationContext } from './support/navigationSubmenu';
import { stampSocialLinksContext } from './support/socialLinks';
import { stampTabIds } from './support/tabIds';
import {
    DEFAULT_MAX_PATTERN_DEPTH,
    inlinePatterns,
} from './patterns';
import type { PatternRecord } from './patterns';
import { inlineQueries } from './queries';
import type { ResolvedQuery } from './queries';
import { getBlockRenderer } from './registry';
import { attrString, classList } from './support/attributes';
import { inlineSiteMeta } from './siteMeta';
import type { SiteMeta } from './siteMeta';
import {
    DEFAULT_MAX_TEMPLATE_PART_DEPTH,
    inlineNavigationOverlays,
    inlineTemplateParts,
    isNavigationOverlayContent,
    NAVIGATION_OVERLAY_CONTENT_BLOCK,
    stripStoredNavigationOverlayContent,
} from './templateParts';
import type { TemplatePartRecord } from './templateParts';
import { LIST_ITEM_BLOCKS, filterVisibleBlocks, stampVisibilityScopes } from './visibility';
import type { Block } from './types';

const DEFAULT_ENDPOINT = '/visual-editor/api/blocks/preview';

export interface BlockTreeProps {
    tree: Block[] | string | null | undefined;
    dynamicBlockEndpoint?: string;
    fetchOptions?: RequestInit;
    templateParts?: TemplatePartRecord[];
    /**
     * Synced-pattern records keyed by id. When supplied, every
     * `core/block` reference in the tree is replaced (pre-walk) with its
     * referenced pattern's blocks via {@link inlinePatterns}.
     */
    patterns?: PatternRecord[];
    defaultTheme?: string;
    maxTemplatePartDepth?: number;
    maxPatternDepth?: number;
    /**
     * Compiled global-styles CSS — same string the PHP
     * `GlobalStylesCssProvider` emits on Blade pages. When supplied,
     * `BlockTree` injects it as a `<style>` tag inside the rendered
     * fragment so the React-rendered page matches the canvas.
     */
    globalStylesCss?: string | null;
    /**
     * Site-meta envelope used to resolve `core/site-title`,
     * `core/site-tagline`, and `core/site-logo` blocks. Typically
     * fetched server-side from cms-framework's
     * `/api/v1/settings/site` endpoint and injected into the page
     * payload. When omitted, falls back to the global default
     * registered via `setDefaultSiteMeta`. Existing `_resolvedSite*`
     * attributes on a block always win, so hosts can override per
     * block when needed.
     */
    siteMeta?: SiteMeta | null;
    /**
     * Pre-resolved `core/query` results keyed by `queryId`. When
     * supplied, every `core/query` block in the tree is replaced with
     * one stamped copy of its inner blocks per result via
     * {@link inlineQueries}. Hosts that pre-fetch results server-side
     * (Inertia + React) pass them here; for canvas / on-the-fly
     * fetching see `useQueryPreview`.
     */
    queryResults?: ResolvedQuery[];
    /**
     * Whether a block's Custom CSS may load resources (`url(`,
     * `image-set(`, `image(`, `src(`). Pass the host's config
     * `effects.custom_css_allow_urls` so the page matches Blade; Custom
     * CSS that loads one is dropped when `false`. Defaults to `true`.
     *
     * @since 1.15.0
     */
    customCssAllowUrls?: boolean;
    /**
     * The theme's duotone presets (`settings.color.duotone`, flat or
     * origin-keyed), so `var:preset|duotone|…` picks resolve the way the
     * Blade renderer resolves them against the active theme. Custom stop
     * lists need no presets.
     *
     * @since 1.15.0
     */
    duotonePresets?: DuotonePresets;
    /**
     * The theme's lightbox default, so images with no setting of their own
     * follow `settings.blocks.{artisanpack,core}/image.lightbox.enabled` as
     * they do on the Blade renderer.
     *
     * @since 1.20.0
     */
    lightboxDefault?: boolean;
    /**
     * URL of the page being rendered, so navigation links / submenus
     * pointing at it get `current-menu-item` + `aria-current="page"` and
     * the ones leading to it `current-menu-ancestor`, as Blade marks them
     * from the request. Pass an absolute URL (e.g. `new URL(page.url,
     * siteUrl).href` under Inertia): with a relative one only relative
     * menu links can match. Omitted, no link is marked.
     *
     * @since 1.15.2
     */
    currentUrl?: string | null;
}

export function BlockTree({
    tree,
    dynamicBlockEndpoint = DEFAULT_ENDPOINT,
    fetchOptions,
    templateParts,
    patterns,
    defaultTheme,
    maxTemplatePartDepth = DEFAULT_MAX_TEMPLATE_PART_DEPTH,
    maxPatternDepth = DEFAULT_MAX_PATTERN_DEPTH,
    globalStylesCss,
    siteMeta,
    queryResults,
    customCssAllowUrls = true,
    duotonePresets,
    lightboxDefault = false,
    currentUrl,
}: BlockTreeProps): ReactElement {
    const blocks = useMemo(() => {
        const normalized = normalizeTree(tree);

        // Run the inliner whenever templateParts is supplied at all, even
        // when it's an empty array — the host explicitly told us "no parts
        // available," so any core/template-part references in the tree
        // should be flagged unresolved instead of silently rendering an
        // empty wrapper.
        const withParts =
            templateParts === undefined
                ? normalized
                : inlineTemplateParts(normalized, {
                      parts: templateParts,
                      defaultTheme,
                      maxDepth: maxTemplatePartDepth,
                  });

        // Same opt-in semantics as templateParts: an empty `patterns`
        // array means "no synced patterns available," so any `core/block`
        // references should resolve to an unresolved marker instead of
        // falling through to the dynamic-block fallback. Pattern inlining
        // runs after template-part inlining so a part that itself
        // contains a synced-pattern reference resolves in the same pass.
        const withPatterns =
            patterns === undefined
                ? withParts
                : inlinePatterns(withParts, {
                      patterns,
                      maxDepth: maxPatternDepth,
                  });

        // Overlay-only pass (RN-9): a navigation that only appears once
        // synced patterns are expanded gets its `overlay` part resolved
        // here. Navigations already resolved above are skipped. It runs
        // before query inlining so a navigation inside a query loop's
        // template is resolved once and then stamped per result.
        const withOverlays =
            templateParts === undefined || patterns === undefined
                ? withPatterns
                : inlineNavigationOverlays(withPatterns, {
                      parts: templateParts,
                      defaultTheme,
                      maxDepth: maxTemplatePartDepth,
                  });

        const withSiteMeta = inlineSiteMeta(withOverlays, siteMeta);

        // Query inlining runs after the other inliners so a `core/query`
        // block reachable only through a resolved template part / pattern
        // still gets its loop expanded.
        const withQueries =
            queryResults === undefined
                ? withSiteMeta
                : inlineQueries(withSiteMeta, { queries: queryResults });

        // Heading anchors (#888) — stamp a unique auto-generated `anchor`
        // on every heading that lacks one, after every inliner so injected
        // headings take part, the way Blade's `TocResolver` pass does.
        // Current page (#975) — mark navigation links against the
        // host-supplied URL, after every inliner so links from template
        // parts and patterns take part.
        // Social Icons (#1023) — hand each parent's settings to its icons.
        // Navigation submenus (#1228) — hand each navigation's submenu
        // settings to the submenus below it.
        // Tab ids (#1057) — unique across the tree, after every inliner so
        // sections from template parts, patterns and query rows take part.
        return stampTabIds(
            stampNavigationContext(
                stampSocialLinksContext(stampNavigationCurrent(stampHeadingAnchors(withQueries), currentUrl))
            )
        );
    }, [
        tree,
        templateParts,
        patterns,
        defaultTheme,
        maxTemplatePartDepth,
        maxPatternDepth,
        siteMeta,
        queryResults,
        currentUrl,
    ]);

    const flexArbitraryCss = useMemo(
        () => buildArbitraryStyles(collectFlexArbitraryRules(blocks)),
        [blocks]
    );

    // Block Visibility (#491 · #492 · #493) — server-side
    // `TreePruner` has already dropped `hidden()` blocks from the
    // payload; here we filter defensively (host-assembled trees) and
    // stamp `_veVisScope` classes + emit the accumulated `@media`
    // rules so screen-size rules take effect at the same breakpoints
    // as the Blade renderer.
    const { tree: visibleBlocks, css: visibilityCss } = useMemo(() => {
        return stampVisibilityScopes(filterVisibleBlocks(blocks));
    }, [blocks]);

    // Column responsive width (#712 · #487) — stamp the `ve-w-<hash>`
    // scope class onto every `core/column` with an explicit or
    // per-breakpoint width and emit the matching `flex-basis`/`flex-grow`
    // `!important` rules, so a column beats WP core's mobile stacking rule
    // the same way it does through the Blade renderer.
    const { tree: columnWidthTree, css: columnWidthCss } = useMemo(() => {
        return stampColumnWidthScopes(visibleBlocks);
    }, [visibleBlocks]);

    // Photo Grid wrapper (#714 · #594) — stamp the `has-photo-grid` +
    // hashed `photo-grid-<hash>` scope class onto every group / columns /
    // grid block with the Photo Grid panel enabled and emit the matching
    // custom-property rule, so image-bearing descendants get the same
    // aspect-ratio / object-fit / object-position sizing the Blade renderer
    // applies.
    const { tree: photoGridTree, css: photoGridCss } = useMemo(() => {
        return stampPhotoGridScopes(columnWidthTree);
    }, [columnWidthTree]);

    // Per-instance layout (#871) — stamp the hashed `wp-container-<hash>`
    // scope onto every group / post-content block whose layout panel sets
    // content / wide size, justification, orientation, wrap or grid
    // columns, and emit the matching rules the Blade renderer pushes from
    // `LayoutSupport::containerClasses()`.
    const { tree: layoutTree, css: layoutCss } = useMemo(() => {
        return stampLayoutScopes(photoGridTree);
    }, [photoGridTree]);

    // Generic responsive overrides (#886) — append the hashed
    // `ve-r-<hash>` scope to each block's `className` and emit the
    // per-breakpoint rules Blade pushes from
    // `BlockSupports::compileResponsive()`. Runs before effects so the
    // class lands ahead of `ve-fx-<hash>`, as in Blade.
    const { tree: responsiveTree, css: responsiveCss } = useMemo(() => {
        return stampResponsiveScopes(layoutTree);
    }, [layoutTree]);

    // Block effects + Custom CSS (#881) — append the hashed `ve-fx-<hash>`
    // scope to each block's `className` and emit the rules Blade pushes
    // from `BlockSupports::compile()`.
    const { tree: effectsTree, css: effectsCss } = useMemo(() => {
        return stampEffectsScopes(responsiveTree, { allowCustomCssUrls: customCssAllowUrls });
    }, [responsiveTree, customCssAllowUrls]);

    // Duotone (#873, F-4) — stamp the `wp-duotone-*` scope on image,
    // featured image, cover, avatar, site logo and post author blocks
    // whose media renders, and print the rules plus the hidden SVG filter
    // definitions Blade drains from `DuotoneCssAccumulator`.
    const { tree: renderTree, css: duotoneCss, filters: duotoneFilters } = useMemo(() => {
        return stampDuotoneScopes(stampLightboxDefault(effectsTree, lightboxDefault), duotonePresets);
    }, [effectsTree, duotonePresets, lightboxDefault]);

    // Navigation overlay (#804) — the drawer's breakpoint + open-state
    // rules, emitted once when any navigation block has its overlay on.
    const hasNavigationOverlay = useMemo(() => treeHasNavigationOverlay(renderTree), [renderTree]);

    // Navigation collapse breakpoint (#977) — the rules for every
    // `collapseBreakpoint` a navigation in the tree uses, each once.
    const navigationCollapseCss = useMemo(() => treeNavigationCollapseCss(renderTree), [renderTree]);

    return (
        <>
            <GlobalStyles css={globalStylesCss} />
            {flexArbitraryCss !== '' && (
                <style data-ve-flex-arbitrary>{flexArbitraryCss}</style>
            )}
            {visibilityCss !== '' && (
                <style data-ve-visibility="">{visibilityCss}</style>
            )}
            {columnWidthCss !== '' && (
                // Explicit empty-string value so React's SSR serialization
                // (`data-ve-column-width=""`) matches Vue's, keeping the
                // React/Vue raw-HTML parity check byte-identical.
                <style data-ve-column-width="">{columnWidthCss}</style>
            )}
            {photoGridCss !== '' && (
                <style data-ve-photo-grid="">{photoGridCss}</style>
            )}
            {layoutCss !== '' && (
                // Raw HTML so the `>` child combinator isn't escaped to
                // `&gt;` inside the style element. The rule values are
                // whitelisted by `layoutContainer()` and carry no `<`.
                <style data-ve-layout="" dangerouslySetInnerHTML={{ __html: layoutCss }} />
            )}
            {responsiveCss !== '' && (
                // Values are stripped to the CSS-value whitelist, so the
                // rules carry no character React would escape.
                <style data-ve-responsive="">{responsiveCss}</style>
            )}
            {effectsCss !== '' && (
                // Raw HTML so `>` in Custom CSS isn't escaped to `&gt;`.
                // `sanitizeCustomCss()` rejects any `<`.
                <style data-ve-effects="" dangerouslySetInnerHTML={{ __html: effectsCss }} />
            )}
            {hasNavigationOverlay && (
                <style data-ve-navigation-overlay="">{NAVIGATION_OVERLAY_CSS}</style>
            )}
            {navigationCollapseCss !== '' && (
                <style data-ve-navigation-collapse="">{navigationCollapseCss}</style>
            )}
            {duotoneCss !== '' && (
                // Raw HTML so a `>` target combinator isn't escaped.
                <style data-ve-duotone="" dangerouslySetInnerHTML={{ __html: duotoneCss }} />
            )}
            {duotoneFilters !== '' && (
                <svg
                    data-ve-duotone=""
                    xmlns="http://www.w3.org/2000/svg"
                    viewBox="0 0 0 0"
                    width="0"
                    height="0"
                    focusable="false"
                    aria-hidden="true"
                    style={{ visibility: 'hidden', position: 'absolute', left: '-9999px', overflow: 'hidden' }}
                >
                    <defs dangerouslySetInnerHTML={{ __html: duotoneFilters }} />
                </svg>
            )}
            {renderTree.map((block, index) =>
                renderBlock(block, index, dynamicBlockEndpoint, fetchOptions)
            )}
        </>
    );
}

/**
 * Walk a normalized block tree collecting every `artisanpackFlex`
 * attribute's arbitrary-value rules. The result is handed to
 * {@link buildArbitraryStyles} so the page emits a single
 * `<style data-ve-flex-arbitrary>` block matching what the Blade
 * renderer's `ResponsiveCssAccumulator` flushes on the front-end.
 */
function collectFlexArbitraryRules(blocks: Block[]): ArbitraryRule[] {
    const rules: ArbitraryRule[] = [];
    const stack: Block[] = [...blocks];

    while (stack.length > 0) {
        const block = stack.pop();
        if (!block) {
            continue;
        }

        const flex =
            block.attributes !== null &&
            typeof block.attributes === 'object' &&
            !Array.isArray(block.attributes)
                ? (block.attributes as Record<string, unknown>).artisanpackFlex
                : null;

        if (flex && typeof flex === 'object') {
            const serialized = serializeFlex(flex);
            if (serialized.arbitraryRules.length > 0) {
                // #949 — breakpoint keywords re-emitted after the arbitrary rules they compete with.
                rules.push(...serialized.arbitraryRules, ...keywordOverrideRules(serialized));
            }
        }

        if (Array.isArray(block.innerBlocks)) {
            for (const child of block.innerBlocks) {
                if (child && typeof child === 'object') {
                    stack.push(child as Block);
                }
            }
        }
    }

    return rules;
}

function renderBlock(
    block: Block,
    index: number,
    endpoint: string,
    fetchOptions: RequestInit | undefined
): ReactNode {
    const name = typeof block.name === 'string' ? block.name.trim() : '';

    // Only the inliner may create overlay-content blocks; a stored one
    // (e.g. reached through a synced pattern) is never rendered.
    if (name === '' || (name === NAVIGATION_OVERLAY_CONTENT_BLOCK && !isNavigationOverlayContent(block))) {
        return null;
    }

    const attributes =
        block.attributes !== null && typeof block.attributes === 'object' && !Array.isArray(block.attributes)
            ? (block.attributes as Record<string, unknown>)
            : {};

    const allInnerBlocks = Array.isArray(block.innerBlocks) ? block.innerBlocks.filter(isBlock) : [];
    const innerBlocks = allInnerBlocks.filter((child) => slotName(child) === '');
    const key = typeof block.clientId === 'string' && block.clientId !== '' ? block.clientId : `${name}-${index}`;

    const renderedChildren =
        innerBlocks.length === 0
            ? null
            : innerBlocks.map((child, childIndex) =>
                  renderBlock(child, childIndex, endpoint, fetchOptions)
              );

    // Slot containers (#804) render their inner blocks into a named slot
    // on the parent renderer instead of in place.
    const slots: Record<string, ReactNode> = {};

    for (const child of allInnerBlocks) {
        const slot = slotName(child);

        if (slot === '') {
            continue;
        }

        const slotChildren = (Array.isArray(child.innerBlocks) ? child.innerBlocks.filter(isBlock) : [])
            .map((slotBlock, slotIndex) => renderBlock(slotBlock, slotIndex, endpoint, fetchOptions))
            .filter((node) => node !== null);

        if (slotChildren.length === 0) {
            continue;
        }

        slots[slot] = <Fragment>{slotChildren}</Fragment>;
    }

    const Renderer = getBlockRenderer(name);

    // Visibility screen-size scope class stamped by
    // `stampVisibilityScopes()`. List-item blocks take it on their own
    // `<li>` (a `<div>` wrapper inside a `<ul>` is invalid HTML, #806);
    // everything else gets the display-contents wrapper below.
    const scope = typeof attributes._veVisScope === 'string' ? attributes._veVisScope : '';
    const mergeScopeIntoRoot = scope !== '' && Renderer !== undefined && LIST_ITEM_BLOCKS.has(name);
    const rendererAttributes = mergeScopeIntoRoot
        ? { ...attributes, className: classList([attrString(attributes.className), scope]) }
        : attributes;

    const element = Renderer !== undefined
        ? (
            <Renderer
                key={key}
                name={name}
                attributes={rendererAttributes}
                innerBlocks={innerBlocks}
                {...(Object.keys(slots).length > 0 ? { slots } : {})}
            >
                {renderedChildren === null ? null : <Fragment>{renderedChildren}</Fragment>}
            </Renderer>
        )
        : (
            <DynamicBlock
                key={key}
                name={name}
                attributes={attributes}
                endpoint={endpoint}
                fetchOptions={fetchOptions}
            />
        );

    // Wrap in a display-contents div so the emitted
    // `@media (min-width:X) and (max-width:Y-1)` rules can hide the
    // whole block without perturbing flex / grid parent layout in the
    // common case (display:none still overrides display:contents when
    // the rule fires).
    if (scope !== '' && !mergeScopeIntoRoot) {
        return (
            <div key={key} className={scope} data-ve-vis-scope="" style={{ display: 'contents' }}>
                {element}
            </div>
        );
    }

    return element;
}

/**
 * Slot a block is routed into, or `''` for a regular in-place child. Only
 * the synthetic overlay-content block the template-part inliner appends
 * (carrying its private marker) is routed, so a stray `_slot` attribute
 * or a stored block with the overlay-content name is ignored.
 */
function slotName(block: Block): string {
    if (!isNavigationOverlayContent(block)) {
        return '';
    }

    const attributes = block.attributes;

    if (attributes === null || typeof attributes !== 'object' || Array.isArray(attributes)) {
        return '';
    }

    const slot = (attributes as Record<string, unknown>)._slot;

    return typeof slot === 'string' ? slot : '';
}

/**
 * Parse the incoming tree and drop stored overlay-content blocks (RN-10)
 * before any inlining runs, so only the inliner's own (marked) overlay
 * blocks ever reach the overlay slot.
 */
function normalizeTree(tree: Block[] | string | null | undefined): Block[] {
    return stripStoredNavigationOverlayContent(parseTree(tree));
}

function parseTree(tree: Block[] | string | null | undefined): Block[] {
    if (tree === null || tree === undefined) {
        return [];
    }

    if (typeof tree === 'string') {
        try {
            const parsed = JSON.parse(tree);

            return Array.isArray(parsed) ? parsed.filter(isBlock) : [];
        } catch {
            return [];
        }
    }

    return Array.isArray(tree) ? tree.filter(isBlock) : [];
}

function isBlock(value: unknown): value is Block {
    return (
        value !== null &&
        typeof value === 'object' &&
        !Array.isArray(value) &&
        typeof (value as { name?: unknown }).name === 'string'
    );
}

export { UnknownBlock };
