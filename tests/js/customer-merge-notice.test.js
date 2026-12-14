import {describe, expect, it, vi} from 'vitest';
import {createSSRApp, h} from 'vue';
import {renderToString} from '@vue/server-renderer';

vi.mock('@/utils/translator/Translator', () => ({
    default: (text, value) => value === undefined ? text : text.replace('%1$s', value),
}));
vi.mock('@/Bits/Components/Icons/DynamicIcon.vue', () => ({default: {render: () => null}}));

import CustomerMergeNotice from '@/Modules/Customers/parts/CustomerMergeNotice.vue';

async function render(merge) {
    const app = createSSRApp(CustomerMergeNotice, {merge});
    app.component('RouterLink', {
        props: ['to'],
        setup: (props, {slots}) => () => h('a', {
            'data-route': props.to.name,
            'data-customer': props.to.params.customer_id,
        }, slots.default()),
    });
    return renderToString(app);
}

describe('customer merge notice', () => {
    it('shows the surviving profile after a completed merge', async () => {
        const html = await render({target_id: 203, status: 'completed'});
        expect(html).toContain('This profile has been merged');
        expect(html).toContain('data-route="view_customer"');
        expect(html).toContain('data-customer="203"');
        expect(html).toContain('View retained customer #203');
    });

    it('distinguishes pending work, failure, and late-arriving history', async () => {
        expect(await render({target_id: 203, status: 'pending'})).toContain('being merged in the background');
        const failed = await render({target_id: 203, status: 'failed'});
        expect(failed).toContain('needs attention');
        expect(failed).not.toContain('This profile has been merged');
        expect(await render({target_id: 203, status: 'completed', has_remaining_resources: true})).toContain('needs recovery');
    });

    it('does not label an ordinary customer as merged', async () => {
        expect(await render({target_id: 0, status: ''})).not.toContain('fct-alert');
    });

    it.each([0, 203])('warns about an incomplete merge on profile target %s', async (targetId) => {
        const html = await render({target_id: targetId, status: 'incomplete', has_remaining_resources: targetId > 0});
        expect(html).toContain('Customer merge needs attention. Some history may still be separate.');
        expect(html).not.toContain('More history arrived');
        expect(html).not.toContain('This profile has been merged');
    });
});
