/**
 * Site-editor SPA root.
 *
 * D1 (#368) built the four shell regions (top bar / navigator / canvas /
 * inspector). D2 (#369) plugs in the Templates and Template Parts
 * sections: the navigator-outlet hosts the entity browser, the canvas
 * swaps its empty state for the block editor when an entity id appears
 * in the URL, and the inspector outlet renders the reused A1
 * `InspectorSidebar` with a kind-specific Document panel.
 *
 * The top-bar Save button is wired to whatever entity editor is mounted
 * via an `entityState` hand-off — the site editor tracks one entity at a
 * time, so the shell owns a single save slot rather than a per-section
 * context tree. D3–D5 will hook their own `entityState` into the same
 * slot when they ship.
 */

import { Suspense, lazy, useCallback, useEffect, useId, useMemo, useState } from 'react';
import { ToastProvider } from '@artisanpack-ui/react/feedback';
import { __, sprintf } from '@wordpress/i18n';

import { TEXT_DOMAIN, bootI18n } from '../vendor/i18n';

import {
    closeFontLibrary,
    useFontLibraryOpen,
} from '../fonts/font-library-ui-store';

import type { EntityKind, SiteEditorApiConfig } from './api-client';
import { BlockEditorBoundary } from './block-editor-boundary';
import { CanvasFrame } from './canvas-frame';
import {
    useEntityEditorViews,
    type EntityEditorState,
} from './entity-editor';
import { InspectorOutlet } from './inspector-outlet';
import {
    NAVIGATOR_PANEL_ID,
    NavigatorSidebar,
    navigatorTabId,
} from './navigator-sidebar';
import { SectionOutlet } from './section-outlet';
import { getSection, type SiteEditorSectionId } from './sections';
import {
    TemplateCreateDialog,
    TemplatesBrowser,
} from './templates-section';
import {
    TemplatePartCreateDialog,
    TemplatePartsBrowser,
} from './template-parts-section';
import { useSiteEditorDeepLink } from './use-deep-link';
import { usePersistedToggle } from './use-persisted-toggle';
import { useSiteEditorRouting } from './use-site-editor-routing';
import { registerAnimationsAttribute } from '../animations/register-attribute';
import { registerAnimationsPanel } from '../animations/with-animations-panel';
import { registerBackgroundControls } from '../background-controls';
import { registerBindingsAttribute } from '../bindings/register-attribute';
import { registerBindingsPanel } from '../bindings/with-bindings-panel';
import { registerArtisanPackBlocks } from '../blocks';
import { EditorSnackbars } from '../editor/editor-snackbars';
import { registerThemeBlockStyles } from '../block-style-registry';
import { registerDynamicContent } from '../dynamic-content';
import { registerDynamicLinkFormat } from '../formats/dynamic-link/register';
import { registerInlineIconFormat } from '../formats/inline-icon/register';
import { registerBoxShadows } from '../box-shadows/register';
import { registerGradientBorders } from '../gradient-borders/register';
import { registerPositioning } from '../positioning/register';
import { registerEffects } from '../effects/register';
import { registerResponsiveAttribute } from '../responsive/register-attribute';
import { registerResponsiveAttributesFilter } from '../responsive/with-responsive-attributes';
import { registerStateAttribute } from '../states/register-attribute';
import { registerStateAttributesFilter } from '../states/with-state-attributes';
import { registerStateStylesFilters } from '../states/with-state-styles';
import { registerVisibilityAttribute } from '../visibility/register-attribute';
import { registerVisibilityPanel } from '../visibility/with-visibility-panel';
import { registerVisibilityCanvas } from '../visibility/with-visibility-canvas';

import { BlockLibrarySidebar } from '../editor/block-library-sidebar';
import {
    disableContrastCheckerOnBlocks,
    registerContrastWarning,
} from '../editor/contrast-warning';
import { TopBar } from '../editor/top-bar';
import { registerNavigationBlockGap } from '../editor/navigation-block-gap';
import { registerNavigationCollapseBreakpoint } from '../editor/with-navigation-collapse-breakpoint';
import { registerNavigationItemIcon } from '../editor/with-navigation-item-icon';
import { registerSyncedPatternIndicator } from '../editor/synced-pattern-indicator';
import { registryFromSnapshot, setResponsiveRegistry } from '../responsive/registry';
import type { BreakpointRegistrySnapshot } from '../responsive/types';
import {
    siteEditorCanvasPreviewProps,
    useCanvasPreviewWidth,
} from '../responsive/use-canvas-preview-width';

import './site-editor-app.css';

