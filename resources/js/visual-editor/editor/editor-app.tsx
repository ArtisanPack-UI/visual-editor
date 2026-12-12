/**
 * Visual editor React app.
 *
 * Mounts a `BlockEditorProvider` for a single resource+id pair and wires the
 * persistence loop so keystrokes hit Laravel via debounced PUTs. M7 (#317)
 * added the top bar chrome; A1 (#343) moved the title input into the canvas
 * and introduced the real inspector sidebar (block + document tabs) in place
 * of the M7 placeholder.
 */

import {
    useCallback,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
} from 'react';
import { Alert, ToastProvider } from '@artisanpack-ui/react/feedback';
import { BlockEditorProvider, BlockToolbar } from '@wordpress/block-editor';
import { Popover, SlotFillProvider } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { EntityProvider } from '@wordpress/core-data';
// Importing `@wordpress/format-library` is a side-effect — it registers
// the core rich-text formats (bold, italic, link, inline code, etc.) so
// the block toolbar's inline formatting controls render inside RichText
// blocks. Without this import the toolbar renders but the formats are
// empty (#343).
import '@wordpress/format-library';
import { __, sprintf } from '@wordpress/i18n';
import type { BlockInstance } from '@wordpress/blocks';

import { bootI18n, TEXT_DOMAIN } from '../vendor/i18n';
import { ensureMediaBridgeFilter } from '../media-bridge';
import { useThemedEditorSettings } from '../use-themed-editor-settings';

import { registerArtisanPackBlocks } from '../blocks';
import { EditorSnackbars } from './editor-snackbars';
import { registerThemeBlockStyles } from '../block-style-registry';

import { BlockLibrarySidebar } from './block-library-sidebar';
import {
    disableContrastCheckerOnBlocks,
    registerContrastWarning,
} from './contrast-warning';
import { registerResponsiveAttribute } from '../responsive/register-attribute';
import { registerResponsiveAttributesFilter } from '../responsive/with-responsive-attributes';
import { registerStateAttribute } from '../states/register-attribute';
import { registerStateAttributesFilter } from '../states/with-state-attributes';
import { registerBackgroundControls } from '../background-controls';
import { registerBoxShadows } from '../box-shadows/register';
import { registerGradientBorders } from '../gradient-borders/register';
import { registerPositioning } from '../positioning/register';
import { registerEffects } from '../effects/register';
import { registerStateStylesFilters } from '../states/with-state-styles';
import { registerAnimationsAttribute } from '../animations/register-attribute';
import { registerAnimationsPanel } from '../animations/with-animations-panel';
import { registerVisibilityAttribute } from '../visibility/register-attribute';
import { registerVisibilityPanel, setVisibilityBreakpoints, setVisibilityRoles } from '../visibility/with-visibility-panel';
import { registerVisibilityCanvas } from '../visibility/with-visibility-canvas';
import { registryFromSnapshot, setResponsiveRegistry } from '../responsive/registry';
import type { BreakpointRegistrySnapshot } from '../responsive/types';
import { useCanvasPreviewWidth } from '../responsive/use-canvas-preview-width';
import {
    setBindingsApiConfig,
    setBindingsResourceContext,
} from '../bindings';
import { registerBindingsAttribute } from '../bindings/register-attribute';
import { registerBindingsPanel } from '../bindings/with-bindings-panel';
import { registerDynamicContent } from '../dynamic-content';
import { registerDynamicLinkFormat } from '../formats/dynamic-link/register';
import { registerInlineIconFormat } from '../formats/inline-icon/register';
import { StateInspectorSync } from '../states/StateInspectorSync';
import { StateWriteInterceptor } from '../states/state-write-interceptor';
import { ConvertToPatternControl } from './convert-to-pattern-control';
import { EditorCanvas } from './editor-canvas';
import {
    PagePatternModal,
    type TemplateOption,
} from './page-pattern-modal/page-pattern-modal';
import { useFreshContentDetection } from './page-pattern-modal/use-fresh-content-detection';
import { filterModalPatterns } from './page-pattern-modal/filter-modal-patterns';
import { registerNavigationBlockGap } from './navigation-block-gap';
import { registerNavigationCollapseBreakpoint } from './with-navigation-collapse-breakpoint';
import { registerNavigationItemIcon } from './with-navigation-item-icon';
import { registerSyncedPatternIndicator } from './synced-pattern-indicator';
import {
    listPatterns,
    SiteEditorApiError as PatternsApiError,
    type PatternRecord,
} from '../site-editor/patterns/api-client';
import { listEntities } from '../site-editor/api-client';
import {
    DocumentPanels,
    type AuthorOption,
    type DocumentSupports,
    type FeaturedImageValue,
    type PostStatus,
} from './document-panels';
import { entityTypeForResource, patternPostTypeForResource } from './entity-type';
import {
    customEntryPostTypeForResource,
    seedCurrentEntryRecord,
    useEntryFieldMirror,
    type CurrentEntryIdentity,
    type MirroredEntryField,
} from './current-entry';
import { InspectorSidebar } from './inspector-sidebar';
import { KeyboardShortcutsModal } from './keyboard-shortcuts-modal';
import { useSaveNotifications } from './save-notifications';
import { TopBar, type ViewMode } from './top-bar';
import {
    canRedo as historyCanRedo,
    canUndo as historyCanUndo,
    EMPTY_EDITOR_HISTORY,
    recordChange,
    recordInput,
    redo as historyRedo,
    undo as historyUndo,
    type EditorHistory,
    type HistoryEntry,
    type HistorySelection,
    type HistoryStep,
} from './editor-history';
import {
    composedFallbackNotice,
    hydrateBlocks,
    selectComposedTemplate,
    splitTemplateAroundContentSlot,
    useAppliedTemplate,
    useComposedFallbackToast,
} from './composed-view';
import { usePersistence, type EntityIdentity } from './use-persistence';

// Side-effect imports for the editor *chrome* — the top bar, block
// toolbar, and inspector sidebar that render in the parent document,
// outside the `BlockCanvas` iframe. The same stylesheets are injected
// *into* the iframe separately via `canvas-styles.ts` (#347), because
// the iframe document doesn't inherit the parent's Vite-injected
// `<style>` tags.
import '@wordpress/components/build-style/style.css';
import '@wordpress/block-editor/build-style/style.css';
import '@wordpress/block-editor/build-style/content.css';
import '@wordpress/block-library/build-style/style.css';
import '@wordpress/block-library/build-style/editor.css';

import './editor-app.css';
// Loaded last so DaisyUI-driven custom properties win the cascade against
// the `@wordpress/*` stylesheets above (M8 · #318).
import './visual-editor-theme.css';

export type { PostStatus, FeaturedImageValue, AuthorOption, DocumentSupports };

let blocksRegistered = false;

