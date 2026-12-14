import {describe, it, expect, vi} from 'vitest';
vi.hoisted(() => {
    globalThis.window = globalThis.window || {};
    globalThis.window.addEventListener = globalThis.window.addEventListener || (() => {});
    globalThis.window.removeEventListener = globalThis.window.removeEventListener || (() => {});
    globalThis.MouseEvent = globalThis.MouseEvent || class MouseEvent {};
});

vi.mock('@/utils/translator/Translator', () => ({default: (text) => text, pluralizeTranslate: (text) => text}));
vi.mock('@/utils/Config/AppConfig', () => ({default: {get: (key, fallback) => fallback ?? '', onShopUpdate: () => {}}}));

import CheckoutFields from '@/Modules/Settings/CheckoutFields.vue';

describe('checkout card order saves', () => {
    it('writes the latest order last and toasts once', async () => {
        const resolvers = [];
        const ctx = {
            cardOrder: [],
            cardOrderSaving: false,
            cardOrderQueued: false,
            unsavedCards: [],
            $post: vi.fn(() => new Promise(resolve => resolvers.push(resolve))),
            $notify: {success: vi.fn()},
            handleError: vi.fn(),
        };
        ctx.postCardOrder = CheckoutFields.methods.postCardOrder.bind(ctx);
        const save = CheckoutFields.methods.saveCardOrder.bind(ctx);

        save([{key: 'a'}, {key: 'b'}]);
        save([{key: 'b'}, {key: 'a'}]);
        expect(ctx.$post).toHaveBeenCalledTimes(1);

        resolvers[0]({message: 'ok'});
        await new Promise(resolve => setTimeout(resolve));
        expect(ctx.$post).toHaveBeenCalledTimes(2);
        expect(ctx.$post.mock.calls[1][1].order).toEqual(['b', 'a']);
        expect(ctx.$notify.success).not.toHaveBeenCalled();

        resolvers[1]({message: 'ok'});
        await new Promise(resolve => setTimeout(resolve));
        expect(ctx.$notify.success).toHaveBeenCalledTimes(1);
    });

    it('still sends the latest order when the in-flight save fails', async () => {
        const settle = [];
        const ctx = {
            cardOrder: [],
            cardOrderSaving: false,
            cardOrderQueued: false,
            unsavedCards: [],
            $post: vi.fn(() => new Promise((resolve, reject) => settle.push({resolve, reject}))),
            $notify: {success: vi.fn()},
            handleError: vi.fn(),
        };
        ctx.postCardOrder = CheckoutFields.methods.postCardOrder.bind(ctx);
        const save = CheckoutFields.methods.saveCardOrder.bind(ctx);

        save([{key: 'a'}, {key: 'b'}]);
        save([{key: 'b'}, {key: 'a'}]);

        settle[0].reject(new Error('fail'));
        await new Promise(resolve => setTimeout(resolve));
        expect(ctx.handleError).toHaveBeenCalledTimes(1);
        expect(ctx.$post).toHaveBeenCalledTimes(2);
        expect(ctx.$post.mock.calls[1][1].order).toEqual(['b', 'a']);

        settle[1].resolve({message: 'ok'});
        await new Promise(resolve => setTimeout(resolve));
        expect(ctx.$notify.success).toHaveBeenCalledTimes(1);
    });
});

