/**
 * Navigation submenu toggles — Vue renderer (#1228).
 *
 * The navigation's `showSubmenuIcon` and submenu visibility reach every
 * submenu below it; the markup matches `navigation-submenu.blade.php`
 * (the shared goldens in `packages/renderer-markup-parity` cover every
 * mode byte for byte), and the toggle behaves like the Blade partial's
 * inline controller.
 */

import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it } from 'vitest';

import '../src/index';
import { BlockTree } from '../src/BlockTree';
import { stampNavigationContext } from '../src/support/navigationSubmenu';
import { NAVIGATION_OVERLAY_CONTENT_BLOCK } from '../src/templateParts';
import type { Block } from '../src/types';
import { makeBlock, normalizeHtml } from './helpers';

const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true" focusable="false"><path d="M1.50002 4L6.00002 8L10.5 4" stroke-width="1.5"></path></svg>';

function link(label: string): Block {
    return makeBlock('core/navigation-link', { label, url: `/${label.toLowerCase()}` });
}

function submenu(label: string, innerBlocks: Block[], attributes: Record<string, unknown> = {}): Block {
    return makeBlock('core/navigation-submenu', { label, url: `/${label.toLowerCase()}`, ...attributes }, innerBlocks);
}

function navigation(attributes: Record<string, unknown> = {}, items?: Block[]): Block {
    return makeBlock(
        'core/navigation',
        { overlayMenu: 'never', ...attributes },
        items ?? [
            link('Home'),
            submenu('Services', [link('Design'), submenu('Build', [link('Apps')])]),
            submenu('About', [link('Team')]),
        ]
    );
}

const mounted: VueWrapper[] = [];

function renderNav(tree: Block[]): HTMLElement {
    const host = document.createElement('div');

    document.body.appendChild(host);
    mounted.push(mount(BlockTree, { props: { tree }, attachTo: host }));

    return host;
}

function toggle(container: HTMLElement, label: string): HTMLButtonElement {
    return container.querySelector(`[aria-label="${label} submenu"]`) as HTMLButtonElement;
}

function expanded(container: HTMLElement, label: string): string | null {
    return toggle(container, label).getAttribute('aria-expanded');
}

async function click(element: Element): Promise<void> {
    (element as HTMLElement).click();
    await nextTick();
}

async function focus(element: HTMLElement): Promise<void> {
    element.focus();
    await nextTick();
}

async function escape(element: Element): Promise<void> {
    element.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    await nextTick();
}

afterEach(() => {
    while (mounted.length > 0) {
        mounted.pop()?.unmount();
    }

    document.body.innerHTML = '';
    document.body.style.overflow = '';
});

describe('NavigationSubmenuBlock markup (#1228)', () => {
    it('renders a hover-click toggle after the link by default, nested submenus included', () => {
        const container = renderNav([navigation()]);
        const html = normalizeHtml(container.innerHTML.replace(/<!--.*?-->/g, ''));

        expect(html).toContain(
            '<li class="wp-block-navigation-item wp-block-navigation-submenu has-child open-on-hover-click"><a class="wp-block-navigation-item__content" href="/services"><span class="wp-block-navigation-item__label">Services</span></a>' +
                `<button aria-label="Services submenu" aria-expanded="false" class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle">${ICON}</button>`
        );
        expect(container.querySelectorAll('.open-on-hover-click')).toHaveLength(3);
        expect(toggle(container, 'Build')).not.toBeNull();
    });

    it('renders the parent item as the toggle button when submenus open on click', () => {
        const container = renderNav([navigation({ openSubmenusOnClick: true })]);
        const html = normalizeHtml(container.innerHTML.replace(/<!--.*?-->/g, ''));

        expect(html).toContain(
            '<li class="wp-block-navigation-item wp-block-navigation-submenu has-child open-on-click"><button aria-label="Services submenu" aria-expanded="false" class="wp-block-navigation-item__content wp-block-navigation-submenu__toggle"><span class="wp-block-navigation-item__label">Services</span></button>' +
                `<span class="wp-block-navigation__submenu-icon">${ICON}</span>`
        );
        expect(container.querySelector('a[href="/services"]')).toBeNull();
    });

    it('renders the link alone when the navigation hides submenu icons', () => {
        const container = renderNav([navigation({ showSubmenuIcon: false })]);

        expect(container.querySelector('.wp-block-navigation-submenu__toggle')).toBeNull();
        expect(container.querySelector('li.wp-block-navigation-submenu')?.className).toBe(
            'wp-block-navigation-item wp-block-navigation-submenu has-child'
        );
    });

    it('prints no toggle for a submenu outside a navigation', () => {
        const container = renderNav([submenu('Loose', [link('Child')])]);

        expect(container.querySelector('.wp-block-navigation-submenu__toggle')).toBeNull();
    });
});

