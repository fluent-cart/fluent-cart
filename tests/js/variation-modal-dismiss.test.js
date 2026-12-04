import {describe, expect, it, vi} from 'vitest';
import React from 'react';

/**
 * Cancel, the X, a click on the overlay and Escape must throw the picks away. Only the confirm
 * button hands the selection to onModalClosed. These tests run the real SelectVariationModal with a
 * minimal hook runtime and press its buttons through the element tree it returns.
 */

const FakeSelector = () => null;

const mountModal = async (props) => {
    vi.resetModules();
    vi.doMock('@/BlockEditor/Components/ProductPicker/VariationSelector', () => ({default: FakeSelector}));
    vi.doMock('@/BlockEditor/Components/Input', () => ({default: () => null}));

    const states = [];
    const refs = [];
    const effectDeps = [];
    let pendingEffects = [];
    let stateIndex = 0;
    let refIndex = 0;
    let effectIndex = 0;
    const current = {tree: null};
    let SelectVariationModal = null;

    // What each render hands the selector as ticked while the dialog is open (null when closed).
    const seedsPaintedWhileOpen = [];
    const openSelectorSeed = (tree) => {
        const walk = (node) => {
            if (Array.isArray(node)) {
                return node.map(walk).find((found) => found !== undefined);
            }
            if (node && typeof node === 'object' && node.props) {
                return node.type === FakeSelector ? node.props.preSelectedVariations : walk(node.props.children);
            }
            return undefined;
        };
        const seed = walk(tree);
        return seed === undefined ? null : seed;
    };

    const render = () => {
        stateIndex = 0;
        refIndex = 0;
        effectIndex = 0;
        pendingEffects = [];
        current.tree = SelectVariationModal(props);
        seedsPaintedWhileOpen.push(openSelectorSeed(current.tree));
        const effects = pendingEffects;
        pendingEffects = [];
        effects.forEach((effect) => effect());
    };

    globalThis.React = React;
    globalThis.window = {fluent_cart_block_translation: {}, requestAnimationFrame: () => 0};
    globalThis.wp = {
        element: {
            useState: (initial) => {
                const index = stateIndex++;
                if (!(index in states)) {
                    states[index] = initial;
                }
                return [states[index], (value) => {
                    states[index] = typeof value === 'function' ? value(states[index]) : value;
                    render();
                }];
            },
            useRef: (initial) => {
                const index = refIndex++;
                refs[index] = refs[index] || {current: initial};
                return refs[index];
            },
            // Runs an effect after render when its deps changed, as React does.
            useEffect: (effect, deps) => {
                const index = effectIndex++;
                const previous = effectDeps[index];
                if (!previous || !deps || deps.some((dep, key) => dep !== previous[key])) {
                    pendingEffects.push(effect);
                }
                effectDeps[index] = deps;
            },
            createPortal: (children) => children,
        },
    };

    ({default: SelectVariationModal} = await import('@/BlockEditor/Components/ProductPicker/SelectVariationModal.jsx'));
    render();

    const findAll = (node, test, found = []) => {
        if (Array.isArray(node)) {
            node.forEach((child) => findAll(child, test, found));
        } else if (node && typeof node === 'object' && node.props) {
            if (test(node)) {
                found.push(node);
            }
            findAll(node.props.children, test, found);
        }
        return found;
    };
    const textOf = (node) => [].concat(node.props.children).join('');
    const find = (test) => findAll(current.tree, test)[0];

    const modal = {
        open: () => find((node) => node.type === 'button' && /fct-button-secondary/.test(node.props.className || ''))
            .props.onClick({currentTarget: {ownerDocument: {body: {}}}}),
        pick: (selection) => find((node) => node.type === FakeSelector).props.onVariationSelectionUpdated(selection),
        selectorProps: () => find((node) => node.type === FakeSelector).props,
        cancel: () => find((node) => node.type === 'button' && textOf(node) === 'Cancel').props.onClick(),
        close: () => find((node) => node.type === 'button' && node.props['aria-label'] === 'Close').props.onClick(),
        overlay: () => find((node) => node.props.className === 'fct-popup-overlay').props.onClick(),
        escape: () => find((node) => node.props.role === 'dialog').props.onKeyDownCapture({key: 'Escape', stopPropagation() {}}),
        confirmButton: () => find((node) => node.type === 'button' && /fct-button-primary/.test(node.props.className || '')),
        confirm: () => modal.confirmButton().props.onClick(),
        isOpen: () => findAll(current.tree, (node) => node.props.role === 'dialog').length > 0,
    };

    modal.component = SelectVariationModal;
    modal.rerender = render;
    modal.seedsPaintedWhileOpen = seedsPaintedWhileOpen;
    return modal;
};

const props = (extra = {}) => ({
    button: true,
    isMultiple: true,
    onModalClosed: vi.fn(),
    onModalDismissed: vi.fn(),
    ...extra,
});

