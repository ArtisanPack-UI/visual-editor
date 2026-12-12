/**
 * Navigation item icon — attribute, inspector control and canvas preview (#1229).
 */

import { act, fireEvent, render, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { ComponentType, ReactNode } from 'react';

const filters: Array<{ hook: string; namespace: string; callback: (component: unknown) => unknown }> = [];
const fetchIconSvg = vi.fn<(set: string, name: string) => Promise<string>>();

vi.mock('@wordpress/hooks', () => ({
    addFilter: (hook: string, namespace: string, callback: (component: unknown) => unknown) => {
        filters.push({ hook, namespace, callback });
    },
    hasFilter: () => false,
}));

// `@wordpress/block-editor` cannot load under vitest; the slot is not
// under test, so render the fill inline.
vi.mock('@wordpress/block-editor', () => ({
    InspectorControls: ({ children }: { children: ReactNode }) => <div data-testid="inspector">{children}</div>,
}));

vi.mock('@wordpress/components', () => ({
    PanelBody: ({ title, children }: { title: string; children: ReactNode }) => (
        <section aria-label={title}>{children}</section>
    ),
    Button: ({ children, onClick }: { children: ReactNode; onClick: () => void }) => (
        <button type="button" onClick={onClick}>
            {children}
        </button>
    ),
}));

vi.mock('../../blocks/icon/fetch-svg', () => ({
    fetchIconSvg: (set: string, name: string) => fetchIconSvg(set, name),
}));

vi.mock('../../blocks/icon/icon-picker', () => ({
    default: ({ onSelect }: { onSelect: (ref: { set: string; name: string }) => void }) => (
        <button type="button" onClick={() => onSelect({ set: 'fab', name: 'github' })}>
            Pick github
        </button>
    ),
}));

import {
    addNavigationItemIconAttribute,
    fillSvgToWrapper,
    navigationItemIconRef,
} from '../navigation-item-icon';
import {
    registerNavigationItemIcon,
    syncNavigationIconPreview,
    withNavigationItemIcon,
} from '../with-navigation-item-icon';

const REGISTERED_KEY = Symbol.for('artisanpack-ui.visual-editor.navigation-item-icon.registered');
const RAW_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><path d="M0 0h16v16H0z"></path></svg>';
const FILLED_SVG = '<svg width="100%" height="100%" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><path d="M0 0h16v16H0z"></path></svg>';

beforeEach(() => {
    filters.length = 0;
    fetchIconSvg.mockReset();
    fetchIconSvg.mockResolvedValue(RAW_SVG);
    delete (globalThis as Record<symbol, unknown>)[REGISTERED_KEY];
    document.body.innerHTML = '';
});

describe('addNavigationItemIconAttribute', () => {
    it('adds an object icon attribute to the navigation link and submenu only', () => {
        for (const name of ['core/navigation-link', 'core/navigation-submenu']) {
            const settings = addNavigationItemIconAttribute({ attributes: { label: { type: 'string' } } }, name);

            expect(settings.attributes).toEqual({ label: { type: 'string' }, icon: { type: 'object' } });
        }

        const paragraph = { attributes: {} };

        expect(addNavigationItemIconAttribute(paragraph, 'core/paragraph')).toBe(paragraph);
    });

    it('leaves a block that already declares icon alone', () => {
        const settings = { attributes: { icon: { type: 'string' } } };

        expect(addNavigationItemIconAttribute(settings, 'core/navigation-link')).toBe(settings);
    });
});

describe('navigationItemIconRef', () => {
    it('accepts a valid reference and rejects anything else', () => {
        expect(navigationItemIconRef({ set: 'fas', name: 'house' })).toEqual({ set: 'fas', name: 'house' });
        expect(navigationItemIconRef({ set: 'fas', name: 'a..b' })).toBeNull();
        expect(navigationItemIconRef({ set: '../fas', name: 'house' })).toBeNull();
        expect(navigationItemIconRef({ set: 'fas' })).toBeNull();
        expect(navigationItemIconRef('fas:house')).toBeNull();
        expect(navigationItemIconRef(undefined)).toBeNull();
    });
});

describe('fillSvgToWrapper', () => {
    it('sizes the root svg like the server does', () => {
        expect(fillSvgToWrapper('<svg width=24 height="24" viewBox="0 0 24 24"><svg width="5"></svg></svg>')).toBe(
            '<svg width="100%" height="100%" viewBox="0 0 24 24"><svg width="5"></svg></svg>'
        );
    });
});

describe('syncNavigationIconPreview', () => {
    function block(): HTMLElement {
        const element = document.createElement('div');

        element.innerHTML =
            '<a class="wp-block-navigation-item__content"><span class="wp-block-navigation-item__label">Design</span></a>' +
            '<ul><li><a class="wp-block-navigation-item__content"><span class="wp-block-navigation-item__label">Child</span></a></li></ul>';
        document.body.append(element);

        return element;
    }

    it("puts the icon first in the block's own content and removes it again", () => {
        const element = block();

        syncNavigationIconPreview(element, FILLED_SVG);
        syncNavigationIconPreview(element, FILLED_SVG);

        const content = element.querySelector(':scope > .wp-block-navigation-item__content');

        expect(content?.innerHTML).toBe(
            `<span class="wp-block-navigation-item__icon" aria-hidden="true" data-ap-navigation-icon="">${FILLED_SVG}</span>` +
                '<span class="wp-block-navigation-item__label">Design</span>'
        );
        expect(element.querySelectorAll('.wp-block-navigation-item__icon')).toHaveLength(1);

        syncNavigationIconPreview(element, '');

        expect(element.querySelector('.wp-block-navigation-item__icon')).toBeNull();
    });
});

describe('withNavigationItemIcon', () => {
    const BlockEdit = (): JSX.Element => (
        <a className="wp-block-navigation-item__content">
            <span className="wp-block-navigation-item__label">Design</span>
        </a>
    );
    const Wrapped = withNavigationItemIcon(BlockEdit as ComponentType<never>) as ComponentType<{
        name: string;
        clientId: string;
        attributes: Record<string, unknown>;
        setAttributes: (updates: Record<string, unknown>) => void;
    }>;

    function renderInBlock(props: { name: string; attributes: Record<string, unknown>; setAttributes?: () => void }) {
        const wrapper = document.createElement('div');

        wrapper.id = 'block-item-1';
        document.body.append(wrapper);

        return render(<Wrapped clientId="item-1" setAttributes={vi.fn()} {...props} />, { container: wrapper });
    }

    it('shows the icon in the canvas before the label, like the front end', async () => {
        const { container } = renderInBlock({
            name: 'core/navigation-link',
            attributes: { icon: { set: 'fas', name: 'house' } },
        });

        await waitFor(() => expect(container.querySelector('.wp-block-navigation-item__icon')).not.toBeNull());

        expect(fetchIconSvg).toHaveBeenCalledWith('fas', 'house');
        expect(container.querySelector('.wp-block-navigation-item__content')?.firstElementChild?.outerHTML).toBe(
            `<span class="wp-block-navigation-item__icon" aria-hidden="true" data-ap-navigation-icon="">${FILLED_SVG}</span>`
        );
    });

    it('chooses, changes and removes the icon from the inspector', async () => {
        const setAttributes = vi.fn();
        const empty = renderInBlock({ name: 'core/navigation-submenu', attributes: {}, setAttributes });

        fireEvent.click(empty.getByText('Choose icon…'));
        fireEvent.click(empty.getByText('Pick github'));
        expect(setAttributes).toHaveBeenLastCalledWith({ icon: { set: 'fab', name: 'github' } });
        expect(empty.queryByText('Remove icon')).toBeNull();
        empty.unmount();

        const chosen = renderInBlock({
            name: 'core/navigation-submenu',
            attributes: { icon: { set: 'fas', name: 'house' } },
            setAttributes,
        });

        await act(async () => {});

        expect(chosen.getByText('fas:house', { exact: false })).toBeTruthy();
        expect(chosen.getByText('Change icon…')).toBeTruthy();

        fireEvent.click(chosen.getByText('Remove icon'));
        expect(setAttributes).toHaveBeenLastCalledWith({ icon: undefined });
    });

    it('adds nothing to other blocks', () => {
        const other = renderInBlock({ name: 'core/paragraph', attributes: {} });

        expect(other.queryByTestId('inspector')).toBeNull();
        expect(fetchIconSvg).not.toHaveBeenCalled();
    });
});

describe('registerNavigationItemIcon', () => {
    it('installs the BlockEdit filter once', () => {
        registerNavigationItemIcon();
        registerNavigationItemIcon();

        expect(filters.map((filter) => filter.hook)).toEqual(['editor.BlockEdit']);
    });
});
