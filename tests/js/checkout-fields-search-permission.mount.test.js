import {describe, expect, it, vi} from 'vitest';
import {createMemoryHistory, createRouter} from 'vue-router';

vi.mock('@/utils/Config/AppConfig', () => ({default: {get: (key, fallback) => ({wp_locale: 'en-US', payment_routes: []}[key] ?? fallback), onShopUpdate: () => {}}}));

globalThis.window = globalThis.window || globalThis;
window.fluentCartRestVars = {rest: {url: 'https://wp.test/wp-json/fluent-cart/v2', nonce: 'x'}};
// routes.js pulls in every admin screen, and some read the DOM at import time.
const anything = () => new Proxy(function () {}, {get: (target, key) => (key === Symbol.toPrimitive ? () => '' : anything()), apply: () => anything()});
vi.stubGlobal('document', anything());
vi.stubGlobal('dispatchEvent', () => true);
vi.stubGlobal('CustomEvent', class {});
vi.stubGlobal('matchMedia', () => ({matches: false, addEventListener() {}}));
vi.stubGlobal('localStorage', {getItem: () => null, setItem() {}, removeItem() {}});
vi.stubGlobal('navigator', {language: 'en-US', userAgent: 'node', platform: 'node', appVersion: 'node'});
vi.stubGlobal('location', {origin: 'https://wp.test', href: 'https://wp.test/', hash: ''});

// Real route table and real search data; only the user's permissions change.
const titlesFor = async (permissions) => {
    window.fluentCartAdminApp = {app_config: {permissions}};
    vi.resetModules();
    const {routes} = await import('@/routes.js');
    const {openableSearchData} = await import('@/Modules/GlobalSearch/SearchData.js');
    const router = createRouter({history: createMemoryHistory(), routes: Object.values(routes)});
    return openableSearchData(router).map(({title}) => title);
};

// The first import loads every admin screen, which is slow on a busy machine.
describe('admin search hides pages the user cannot open', {timeout: 30000}, () => {
    it('a Manager without store/sensitive gets no sensitive settings pages', async () => {
        const titles = await titlesFor(['store/settings']);
        expect(titles).not.toContain('Checkout Fields');
        expect(titles).not.toContain('Email Notifications');
        expect(titles).not.toContain('Revenue Report');
        expect(titles).toContain('Store Setup');
    });

    it('store/sensitive shows them', async () => {
        const titles = await titlesFor(['store/settings', 'store/sensitive']);
        expect(titles).toContain('Checkout Fields');
        expect(titles).toContain('Email Notifications');
    });
});