describe('SelectVariationModal dismissing', () => {
    it.each(['cancel', 'close', 'overlay', 'escape'])('%s discards the picks and tells the caller it was dismissed', async (way) => {
        const handlers = props({preSelectedVariations: {1: {id: 1}}});
        const modal = await mountModal(handlers);

        modal.open();
        modal.pick({1: {id: 1}, 2: {id: 2}});
        modal[way]();

        expect(handlers.onModalClosed).not.toHaveBeenCalled();
        expect(handlers.onModalDismissed).toHaveBeenCalledTimes(1);
        expect(modal.isOpen()).toBe(false);
    });

    it('confirm hands the picks to onModalClosed and does not report a dismissal', async () => {
        const handlers = props({preSelectedVariations: {1: {id: 1}}});
        const modal = await mountModal(handlers);

        modal.open();
        modal.pick({1: {id: 1}, 2: {id: 2}});
        modal.confirm();

        expect(handlers.onModalClosed).toHaveBeenCalledTimes(1);
        expect(handlers.onModalClosed).toHaveBeenCalledWith({1: {id: 1}, 2: {id: 2}});
        expect(handlers.onModalDismissed).not.toHaveBeenCalled();
        expect(modal.isOpen()).toBe(false);
    });

    it('reopening after a dismissal starts from the saved selection, not the cancelled picks', async () => {
        const handlers = props({preSelectedVariations: {1: {id: 1}}});
        const modal = await mountModal(handlers);

        modal.open();
        modal.pick({2: {id: 2}});
        modal.cancel();
        modal.open();
        modal.confirm();

        expect(handlers.onModalClosed).toHaveBeenCalledTimes(1);
        expect(handlers.onModalClosed).toHaveBeenLastCalledWith({1: {id: 1}});
    });

    it('a selection that loads while the dialog is open becomes the picks, so confirm keeps it', async () => {
        const handlers = props({preSelectedVariations: {}});
        const modal = await mountModal(handlers);

        modal.open();
        // The caller's saved variants arrive after the author opened the picker.
        handlers.preSelectedVariations = {7: {id: 7}};
        modal.rerender();

        expect(modal.confirmButton().props.disabled).toBe(false);
        modal.confirm();

        expect(handlers.onModalClosed).toHaveBeenCalledWith({7: {id: 7}});
    });

    it('a re-render with the same selection in a new object keeps the author\'s picks', async () => {
        const handlers = props({preSelectedVariations: {7: {id: 7}}});
        const modal = await mountModal(handlers);

        modal.open();
        modal.pick({7: {id: 7}, 8: {id: 8}});
        handlers.preSelectedVariations = {7: {id: 7}};
        modal.rerender();
        modal.confirm();

        expect(handlers.onModalClosed).toHaveBeenCalledWith({7: {id: 7}, 8: {id: 8}});
    });

    it('a selection that loads after the author picked keeps the picks, on screen and on confirm', async () => {
        const handlers = props({preSelectedVariations: {}});
        const modal = await mountModal(handlers);

        modal.open();
        modal.pick({8: {id: 8}});
        handlers.preSelectedVariations = {7: {id: 7}};
        modal.rerender();

        expect(modal.selectorProps().preSelectedVariations).toEqual({});
        modal.confirm();
        expect(handlers.onModalClosed).toHaveBeenCalledWith({8: {id: 8}});
    });

    it('a caller re-render with a new object does not reset the ticks on screen', async () => {
        const handlers = props({preSelectedVariations: {7: {id: 7}}});
        const modal = await mountModal(handlers);

        modal.open();
        const seed = modal.selectorProps().preSelectedVariations;
        modal.pick({7: {id: 7}, 8: {id: 8}});
        handlers.preSelectedVariations = {7: {id: 7}};
        modal.rerender();

        expect(modal.selectorProps().preSelectedVariations).toBe(seed);
    });

    it('reopening never paints the previous session\'s ticks, not even for one render', async () => {
        const handlers = props({preSelectedVariations: {7: {id: 7}}});
        const modal = await mountModal(handlers);

        modal.open();
        modal.pick({8: {id: 8}});
        modal.confirm();
        handlers.preSelectedVariations = {8: {id: 8}};
        modal.rerender();
        modal.seedsPaintedWhileOpen.length = 0;
        modal.open();

        const painted = modal.seedsPaintedWhileOpen.filter(Boolean);
        expect(painted.length).toBeGreaterThan(0);
        painted.forEach((seed) => expect(seed).toEqual({8: {id: 8}}));
    });

    it('marks itself so add-ons can tell it apart from cores whose Cancel saved the picks', async () => {
        const modal = await mountModal(props());

        expect(modal.component.discardsOnDismiss).toBe(true);
    });

    it('confirm stays off for an empty pick when nothing was chosen before', async () => {
        const modal = await mountModal(props());

        modal.open();

        expect(modal.confirmButton().props.disabled).toBe(true);
    });

    it('confirm can clear a selection the caller already holds', async () => {
        const handlers = props({preSelectedVariations: {1: {id: 1}}});
        const modal = await mountModal(handlers);

        modal.open();
        modal.pick({});

        expect(modal.confirmButton().props.disabled).toBe(false);

        modal.confirm();

        expect(handlers.onModalClosed).toHaveBeenCalledWith({});
    });
});