/**
 * Lazy section orchestrators — H7 (#432).
 *
 * The styles, navigation, and patterns sections each carry a
 * substantial dependency graph (style-book canvas, tree editor, link
 * picker, pattern grid + dialogs). Loading them eagerly at boot pads
 * the initial chunk for users who never leave the templates section.
 * `React.lazy()` splits each into its own chunk; the active section's
 * chunk is fetched on first nav. Templates and template-parts stay
 * eager because they share `useEntityEditorViews` with the post
 * editor's already-warm bundle and they're the default landing path.
 */
const StylesSectionView = lazy(() => import('./styles/styles-section'));
const NavigationSectionView = lazy(
    () => import('./navigation/navigation-section')
);
const PatternsSectionView = lazy(() => import('./patterns/patterns-section'));

// #739: the Font Library modal is only reachable from a picker's "Manage
// fonts…" button, so its chunk (modal + font preview + REST client) is split
// out and fetched on first open rather than padding the boot bundle — the same
// weight tradeoff the lazy sections above make.
const FontLibraryModal = lazy(() => import('../fonts/font-library-modal'));

const NAVIGATOR_STORAGE_KEY = 'ap-site-editor:navigator-open';
const INSERTER_STORAGE_KEY = 'ap-site-editor:inserter-open';
const INSPECTOR_STORAGE_KEY = 'ap-site-editor:inspector-open';

const IDLE_ENTITY_STATE: EntityEditorState = {
    entityId: null,
    entityTitle: '',
    isDirty: false,
    saveStatus: 'idle',
    saveErrorMessage: null,
    lastSavedAt: null,
    save: null,
};

/**
 * Section ids whose content D2 ships. Others still render the D1
 * placeholder.
 */
const D2_SECTIONS: ReadonlySet<SiteEditorSectionId> = new Set([
    'templates',
    'template-parts',
]);

/**
 * Section ids D3 (#370) ships — the Styles section mounts the
 * global-styles UI instead of the placeholder outlet.
 */
const D3_SECTIONS: ReadonlySet<SiteEditorSectionId> = new Set<SiteEditorSectionId>([
    'styles',
]);

/**
 * Section ids D4 (#371) ships — the Navigation section mounts the
 * native tree editor (per design brief §3.8) instead of the
 * block-canvas placeholder. The shell still treats it as an
 * "entity-driven" section: the tree editor only renders once the URL
 * carries a navigation id, with the empty list / locations panel
 * showing in the navigator outlet beforehand.
 */
const D4_SECTIONS: ReadonlySet<SiteEditorSectionId> = new Set<SiteEditorSectionId>([
    'navigation',
]);

/**
 * Section ids D5 (#372) ships — the Patterns section mounts a card
 * grid + tabbed list (synced/unsynced) and reuses the site-editor
 * canvas in edit mode. Like Navigation, the canvas swap is driven by
 * whether the URL carries an entity id: no id → grid, id → editor.
 */
const D5_SECTIONS: ReadonlySet<SiteEditorSectionId> = new Set<SiteEditorSectionId>([
    'patterns',
]);

export interface SiteEditorAppProps {
    /**
     * Pathname prefix the SPA owns (e.g. `/visual-editor/site`).
     *
     * Must be a same-origin absolute path beginning with a single `/`.
     * Anything else — a relative path, an absolute URL, a
     * protocol-relative `//host` — is rejected and replaced with the
     * package's own default mount path, with a `console.warn` naming the
     * value. The substitution keeps `<a href>` builders from emitting
     * off-site links, but the host will not serve the resulting URLs, so
     * treat the warning as a misconfiguration to fix rather than a notice.
     */
    routeBase: string;
    /** Base URL for the site-editor REST surface (e.g. `/visual-editor/api`). */
    apiBase: string;
    /**
     * URL the top-bar exit link points at. Optional — omit it and no
     * exit link renders (a standalone embed with nowhere to go back to
     * shouldn't be forced to invent a target).
     */
    exitUrl?: string;
    /**
     * Label for the exit link. Used verbatim — the consuming app owns
     * its translation. Falls back to a generic translated "← Back"
     * when `exitUrl` is set without a label.
     */
    exitLabel?: string;
    /** Theme slug used when creating new templates / parts. */
    theme?: string;
    /**
     * Serialised breakpoint registry (#617). When present, hydrated
     * via `registryFromSnapshot()` and forwarded to `TopBar` as
     * `viewportRegistry` so host-configured `label` /
     * `previewWidthPx` overrides reach the viewport switcher.
     */
    breakpoints?: BreakpointRegistrySnapshot | null;
}

let editorBooted = false;

