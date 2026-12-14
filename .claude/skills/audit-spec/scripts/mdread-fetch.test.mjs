import test from 'node:test';
import assert from 'node:assert/strict';
import { randomBytes, webcrypto } from 'node:crypto';
import { gzipSync } from 'node:zlib';
import { mkdtempSync, readFileSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { loadShare, renderMarkdown } from './mdread-fetch.mjs';

const document = {
  v: 1, name: 'Synthetic audit', kind: 'file',
  files: [{ name: 'audit.md', path: 'audit.md', content: '# Finding\n\nEvidence: café বাংলা\n' }],
};
const script = fileURLToPath(new URL('./mdread-fetch.mjs', import.meta.url));

async function fixture(doc = document, { compressed = false, plain } = {}) {
  const key = randomBytes(32);
  const iv = randomBytes(12);
  const cryptoKey = await webcrypto.subtle.importKey('raw', key, 'AES-GCM', false, ['encrypt']);
  const decoded = plain ?? Buffer.from(JSON.stringify(doc));
  const ciphertext = Buffer.from(await webcrypto.subtle.encrypt(
    { name: 'AES-GCM', iv }, cryptoKey, compressed ? gzipSync(decoded) : decoded
  ));
  const payload = Buffer.concat([Buffer.from([1, compressed ? 1 : 0]), iv, ciphertext]);
  return {
    key, payload,
    link: 'https://mdread.app/#d=' + Buffer.concat([payload, key]).toString('base64url'),
    share: 'https://mdread.app/s/abcdef#k=' + key.toString('base64url'),
  };
}

test('plain and compressed inline shares preserve Unicode and exact file content', async () => {
  for (const compressed of [false, true]) {
    const input = await fixture(document, { compressed });
    assert.deepEqual(await loadShare(input.link), document);
    assert.equal(renderMarkdown(await loadShare(input.link)), document.files[0].content);
  }
});

test('folder JSON retains separate paths and markdown includes both members', async () => {
  const folder = { ...document, kind: 'folder', files: [
    ...document.files,
    { name: 'other.md', path: 'nested/other.md', content: '# F-001\nA different issue' },
  ] };
  const input = await fixture(folder);
  assert.deepEqual(await loadShare(input.link), folder);
  const md = renderMarkdown(folder);
  assert.match(md, /mdread file: audit.md/);
  assert.match(md, /mdread file: nested\/other.md/);
  assert.ok(md.includes(folder.files[1].content));
});

test('static download never sends the key and refuses redirects', async () => {
  const input = await fixture();
  const doc = await loadShare(input.share, { fetchImpl: async (url, options) => {
    assert.equal(url, 'https://mdread.app/api/share/abcdef');
    assert.equal(options.redirect, 'error');
    assert.ok(options.signal instanceof AbortSignal);
    return new Response(input.payload);
  } });
  assert.deepEqual(doc, document);
});

test('invalid origins, room URLs, key fragments and keys fail before network access', async () => {
  const input = await fixture();
  const links = [
    input.share.replace('https:', 'http:'),
    input.share.replace('mdread.app', 'example.com'),
    input.share.replace('mdread.app', 'mdread.app.evil.test'),
    input.share.replace('https://', 'https://user:pass@'),
    input.share.replace('/s/', '/c/'),
    'https://mdread.app/s/abcdef',
    'https://mdread.app/s/abcdef#k=bad!',
    'https://mdread.app/s/abcdef#k=YQ',
    input.share + '&k=duplicate',
    input.link.replace('/#d=', '/s/abcdef#d='),
    'not a URL',
  ];
  for (const link of links) {
    let fetched = false;
    await assert.rejects(loadShare(link, { fetchImpl: async () => { fetched = true; } }));
    assert.equal(fetched, false);
  }
});

test('expired, revoked, and unavailable shares have actionable errors', async () => {
  const input = await fixture();
  for (const status of [404, 410]) {
    await assert.rejects(loadShare(input.share, {
      fetchImpl: async () => new Response('', { status }),
    }), /expired or been revoked/);
  }
  await assert.rejects(loadShare(input.share, {
    fetchImpl: async () => new Response('', { status: 503 }),
  }), /HTTP 503/);
  await assert.rejects(loadShare(input.share, {
    fetchImpl: async () => { throw new Error('network detail with secret'); },
  }), /download failed or timed out/);
});

test('download bounds cover declared and streamed sizes', async () => {
  const input = await fixture();
  for (const headers of [{}, { 'content-length': '999999' }]) {
    await assert.rejects(loadShare(input.share, {
      maxBytes: 32,
      fetchImpl: async () => new Response(input.payload, { headers }),
    }), /download limit/);
  }
});

test('slow fetches are cancelled by the configured deadline', async () => {
  const input = await fixture();
  let aborted = false;
  await assert.rejects(loadShare(input.share, {
    timeoutMs: 10,
    fetchImpl: async (url, { signal }) => new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error('mock deadline missed')), 500);
      signal.addEventListener('abort', () => {
        aborted = true;
        clearTimeout(timer);
        reject(signal.reason);
      }, { once: true });
    }),
  }), /timed out/);
  assert.equal(aborted, true);
});

