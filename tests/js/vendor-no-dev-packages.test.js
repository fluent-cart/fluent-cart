import {describe, expect, it} from 'vitest';
import {readdirSync, readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

/**
 * The release zip takes vendor/ from disk. A dev-mode Composer install then ships
 * dev packages and loads their files on every request.
 */
const vendor = (file) => fileURLToPath(new URL(`../../vendor/${file}`, import.meta.url));

describe('vendor/ is a no-dev Composer install', () => {
    const installed = JSON.parse(readFileSync(vendor('composer/installed.json'), 'utf8'));

    it('lists no dev package', () => {
        expect(installed.dev).toBe(false);
        expect(installed['dev-package-names']).toEqual([]);
    });

    it('autoloads no file from a package that is not installed', () => {
        const packages = installed.packages.map((pkg) => pkg.name);
        const files = [...readFileSync(vendor('composer/autoload_files.php'), 'utf8').matchAll(/\$vendorDir \. '\/([^/]+\/[^/]+)\//g)].map((match) => match[1]);

        expect(files.filter((name) => !packages.includes(name))).toEqual([]);
    });

    it('holds every installed package and no other', () => {
        const expected = [...new Set(installed.packages.map((pkg) => pkg.name.split('/')[0]))].sort();
        const onDisk = readdirSync(vendor(''), {withFileTypes: true})
            .filter((entry) => entry.isDirectory() && entry.name !== 'composer')
            .map((entry) => entry.name)
            .sort();

        expect(onDisk).toEqual(expected);
    });
});