function registerOnce(): void {
    if (blocksRegistered) {
        return;
    }

    bootI18n();
    ensureMediaBridgeFilter();
    // Install the contrast-checker suppression filter before blocks
    // register so it reaches every block at registration time.
    disableContrastCheckerOnBlocks();
    registerContrastWarning();
    registerSyncedPatternIndicator();
    // #814 — surface `core/navigation`'s Block spacing in the canvas.
    registerNavigationBlockGap();
    // #977 — `core/navigation`'s "Collapse below" control + canvas preview.
    registerNavigationCollapseBreakpoint();
    // #1229 — the navigation link / submenu Icon control + canvas preview.
    registerNavigationItemIcon();
    // #649 — register the background-controls BlockEdit HOC FIRST so
    // it wraps innermost. `@wordpress/hooks` composes filters in
    // registration order, so the LAST-registered HOC wraps outermost;
    // registering background-controls before the responsive + state
    // HOCs below makes those wrap around it, which means the
    // `context.attributes` this HOC hands to filter callbacks is the
    // breakpoint-merged / state-resolved view — not the raw idle
    // attributes — and `context.setAttributes` routes writes through
    // the responsive/state wrappers.
    registerBackgroundControls();
    // #487 — register the responsive feature filters BEFORE blocks load
    // so opted-in blocks pick up the auto-injected `responsive`
    // attribute at registration time and the BlockEdit HOC wraps every
    // edit component on first render.
    registerResponsiveAttribute();
    registerResponsiveAttributesFilter();
    // #488 — register the state feature filters BEFORE blocks load so
    // opted-in blocks pick up the auto-injected `states` attribute at
    // registration time and the BlockEdit HOC wraps every edit
    // component on first render.
    registerStateAttribute();
    registerStateAttributesFilter();
    registerStateStylesFilters();
    // #489 — register the animation feature filters BEFORE blocks load
    // so opted-in blocks pick up the auto-injected
    // `artisanpackAnimations` attribute at registration time and the
    // BlockEdit HOC drops the AnimationPanel into the inspector on
    // first render.
    registerAnimationsAttribute();
    registerAnimationsPanel();
    // #491 · #492 · #493 — register the block-visibility feature
    // filters BEFORE blocks load so opted-in blocks pick up the
    // auto-injected `artisanpackVisibility` attribute at registration
    // time and the BlockEdit HOC drops the VisibilityPanel into the
    // inspector on first render. Every block opts in by default;
    // blocks that must not be conditionally hidden declare
    // `supports.artisanpackVisibility: false` in their block.json.
    registerVisibilityAttribute();
    registerVisibilityPanel();
    // #805 — preview screen-size rules in the canvas and flag
    // visibility in List View labels.
    registerVisibilityCanvas();
    // #504 — register the bindings sidecar attribute on every block
    // and inject the inspector panel. Runs at editor-bootstrap time so
    // the `bindings` storage key is in every block's schema by the time
    // `registerArtisanPackBlocks()` runs below.
    registerBindingsAttribute();
    registerBindingsPanel();
    // #650 — Dynamic Content editor UX: `{{` autocomplete, token chip
    // decoration, toolbar Token Inserter, and Image DC binding panel.
    registerDynamicContent();
    // #490 — register the gradient-border feature filters BEFORE
    // blocks load so the supports-extension fires at registration
    // time (extending opted-in blocks' state/responsive routing lists
    // automatically) and the BlockEdit HOC wraps every edit component
    // on first render.
    registerGradientBorders();
    registerBoxShadows();
    registerPositioning();
    // #881 — block effects + Custom CSS (attribute, panel, canvas preview).
    registerEffects();
    // #717 — register the inline-icon RichText format so authors can drop
    // an icon at the caret inside any editable rich-text field (headings,
    // paragraphs, buttons, list items, captions). Runs before blocks so
    // the format's toolbar button is available the first time any
    // RichText renders.
    registerInlineIconFormat();
    // #662 — swap the built-in `core/link` edit for a Dynamic-Content-aware
    // one so the inline RichText link popover (paragraphs, headings, list
    // items) gets a "Dynamic Content" tab. Runs after `@wordpress/format-
    // library`'s side-effect import (top of file) has registered core/link,
    // so the unregister-then-reregister swap finds it.
    registerDynamicLinkFormat();
    // I7 (#415): register all artisanpack/* blocks and set the default
    // block to artisanpack/paragraph. Core blocks are no longer loaded.
    registerArtisanPackBlocks();
    // #876 — theme block style variations into the Styles picker.
    registerThemeBlockStyles();
    blocksRegistered = true;
}

const VALID_STATUSES: readonly PostStatus[] = [
    'draft',
    'pending',
    'scheduled',
    'published',
    'private',
];

function normalizeStatus(value: string | undefined): PostStatus {
    if (value !== undefined) {
        const match = VALID_STATUSES.find((status) => status === value);

        if (match !== undefined) {
            return match;
        }
    }

    return 'draft';
}

export interface MetadataChange {
    title: string;
    slug: string;
    status: PostStatus;
    excerpt: string;
    featuredImage: FeaturedImageValue | null;
    authorId: number | string | null;
    commentsOpen: boolean;
    /** Selected category ids — surfaced for `documentType === 'post'`. */
    categories: ReadonlyArray<number>;
    /** Selected tag ids — surfaced for `documentType === 'post'`. */
    tags: ReadonlyArray<number>;
    /** Parent page id; `null` clears the relationship. Page-only. */
    parent: number | null;
    /** Page menu_order. Page-only. */
    menuOrder: number;
    /** Theme template slug applied to this page. Page-only. */
    template: string;
}

export interface EditorAppProps {
    apiBase: string;
    resource: string;
    id: string;
    initialTitle?: string;
    initialSlug?: string;
    initialStatus?: PostStatus | string;
    initialExcerpt?: string;
    initialFeaturedImage?: FeaturedImageValue | null;
    initialAuthorId?: number | string | null;
    initialCommentsOpen?: boolean;
    initialCategories?: ReadonlyArray<number>;
    initialTags?: ReadonlyArray<number>;
    initialParent?: number | null;
    initialMenuOrder?: number;
    initialTemplate?: string;
    /**
     * ISO-8601 timestamp when the record was created (#639). Passed
     * verbatim to the fresh-content detection hook that gates the
     * page-pattern modal from auto-opening on already-saved pages.
     */
    initialCreatedAt?: string;
    /**
     * ISO-8601 timestamp when the record was last updated (#639).
     * See {@link initialCreatedAt}.
     */
    initialUpdatedAt?: string;
    /**
     * Post-type slug the page-pattern modal scopes its fetch to. Takes
     * precedence over the `posts` / `pages` mapping so hosts can opt
     * custom content types (e.g. `package`) into the modal without
     * enrolling them in the core-data entity wrap.
     */
    patternPostType?: string;
    authorOptions?: ReadonlyArray<AuthorOption>;
    supports?: DocumentSupports;
    previewUrl?: string | null;
    onMetadataChange?: (change: MetadataChange) => void;
    /**
     * Serialised breakpoint registry (#617). When present, hydrated
     * via `registryFromSnapshot()` and passed to `TopBar` as
     * `viewportRegistry` so host-configured `label` and
     * `previewWidthPx` overrides reach the viewport switcher.
     */
    breakpoints?: BreakpointRegistrySnapshot | null;
    /**
     * Path the site editor SPA is mounted at, for the composed view's
     * **Edit template ↗** link (#623). Omit to use the package default
     * mount path; hosts that mount the site editor elsewhere pass theirs.
     */
    siteEditorRouteBase?: string;
    /**
     * Role list surfaced to the Block Visibility "User Role" rule
     * panel (#492). Each entry is `{ slug, label }`; slug is the
     * value persisted into `artisanpackVisibility.userRole.roles`,
     * label is the display string. The host resolves this from its
     * own role system (cms-framework `RoleManager`, Spatie, custom)
     * and passes it through; when omitted, the panel renders the
     * "No roles registered" hint.
     */
    visibilityRoles?: Array<{ slug: string; label: string }>;
}