test('aborted response bodies do not produce partial reports', async () => {
  const input = await fixture();
  await assert.rejects(loadShare(input.share, {
    fetchImpl: async () => new Response(new ReadableStream({
      start(controller) {
        controller.enqueue(input.payload.subarray(0, 20));
        controller.error(new Error('aborted'));
      },
    })),
  }), /body is unavailable/);
});

test('wrong key, truncated payload, unknown version and flags are rejected', async () => {
  const input = await fixture();
  await assert.rejects(loadShare(
    'https://mdread.app/#d=' + Buffer.concat([input.payload, randomBytes(32)]).toString('base64url')
  ), /Could not decrypt/);
  for (const [byte, value, message] of [[0, 2, /version/], [1, 2, /flags/]]) {
    const changed = Buffer.from(input.payload);
    changed[byte] = value;
    await assert.rejects(loadShare(
      'https://mdread.app/#d=' + Buffer.concat([changed, input.key]).toString('base64url')
    ), message);
  }
  await assert.rejects(loadShare('https://mdread.app/#d=YQ'), /truncated/);
});

test('decoded size limits cover plain and gzip content', async () => {
  for (const compressed of [false, true]) {
    const input = await fixture({ ...document, name: 'x'.repeat(2000) }, { compressed });
    await assert.rejects(loadShare(input.link, { maxPlainBytes: 100 }), /size limit/);
  }
});

test('invalid UTF-8, JSON, schema and empty documents fail cleanly', async () => {
  for (const plain of [Buffer.from('not json'), Buffer.from([0xff, 0xfe])]) {
    const input = await fixture(document, { plain });
    await assert.rejects(loadShare(input.link), /UTF-8 JSON/);
  }
  for (const doc of [null, {}, { ...document, v: 2 }, { ...document, files: [] },
    { ...document, files: [{ content: 17, name: 'x' }] }]) {
    const input = await fixture(doc);
    await assert.rejects(loadShare(input.link), /structure/);
  }
});

test('CLI JSON output honors --out and never overwrites an existing snapshot', async () => {
  const input = await fixture();
  const dir = mkdtempSync(join(tmpdir(), 'audit-spec-fixture-'));
  const output = join(dir, 'source.json');
  const result = spawnSync(process.execPath, [script, '--out', output, input.link, '--json'], {
    encoding: 'utf8',
  });
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stdout, '');
  assert.deepEqual(JSON.parse(readFileSync(output, 'utf8')), document);
  assert.equal(statSync(output).mode & 0o777, 0o600);
  const repeated = spawnSync(process.execPath, [script, input.link, '--out', output], {
    encoding: 'utf8',
  });
  assert.equal(repeated.status, 1);
  assert.match(repeated.stderr, /use a new file/);
  assert.deepEqual(JSON.parse(readFileSync(output, 'utf8')), document);
});

test('CLI rejects missing output path, unknown flags and repeated positional arguments', () => {
  for (const args of [[], ['--out'], ['--json', '--json'], ['--unknown'], ['a', 'b']]) {
    const result = spawnSync(process.execPath, [script, ...args], { encoding: 'utf8' });
    assert.equal(result.status, 1);
    assert.match(result.stderr, /mdread-fetch:/);
    assert.doesNotMatch(result.stderr, /at main|node:internal/);
  }
});