describe('add-on cards on the checkout fields page', () => {
    const run = (name, ctx, ...args) => CheckoutFields.methods[name].call(ctx, ...args);
    const tick = () => new Promise(resolve => setTimeout(resolve));
    const page = (tasks) => {
        const ctx = {
            saving: false,
            isSaving: false,
            isSorting: false,
            settings: {basic_info: {}},
            customSections: [{id: 'gift', title: 'Gift'}],
            cardOrder: ['gift', 'basic_info'],
            addressFieldOrder: {billing_address: ['city', 'postcode']},
            movedAddressSections: ['billing_address'],
            $post: vi.fn(() => Promise.resolve({message: 'Saved'})),
            $notify: {success: vi.fn()},
            $t: (text) => text,
            handleError: vi.fn(),
            getFields: vi.fn(),
            fieldOrderPayload: vi.fn(() => ({basic_info: ['email', 'name']})),
        };
        globalThis.window.fluent_cart_admin = {hooks: {applyFilters: vi.fn((name, value, context) => tasks(context))}};
        return ctx;
    };

    it('saves the add-on part first, then the settings and the card order, then reloads', async () => {
        let finishAddon;
        const ctx = page(() => [new Promise(resolve => { finishAddon = resolve; })]);

        run('saveFields', ctx);
        await tick();
        expect(globalThis.window.fluent_cart_admin.hooks.applyFilters).toHaveBeenCalledWith('fluent_cart_checkout_fields_save', [], {sections: ctx.customSections});
        expect(ctx.$post).not.toHaveBeenCalled();

        finishAddon();
        await tick();
        expect(ctx.$post.mock.calls.map(call => call[0])).toEqual(['checkout-fields/save-fields', 'checkout-fields/save-field-order', 'checkout-fields/save-field-order']);
        // A moved address list saves with the page Save.
        expect(ctx.$post.mock.calls[2][1]).toEqual({section: 'billing_address', order: ['city', 'postcode']});
        expect(ctx.movedAddressSections).toEqual([]);
        expect(ctx.$post.mock.calls[0][1].field_order).toEqual({basic_info: ['email', 'name']});
        // Read before the add-on saves, while the moved fields still have the ids the order holds.
        expect(ctx.fieldOrderPayload.mock.invocationCallOrder[0]).toBeLessThan(globalThis.window.fluent_cart_admin.hooks.applyFilters.mock.invocationCallOrder[0]);
        expect(ctx.$post.mock.calls[1][1]).toEqual({section: 'section', order: ['gift', 'basic_info']});
        expect(ctx.$notify.success).toHaveBeenCalledWith('Saved');
        expect(ctx.getFields).toHaveBeenCalledTimes(1);
        expect(ctx.saving).toBe(false);
    });

    it('shows a failed add-on save and claims no success', async () => {
        const ctx = page(() => [Promise.reject({message: 'Fix the highlighted field before saving.'})]);

        run('saveFields', ctx);
        await tick();

        expect(ctx.handleError).toHaveBeenCalledWith({message: 'Fix the highlighted field before saving.'});
        expect(ctx.$post).not.toHaveBeenCalled();
        expect(ctx.$notify.success).not.toHaveBeenCalled();
        expect(ctx.getFields).not.toHaveBeenCalled();
        expect(ctx.saving).toBe(false);
        // The unsaved moves stay.
        expect(ctx.movedAddressSections).toEqual(['billing_address']);
    });

    it('adds and removes custom cards in the list and the order', () => {
        const ctx = {customSections: [], cardOrder: ['basic_info'], cardFields: {}, unsavedCards: []};

        run('addCustomCard', ctx, {id: 'gift', title: 'Gift'});
        expect(ctx.cardOrder).toEqual(['basic_info', 'gift']);
        expect(CheckoutFields.computed.cardList.call({...ctx, fields: {basic_info: {}}}).map(card => [card.key, card.title, !!card.custom]))
            .toEqual([['basic_info', 'Basic Info', false], ['gift', 'Gift', true]]);

        ctx.cardFields.gift = [{name: 'note'}];
        run('removeCustomCard', ctx, 'gift');
        expect(ctx.customSections).toEqual([]);
        expect(ctx.cardOrder).toEqual(['basic_info']);
        expect(ctx.cardFields).toEqual({});
    });

    it('an enabled add-on business field keeps B2B Only Mode available', () => {
        const hasBusinessField = (cardFields) => CheckoutFields.computed.hasBusinessField.call({settings: {business_details: {company_name: {enabled: 'no'}}}, cardFields});

        expect(hasBusinessField({})).toBe(false);
        expect(hasBusinessField({business_details: [{enabled: false}]})).toBe(false);
        expect(hasBusinessField({business_details: [{enabled: true}]})).toBe(true);

        // Only a custom business field enabled: the B2B Only Mode switch stays usable, so the mode can be saved on.
        const disabled = (cardFields) => CheckoutFields.methods.isB2BOnlyModeDisabled.call({hasBusinessField: hasBusinessField(cardFields)}, 'business_details', 'b2b_only_mode');
        expect(disabled({business_details: [{enabled: true}]})).toBe(false);
        expect(disabled({})).toBe(true);

        const b2bOnlyMode = {enabled: 'yes'};
        CheckoutFields.watch.hasBusinessField.call({settings: {business_details: {b2b_only_mode: b2bOnlyMode}}}, false);
        expect(b2bOnlyMode.enabled).toBe('no');
    });
});