describe('stampNavigationContext (#1228)', () => {
    it('stamps nested submenus and overwrites a stored _veNavigation', () => {
        const nested = submenu('Build', [link('Apps')], { _veNavigation: { showSubmenuIcon: false, submenuVisibility: 'click' } });
        const [stamped] = stampNavigationContext([navigation({ submenuVisibility: 'always' }, [submenu('Services', [nested])])]);
        const services = stamped.innerBlocks?.[0];
        const build = services?.innerBlocks?.[0];

        expect(services?.attributes?._veNavigation).toEqual({ showSubmenuIcon: true, submenuVisibility: 'always' });
        expect(build?.attributes?._veNavigation).toEqual({ showSubmenuIcon: true, submenuVisibility: 'always' });
    });

    it('lets the legacy openSubmenusOnClick win and a nested navigation stamp its own subtree', () => {
        const inner = navigation({ showSubmenuIcon: false }, [submenu('Inner', [link('Child')])]);
        const [stamped] = stampNavigationContext([
            navigation({ openSubmenusOnClick: false, submenuVisibility: 'click' }, [submenu('Outer', [link('A')]), inner]),
        ]);

        expect(stamped.innerBlocks?.[0].attributes?._veNavigation).toEqual({ showSubmenuIcon: true, submenuVisibility: 'hover' });
        expect(stamped.innerBlocks?.[1].innerBlocks?.[0].attributes?._veNavigation).toEqual({
            showSubmenuIcon: false,
            submenuVisibility: 'hover',
        });
    });

    it('hands no context into an overlay template part', () => {
        const overlay = makeBlock(NAVIGATION_OVERLAY_CONTENT_BLOCK, { _slot: 'overlay' }, [submenu('Overlay', [link('A')])]);
        const [stamped] = stampNavigationContext([navigation({}, [overlay])]);

        expect(stamped.innerBlocks?.[0].innerBlocks?.[0].attributes?._veNavigation).toBeUndefined();
    });

    it('leaves a tree without navigations untouched', () => {
        const tree = [makeBlock('core/paragraph', { content: 'Hi' })];

        expect(stampNavigationContext(tree)).toBe(tree);
    });
});

describe('NavigationSubmenuBlock behaviour (#1228)', async () => {
    it('flips aria-expanded on the toggle', async () => {
        const container = renderNav([navigation()]);

        await click(toggle(container, 'Services'));
        expect(expanded(container, 'Services')).toBe('true');

        await click(toggle(container, 'Services'));
        expect(expanded(container, 'Services')).toBe('false');
    });

    it('closes an open sibling when another submenu opens, but keeps the parent of a nested one open', async () => {
        const container = renderNav([navigation()]);

        await click(toggle(container, 'Services'));
        await click(toggle(container, 'Build'));

        expect(expanded(container, 'Services')).toBe('true');
        expect(expanded(container, 'Build')).toBe('true');

        await click(toggle(container, 'About'));

        expect(expanded(container, 'About')).toBe('true');
        expect(expanded(container, 'Services')).toBe('false');
    });

    it('closes on a click outside', async () => {
        const container = renderNav([navigation({ openSubmenusOnClick: true })]);

        await click(toggle(container, 'Services'));
        await click(document.body);

        expect(expanded(container, 'Services')).toBe('false');
    });

    it('closes the innermost open submenu on Escape and returns focus to its toggle', async () => {
        const container = renderNav([navigation()]);

        await click(toggle(container, 'Services'));
        await click(toggle(container, 'Build'));

        const apps = container.querySelector('a[href="/apps"]') as HTMLAnchorElement;
        await focus(apps);
        await escape(apps);

        expect(expanded(container, 'Build')).toBe('false');
        expect(expanded(container, 'Services')).toBe('true');
        expect(document.activeElement).toBe(toggle(container, 'Build'));
    });

    it('closes when focus leaves the submenu item', async () => {
        const container = renderNav([navigation()]);

        await click(toggle(container, 'About'));

        const team = container.querySelector('a[href="/team"]') as HTMLAnchorElement;
        const home = container.querySelector('a[href="/home"]') as HTMLAnchorElement;

        await focus(team);
        expect(expanded(container, 'About')).toBe('true');

        await focus(home);
        expect(expanded(container, 'About')).toBe('false');
    });

    it('closes an open submenu on Escape without closing the open overlay around it', async () => {
        const container = renderNav([navigation({ overlayMenu: 'mobile' })]);

        await click(container.querySelector('.wp-block-navigation__responsive-container-open') as HTMLElement);
        await click(toggle(container, 'About'));

        const team = container.querySelector('a[href="/team"]') as HTMLAnchorElement;
        await focus(team);
        await escape(team);

        expect(expanded(container, 'About')).toBe('false');
        expect(container.querySelector('.wp-block-navigation__responsive-container')?.className).toContain('is-menu-open');
    });
});
