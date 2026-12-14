// Builds this plugin's FluentCart admin screens against core's import map.
// Core's Vue and UI kit come from @fluent-cart/*, never bundled here: a second
// Vue breaks every <el-*> component. Replace PLUGIN_FILE, VERSION_CONSTANT and
// the inputs; keep everything else.
import {defineConfig} from 'vite'
import vue from '@vitejs/plugin-vue'
import path from 'path'
import fs from 'fs'
import {fileURLToPath} from 'url'

const ROOT = path.dirname(fileURLToPath(import.meta.url));
const PLUGIN_FILE = 'my-plugin.php';
const VERSION_CONSTANT = 'MY_PLUGIN_VERSION';

const pluginFile = fs.readFileSync(path.resolve(ROOT, PLUGIN_FILE), 'utf8');
const versionMatch = pluginFile.match(new RegExp(`define\\s*\\(\\s*['"]${VERSION_CONSTANT}['"]\\s*,\\s*['"]([^'"]+)['"]\\s*\\)`));
const PLUGIN_VERSION = versionMatch ? versionMatch[1] : '1.0.0';

// Resolved by core's import map; everything else is bundled. Element Plus and
// vue-router need no import: core registers them on its app.
export const CORE_MODULES = {
    'vue': '@fluent-cart/vue',
    'dayjs': '@fluent-cart/dayjs',
    'echarts': '@fluent-cart/echarts',
    '@fluent-cart/ui': '@fluent-cart/ui',
};

// Stateless packages small enough to bundle (they import `vue`, which stays external).
export const BUNDLED_PACKAGES = ['@element-plus/icons-vue'];

// One entry per screen group: <name> -> assets/admin-modules/<name>.js (+ <name>.css).
const INPUTS = {
    'my-feature': path.resolve(ROOT, 'resources/admin-modules/my-feature/entry.js'),
};

// Stamps ?ver= on chunk imports so an entry and its chunks come from one release.
const chunkCacheBustPlugin = {
    name: 'chunk-cache-bust',
    renderDynamicImport() {
        return {left: 'import(', right: ' + "?ver=' + PLUGIN_VERSION + '")'};
    },
    renderChunk(code) {
        const ver = '?ver=' + PLUGIN_VERSION;
        return code.replace(/(from\s*["'])(\.\.?\/[^"']+\.js)(["'])/g, `$1$2${ver}$3`)
            .replace(/(import\s*["'])(\.\.?\/[^"']+\.js)(["'])/g, `$1$2${ver}$3`);
    }
};

export default defineConfig({
    plugins: [vue()],
    build: {
        outDir: 'assets/admin-modules',
        emptyOutDir: true,
        cssCodeSplit: true,
        manifest: false,
        rollupOptions: {
            input: INPUTS,
            external: Object.keys(CORE_MODULES),
            output: {
                format: 'es',
                paths: CORE_MODULES,
                entryFileNames: '[name].js',
                chunkFileNames: 'chunks/[name].js',
                assetFileNames: '[name][extname]',
            },
            plugins: [chunkCacheBustPlugin],
        },
    },
    // Never alias `vue` here: it must stay a bare external.
    resolve: {},
});