describe('field order inside a card', () => {
    const page = (fieldOrder, cardFields) => {
        const ctx = {
            fields: {basic_info: {full_name: {label: 'Full Name'}, first_name: {label: 'First Name'}, last_name: {label: 'Last Name'}, email: {label: 'Email'}},
                business_details: {company_name: {label: 'Company'}, b2b_only_mode: {label: 'B2B Only Mode'}}},
            fieldOrder,
            cardFields,
            loadedNames: {},
            customSections: [{id: 'gift', title: 'Gift'}],
        };
        ctx.isFieldCard = (key) => CheckoutFields.methods.isFieldCard.call(ctx, key);
        ctx.cardRows = (key) => CheckoutFields.methods.cardRows.call(ctx, key);
        return ctx;
    };
    const rows = (ctx, card) => CheckoutFields.methods.cardRows.call(ctx, card);

    it('lists built-in and add-on fields in the saved order, the name fields as one row', () => {
        const ctx = page({basic_info: ['custom:seats', 'email', 'name']}, {basic_info: [{uid: 7, name: 'seats', label: 'Seats'}, {uid: 8, name: 'new_one', label: 'New'}]});

        expect(rows(ctx, 'basic_info').map(row => row.key)).toEqual(['uid:7', 'email', 'name', 'uid:8']);
        expect(rows(ctx, 'basic_info')[2].entries.map(entry => entry.key)).toEqual(['full_name', 'first_name', 'last_name']);
    });

    it('keeps B2B Only Mode out of the field list and the saved order (it is in Card info)', () => {
        const ctx = page({business_details: ['company_name']}, {business_details: [{uid: 3, name: 'po', label: 'PO'}]});
        const list = rows(ctx, 'business_details');
        expect(list.map(row => row.key)).toEqual(['company_name', 'uid:3']);

        CheckoutFields.methods.setRowOrder.call(ctx, 'business_details', [list[1], list[0]]);
        expect(ctx.fieldOrder.business_details).toEqual(['uid:3', 'company_name']);
        expect(rows(ctx, 'business_details').map(row => row.key)).toEqual(['uid:3', 'company_name']);
    });

    it('sends moved add-on fields by their current name', () => {
        const ctx = page({basic_info: ['uid:7', 'name', 'email'], gift: ['custom:note']}, {basic_info: [{uid: 7, name: 'seat_count'}], gift: [{uid: 9, name: 'note'}]});

        expect(CheckoutFields.methods.fieldOrderPayload.call(ctx)).toEqual({
            basic_info: ['custom:seat_count', 'name', 'email'],
            business_details: ['company_name'],
            gift: ['custom:note'],
        });
    });

    it('a field renamed after loading keeps its place and is sent by its new name', () => {
        const ctx = page({basic_info: ['custom:seats', 'email', 'name']}, {});
        CheckoutFields.methods.setCardFields.call(ctx, 'basic_info', [{uid: 7, name: 'seats', label: 'Seats'}]);
        CheckoutFields.methods.setCardFields.call(ctx, 'basic_info', [{uid: 7, name: 'seat_count', label: 'Seat count'}]);

        expect(ctx.cardRows('basic_info').map(row => row.key)).toEqual(['uid:7', 'email', 'name']);
        expect(CheckoutFields.methods.fieldOrderPayload.call(ctx).basic_info).toEqual(['custom:seat_count', 'email', 'name']);
    });

    it('the address lists keep their own order and are marked for the page Save', () => {
        const ctx = {addressFieldOrder: {}, customSections: [], movedAddressSections: []};
        ctx.isFieldCard = (key) => CheckoutFields.methods.isFieldCard.call(ctx, key);
        CheckoutFields.methods.setRowOrder.call(ctx, 'billing_address', [{key: 'city'}, {key: 'postcode'}]);
        CheckoutFields.methods.setRowOrder.call(ctx, 'billing_address', [{key: 'postcode'}, {key: 'city'}]);
        expect(ctx.addressFieldOrder.billing_address).toEqual(['postcode', 'city']);
        expect(ctx.movedAddressSections).toEqual(['billing_address']);
    });
});

