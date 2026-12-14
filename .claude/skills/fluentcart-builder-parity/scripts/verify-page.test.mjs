import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const helper = fileURLToPath(new URL('./verify-page.mjs', import.meta.url));
const cases = [
  ['empty classes mixed with a missing-element count', { classesInHtml: [], selector: '.missing', count: 1 }],
  ['classes mixed with a count', { classesInHtml: ['present'], selector: '.missing', count: 1 }],
  ['count mixed with a style assertion', { selector: '.item', count: 0, property: 'color', expect: 'red' }],
  ['empty class list', { classesInHtml: [] }],
  ['invalid class token', { classesInHtml: ['two classes'] }],
  ['missing style expectation', { selector: '.item', property: 'color' }],
  ['negative count', { selector: '.item', count: -1 }],
  ['empty selector', { selector: '', count: 0 }],
  ['unrecognized extra field', { selector: '.item', count: 0, expected: 1 }],
  ['null assertion', null],
];

for (const [label, check] of cases) {
  test(`rejects ${label} before starting a browser`, () => {
    const dir = mkdtempSync(join(tmpdir(), 'parity-assertion-'));
    try {
      const specPath = join(dir, 'spec.json');
      writeFileSync(specPath, JSON.stringify({ url: 'data:text/html,<div></div>', checks: [check] }));
      const result = spawnSync(process.execPath, [helper, specPath], { encoding: 'utf8', timeout: 5000 });
      assert.equal(result.error, undefined);
      assert.equal(result.status, 1);
      assert.match(result.stderr, /Each check must|Invalid assertion/);
      assert.doesNotMatch(result.stderr, /browserType\.launch|Playwright not found/);
    } finally {
      rmSync(dir, { recursive: true });
    }
  });
}
