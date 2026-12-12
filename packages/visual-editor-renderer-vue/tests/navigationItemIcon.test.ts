/**
 * Navigation item icon (#1229): the server-stamped `_resolvedIconSvg`
 * prints in an `aria-hidden` span inside the item's content, before the
 * label. Cross-renderer markup is pinned by the `navigation-item-icon`
 * parity fixture; these cover the guard cases.
 */

import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import '../src/index';
import { BlockTree } from '../src/BlockTree';
import type { Block } from '../src/types';
import { makeBlock } from './helpers';

const SVG = '<svg width="100%" height="100%" viewBox="0 0 16 16"><path d="M0 0h16v16H0z"></path></svg>';

function navigation(items: Block[]): Block {
    return makeBlock('core/navigation', { overlayMenu: 'never' }, items, 'nav');
}

function mountTree(items: Block[]): HTMLElement {
    const root = document.createElement('div');

    root.innerHTML = mount(BlockTree, { props: { tree: [navigation(items)] } }).html({ raw: true });

    return root;
}

describe('navigation item icon (#1229)', () => {
    it('renders the link icon first in the content, before the label', () => {
        const root = mountTree([
            makeBlock('core/navigation-link', { label: 'Design', url: '/design', description: 'Sites', _resolvedIconSvg: SVG }, [], 'l1'),
        ]);
        const content = root.querySelector('.wp-block-navigation-item__content');

        expect(content?.innerHTML).toBe(
            `<span class="wp-block-navigation-item__icon" aria-hidden="true">${SVG}</span>` +
                '<span class="wp-block-navigation-item__label">Design</span>' +
                '<span class="wp-block-navigation-item__description">Sites</span>'
        );
    });

    it("renders the submenu icon in the submenu's own link only", () => {
        const root = mountTree([
            makeBlock(
                'core/navigation-submenu',
                { label: 'Services', url: '/services', _resolvedIconSvg: SVG },
                [makeBlock('core/navigation-link', { label: 'Design', url: '/design' }, [], 'l1')],
                's1'
            ),
        ]);

        expect(root.querySelectorAll('.wp-block-navigation-item__icon')).toHaveLength(1);
        expect(root.querySelector('.wp-block-navigation-submenu > a > .wp-block-navigation-item__icon')).not.toBeNull();
    });

    it('renders nothing for an icon the server could not resolve or a value that is not an svg', () => {
        const root = mountTree([
            makeBlock('core/navigation-link', { label: 'A', url: '/a', icon: { set: 'fas', name: 'no-such-icon' } }, [], 'l1'),
            makeBlock('core/navigation-link', { label: 'B', url: '/b', _resolvedIconSvg: '<img src="x" onerror="alert(1)">' }, [], 'l2'),
            makeBlock('core/navigation-link', { label: 'C', url: '/c', _resolvedIconSvg: '' }, [], 'l3'),
        ]);

        expect(root.querySelector('.wp-block-navigation-item__icon')).toBeNull();
        expect(root.innerHTML).not.toContain('onerror');
    });
});