describe('a card added since the last save', () => {
    it('waits for the page Save instead of saving the card order on a move', () => {
        const ctx = {cardOrder: [], cardOrderSaving: false, cardOrderQueued: false, customSections: [], unsavedCards: [], $post: vi.fn(() => new Promise(() => {}))};
        ctx.postCardOrder = CheckoutFields.methods.postCardOrder.bind(ctx);
        CheckoutFields.methods.addCustomCard.call(ctx, {id: 'gift', title: 'Gift'});

        CheckoutFields.methods.saveCardOrder.call(ctx, [{key: 'gift'}, {key: 'basic_info'}]);

        expect(ctx.cardOrder).toEqual(['gift', 'basic_info']);
        expect(ctx.$post).not.toHaveBeenCalled();

        // Saved cards move as before.
        ctx.unsavedCards = [];
        CheckoutFields.methods.saveCardOrder.call(ctx, [{key: 'basic_info'}, {key: 'gift'}]);
        expect(ctx.$post).toHaveBeenCalledTimes(1);
    });
});

describe('card moves during the page Save', () => {
    it('are refused, so the Save posts the order it started with', () => {
        const ctx = {saving: true, cardOrder: ['basic_info', 'gift'], cardOrderSaving: false, cardOrderQueued: false, unsavedCards: [], $post: vi.fn()};
        CheckoutFields.methods.saveCardOrder.call(ctx, [{key: 'gift'}, {key: 'basic_info'}]);

        expect(ctx.cardOrder).toEqual(['basic_info', 'gift']);
        expect(ctx.$post).not.toHaveBeenCalled();
    });
});

describe('the page Save and the card order', () => {
    it('posts the card order even with no custom cards, so a failed or pending move is not lost', async () => {
        const ctx = {
            saving: false, isSaving: false, settings: {}, customSections: [], cardOrder: ['address', 'basic_info'],
            movedAddressSections: [],
            $post: vi.fn(() => Promise.resolve({message: 'Saved'})), $notify: {success: vi.fn()}, $t: (text) => text,
            handleError: vi.fn(), getFields: vi.fn(), fieldOrderPayload: () => ({}),
        };
        globalThis.window.fluent_cart_admin = {hooks: {applyFilters: () => []}};

        CheckoutFields.methods.saveFields.call(ctx);
        await new Promise(resolve => setTimeout(resolve));

        expect(ctx.$post.mock.calls.map(call => call[0])).toEqual(['checkout-fields/save-fields', 'checkout-fields/save-field-order']);
        expect(ctx.$post.mock.calls[1][1]).toEqual({section: 'section', order: ['address', 'basic_info']});
    });
});

describe('a card move still saving when the page Save runs', () => {
    it('finishes before the page Save posts the final card order', async () => {
        let finishMove;
        const ctx = {
            saving: false, isSaving: false, settings: {}, customSections: [], cardOrder: ['address', 'basic_info'],
            cardOrderSaving: false, cardOrderQueued: false, unsavedCards: [], movedAddressSections: [],
            $post: vi.fn((url, data) => data && data.section === 'section' && !finishMove
                ? new Promise(resolve => { finishMove = () => resolve({message: 'ok'}); })
                : Promise.resolve({message: 'Saved'})),
            $notify: {success: vi.fn()}, $t: (text) => text, handleError: vi.fn(), getFields: vi.fn(), fieldOrderPayload: () => ({}),
        };
        ctx.postCardOrder = CheckoutFields.methods.postCardOrder.bind(ctx);
        globalThis.window.fluent_cart_admin = {hooks: {applyFilters: () => []}};

        CheckoutFields.methods.saveCardOrder.call(ctx, [{key: 'basic_info'}, {key: 'address'}]);
        CheckoutFields.methods.saveFields.call(ctx);
        await new Promise(resolve => setTimeout(resolve));
        expect(ctx.$post.mock.calls.map(call => call[0])).toEqual(['checkout-fields/save-field-order', 'checkout-fields/save-fields']);

        finishMove();
        await new Promise(resolve => setTimeout(resolve));
        expect(ctx.$post.mock.calls.map(call => call[0])).toEqual(['checkout-fields/save-field-order', 'checkout-fields/save-fields', 'checkout-fields/save-field-order']);
        expect(ctx.$notify.success).toHaveBeenLastCalledWith('Saved');
    });
});