export { entityTypeForResource } from './entity-type';

/** Undo/redo availability, the only history state that renders. */
interface UndoAvailability {
    readonly canUndo: boolean;
    readonly canRedo: boolean;
}

/** The second argument `BlockEditorProvider` passes to `onChange` / `onInput`. */
interface BlockChangeMeta {
    readonly selection?: HistorySelection;
}

const NO_UNDO: UndoAvailability = { canUndo: false, canRedo: false };

export function EditorApp(props: EditorAppProps): JSX.Element {
    registerOnce();

    // #504 — push the current editor's apiBase + resource + record id
    // into the bindings module so the inspector panel resolves its
    // API calls, its picker, and the live canvas overlay against the
    // right parent record.
    //
    // #622 — the composed view renders template-chrome bindings
    // consumers (`core/post-title`, `core/post-author`, `core/post-date`,
    // `core/post-featured-image`, and any other bound blocks) inside
    // this same context, so they resolve against the *current* content
    // item — not against the template's own sample data.
    // Both the set and the teardown live in the effect. Writing a module
    // global during render is unsafe under concurrent rendering, and
    // pairing a render-phase write with an effect cleanup left the context
    // at `(null, null)` after StrictMode's synthetic remount — the panel
    // then resolved against nothing.
    useEffect(() => {
        setBindingsApiConfig({ apiBase: props.apiBase });
        setBindingsResourceContext(props.resource ?? null, props.id ?? null);

        // #622 — clear on unmount so a subsequent editor mount for a
        // different resource doesn't inherit stale sentinel state.
        return (): void => {
            setBindingsResourceContext(null, null);
        };
    }, [props.apiBase, props.resource, props.id]);

    return (
        <ToastProvider>
            <EditorAppShell {...props} />
        </ToastProvider>
    );
}

