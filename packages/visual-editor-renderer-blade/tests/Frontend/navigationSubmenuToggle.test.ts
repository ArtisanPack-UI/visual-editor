/**
 * Submenu toggle behaviour of the inline navigation controller emitted by
 * `navigation.blade.php` (#1228).
 *
 * A toggle flips its `aria-expanded` (the block-library stylesheet shows
 * the submenu from it), opening one closes its open siblings, a click
 * outside or focus leaving the item closes it, and Escape closes the
 * innermost open submenu and returns focus to its toggle.
 */

import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

import { beforeAll, beforeEach, describe, expect, it } from 'vitest';

const here = dirname(fileURLToPath(import.meta.url));
const partial = readFileSync(
    resolve(here, '../../resources/views/blocks/core/navigation.blade.php'),
    'utf8'
);
const script = partial.slice(partial.indexOf('<script>') + '<script>'.length, partial.indexOf('</script>'));

const ICON = '<svg viewBox="0 0 12 12"><path d="M1.50002 4L6.00002 8L10.5 4"></path></svg>';

function hoverSubmenu(label: string, inner: string): string {
    return `<li class="wp-block-navigation-item wp-block-navigation-submenu has-child open-on-hover-click">
        <a class="wp-block-navigation-item__content" href="/${label.toLowerCase()}"><span class="wp-block-navigation-item__label">${label}</span></a><button aria-label="${label} submenu" class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle" aria-expanded="false">${ICON}</button>
        <ul class="wp-block-navigation__submenu-container">${inner}</ul>
    </li>`;
}

function clickSubmenu(label: string, inner: string): string {
    return `<li class="wp-block-navigation-item wp-block-navigation-submenu has-child open-on-click">
        <button aria-label="${label} submenu" class="wp-block-navigation-item__content wp-block-navigation-submenu__toggle" aria-expanded="false"><span class="wp-block-navigation-item__label">${label}</span></button><span class="wp-block-navigation__submenu-icon">${ICON}</span>
        <ul class="wp-block-navigation__submenu-container">${inner}</ul>
    </li>`;
}

function link(label: string): string {
    return `<li class="wp-block-navigation-item wp-block-navigation-link"><a class="wp-block-navigation-item__content" href="/${label.toLowerCase()}">${label}</a></li>`;
}

function toggle(label: string): HTMLButtonElement {
    return document.querySelector(`[aria-label="${label} submenu"]`) as HTMLButtonElement;
}

function expanded(label: string): string | null {
    return toggle(label).getAttribute('aria-expanded');
}

function press(target: Element, key: string): KeyboardEvent {
    const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
    target.dispatchEvent(event);

    return event;
}

describe('navigation.blade.php submenu toggles', () => {
    beforeAll(() => {
        // eslint-disable-next-line no-new-func
        new Function(script)();
    });

    beforeEach(() => {
        document.body.innerHTML = `
            <nav class="wp-block-navigation"><ul class="wp-block-navigation__container">
                ${link('Home')}
                ${hoverSubmenu('Services', `${link('Design')}${hoverSubmenu('Build', link('Apps'))}`)}
                ${clickSubmenu('About', link('Team'))}
            </ul></nav>
            <p id="outside">Outside</p>`;
    });

    it('flips aria-expanded on the chevron toggle of a hover submenu', () => {
        toggle('Services').click();
        expect(expanded('Services')).toBe('true');

        toggle('Services').click();
        expect(expanded('Services')).toBe('false');
    });

    it('opens a click submenu from its parent button and closes its open sibling', () => {
        toggle('Services').click();
        toggle('About').click();

        expect(expanded('About')).toBe('true');
        expect(expanded('Services')).toBe('false');
    });

    it('keeps the parent open when a nested toggle opens, and closes the nested one with its parent', () => {
        toggle('Services').click();
        toggle('Build').click();

        expect(expanded('Services')).toBe('true');
        expect(expanded('Build')).toBe('true');

        toggle('Services').click();

        expect(expanded('Services')).toBe('false');
        expect(expanded('Build')).toBe('false');
    });

    it('closes open submenus on a click outside', () => {
        toggle('Services').click();
        (document.getElementById('outside') as HTMLElement).click();

        expect(expanded('Services')).toBe('false');
    });

    it('closes the innermost open submenu on Escape and returns focus to its toggle', () => {
        toggle('Services').click();
        toggle('Build').click();

        const apps = document.querySelector('a[href="/apps"]') as HTMLAnchorElement;
        apps.focus();

        const event = press(apps, 'Escape');

        expect(event.defaultPrevented).toBe(true);
        expect(expanded('Build')).toBe('false');
        expect(expanded('Services')).toBe('true');
        expect(document.activeElement).toBe(toggle('Build'));
    });

    it('closes a submenu when focus leaves it', () => {
        toggle('About').click();
        const team = document.querySelector('a[href="/team"]') as HTMLAnchorElement;
        const home = document.querySelector('a[href="/home"]') as HTMLAnchorElement;

        team.focus();
        expect(expanded('About')).toBe('true');

        home.focus();
        expect(expanded('About')).toBe('false');
    });
});
