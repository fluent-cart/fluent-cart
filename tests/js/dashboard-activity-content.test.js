import {describe, expect, it, vi} from 'vitest';
import {createSSRApp, h} from 'vue';
import {renderToString} from 'vue/server-renderer';

const report = vi.hoisted(() => ({data: {recentActivities: []}, getRecentActivities: vi.fn()}));
vi.mock('@/Models/Reports/DashBoardReportModel.js', () => ({default: report}));
vi.mock('vue-router', () => ({useRouter: () => ({push: vi.fn()})}));
vi.mock('@/utils/Notify', () => ({default: {}}));
vi.mock('@/utils/permission/Permission', () => ({default: {has: () => true}}));
vi.mock('@/Bits/Components/ConvertedTime.vue', () => ({default: {render: () => null}}));
vi.mock('@/utils/translator/Translator', () => ({
    default: (text, value) => text.replace('%s', value),
    _x: text => text,
    translateNumber: value => value,
}));

import RecentActivity from '@/Pages/Dashboard/Components/RecentActivity.vue';

const renderActivity = (content, moduleName = 'PayPal') => {
    report.data.recentActivities = [{
        title: 'Activity warning', content, module_name: moduleName,
        module_id: 7, created_at: '2026-12-01 00:00:00', created_by: 'FCT-BOT',
    }];
    const app = createSSRApp({render: () => h(RecentActivity)});
    app.component('fct-choice', {render: () => null});
    return renderToString(app);
};

describe('dashboard activity content', () => {
    it('renders an already stored tracking image and phishing overlay as text', async () => {
        const html = await renderActivity('<img src="https://attacker.example/beacon.gif"><a href="https://attacker.example/login" style="position:fixed;inset:0;z-index:99999">Sign in</a>');

        expect(html).toContain('&lt;img');
        expect(html).toContain('&lt;a');
        expect(html).not.toContain('<img');
        expect(html).not.toContain('<a ');
        expect(html).toContain('Sign in&lt;/a&gt;');
    });

    it('keeps subscription warning links as literal text', async () => {
        const html = await renderActivity('Cancel the old subscription. <a href="https://www.paypal.com/">Open PayPal</a>', 'subscription');

        expect(html).toContain('Cancel the old subscription. &lt;a');
        expect(html).toContain('Open PayPal&lt;/a&gt;');
        expect(html).not.toContain('<a ');
    });

    it.each(['Payment received', null, ''])('renders ordinary or empty content: %s', async content => {
        const html = await renderActivity(content);

        expect(html).toContain(`<p class="description">${content ?? ''}</p>`);
        expect(html).toContain('Activity warning');
    });
});
