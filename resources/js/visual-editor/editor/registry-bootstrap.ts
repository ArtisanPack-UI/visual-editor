/**
 * Registry bootstrap (#1238).
 *
 * The content-type, Query Loop post-type and taxonomy registries read
 * `data-content-types`, `data-query-post-types` and `data-taxonomies`
 * off the editor's mount element. The package's Blade mounts stamp all
 * three, but a host that renders its own mount (an Inertia or SPA
 * admin) often doesn't, which left the Single Content variations and
 * the Query Loop's post-type picker and Filters panel on their
 * Posts / Pages / Categories / Tags fallbacks.
 *
 * Before the editor app loads, {@see ensureEditorRegistries} fetches
 * `GET {apiBase}/editor/registries` once for a mount missing any of the
 * attributes and stamps the missing ones, so every registry finds the
 * host's data where it already looks. An attribute the host did stamp —
 * even an empty one — is left alone. A failed request is logged and
 * the editor loads on the fallbacks, as before.
 *
 * Once it stamps anything it clears the registries' cached snapshots, so
 * a read that happened before the fetch can't pin the fallbacks.
 *
 * @package @artisanpack-ui/visual-editor
 * @since 1.22.1
 */

import { refreshQueryPostTypeOptions } from '../blocks/query/post-type-options';
import { refreshContentTypes } from './content-type-registry';
import { refreshTaxonomies } from './taxonomy-registry';

const REGISTRY_ATTRIBUTES = {
    contentTypes: 'contentTypes',
    queryPostTypes: 'queryPostTypes',
    taxonomies: 'taxonomies',
} as const;

type RegistryKey = keyof typeof REGISTRY_ATTRIBUTES;

const REGISTRY_KEYS = Object.keys(REGISTRY_ATTRIBUTES) as RegistryKey[];

function missingRegistries(element: HTMLElement): RegistryKey[] {
    return REGISTRY_KEYS.filter(
        (key) => element.dataset[REGISTRY_ATTRIBUTES[key]] === undefined
    );
}

/**
 * Fetch and stamp whichever registries the mount element is missing.
 * Never rejects.
 *
 * @since 1.22.1
 */
export async function ensureEditorRegistries(
    element: HTMLElement,
    apiBase: string
): Promise<void> {
    const missing = missingRegistries(element);

    if (missing.length === 0 || typeof fetch !== 'function') {
        return;
    }

    try {
        const response = await fetch(`${apiBase.replace(/\/+$/, '')}/editor/registries`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const body: unknown = await response.json();

        if (body === null || typeof body !== 'object') {
            return;
        }

        let stamped = false;

        for (const key of missing) {
            const value = (body as Record<string, unknown>)[key];

            // Re-check: another mount of the same element may have
            // stamped it while this request was in flight.
            if (Array.isArray(value) && element.dataset[REGISTRY_ATTRIBUTES[key]] === undefined) {
                element.dataset[REGISTRY_ATTRIBUTES[key]] = JSON.stringify(value);
                stamped = true;
            }
        }

        if (stamped) {
            refreshContentTypes();
            refreshQueryPostTypeOptions();
            refreshTaxonomies();
        }
    } catch (error) {
        console.warn(
            'visual-editor: could not load the editor registries; using the built-in content types and taxonomies.',
            error
        );
    }
}