function ensureEditorBoot(): void {
    if (editorBooted) {
        return;
    }

    bootI18n();

    // #799 — mirror the post editor's contrast-checker suppression +
    // warning fill so color-picker drags in the site editor don't hit
    // the same `BlockColorContrastChecker` render loop that crashes
    // blocks in the post editor. Both registrations are idempotent
    // across the two boot paths.
    disableContrastCheckerOnBlocks();
    registerContrastWarning();

    // Mount D5's synced-pattern indicator filter before block
    // registration so `artisanpack/block` reference blocks get the badge
    // from the first render. Idempotent across HMR.
    registerSyncedPatternIndicator();

    // #814 — the site editor renders its canvas inline (#418), so
    // upstream's layout-support `gap` rule for `core/navigation` never
    // reaches the DOM. Write it onto the wrapper instead.
    registerNavigationBlockGap();
    // #977 — `core/navigation`'s "Collapse below" control + canvas preview.
    registerNavigationCollapseBreakpoint();
    // #1229 — the navigation link / submenu Icon control + canvas preview.
    registerNavigationItemIcon();

    // #649 — register the background-controls BlockEdit HOC so external
    // packages can contribute panels to any block that opts into a
    // background support via the shared
    // `ap.visual-editor.background-controls` filter. Idempotent across
    // the post-editor and site-editor bootstrap paths.
    registerBackgroundControls();

    // #700 — responsive + state feature filters. Must be registered
    // BEFORE `registerArtisanPackBlocks()` below so opted-in blocks
    // pick up the auto-injected `responsive` / `states` storage keys
    // at registration time and the `editor.BlockEdit` HOCs wrap every
    // edit component on first render. Without these, per-breakpoint
    // and per-state panel writes leak to the base attribute and apply
    // to every size / state — the site editor was missing the whole
    // pipeline (the post editor calls the same functions at
    // `editor/editor-app.tsx:211-219`).
    registerResponsiveAttribute();
    registerResponsiveAttributesFilter();
    registerStateAttribute();
    registerStateAttributesFilter();
    registerStateStylesFilters();

    // #799 — mirror the post editor's animations, visibility, and
    // bindings registrations so the site editor's inspector renders
    // the same set of ArtisanPack default sections (Motion
    // preferences, Entrance/Hover/Continuous animation, Visibility,
    // Block bindings) for a selected block. These filter registrations
    // must run BEFORE `registerArtisanPackBlocks()` below so the
    // sidecar attributes are in each block's schema at registration
    // time and the `editor.BlockEdit` HOCs wrap every edit component
    // on first render. Each registrar carries its own page-global
    // sentinel so re-running from a second boot path is a no-op.
    registerAnimationsAttribute();
    registerAnimationsPanel();
    registerVisibilityAttribute();
    registerVisibilityPanel();
    // #805 — preview screen-size rules in the canvas and flag
    // visibility in List View labels.
    registerVisibilityCanvas();
    registerBindingsAttribute();
    registerBindingsPanel();

    // #799 — Dynamic Content editor UX (`{{` autocomplete, token
    // chip decoration, Token Inserter toolbar, image/button binding
    // panels) and the Dynamic-Content-aware `core/link` edit. Both
    // are idempotent across boot paths.
    registerDynamicContent();
    registerDynamicLinkFormat();

    // #490 — gradient border feature filters; same "before
    // registerArtisanPackBlocks" placement as the post-editor so opted-in
    // blocks pick up the routed `border.gradient` path at registration.
    registerGradientBorders();
    registerBoxShadows();
    registerPositioning();
    // #881 — block effects + Custom CSS (attribute, panel, canvas preview).
    registerEffects();

    // #717 — inline-icon RichText format, mirroring the post editor so
    // icons can be inserted inline inside any rich-text field edited in
    // the site editor too.
    registerInlineIconFormat();

    // I7 (#415): register all artisanpack/* blocks and set the default
    // block to artisanpack/paragraph. Core blocks are no longer loaded.
    registerArtisanPackBlocks();
    // #876 — theme block style variations into the Styles picker.
    registerThemeBlockStyles();

    editorBooted = true;
}

function sectionKind(section: SiteEditorSectionId): EntityKind | null {
    if (section === 'templates') {
        return 'template';
    }

    if (section === 'template-parts') {
        return 'template-part';
    }

    return null;
}

/**
 * SPA root. The `ToastProvider` wrapper mirrors the post editor
 * (`editor-app.tsx`): the shell's own hooks — #625's deep-link resolver
 * for one — announce through `useToast`, which needs a provider ancestor
 * mounted outside the component that consumes it.
 */
export function SiteEditorApp(props: SiteEditorAppProps): JSX.Element {
    return (
        <ToastProvider>
            <SiteEditorAppShell {...props} />
            {/* After the shell, so Tab from the inspector reaches a snackbar's action. */}
            <EditorSnackbars />
        </ToastProvider>
    );
}