function EditorAppShell(props: EditorAppProps): JSX.Element {
    const {
        initialTitle = '',
        initialSlug = '',
        initialStatus,
        initialExcerpt = '',
        initialFeaturedImage = null,
        initialAuthorId = null,
        initialCommentsOpen = true,
        initialCategories,
        initialTags,
        initialParent = null,
        initialMenuOrder = 0,
        initialTemplate = '',
        authorOptions,
        supports,
        previewUrl = null,
        onMetadataChange,
    } = props;

    const themedSettings = useThemedEditorSettings({ apiBase: props.apiBase });

    const documentType = entityTypeForResource(props.resource);
    const patternPostType = patternPostTypeForResource(
        props.resource,
        props.patternPostType
    );
    // Validate against a whole-digit regex *before* parsing so malformed
    // ids like "42abc" don't silently promote to 42 — the EntityProvider
    // wrap below would otherwise fetch the wrong entity record.
    const numericId = useMemo<number | null>(
        () => (/^\d+$/.test(props.id) ? Number.parseInt(props.id, 10) : null),
        [props.id]
    );

    // G4a: thread the entity identity (kind/name/id) through the
    // persistence layer so sidebar metadata edits and post-title block
    // edits round-trip via the G3 entity endpoint after the block save.
    // Bypasses for non-cms-framework resources (custom HasBlockContent
    // models without a shim entity registration) — the persistence loop
    // skips the metadata flush when `entity` is null.
    const entityIdentity = useMemo(
        () =>
            documentType !== null && numericId !== null
                ? { kind: 'postType', name: documentType, id: numericId }
                : null,
        [documentType, numericId]
    );

    // #992 — custom content types have no G3 entity endpoint, so the
    // canvas gets a client-only entity seeded from the dataset props
    // instead. `canvasEntity` is what the post-* blocks read and edit;
    // `entityIdentity` above stays posts/pages-only. Custom entries
    // save their title/excerpt through the generic `entry` endpoint
    // instead — see `persistenceEntity` below.
    const customEntryPostType =
        documentType === null
            ? customEntryPostTypeForResource(props.resource, props.patternPostType)
            : null;
    const customEntryIdentity = useMemo<CurrentEntryIdentity | null>(() => {
        if (customEntryPostType === null || numericId === null) {
            return null;
        }

        const identity: CurrentEntryIdentity = {
            kind: 'postType',
            name: customEntryPostType,
            id: numericId,
        };

        // Seeded during render, before any block reads the record — see
        // `seedCurrentEntryRecord`. Idempotent across re-renders; the
        // dataset props only seed the first record, later changes flow
        // through entity edits.
        seedCurrentEntryRecord(identity, {
            title: initialTitle,
            excerpt: initialExcerpt,
        });

        return identity;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [customEntryPostType, numericId]);
    const canvasEntity = useMemo<CurrentEntryIdentity | null>(
        () =>
            entityIdentity !== null
                ? { kind: 'postType', name: entityIdentity.name, id: entityIdentity.id }
                : customEntryIdentity,
        [entityIdentity, customEntryIdentity]
    );

    // The entity whose staged edits the persistence loop flushes: the
    // G3 entity for posts/pages, or the custom entry routed to the
    // title/excerpt `entry` endpoint (#992). Hosts that pass
    // `onMetadataChange` already persist metadata themselves, so their
    // custom entries skip the endpoint rather than writing twice.
    const savesCustomEntry = onMetadataChange === undefined;
    const persistenceEntity = useMemo<EntityIdentity | null>(
        () =>
            entityIdentity !== null
                ? entityIdentity
                : customEntryIdentity !== null && savesCustomEntry
                    ? { ...customEntryIdentity, endpoint: 'entry' }
                    : null,
        [entityIdentity, customEntryIdentity, savesCustomEntry]
    );

    // Memoized block context value. Stable reference across editor-app
    // re-renders (e.g. on entity-edit dispatches) so `BlockContextProvider`
    // doesn't fan out a new context object to every block on every render
    // — the cascading `Edit` re-renders that follows clobbers the
    // block-editor's selection state, leaving the inspector's "Block" tab
    // stuck on its empty placeholder mid-edit.
    const blockContextValue = useMemo(
        () =>
            canvasEntity !== null
                ? { postType: canvasEntity.name, postId: canvasEntity.id }
                : null,
        [canvasEntity]
    );

    const {
        blocks,
        loadStatus,
        saveStatus,
        loadError,
        saveError,
        lastSavedAt,
        onBlocksChange,
        queueBlocksForSave,
        queueMetadataForSave,
        flush,
    } = usePersistence({ ...props, entity: persistenceEntity });
    const blocksRef = useRef<BlockInstance[]>(blocks);
    blocksRef.current = blocks;

    const { editEntityRecord } = useDispatch('core') as {
        editEntityRecord?: (
            kind: string,
            name: string,
            id: number,
            edits: Record<string, unknown>
        ) => void;
    };

    /**
     * Stages a metadata edit on the core-data entity record (when the
     * editor is mounted against a cms-framework Post/Page) and schedules
     * the debounced metadata flush. Sidebar handlers below call this
     * alongside their `setLocalState` mirror so the canvas's
     * `useEntityProp`-driven blocks (e.g. `core/post-title`) and the
     * inspector share a single source of truth on save.
     */
    const stageEntityEdit = useCallback(
        (field: string, value: unknown): void => {
            if (canvasEntity === null || editEntityRecord === undefined) {
                return;
            }

            // #992 — a custom entry's record only carries title and
            // excerpt, the two fields its `entry` endpoint saves. Its
            // other metadata still reaches the host through
            // `onMetadataChange`.
            if (entityIdentity === null && field !== 'title' && field !== 'excerpt') {
                return;
            }

            editEntityRecord(
                canvasEntity.kind,
                canvasEntity.name,
                canvasEntity.id,
                { [field]: value }
            );

            if (persistenceEntity !== null) {
                queueMetadataForSave();
            }
        },
        [canvasEntity, entityIdentity, persistenceEntity, editEntityRecord, queueMetadataForSave]
    );

    // Watches the entity edits bag. Blocks rendered inside the canvas
    // (e.g. `core/post-title` typing into a `PlainText`) call
    // `editEntityRecord` directly through `useEntityProp`'s setter — they
    // never reach `stageEntityEdit`. Subscribing here picks up those
    // edits and re-arms the metadata-save debounce so block-level
    // metadata edits round-trip on the same cycle as sidebar edits.
    const stagedEntityEdits = useSelect(
        (select) => {
            if (persistenceEntity === null) {
                return null;
            }

            const store = select('core') as
                | {
                      getEntityRecordEdits?: (
                          kind: string,
                          name: string,
                          id: number
                      ) => Record<string, unknown> | null;
                  }
                | undefined;

            return (
                store?.getEntityRecordEdits?.(
                    persistenceEntity.kind,
                    persistenceEntity.name,
                    persistenceEntity.id
                ) ?? null
            );
        },
        [persistenceEntity]
    );

    useEffect(() => {
        if (
            stagedEntityEdits !== null
            && Object.keys(stagedEntityEdits).length > 0
        ) {
            queueMetadataForSave();
        }
    }, [stagedEntityEdits, queueMetadataForSave]);

    useSaveNotifications({
        saveStatus,
        saveErrorMessage: saveError?.message ?? null,
    });

    const mainHeadingId = useId();
    const [title, setTitle] = useState<string>(initialTitle);
    const [slug, setSlug] = useState<string>(initialSlug);
    const [status, setStatus] = useState<PostStatus>(
        normalizeStatus(typeof initialStatus === 'string' ? initialStatus : undefined)
    );
    const [excerpt, setExcerpt] = useState<string>(initialExcerpt);
    const [featuredImage, setFeaturedImage] = useState<FeaturedImageValue | null>(
        initialFeaturedImage
    );
    const [authorId, setAuthorId] = useState<number | string | null>(initialAuthorId);
    const [commentsOpen, setCommentsOpen] = useState<boolean>(initialCommentsOpen);
    const [categories, setCategories] = useState<ReadonlyArray<number>>(
        initialCategories ?? []
    );
    const [tags, setTags] = useState<ReadonlyArray<number>>(initialTags ?? []);
    const [parent, setParent] = useState<number | null>(initialParent);
    const [menuOrder, setMenuOrder] = useState<number>(initialMenuOrder);
    const [template, setTemplate] = useState<string>(initialTemplate);
    const [inserterOpen, setInserterOpen] = useState<boolean>(false);
    const [inspectorOpen, setInspectorOpen] = useState<boolean>(true);
    const [shortcutsOpen, setShortcutsOpen] = useState<boolean>(false);
    // #639 — page-pattern modal state. Auto-opens on first-load for
    // fresh records with no persisted content and at least one
    // applicable pattern; the user can also open it manually via the
    // top-bar button. Dismissing clears both `patternModalOpen` and
    // `patternModalDismissed` so the auto-open path doesn't re-fire
    // within a single session.
    const [patternModalOpen, setPatternModalOpen] = useState<boolean>(false);
    const [patternModalDismissed, setPatternModalDismissed] = useState<boolean>(false);
    const [pagePatterns, setPagePatterns] = useState<readonly PatternRecord[]>([]);
    const [pagePatternsLoading, setPagePatternsLoading] = useState<boolean>(true);
    const [pagePatternsError, setPagePatternsError] = useState<string | null>(null);
    const [templateOptions, setTemplateOptions] = useState<readonly TemplateOption[]>([]);
    // #620 — Composed-view toggle. Ephemeral: every editor mount starts
    // in `content` mode; the applied-template fetch (#621) is only
    // triggered on the first flip to `with-template`.
    const [viewMode, setViewMode] = useState<ViewMode>('content');
    // #617 — viewport preset selection resizes the canvas frame.
    // The shared hook holds the `null | positive-int` slot and the
    // `onViewportChange` callback so post + site editors can't
    // drift on the base-vs-named-preset contract.
    const { canvasPreviewWidthPx, handleViewportChange } = useCanvasPreviewWidth();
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
    // Publish the hydrated breakpoint list, with widths, to the
    // Visibility panel so its Screen Size subsection offers the device
    // keys (Mobile ≤767 / Tablet ≤1023, hidden via max-width) plus a
    // Desktop shortcut, and still renders legacy min-width keys that
    // saved content uses (#974).
    useEffect(() => {
        setVisibilityBreakpoints([
            ...viewportRegistry.devicePrefixes().flatMap((key: string) => {
                const maxWidthPx = viewportRegistry.maxWidth(key);

                return typeof maxWidthPx === 'number'
                    ? [{ key, label: viewportRegistry.label(key), maxWidthPx }]
                    : [];
            }),
            ...viewportRegistry.legacyPrefixes().flatMap((key: string) => {
                const minWidthPx = viewportRegistry.get(key);

                return typeof minWidthPx === 'number'
                    ? [{ key, label: viewportRegistry.label(key), minWidthPx }]
                    : [];
            }),
        ]);
    }, [viewportRegistry]);
    // Publish the host-supplied role list to the Visibility panel's
    // User Role subsection (#492). When the prop is omitted the panel
    // renders the "No roles registered" hint the user can act on.
    useEffect(() => {
        setVisibilityRoles(props.visibilityRoles ?? []);
    }, [props.visibilityRoles]);
    // Undo history (see `editor-history.ts`). It lives in a ref because
    // `onInput` records typing on every keystroke, and re-rendering the
    // editor per keystroke is what `handleInput` below must avoid. Only
    // the undo/redo availability is state, and it changes rarely.
    const historyRef = useRef<EditorHistory>(EMPTY_EDITOR_HISTORY);
    const [undoAvailability, setUndoAvailability] = useState<UndoAvailability>(NO_UNDO);
    // The tree an undo or redo restored, with its selection.
    // `BlockEditorProvider` applies `selection` whenever it resets to a
    // tree it didn't emit, so the selection is only forwarded while
    // `blocks` is still that exact tree; a later reset (a pattern insert,
    // say) must not reapply an old caret.
    const [restored, setRestored] = useState<{
        readonly blocks: BlockInstance[];
        readonly selection?: HistorySelection;
    } | null>(null);

    const currentMetadata = useMemo(
        (): MetadataChange => ({
            title,
            slug,
            status,
            excerpt,
            featuredImage,
            authorId,
            commentsOpen,
            categories,
            tags,
            parent,
            menuOrder,
            template,
        }),
        [
            authorId,
            categories,
            commentsOpen,
            excerpt,
            featuredImage,
            menuOrder,
            parent,
            slug,
            status,
            tags,
            template,
            title,
        ]
    );

    const emitMetadata = useCallback(
        (next: Partial<MetadataChange>): void => {
            if (onMetadataChange === undefined) {
                return;
            }

            onMetadataChange({
                ...currentMetadata,
                ...next,
            });
        },
        [currentMetadata, onMetadataChange]
    );

    // #992 — two-way title / excerpt sync. The Post Title / Post Excerpt
    // blocks stage edits on the entity record through `useEntityProp`;
    // mirror them into the document fields (and out to the host). The
    // record edit is already staged, so nothing is re-staged here and
    // the metadata save still fires once, from the watcher above. The
    // field handlers below stage onto the same record (the block reads
    // it) and note the value so the mirror doesn't echo it back.
    const mirrorEntryFields = useCallback(
        (changes: Partial<Record<MirroredEntryField, string>>): void => {
            if (changes.title !== undefined) {
                setTitle(changes.title);
            }

            if (changes.excerpt !== undefined) {
                setExcerpt(changes.excerpt);
            }

            emitMetadata(changes);
        },
        [emitMetadata]
    );

    const noteFieldEdit = useEntryFieldMirror(
        canvasEntity,
        { title, excerpt },
        mirrorEntryFields
    );

    const handleTitleChange = useCallback(
        (value: string): void => {
            setTitle(value);
            emitMetadata({ title: value });
            noteFieldEdit('title', value);
            stageEntityEdit('title', value);
        },
        [emitMetadata, noteFieldEdit, stageEntityEdit]
    );

    const handleSlugChange = useCallback(
        (value: string): void => {
            setSlug(value);
            emitMetadata({ slug: value });
            stageEntityEdit('slug', value);
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleStatusChange = useCallback(
        (value: PostStatus): void => {
            setStatus(value);
            emitMetadata({ status: value });
            stageEntityEdit('status', value);
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleExcerptChange = useCallback(
        (value: string): void => {
            setExcerpt(value);
            emitMetadata({ excerpt: value });
            noteFieldEdit('excerpt', value);
            stageEntityEdit('excerpt', value);
        },
        [emitMetadata, noteFieldEdit, stageEntityEdit]
    );




    const handleFeaturedImageChange = useCallback(
        (value: FeaturedImageValue | null): void => {
            setFeaturedImage(value);
            emitMetadata({ featuredImage: value });
            // The G3 endpoint's WP-shape envelope expects
            // `featured_media: <id|null>`, not the host's
            // `{id, url, alt}` blob.
            stageEntityEdit('featured_media', value === null ? null : value.id);
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleAuthorChange = useCallback(
        (value: number | string | null): void => {
            setAuthorId(value);
            emitMetadata({ authorId: value });
            // WP-shape entity field is `author`, scalar id.
            stageEntityEdit(
                'author',
                typeof value === 'string' && value !== '' && /^\d+$/.test(value)
                    ? Number.parseInt(value, 10)
                    : (value as number | null)
            );
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleCommentsOpenChange = useCallback(
        (value: boolean): void => {
            setCommentsOpen(value);
            emitMetadata({ commentsOpen: value });
            // `comments_open` isn't part of the V1 UpdatePostRequest
            // surface, so we don't stage it on the entity record. Hosts
            // that wire a comments column persist it through
            // `onMetadataChange` until the entity adapter formalizes it.
        },
        [emitMetadata]
    );

    const handleCategoriesChange = useCallback(
        (value: ReadonlyArray<number>): void => {
            setCategories(value);
            emitMetadata({ categories: value });
            stageEntityEdit('categories', [...value]);
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleTagsChange = useCallback(
        (value: ReadonlyArray<number>): void => {
            setTags(value);
            emitMetadata({ tags: value });
            stageEntityEdit('tags', [...value]);
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleParentChange = useCallback(
        (value: number | null): void => {
            setParent(value);
            emitMetadata({ parent: value });
            stageEntityEdit('parent', value);
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleMenuOrderChange = useCallback(
        (value: number): void => {
            setMenuOrder(value);
            emitMetadata({ menuOrder: value });
            stageEntityEdit('menu_order', value);
        },
        [emitMetadata, stageEntityEdit]
    );

    const handleTemplateChange = useCallback(
        (value: string): void => {
            setTemplate(value);
            emitMetadata({ template: value });
            stageEntityEdit('template', value);
        },
        [emitMetadata, stageEntityEdit]
    );

    const commitHistory = useCallback((next: EditorHistory): void => {
        historyRef.current = next;

        const availability: UndoAvailability = {
            canUndo: historyCanUndo(next),
            canRedo: historyCanRedo(next),
        };

        setUndoAvailability((current) =>
            current.canUndo === availability.canUndo && current.canRedo === availability.canRedo
                ? current
                : availability
        );
    }, []);

    // The tree the editor loaded is the history's baseline, so the first
    // edit after load can be undone.
    const baselineEntry = useCallback((): HistoryEntry => ({ blocks: blocksRef.current }), []);

    const handleInput = useCallback(
        (next: BlockInstance[], meta?: BlockChangeMeta): void => {
            // `onInput` fires on intermediate, non-persistent changes —
            // color-picker drag frames, mid-typing rich-text updates, etc.
            // Calling `setBlocks(next)` here re-renders the entire editor
            // tree (TopBar, InspectorSidebar, BlockInspector panels) on
            // every frame, which triggers a runaway layout-effect cascade
            // inside Gutenberg's block-support hooks and crashes the
            // block with "Maximum update depth exceeded" (#343 A1, #347).
            //
            // The block-editor store already has the latest tree from
            // the dispatch that triggered this callback, so the canvas
            // stays in sync without our mirror. We only need to queue a
            // debounced save and record the change in the undo history.
            //
            // Invariant: letting the `value` prop go stale between
            // commits is SAFE. `use-block-sync` only reacts to
            // reference-changes of `controlledBlocks` (its effect deps
            // are `[controlledBlocks, clientId]`); when `value` doesn't
            // change, the sync effect is a no-op and the internal
            // store keeps itself consistent. Any attempt to "mirror"
            // per-frame into a transient state reintroduces the
            // cascade we're explicitly avoiding — there's no React
            // pattern that feeds a reactive `value` prop without
            // triggering a render.
            //
            // The history is safe to update here: it lives in a ref and
            // only re-renders when undo or redo availability flips, so a
            // run of typing becomes its own undo level.
            commitHistory(
                recordInput(historyRef.current, { blocks: next, selection: meta?.selection }, baselineEntry())
            );
            queueBlocksForSave(next);
        },
        [baselineEntry, commitHistory, queueBlocksForSave]
    );

    const handleChange = useCallback(
        (next: BlockInstance[], meta?: BlockChangeMeta): void => {
            commitHistory(
                recordChange(historyRef.current, { blocks: next, selection: meta?.selection }, baselineEntry())
            );
            onBlocksChange(next);
        },
        [baselineEntry, commitHistory, onBlocksChange]
    );

    // #621/#655 — composed-view wiring.
    //
    // The block canvas stays exactly as it is: raw content, one
    // BlockEditorProvider, one tree, the existing persistence loop. The
    // template's chrome renders as inert block previews *inside* the same
    // iframe (see `chrome-blocks.tsx`), each mounting its own isolated
    // block-editor store. Nothing here touches the content provider's
    // `value`, so selection, undo history, and unsaved-changes survive a
    // toggle by construction — which is what the earlier composed-tree
    // approach could not manage without freezing the editor.
    const appliedTemplateState = useAppliedTemplate({
        apiBase: props.apiBase,
        resource: props.resource,
        id: props.id,
        // Passing the live `template` state (not the persisted value) keys
        // the hook's cache on the current selection and rides along on the
        // request, so switching templates in the document panel re-resolves
        // the preview immediately instead of waiting on the debounced save.
        //
        // Only pages surface the template control (see the document panel's
        // `onTemplateChange` gate), so only pages have a selection worth
        // overriding with. Elsewhere `template` stays `''` — the explicit
        // "selection cleared" sentinel — which made the endpoint answer
        // `missing/empty` for every post and custom resource, so their
        // persisted template could never resolve. `undefined` sends no
        // param and lets the server read the stored value.
        template: documentType === 'page' ? template : undefined,
        enabled: viewMode === 'with-template',
    });

    // #624 — announce a fallback once per toggle-on event. Lives beside the
    // selection below rather than inside it because the selection is a
    // `useMemo` and firing a toast from one would be a render side effect.
    useComposedFallbackToast({
        viewMode,
        state: appliedTemplateState,
        template: documentType === 'page' ? template : undefined,
    });

    const composedChrome: {
        header: readonly BlockInstance[];
        footer: readonly BlockInstance[];
        templateName: string;
        /** `null` on the fallback — nothing for the ribbon to link to. */
        templateSlug: string | null;
        isFallback: boolean;
        slotFound: boolean;
    } | null = useMemo(() => {
        if (viewMode !== 'with-template') {
            return null;
        }

        // #624 — a missing / unknown / failed template routes to the
        // built-in default tree instead of returning null, so the canvas
        // always has a shape once the toggle is on.
        const selected = selectComposedTemplate(appliedTemplateState);

        if (selected === null) {
            return null;
        }

        const split = splitTemplateAroundContentSlot(
            selected.blocks,
            selected.name
        );

        // Hydrate each side separately. The split clones a wrapper onto
        // both sides when the slot is nested inside it, and hydrating
        // after the split gives each preview store its own clientIds
        // rather than two stores holding the same one.
        return {
            header: hydrateBlocks(split.header),
            footer: hydrateBlocks(split.footer),
            templateName: split.templateName,
            templateSlug: selected.slug,
            isFallback: selected.fallbackReason !== null,
            slotFound: split.slotFound,
        };
    }, [appliedTemplateState, viewMode]);

    // Deliberately never disabled. Disabling on `loading` meant a request
    // that never settled left the author stuck in composed view with no way
    // back — and flipping back to `content` is always safe, since
    // `composedChrome` is null while loading anyway.
    const viewModeDisabledReason: string | null = null;

    // Standing explanation of what the composed canvas is showing. The
    // #624 toast announces a fallback the moment it happens; this notice
    // is what an author still sees a minute later, once the toast has
    // auto-dismissed and the canvas is all that's left.
    const composedNotice: {
        tone: 'info' | 'warning' | 'error';
        message: string;
    } | null =
        useMemo(() => {
            if (viewMode !== 'with-template') {
                return null;
            }

            // #624 — composing against the built-in default template. Say
            // so plainly: the canvas otherwise looks like a real (and very
            // plain) template resolved successfully.
            const fallback = composedFallbackNotice(appliedTemplateState);

            if (fallback !== null) {
                return fallback;
            }

            // Resolved, but the template never says where content goes, so
            // the split put all of it above the canvas. Say so rather than
            // let the author read the position as meaningful.
            if (composedChrome !== null && !composedChrome.slotFound) {
                return {
                    tone: 'warning',
                    message: sprintf(
                        /* translators: %s: template name. */
                        __(
                            'The template “%s” has no content area, so your content is shown below the whole template.',
                            TEXT_DOMAIN
                        ),
                        composedChrome.templateName
                    ),
                };
            }

            // Composed view is working. Say once, up front, that the
            // surrounding chrome is a preview — the template areas render
            // as real blocks but are inert (`useDisabled()` in
            // `ChromeBlocks`), and without a word for it an author reading
            // a header they can't click assumes the editor is broken.
            // Stated here rather than labelled on each region so the
            // canvas still reads as the page it's previewing.
            if (composedChrome !== null) {
                return {
                    tone: 'info',
                    message: sprintf(
                        /* translators: %s: template name. */
                        __(
                            'Previewing the “%s” template. Only your content is editable here — the surrounding template areas are edited in the site editor.',
                            TEXT_DOMAIN
                        ),
                        composedChrome.templateName
                    ),
                };
            }

            return null;
        }, [appliedTemplateState, composedChrome, viewMode]);

    const applyHistoryStep = useCallback(
        (step: HistoryStep | null): void => {
            if (step === null) {
                return;
            }

            commitHistory(step.history);

            // A fresh array, because undoing uncommitted typing restores
            // the tree the provider already holds as `value`; the same
            // reference wouldn't make it reset its store. `onBlocksChange`
            // stores the array as given, so it also identifies the tree
            // the selection belongs to.
            const restoredBlocks = [...step.entry.blocks];

            setRestored({ blocks: restoredBlocks, selection: step.entry.selection });
            onBlocksChange(restoredBlocks);
        },
        [commitHistory, onBlocksChange]
    );

    const handleUndo = useCallback((): void => {
        applyHistoryStep(historyUndo(historyRef.current));
    }, [applyHistoryStep]);

    const handleRedo = useCallback((): void => {
        applyHistoryStep(historyRedo(historyRef.current));
    }, [applyHistoryStep]);

    // #639 — fetch page-scope patterns whenever the mounted post-type
    // context changes. `patternPostType` is the WP-style singular slug
    // (`page`, `post`, or a host-supplied custom type); when it's null
    // (custom HasBlockContent models the host didn't opt in), we skip
    // the fetch and the modal stays closed.
    useEffect(() => {
        if (patternPostType === null) {
            setPagePatterns([]);
            setPagePatternsLoading(false);
            return;
        }

        let cancelled = false;

        setPagePatternsLoading(true);
        setPagePatternsError(null);

        // Scope the modal fetch to theme-source patterns only. The
        // page-pattern-inserter is a page-starter picker; user-created
        // snippet patterns (`source: 'user'`, saved via "Convert to
        // pattern" in the sidebar) belong to the block inserter panel,
        // not the whole-page modal. Filtering server-side keeps the
        // modal grid focused on layouts a developer or theme deliberately
        // shipped as starters.
        listPatterns(
            { apiBase: props.apiBase },
            { postType: patternPostType, source: 'theme', perPage: 100 }
        )
            .then((records) => {
                if (cancelled) {
                    return;
                }

                // Tighten the server's permissive `?post_type=` filter
                // client-side so unscoped patterns (which the sidebar
                // block-inserter treats as "library of everything")
                // don't leak into the whole-page modal. See the helper
                // for the seed carve-out.
                setPagePatterns(filterModalPatterns(records, patternPostType));
                setPagePatternsLoading(false);
            })
            .catch((error: unknown) => {
                if (cancelled) {
                    return;
                }

                setPagePatterns([]);
                setPagePatternsLoading(false);
                setPagePatternsError(
                    error instanceof PatternsApiError
                        ? error.message
                        : __('Failed to load patterns.', TEXT_DOMAIN)
                );
            });

        return () => {
            cancelled = true;
        };
    }, [patternPostType, props.apiBase]);

    // #639 — fetch the site-editor template list once per mount so the
    // modal's template selector has entries to render. Templates are
    // free-form theme templates; when the fetch fails or returns nothing,
    // the selector row is suppressed (falsy `templateOptions`).
    useEffect(() => {
        if (documentType !== 'page') {
            // Only pages carry a `template` field today; skip the fetch
            // for other post types so we don't ship a selector the caller
            // has no persistence path for.
            setTemplateOptions([]);
            return;
        }

        let cancelled = false;

        listEntities({ apiBase: props.apiBase }, 'template', { perPage: 100 })
            .then((records) => {
                if (cancelled) {
                    return;
                }

                const options: TemplateOption[] = [
                    {
                        slug: '',
                        label: __('Default template', TEXT_DOMAIN),
                    },
                ];

                for (const record of records) {
                    options.push({
                        slug: record.slug,
                        label:
                            record.title.rendered && record.title.rendered.trim() !== ''
                                ? record.title.rendered
                                : record.slug,
                        source: __('Theme', TEXT_DOMAIN),
                    });
                }

                setTemplateOptions(options);
            })
            .catch(() => {
                if (cancelled) {
                    return;
                }

                // A failed template fetch shouldn't block the pattern
                // grid from rendering — silently drop back to "no
                // selector" so the modal still works.
                setTemplateOptions([]);
            });

        return () => {
            cancelled = true;
        };
    }, [documentType, props.apiBase]);

    // #639 — the auto-open trigger. Fires exactly once when all of the
    // following hold: the initial load has completed, the record has
    // never been saved AND has no content, at least one pattern
    // applies to the current post-type context, and the user hasn't
    // already dismissed the modal in this session.
    const isFreshCanvas = useFreshContentDetection({
        blocks,
        createdAt: props.initialCreatedAt,
        updatedAt: props.initialUpdatedAt,
        loadStatus,
    });

    useEffect(() => {
        if (patternModalDismissed) {
            return;
        }

        if (!isFreshCanvas) {
            return;
        }

        if (pagePatternsLoading) {
            return;
        }

        if (pagePatterns.length === 0) {
            // Zero patterns registered for this post type — the auto-open
            // path is suppressed so users aren't invited into an empty
            // modal. Toolbar re-open still works.
            return;
        }

        setPatternModalOpen(true);
    }, [
        isFreshCanvas,
        pagePatterns.length,
        pagePatternsLoading,
        patternModalDismissed,
    ]);

    const handleCloseModal = useCallback((): void => {
        setPatternModalOpen(false);
        setPatternModalDismissed(true);
    }, []);

    const handleOpenModal = useCallback((): void => {
        setPatternModalOpen(true);
    }, []);

    // Insert the pattern's block tree into the canvas. An empty tree
    // (e.g. the `Blank` seed) is a no-op — same semantics as WordPress's
    // "Start blank" affordance.
    //
    // Gated on `loadStatus === 'ready'` so users can't drop pattern
    // blocks into an entity whose initial fetch is still in flight or
    // has errored — the debounced save would otherwise race the load
    // and clobber the real content once it lands.
    const handleInsertPatternBlocks = useCallback(
        (patternBlocks: readonly BlockInstance[]): void => {
            if (patternBlocks.length === 0) {
                return;
            }

            if (loadStatus !== 'ready') {
                return;
            }

            // Push through the same `onChange` path a real edit would
            // take so history + persistence pick up the insertion.
            handleChange([...patternBlocks]);
        },
        [handleChange, loadStatus]
    );

    // Expose the manual-open button when the fetch has settled AND
    // either at least one pattern applies to this post type OR the
    // fetch itself failed (the modal surfaces the error so users get
    // a chance to retry / diagnose instead of the feature silently
    // disappearing). Zero-pattern success case still suppresses the
    // button, matching the auto-open suppression for zero-pattern
    // contexts. Also gated on `loadStatus === 'ready'` so users can't
    // insert pattern blocks into an entity that hasn't loaded — that
    // would race the persistence loop's initial fetch and clobber the
    // real content once it lands.
    const patternModalTriggerAvailable =
        loadStatus === 'ready'
        && !pagePatternsLoading
        && (pagePatterns.length > 0 || pagePatternsError !== null);

    const handleToggleInserter = useCallback((): void => {
        setInserterOpen((open) => !open);
    }, []);

    const handleToggleInspector = useCallback((): void => {
        setInspectorOpen((open) => !open);
    }, []);

    const handleShowShortcuts = useCallback((): void => {
        setShortcutsOpen(true);
    }, []);

    // #620 — flip the ephemeral composed-view state. Presentational only:
    // #621 owns the actual composition of the template around the canvas.
    const handleViewModeChange = useCallback((next: ViewMode): void => {
        setViewMode(next);
    }, []);

    const handleCloseShortcuts = useCallback((): void => {
        setShortcutsOpen(false);
    }, []);

    const topBar = useMemo(
        () => (
            <TopBar
                saveStatus={saveStatus}
                contentLoaded={loadStatus === 'ready'}
                lastSavedAt={lastSavedAt}
                saveErrorMessage={saveError?.message ?? null}
                canUndo={undoAvailability.canUndo}
                canRedo={undoAvailability.canRedo}
                onUndo={handleUndo}
                onRedo={handleRedo}
                isInserterOpen={inserterOpen}
                isInspectorOpen={inspectorOpen}
                onToggleInserter={handleToggleInserter}
                onToggleInspector={handleToggleInspector}
                previewUrl={previewUrl}
                onSave={flush}
                onShowKeyboardShortcuts={handleShowShortcuts}
                onViewportChange={handleViewportChange}
                viewportRegistry={viewportRegistry}
                onOpenPatternModal={
                    patternModalTriggerAvailable ? handleOpenModal : undefined
                }
                viewMode={viewMode}
                onViewModeChange={handleViewModeChange}
                viewModeDisabledReason={viewModeDisabledReason}
            />
        ),
        [
            flush,
            handleOpenModal,
            handleRedo,
            handleShowShortcuts,
            handleToggleInserter,
            handleToggleInspector,
            handleUndo,
            handleViewModeChange,
            handleViewportChange,
            undoAvailability,
            inserterOpen,
            inspectorOpen,
            lastSavedAt,
            loadStatus,
            patternModalTriggerAvailable,
            previewUrl,
            saveError,
            saveStatus,
            viewMode,
            viewModeDisabledReason,
            viewportRegistry,
        ]
    );

    const shortcutsModal = (
        <KeyboardShortcutsModal
            open={shortcutsOpen}
            onClose={handleCloseShortcuts}
        />
    );

    // #639 — the page-pattern-inserter modal itself. Rendered at the
    // shell level so it overlays the whole editor (including the load
    // / error states below), not just the block-editor tree.
    const pagePatternModal = (
        <PagePatternModal
            open={patternModalOpen}
            onClose={handleCloseModal}
            patterns={pagePatterns}
            onInsertBlocks={handleInsertPatternBlocks}
            templateOptions={templateOptions.length > 0 ? templateOptions : undefined}
            initialTemplate={template}
            onTemplateChange={
                documentType === 'page' ? handleTemplateChange : undefined
            }
            loading={pagePatternsLoading}
            errorMessage={pagePatternsError}
            apiBase={props.apiBase}
        />
    );

    const documentPanels = (
        <DocumentPanels
            status={status}
            slug={slug}
            onStatusChange={handleStatusChange}
            onSlugChange={handleSlugChange}
            authorId={authorId}
            authorOptions={authorOptions}
            onAuthorChange={handleAuthorChange}
            excerpt={excerpt}
            onExcerptChange={handleExcerptChange}
            featuredImage={featuredImage}
            onFeaturedImageChange={handleFeaturedImageChange}
            commentsOpen={commentsOpen}
            onCommentsOpenChange={handleCommentsOpenChange}
            supports={supports}
            documentType={documentType}
            categories={categories}
            onCategoriesChange={
                documentType === 'post' ? handleCategoriesChange : undefined
            }
            tags={tags}
            onTagsChange={documentType === 'post' ? handleTagsChange : undefined}
            parent={parent}
            onParentChange={
                documentType === 'page' ? handleParentChange : undefined
            }
            menuOrder={menuOrder}
            onMenuOrderChange={
                documentType === 'page' ? handleMenuOrderChange : undefined
            }
            template={template}
            onTemplateChange={
                documentType === 'page' ? handleTemplateChange : undefined
            }
        />
    );

    if (loadStatus === 'loading') {
        return (
            <div className="ap-visual-editor__shell" data-state="loading">
                {topBar}
                <p className="ap-visual-editor__status ap-visual-editor__status--loading">
                    {__('Loading content…', TEXT_DOMAIN)}
                </p>
                {shortcutsModal}
                {/*
                 * #639 — pattern modal is intentionally NOT rendered in
                 * the load-in-progress / load-error branches. The
                 * insert handler is gated on `loadStatus === 'ready'`,
                 * but suppressing the whole modal here also removes
                 * the visual affordance so users don't see a modal
                 * whose actions silently no-op.
                 */}
            </div>
        );
    }

    if (loadStatus === 'error') {
        return (
            <div className="ap-visual-editor__shell" data-state="error">
                {topBar}
                <div
                    className="ap-visual-editor__status ap-visual-editor__status--error"
                    data-testid="ap-visual-editor-load-error"
                >
                    <Alert color="error">
                        {loadError?.message ??
                            __('Unable to load content.', TEXT_DOMAIN)}
                    </Alert>
                </div>
                {shortcutsModal}
            </div>
        );
    }

    const editorBody = (
        <BlockEditorProvider
            value={blocks}
            selection={restored !== null && restored.blocks === blocks ? restored.selection : undefined}
            settings={themedSettings}
            onInput={handleInput}
            onChange={handleChange}
        >
            {inserterOpen ? (
                <div
                    className="ap-visual-editor__sidebar ap-visual-editor__sidebar--inserter"
                    data-testid="ap-visual-editor-inserter-panel"
                >
                    <BlockLibrarySidebar apiBase={props.apiBase} />
                </div>
            ) : null}
            {/*
             * #347: the block list renders inside `EditorCanvas`'s
             * `BlockCanvas` iframe. `blockContextValue` is non-null
             * for Post/Page and custom content entries (#992) — it stamps
             * `postType`/`postId` into block context so `core/post-*`
             * blocks (which declare `usesContext: ["postId",
             * "postType", "queryId"]`) see the active entity. Outside
             * an entity-mounted canvas it's null and the blocks render
             * their placeholder shell.
             */}
            <div
                className="ap-visual-editor__canvas-stack"
                data-composed={composedChrome !== null}
            >
                {/*
                 * #791 — fixed block toolbar. `editorSettings.hasFixedToolbar`
                 * is true, which tells `BlockTools` inside `EditorCanvas`
                 * to skip its floating toolbar popover; we render the
                 * toolbar here instead so it always sits inside the editor
                 * viewport rather than escaping above the canvas when the
                 * iframe is scrolled. `<BlockToolbar>` renders nothing when
                 * no block is selected, so the bar collapses to zero height
                 * outside of an active selection.
                 */}
                <div
                    className="ap-visual-editor__block-toolbar-bar"
                    data-testid="ap-visual-editor-block-toolbar"
                >
                    <BlockToolbar hideDragHandle />
                </div>
                {composedNotice !== null ? (
                    <div className="ap-visual-editor__composed-notice">
                        <Alert
                            color={composedNotice.tone}
                            role="status"
                        >
                            {composedNotice.message}
                        </Alert>
                    </div>
                ) : null}
                <EditorCanvas
                    showTitle={supports?.title !== false}
                    title={title}
                    onTitleChange={handleTitleChange}
                    blockContext={blockContextValue}
                    apiBase={props.apiBase}
                    previewWidthPx={canvasPreviewWidthPx}
                    siteEditorRouteBase={props.siteEditorRouteBase}
                    chrome={
                        composedChrome === null
                            ? null
                            : {
                                header: composedChrome.header,
                                footer: composedChrome.footer,
                                templateName: composedChrome.templateName,
                                templateSlug: composedChrome.templateSlug,
                            }
                    }
                />
            </div>
            {/*
             * #488 — watch the selected block's attributes and re-route
             * writes from WP's color/border panels (which dispatch
             * directly to the block-editor store, bypassing the
             * editor.BlockEdit prop chain) into `attributes.states`
             * when the active state is non-idle.
             */}
            <StateWriteInterceptor />
            <StateInspectorSync />
            <Popover.Slot />
            <ConvertToPatternControl apiBase={props.apiBase} />
            {inspectorOpen ? (
                <div
                    className="ap-visual-editor__sidebar ap-visual-editor__sidebar--inspector"
                    data-testid="ap-visual-editor-inspector-panel"
                >
                    <InspectorSidebar
                        documentContent={documentPanels}
                        showDocumentTab={supports?.document !== false}
                    />
                </div>
            ) : null}
        </BlockEditorProvider>
    );

    // G3: when the editor mounts for a cms-framework Post or Page, wrap
    // the canvas in `EntityProvider` so `core/post-*` blocks pick up
    // their entity context (kind, name, id) and resolve through the
    // core-data shim's `useEntityRecord` / `useEntityProp` hooks. Custom
    // content types wrap with their seeded client-only entity (#992);
    // resources without a numeric id skip the wrap.
    const wrappedBody =
        canvasEntity !== null ? (
            <EntityProvider
                kind="postType"
                name={canvasEntity.name}
                id={canvasEntity.id}
            >
                {editorBody}
            </EntityProvider>
        ) : (
            editorBody
        );

    const mainHeadingText = sprintf(
        /* translators: %s: post title or fallback. */
        __('Editing: %s', TEXT_DOMAIN),
        title === '' ? __('Untitled', TEXT_DOMAIN) : title
    );

    return (
        <SlotFillProvider>
            <div
                className="ap-visual-editor__shell"
                data-inserter-open={inserterOpen}
                data-inspector-open={inspectorOpen}
                data-document-type={documentType ?? 'unset'}
            >
                {topBar}
                <main
                    className="ap-visual-editor__body"
                    aria-labelledby={mainHeadingId}
                >
                    <h1 id={mainHeadingId} className="screen-reader-text">
                        {mainHeadingText}
                    </h1>
                    {wrappedBody}
                </main>
                {shortcutsModal}
                {pagePatternModal}
            </div>
            <EditorSnackbars />
        </SlotFillProvider>
    );
}