describe('a queued card move after a card was added', () => {
    it('waits for the page Save instead of posting the queued order', async () => {
        let finishFirst;
        const ctx = {
            saving: false, cardOrder: [], cardOrderSaving: false, cardOrderQueued: false, unsavedCards: [], customSections: [],
            $post: vi.fn(() => new Promise(resolve => { finishFirst = () => resolve({message: 'ok'}); })),
            $notify: {success: vi.fn()}, handleError: vi.fn(),
        };
        ctx.postCardOrder = CheckoutFields.methods.postCardOrder.bind(ctx);

        CheckoutFields.methods.saveCardOrder.call(ctx, [{key: 'address'}, {key: 'basic_info'}]);
        CheckoutFields.methods.saveCardOrder.call(ctx, [{key: 'basic_info'}, {key: 'address'}]);
        CheckoutFields.methods.addCustomCard.call(ctx, {id: 'gift', title: 'Gift'});
        finishFirst();
        await new Promise(resolve => setTimeout(resolve));

        expect(ctx.$post).toHaveBeenCalledTimes(1);
        expect(ctx.$notify.success).not.toHaveBeenCalled();
        expect(ctx.cardOrderSaving).toBe(false);
    });
});

describe('card info modal, counts and collapse', () => {
    it('Card info: Cancel puts back B2B Only Mode; Done keeps it', () => {
        const ctx = {settings: {business_details: {b2b_only_mode: {enabled: 'no'}}}, modal: null, modalSnapshot: null};
        CheckoutFields.methods.openModal.call(ctx, {section: 'business_details', title: 'Business Details'});
        ctx.settings.business_details.b2b_only_mode.enabled = 'yes';
        CheckoutFields.methods.closeModal.call(ctx, false);
        expect(ctx.settings.business_details.b2b_only_mode.enabled).toBe('no');
        expect(ctx.modal).toBe(null);

        CheckoutFields.methods.openModal.call(ctx, {section: 'business_details', title: 'Business Details'});
        ctx.settings.business_details.b2b_only_mode.enabled = 'yes';
        CheckoutFields.methods.closeModal.call(ctx, true);
        expect(ctx.settings.business_details.b2b_only_mode.enabled).toBe('yes');
    });

    it('counts the rows the owner sees (default Basic Info: 4 fields), Terms as one; collapse all marks every card', () => {
        const ctx = {
            fields: {basic_info: {full_name: {label: 'Full Name'}, first_name: {}, last_name: {}, email: {}}, billing_address: {city: {}}, shipping_address: {city: {}, state: {}}, agree_terms: {label: 'Terms'}},
            fieldOrder: {}, cardFields: {basic_info: [{uid: 1, name: 'seats'}]}, loadedNames: {}, customSections: [], addressFieldOrder: {},
        };
        ['isFieldCard', 'cardRows', 'fieldList', 'orderedFields'].forEach(name => { ctx[name] = (...args) => CheckoutFields.methods[name].call(ctx, ...args); });
        const count = (card) => CheckoutFields.methods.cardFieldCount.call(ctx, card);
        // Full, first and last name + email + one add-on field, as the rows show them.
        expect(count({key: 'basic_info', sections: ['basic_info']})).toBe(5);
        ctx.cardFields = {};
        expect(count({key: 'basic_info', sections: ['basic_info']})).toBe(4);
        expect(count({key: 'address', sections: ['billing_address', 'shipping_address']})).toBe(3);
        expect(count({key: 'agree_terms', sections: ['agree_terms']})).toBe(1);

        const page = {cardList: [{key: 'a'}, {key: 'b'}], collapsed: {}};
        CheckoutFields.methods.setCollapsed.call(page, true);
        expect(page.collapsed).toEqual({a: true, b: true});
        CheckoutFields.methods.setCollapsed.call(page, false);
        expect(page.collapsed).toEqual({});
    });
});

describe('built-in field rows', () => {
    it('keep the inline Required checkbox and toggle, with no Edit button', async () => {
        const fs = await import('node:fs');
        const source = fs.readFileSync('resources/admin/Modules/Settings/CheckoutFields.vue', 'utf8');
        const start = source.indexOf(':data-fct-field=');
        const row = source.slice(start, source.indexOf('</div>', start));
        expect(row).toMatch(/<fct-choice[\s\S]*?v-model="settings\[sectionKey\]\[fieldKey\]\.required"[\s\S]*?:disabled="settings\[sectionKey\]\[fieldKey\]\.enabled !== 'yes'"/);
        expect(row).toMatch(/<fct-switch[\s\S]*?v-model="settings\[sectionKey\]\[fieldKey\]\.enabled"[\s\S]*?@change="clearRequiredWhenDisabled/);
        expect(row).not.toMatch(/<button|role="button"|translate\('Edit %1\$s'/);
        expect(source).not.toMatch(/kind: 'field'/);
    });
});
