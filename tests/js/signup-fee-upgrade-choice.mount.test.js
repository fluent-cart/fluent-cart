import {beforeEach, expect, it, vi} from 'vitest';
import {h, nextTick, ref} from 'vue';
import {FakeNode, renderer} from './support/fake-dom-renderer.js';

const state = vi.hoisted(() => ({supported: true, post: vi.fn(), success: vi.fn(), error: vi.fn()}));
vi.mock('@/utils/Config/AppConfig', () => ({default: {get: (key, fallback) => key === 'app_config.signupFeeCreditChoice' ? state.supported : fallback}}));
vi.mock('@/utils/translator/Translator', () => ({default: text => text}));
vi.mock('@/utils/http/Rest', () => ({default: {post: (...args) => state.post(...args)}}));
vi.mock('@/utils/Notify', () => ({default: {success: (...args) => state.success(...args), error: (...args) => state.error(...args)}}));
vi.mock('@/utils/Theme', () => ({default: {isAdminBarEnabled: () => false}}));
vi.mock('@/Bits/Components/VariationSelector.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));
vi.mock('@/Bits/Components/LabelHint.vue', () => ({default: {props: ['title'], setup: props => () => h('span', props.title)}}));
import SignupFeeCredit from '@/Modules/Products/UpgradePaths/SignupFeeCredit.vue';
import AddModal from '@/Modules/Products/UpgradePaths/AddModal.vue';
import EditModal from '@/Modules/Products/UpgradePaths/EditModal.vue';

const flush = async () => { for (let i = 0; i < 6; i++) { await Promise.resolve(); await nextTick(); } };
const Choice = {
    props: ['modelValue', 'trueValue', 'falseValue', 'disabled', 'help'],
    emits: ['update:modelValue'],
    setup: (props, {emit, slots}) => () => h('label', [h('input', {
        type: 'checkbox', checked: props.modelValue === props.trueValue, disabled: props.disabled,
        onChange: event => emit('update:modelValue', event.target.checked ? props.trueValue : props.falseValue),
    }), slots.default?.(), h('span', props.help)]),
};
const mount = (component, props) => {
    const root = new FakeNode('div');
    const app = renderer.createApp(component, props);
    app.config.globalProperties.$t = text => text;
    app.component('fct-choice', Choice);
    app.component('fct-dialog', {setup: (_, {slots}) => () => h('div', [slots.default?.(), slots.footer?.()])});
    app.component('fct-select', {render: () => null});
    app.component('fct-input', {render: () => null});
    app.component('fct-button', {setup: (_, {slots}) => () => h('button', slots.default?.())});
    app.mount(root);
    return {root, app};
};
const checkbox = root => root.findAll(node => node.attrs.type === 'checkbox');
const button = (root, label) => root.findAll(node => node.tagName === 'button' && node.textContent === label)[0];
const change = async (input, checked) => { input.listeners.change({target: {checked}}); await flush(); };
const props = {pathOptions: [], allVariants: [], existingUpgradePathMap: {}, productId: 1};

beforeEach(() => {
    state.supported = true;
    state.post.mockReset().mockResolvedValue({message: 'Saved'});
    state.success.mockReset(); state.error.mockReset();
});

it('adds inclusion by default and keeps the explicit choice when proration is toggled', async () => {
    const {root, app} = mount(AddModal, props);
    await change(checkbox(root)[0], true);
    expect(checkbox(root)[1].attrs.checked).toBe(true);
    await change(checkbox(root)[1], false);
    await change(checkbox(root)[0], false);
    expect(checkbox(root)).toHaveLength(1);
    await change(checkbox(root)[0], true);
    expect(checkbox(root)[1].attrs.checked).toBe(false);
    button(root, 'Save').listeners.click(); await flush();
    expect(state.post).toHaveBeenCalledWith('products/1/upgrade-path', expect.objectContaining({include_signup_fee: '0'}));
    app.unmount();
});

it.each([['1', true], ['0', false], [undefined, true]])('loads and submits an existing choice %s', async (choice, checked) => {
    const {root, app} = mount(EditModal, {...props, pathId: 4, preSelectedFromVariant: 1,
        preSelectedToVariants: [2], preSelectedIsProrate: '1', preSelectedDiscountAmount: '750',
        preSelectedIncludeSignupFee: choice});
    await flush();
    expect(checkbox(root)[1].attrs.checked).toBe(checked);
    button(root, 'Update').listeners.click(); await flush();
    expect(state.post).toHaveBeenCalledWith('products/upgrade-path/4/update', expect.objectContaining({include_signup_fee: checked ? '1' : '0'}));
    app.unmount();
});

it('keeps the edited choice when saving fails', async () => {
    state.post.mockRejectedValue({message: 'Save failed'});
    const {root, app} = mount(EditModal, {...props, pathId: 4, preSelectedFromVariant: 1,
        preSelectedToVariants: [2], preSelectedIsProrate: '1', preSelectedDiscountAmount: '750'});
    await change(checkbox(root)[1], false);
    button(root, 'Update').listeners.click(); await flush();
    expect(checkbox(root)[1].attrs.checked).toBe(false);
    expect(state.success).not.toHaveBeenCalled();
    expect(state.error).toHaveBeenCalledWith('Save failed');
    app.unmount();
});

it('requires compatible Pro for exclusion but allows returning to inclusion', async () => {
    state.supported = false;
    const model = ref('1');
    const {root, app} = mount({setup: () => () => h(SignupFeeCredit, {
        modelValue: model.value, 'onUpdate:modelValue': value => { model.value = value; },
    })});
    expect(checkbox(root)[0].attrs.disabled).toBe(true);
    expect(root.textContent).toContain('Update FluentCart Pro');
    model.value = '0'; await flush();
    expect(checkbox(root)[0].attrs.disabled).toBe(false);
    await change(checkbox(root)[0], true);
    expect(model.value).toBe('1');
    app.unmount();
});
