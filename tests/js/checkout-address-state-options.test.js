import {describe, expect, it, vi} from 'vitest';

vi.mock('../../resources/public/checkout/CheckoutHelper', () => ({default: {}}));
vi.mock('@/utils/support/Url', () => ({default: {}}));
vi.mock('../../resources/public/checkout/LocalizationService', () => ({default: {}}));
vi.mock('../../resources/public/components/select/NiceSelect', () => ({default: class {}}));
vi.mock('../../resources/public/checkout/shippingDestination', () => ({
    checkoutSaveQueue: null,
    needsCheckoutHold: () => false,
    saveResponseSequence: null,
    startCheckoutSave: vi.fn(),
}));
vi.mock('../../resources/public/checkout/selectPickSave', () => ({
    ownPickSave: vi.fn(),
    savedByPick: vi.fn(),
}));

const {default: AddressService} = await import('../../resources/public/checkout/AddressService.js');

describe('AddressService state list', () => {
    it('translates the empty first state option', () => {
        const setOptions = vi.fn();
        const stub = {
            translate: (text) => ({'Select an option': 'Selecteer een optie'})[text] ?? text,
            formWrapper: {
                querySelector: (selector) => (selector.endsWith('_state') ? {value: ''} : {value: 'NL'}),
            },
            billingStateSelect: {setOptions, setSelected: vi.fn()},
            saveCustomerData: vi.fn(),
            showHideState: vi.fn(),
        };

        AddressService.prototype.onCountryChanged.call(stub, 'billing', {
            states: [{name: 'Noord-Holland', value: 'NH'}],
        });

        expect(setOptions.mock.calls[0][0][0]).toEqual({text: 'Selecteer een optie', value: ''});
    });
});