function SiteEditorAppShell(props: SiteEditorAppProps): JSX.Element {
    ensureEditorBoot();

    const { routeBase, apiBase, exitUrl, exitLabel, theme = 'default' } = props;

    const apiConfig = useMemo<SiteEditorApiConfig>(
        () => ({ apiBase }),
        [apiBase]
    );

    const routing = useSiteEditorRouting({ routeBase });

    // #625 — `?entity=template&slug=…` on the mount URL lands the user on
    // that template's editor view instead of the default section. No-ops
    // when the query string carries no deep link, so plain mounts are
    // unaffected.
    useSiteEditorDeepLink({ apiConfig, navigate: routing.navigate });

    const [navigatorOpen, setNavigatorOpen] = usePersistedToggle(
        NAVIGATOR_STORAGE_KEY,
        true
    );
    // #439: inserter has its own persisted toggle, decoupled from the
    // navigator. The top-bar "+" used to call `handleToggleNavigator` —
    // it now calls `handleToggleInserter`. Inserter and navigator share
    // the left-sidebar slot and are mutually exclusive: opening one
    // closes the other so the canvas keeps a single fixed-width sibling
    // on the left rather than two stacked panels.
    const [inserterOpen, setInserterOpen] = usePersistedToggle(
        INSERTER_STORAGE_KEY,
        false
    );
    const [inspectorOpen, setInspectorOpen] = usePersistedToggle(
        INSPECTOR_STORAGE_KEY,
        true
    );
    const activeSection = useMemo(
        () => getSection(routing.section),
        [routing.section]
    );
    const mainHeadingId = useId();

    // #739: the Font Library modal is mounted once here at the shell root and
    // opened from any font-family picker via the shared `font-library-ui-store`.
    // Every picker across the global-styles and per-block typography panels
    // therefore drives a single modal instance rather than mounting its own.
    const fontLibraryOpen = useFontLibraryOpen();

    const activeEntityId = routing.entityId;
    const isD2Section = D2_SECTIONS.has(activeSection.id);
    const isD3Section = D3_SECTIONS.has(activeSection.id);
    const isD4Section = D4_SECTIONS.has(activeSection.id);
    const isD5Section = D5_SECTIONS.has(activeSection.id);
    const activeKind = sectionKind(activeSection.id);

    // Effective kind passed to the editor hook — always a real value so
    // the hook is called unconditionally. Non-D2 sections get
    // `entityId: null`, which short-circuits the hook into idle state.
    const editorKind: EntityKind = activeKind ?? 'template';
    const editorEntityId = isD2Section ? activeEntityId : null;

    const [entityState, setEntityState] =
        useState<EntityEditorState>(IDLE_ENTITY_STATE);

    // #617 — viewport preset resizes the site-editor canvas. All three
    // canvas surfaces (templates/parts, patterns, styles slots) render
    // into the same `.ap-site-editor__canvas` container so a single
    // shell-level width slot covers them. #805 — the canvas renders
    // in-tree, so at `base` its measured width (not the browser
    // window) drives the visibility canvas preview.
    const { canvasPreviewWidthPx, handleViewportChange, canvasRef } = useCanvasPreviewWidth({
        measureBase: true,
    });
    // #617 — hydrate the viewport switcher's registry from the
    // Blade-stamped `data-breakpoints` payload so host-configured
    // `label` / `previewWidthPx` overrides reach the UI. When the
    // host omits the snapshot, `registryFromSnapshot` falls back to
    // the ship defaults.
    // Published synchronously (#820) so the responsive-attributes HOC and
    // the style hooks cascade against the host's breakpoints on the very
    // first block render.
    const viewportRegistry = useMemo(() => {
        const registry = registryFromSnapshot(props.breakpoints ?? undefined);
        setResponsiveRegistry(registry);
        return registry;
    }, [props.breakpoints]);

    const handleEntityStateChange = useCallback(
        (state: EntityEditorState): void => {
            setEntityState(state);
        },
        []
    );

    // Swap in a no-op receiver for the hook that isn't driving the shell
    // on this render so the active hook has sole ownership of the entity-
    // state slot. Without this both hooks would fight over the slot and
    // one would keep resetting it to idle.
    const noopStateChange = useCallback(
        (_state: EntityEditorState): void => undefined,
        []
    );

    const editorViews = useEntityEditorViews({
        apiConfig,
        kind: editorKind,
        entityId: editorEntityId,
        onStateChange:
            isD3Section || isD4Section || isD5Section
                ? noopStateChange
                : handleEntityStateChange,
    });

    // H7 (#432). Lazy section orchestrators portal their views into
    // these slots; the slots themselves are always present in the DOM
    // (CSS controls navigator/inspector visibility) so the lazy
    // section's portal targets remain stable across open/close
    // toggles.
    const [navigatorSlot, setNavigatorSlot] = useState<HTMLDivElement | null>(
        null
    );
    const [canvasSlot, setCanvasSlot] = useState<HTMLDivElement | null>(null);
    const [inspectorSlot, setInspectorSlot] = useState<HTMLDivElement | null>(
        null
    );
    const [overlaySlot, setOverlaySlot] = useState<HTMLDivElement | null>(null);

    // Same shape as `handleOpenEntity` declared further down — duplicated
    // here so the navigation views hook can receive it without having to
    // hoist the original above the hook calls (the down-stream
    // `handleOpenEntity` would otherwise be a TDZ reference). Both
    // callbacks dispatch through the same routing instance, so no state
    // diverges.
    const handleNavigationOpen = useCallback(
        (entityId: string): void => {
            routing.navigate(activeSection.id, entityId);
        },
        [activeSection.id, routing]
    );

    const handlePatternsOpen = useCallback(
        (entityId: string): void => {
            routing.navigate(activeSection.id, entityId);
        },
        [activeSection.id, routing]
    );

    const handlePatternsClose = useCallback((): void => {
        routing.navigate(activeSection.id, null);
    }, [activeSection.id, routing]);

    const [dialogKind, setDialogKind] = useState<EntityKind | null>(null);

    // Browser-list refresh signal. Bumped after a successful create so the
    // navigator list re-fetches and the new row appears without a full
    // page reload. Each section tracks its own counter so touching one
    // section never invalidates the other.
    const [templatesRefreshKey, setTemplatesRefreshKey] = useState(0);
    const [partsRefreshKey, setPartsRefreshKey] = useState(0);

    useEffect(() => {
        if (typeof document === 'undefined') {
            return;
        }

        document.title = sprintf(
            /* translators: %s: active site-editor section label. */
            __('Site Editor · %s', TEXT_DOMAIN),
            activeSection.label
        );
    }, [activeSection.label]);

    // Reset cached entity state whenever the active section changes so
    // a previous section's save-status chrome never lingers in the top
    // bar. Each section's hook then dispatches its own fresh state on
    // the next render — D2's entity-editor when an entity loads, D3's
    // global-styles hook when `/lookup` resolves.
    useEffect(() => {
        setEntityState(IDLE_ENTITY_STATE);
    }, [activeSection.id]);

    const handleSelectSection = useCallback(
        (sectionId: typeof activeSection.id): void => {
            routing.navigate(sectionId, null);
        },
        [routing]
    );

    const handleToggleNavigator = useCallback((): void => {
        setNavigatorOpen((open) => {
            const next = !open;

            // Mutually-exclusive with the inserter (see #439). Opening
            // the navigator closes any open inserter so the left slot
            // shows one panel at a time.
            if (next) {
                setInserterOpen(false);
            }

            return next;
        });
    }, [setInserterOpen, setNavigatorOpen]);

    const handleToggleInserter = useCallback((): void => {
        setInserterOpen((open) => {
            const next = !open;

            if (next) {
                setNavigatorOpen(false);
            }

            return next;
        });
    }, [setInserterOpen, setNavigatorOpen]);

    const handleToggleInspector = useCallback((): void => {
        setInspectorOpen((open) => !open);
    }, [setInspectorOpen]);

    const handleOpenEntity = useCallback(
        (entityId: string): void => {
            routing.navigate(activeSection.id, entityId);
        },
        [activeSection.id, routing]
    );

    const handleRequestCreate = useCallback((): void => {
        if (activeKind === null) {
            return;
        }

        setDialogKind(activeKind);
    }, [activeKind]);

    const handleCloseDialog = useCallback((): void => {
        setDialogKind(null);
    }, []);

    const handleDialogCreated = useCallback(
        (entityId: number | string): void => {
            setDialogKind(null);

            // Bump the section's refresh counter so the navigator list
            // re-fetches and the new record appears alongside its siblings.
            // Only the active section's counter moves — the sibling list
            // stays cached until the user explicitly visits it.
            if (activeSection.id === 'templates') {
                setTemplatesRefreshKey((v) => v + 1);
            } else if (activeSection.id === 'template-parts') {
                setPartsRefreshKey((v) => v + 1);
            }

            routing.navigate(activeSection.id, String(entityId));
        },
        [activeSection.id, routing]
    );

    const handleSave = useCallback((): void => {
        if (entityState.save === null) {
            return;
        }

        void entityState.save();
    }, [entityState.save]);

    const inserterToggleAriaLabel = useMemo(
        () => ({
            open: __('Open block inserter', TEXT_DOMAIN),
            close: __('Close block inserter', TEXT_DOMAIN),
        }),
        []
    );

    const navigatorToggleAriaLabel = useMemo(
        () => ({
            open: __('Open navigator', TEXT_DOMAIN),
            close: __('Close navigator', TEXT_DOMAIN),
        }),
        []
    );

    const inspectorToggleAriaLabel = useMemo(
        () => ({
            open: __('Open inspector', TEXT_DOMAIN),
            close: __('Close inspector', TEXT_DOMAIN),
        }),
        []
    );

    const saveLabel = useMemo(() => {
        if (entityState.entityTitle !== '' && entityState.entityId !== null) {
            return sprintf(
                /* translators: 1: entity title, 2: section save label (e.g. "Save template"). */
                __('%1$s — %2$s', TEXT_DOMAIN),
                entityState.entityTitle,
                activeSection.saveLabel
            );
        }

        return activeSection.saveLabel;
    }, [activeSection.saveLabel, entityState.entityId, entityState.entityTitle]);

    {/*
      #446: the exit link is consumer-configurable and optional, and
      sits at the very start of the top bar's left group — matching
      the WordPress site-editor layout — rather than in the right-hand
      action cluster. No `exitUrl` → no link (a standalone embed with
      nowhere to go back to). `exitLabel` is used verbatim — the
      consuming app owns its translation — and falls back to a generic
      translated "← Back" when only the URL is supplied.
    */}
    const leadingActions = (
        <>
            {exitUrl !== undefined && exitUrl !== '' ? (
                <a
                    className="ap-site-editor__top-bar-back"
                    href={exitUrl}
                    data-testid="ap-site-editor-exit-link"
                >
                    {exitLabel !== undefined && exitLabel !== ''
                        ? exitLabel
                        : __('← Back', TEXT_DOMAIN)}
                </a>
            ) : null}
            {/*
              #439: navigator toggle. The top-bar's built-in "+" button
              now opens the inserter (matching the post editor), so we
              need a separate control for the navigator. Lives in
              `leadingActions` so it renders flush against the inserter
              toggle without a TopBar API change.
            */}
            <button
                type="button"
                className="ap-site-editor__top-bar-navigator-toggle"
                aria-label={
                    navigatorOpen
                        ? navigatorToggleAriaLabel.close
                        : navigatorToggleAriaLabel.open
                }
                aria-expanded={navigatorOpen}
                aria-pressed={navigatorOpen}
                data-open={navigatorOpen}
                data-testid="ap-site-editor-top-bar-navigator"
                onClick={handleToggleNavigator}
            >
                <svg
                    aria-hidden="true"
                    focusable="false"
                    viewBox="0 0 24 24"
                    width="20"
                    height="20"
                >
                    <path
                        fill="currentColor"
                        d="M4 6h16v2H4V6zm0 5h16v2H4v-2zm0 5h16v2H4v-2z"
                    />
                </svg>
            </button>
        </>
    );

    const extraActions = (
        <div
            className="ap-site-editor__top-bar-extras"
            data-testid="ap-site-editor-top-bar-extras"
        >
            <span
                className="ap-site-editor__mode-indicator"
                role="status"
                aria-live="polite"
                data-testid="ap-site-editor-mode-indicator"
                data-section={activeSection.id}
            >
                {entityState.entityId !== null
                    ? sprintf(
                          /* translators: %s: entity title being edited. */
                          __('Editing: %s', TEXT_DOMAIN),
                          entityState.entityTitle || activeSection.label
                      )
                    : activeSection.modeLabel}
            </span>
            {entityState.isDirty ? (
                <span
                    className="ap-site-editor__dirty-indicator"
                    role="status"
                    data-testid="ap-site-editor-top-bar-dirty"
                >
                    {__('Unsaved', TEXT_DOMAIN)}
                </span>
            ) : null}
            <button
                type="button"
                className="ap-site-editor__top-bar-save"
                disabled={entityState.save === null || entityState.saveStatus === 'saving'}
                aria-label={saveLabel}
                data-testid="ap-site-editor-save"
                onClick={handleSave}
            >
                {entityState.saveStatus === 'saving'
                    ? __('Saving…', TEXT_DOMAIN)
                    : activeSection.saveLabel}
            </button>
        </div>
    );

    const isLazySection = isD3Section || isD4Section || isD5Section;

    let navigatorChildren: JSX.Element;

    if (activeSection.id === 'templates') {
        navigatorChildren = (
            <TemplatesBrowser
                apiConfig={apiConfig}
                activeEntityId={activeEntityId}
                onOpen={handleOpenEntity}
                onRequestCreate={handleRequestCreate}
                refreshKey={templatesRefreshKey}
            />
        );
    } else if (activeSection.id === 'template-parts') {
        navigatorChildren = (
            <TemplatePartsBrowser
                apiConfig={apiConfig}
                activeEntityId={activeEntityId}
                onOpen={handleOpenEntity}
                onRequestCreate={handleRequestCreate}
                refreshKey={partsRefreshKey}
            />
        );
    } else if (isLazySection) {
        // H7 (#432). The lazy section orchestrator portals its
        // navigator view into this slot once its dynamic chunk
        // resolves. The wrapping div is the stable portal target;
        // re-renders that move it to a different DOM position trigger
        // the callback ref and the lazy section's portal updates.
        navigatorChildren = (
            <div
                className="ap-site-editor__navigator-slot"
                ref={setNavigatorSlot}
                data-testid="ap-site-editor-navigator-slot"
            />
        );
    } else {
        navigatorChildren = (
            <SectionOutlet
                section={activeSection.id}
                sectionLabel={activeSection.label}
            />
        );
    }

    const showEntityEditor = isD2Section && activeEntityId !== null;
    const showNavigationEditor = isD4Section && activeEntityId !== null;
    const showPatternsEditor = isD5Section && activeEntityId !== null;

    // Navigator + canvas + inspector regions. Extracted so the D2
    // (templates / parts) path can wrap all three in a single
    // `BlockEditorBoundary` — the canvas and inspector must share one
    // `core/block-editor` registry or the inspector never sees block
    // selection (#436). The navigator doesn't read the block store, so
    // wrapping it too is harmless. The lazy sections (patterns,
    // navigation, styles) own their own boundary inside their section
    // component, so they render these regions unwrapped.
    // #439: inserter and navigator are mutually exclusive in the left
    // slot — the toggle handlers above already enforce this, so a render
    // guard isn't strictly required, but rendering with explicit
    // precedence here keeps the JSX legible. The inserter mounts only
    // when D2 sections (templates / template-parts) are active because
    // the post editor's `BlockLibrarySidebar` needs to live inside the
    // shared `BlockEditorBoundary` to share the `core/block-editor`
    // registry — which is only mounted on D2 paths.
    const showInserterSidebar = inserterOpen && showEntityEditor;

    const bodyRegions = (
        <>
            {showInserterSidebar ? (
                <div
                    className="ap-site-editor__sidebar ap-site-editor__sidebar--inserter"
                    data-testid="ap-site-editor-inserter-panel"
                >
                    <BlockLibrarySidebar apiBase={apiBase} />
                </div>
            ) : navigatorOpen ? (
                <div className="ap-site-editor__sidebar ap-site-editor__sidebar--navigator">
                    <NavigatorSidebar
                        activeSection={activeSection.id}
                        onSelectSection={handleSelectSection}
                    >
                        {navigatorChildren}
                    </NavigatorSidebar>
                </div>
            ) : null}
            {showEntityEditor ? (
                <div
                    className="ap-site-editor__canvas"
                    data-has-entity="true"
                    data-testid="ap-site-editor-canvas"
                    ref={canvasRef}
                    {...siteEditorCanvasPreviewProps(canvasPreviewWidthPx)}
                >
                    {editorViews.canvas}
                </div>
            ) : isLazySection ? (
                <div
                    className="ap-site-editor__canvas"
                    data-has-entity={
                        isD3Section ||
                        showNavigationEditor ||
                        showPatternsEditor
                    }
                    data-testid="ap-site-editor-canvas"
                    ref={canvasRef}
                    {...siteEditorCanvasPreviewProps(canvasPreviewWidthPx)}
                >
                    <div
                        className="ap-site-editor__canvas-slot"
                        ref={setCanvasSlot}
                        data-testid="ap-site-editor-canvas-slot"
                    />
                </div>
            ) : (
                <CanvasFrame
                    sectionLabel={activeSection.modeLabel}
                    hasEntity={false}
                    canvasPreviewWidthPx={canvasPreviewWidthPx}
                />
            )}
            {inspectorOpen ? (
                <div className="ap-site-editor__sidebar ap-site-editor__sidebar--inspector">
                    {showEntityEditor ? (
                        editorViews.inspector
                    ) : isD3Section ||
                      (isD4Section && showNavigationEditor) ||
                      (isD5Section && showPatternsEditor) ? (
                        <div
                            className="ap-site-editor__inspector-slot"
                            ref={setInspectorSlot}
                            data-testid="ap-site-editor-inspector-slot"
                        />
                    ) : (
                        <InspectorOutlet sectionLabel={activeSection.label} />
                    )}
                </div>
            ) : null}
        </>
    );

    const body =
        showEntityEditor && editorViews.editorBoundary !== null ? (
            <BlockEditorBoundary {...editorViews.editorBoundary}>
                {bodyRegions}
            </BlockEditorBoundary>
        ) : (
            bodyRegions
        );

    return (
        <div
            className="ap-site-editor__shell"
            data-navigator-open={navigatorOpen}
            data-inserter-open={inserterOpen}
            data-inspector-open={inspectorOpen}
            data-active-section={activeSection.id}
            data-has-entity={
                showEntityEditor || isD3Section || isD4Section || isD5Section
            }
            data-testid="ap-site-editor-shell"
        >
            <TopBar
                saveStatus={entityState.saveStatus}
                lastSavedAt={
                    entityState.lastSavedAt !== null
                        ? entityState.lastSavedAt.toISOString()
                        : null
                }
                saveErrorMessage={entityState.saveErrorMessage}
                canUndo={false}
                canRedo={false}
                onUndo={() => undefined}
                onRedo={() => undefined}
                isInserterOpen={inserterOpen}
                isInspectorOpen={inspectorOpen}
                onToggleInserter={handleToggleInserter}
                onToggleInspector={handleToggleInspector}
                inserterDisabledReason={
                    showEntityEditor
                        ? null
                        : __(
                              'Select a template or template part to insert blocks',
                              TEXT_DOMAIN
                          )
                }
                previewUrl={null}
                onSave={handleSave}
                inserterToggleAriaLabel={inserterToggleAriaLabel}
                inspectorToggleAriaLabel={inspectorToggleAriaLabel}
                extraActions={extraActions}
                leadingActions={leadingActions}
                onViewportChange={handleViewportChange}
                viewportRegistry={viewportRegistry}
            />
            <main aria-labelledby={mainHeadingId}>
                <h1 id={mainHeadingId} className="screen-reader-text">
                    {sprintf(
                        /* translators: %s: active site editor section. */
                        __('Site Editor — %s', TEXT_DOMAIN),
                        activeSection.label
                    )}
                </h1>
                <div
                    className="ap-site-editor__body"
                    id={NAVIGATOR_PANEL_ID}
                    role="tabpanel"
                    aria-labelledby={navigatorTabId(activeSection.id)}
                    tabIndex={0}
                >
                    {body}
                </div>
            </main>
            {dialogKind === 'template' ? (
                <TemplateCreateDialog
                    apiConfig={apiConfig}
                    defaultTheme={theme}
                    onClose={handleCloseDialog}
                    onCreated={(entity) => handleDialogCreated(entity.id)}
                />
            ) : null}
            {dialogKind === 'template-part' ? (
                <TemplatePartCreateDialog
                    apiConfig={apiConfig}
                    defaultTheme={theme}
                    onClose={handleCloseDialog}
                    onCreated={(entity) => handleDialogCreated(entity.id)}
                />
            ) : null}
            {/* #739: single Font Library modal for the whole shell. Mounted
              only while open (via the shared store) so its lazy chunk isn't
              fetched until the first "Manage fonts…" click; Suspense fallback
              is null — the brief first-open delay is preferable to padding the
              boot bundle. */}
            {fontLibraryOpen ? (
                <Suspense fallback={null}>
                    <FontLibraryModal
                        isOpen={true}
                        onClose={closeFontLibrary}
                    />
                </Suspense>
            ) : null}
            {/* H7 (#432). Stable portal target for lazy section overlays
              (CreateMenuDialog, CreatePatternDialog, etc.). Always
              mounted so the portal can fire as soon as the lazy section
              resolves. */}
            <div
                ref={setOverlaySlot}
                data-testid="ap-site-editor-overlay-slot"
            />
            {/* H7 (#432). Lazy section orchestrators. Each portals its
              navigator / canvas / inspector / overlay views into the
              shell-controlled slots above. Suspense fallback is null —
              brief blank flash on first nav into a section is
              preferable to a layout-shifting spinner that competes
              with the section's own loading states. */}
            <Suspense fallback={null}>
                {isD3Section ? (
                    <StylesSectionView
                        apiConfig={apiConfig}
                        enabled={isD3Section}
                        onStateChange={handleEntityStateChange}
                        navigatorSlot={navigatorSlot}
                        canvasSlot={canvasSlot}
                        inspectorSlot={inspectorSlot}
                    />
                ) : null}
                {isD4Section ? (
                    <NavigationSectionView
                        apiConfig={apiConfig}
                        enabled={isD4Section}
                        activeEntityId={activeEntityId}
                        onOpenEntity={handleNavigationOpen}
                        onStateChange={handleEntityStateChange}
                        navigatorSlot={navigatorSlot}
                        canvasSlot={canvasSlot}
                        inspectorSlot={inspectorSlot}
                        overlaySlot={overlaySlot}
                    />
                ) : null}
                {isD5Section ? (
                    <PatternsSectionView
                        apiConfig={apiConfig}
                        enabled={isD5Section}
                        activeEntityId={activeEntityId}
                        onOpenEntity={handlePatternsOpen}
                        onCloseEntity={handlePatternsClose}
                        onStateChange={handleEntityStateChange}
                        navigatorSlot={navigatorSlot}
                        canvasSlot={canvasSlot}
                        inspectorSlot={inspectorSlot}
                        overlaySlot={overlaySlot}
                    />
                ) : null}
            </Suspense>
        </div>
    );
}
