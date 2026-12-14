#!/usr/bin/env node
import { webcrypto } from 'node:crypto';
import { gunzipSync } from 'node:zlib';
import { writeFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

function decodeBase64(value, maxBytes) {
  if (!/^[A-Za-z0-9_-]+={0,2}$/.test(value) || value.length > Math.ceil(maxBytes / 3) * 4) {
    throw new Error('Invalid or oversized base64url data');
  }
  const bytes = Buffer.from(value, 'base64url');
  if (bytes.length > maxBytes || bytes.toString('base64url') !== value.replace(/=+$/, '')) {
    throw new Error('Invalid or oversized base64url data');
  }
  return bytes;
}

async function readResponse(response, maxBytes) {
  if (!response.body) throw new Error('Share response is empty');
  if (Number(response.headers.get('content-length')) > maxBytes) {
    await response.body.cancel();
    throw new Error('Share exceeds the download limit');
  }
  const chunks = [];
  let size = 0;
  const reader = response.body.getReader();
  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      size += value.byteLength;
      if (size > maxBytes) throw new Error('Share exceeds the download limit');
      chunks.push(Buffer.from(value));
    }
  } finally {
    await reader.cancel().catch(() => {});
    reader.releaseLock();
  }
  return Buffer.concat(chunks);
}

export async function loadShare(link, {
  fetchImpl = fetch,
  maxBytes = 5 * 1024 * 1024,
  maxPlainBytes = 20 * 1024 * 1024,
  timeoutMs = 15000,
} = {}) {
  let url;
  try {
    url = new URL(link);
  } catch {
    throw new Error('Invalid share URL');
  }
  if (url.origin !== 'https://mdread.app' || url.username || url.password) {
    throw new Error('Only https://mdread.app share URLs are supported');
  }
  if (/^\/c\//.test(url.pathname)) {
    throw new Error('Collaboration rooms need a browser; supply a static /s/ share or local export');
  }

  const fragment = new URLSearchParams(url.hash.slice(1));
  let keyBytes;
  let payload;
  if (fragment.has('d')) {
    if (url.pathname !== '/' || [...fragment.keys()].join() !== 'd') {
      throw new Error('Invalid inline share URL');
    }
    const raw = decodeBase64(fragment.get('d'), maxBytes + 32);
    if (raw.length < 62) throw new Error('Inline share is truncated');
    keyBytes = raw.subarray(-32);
    payload = raw.subarray(0, -32);
  } else {
    const match = url.pathname.match(/^\/s\/([A-Za-z0-9_-]{6,64})\/?$/);
    if (!match) throw new Error('Expected an mdread /s/ share or /#d= inline URL');
    if (!fragment.has('k')) throw new Error('Missing #k= key fragment; copy the whole link');
    if ([...fragment.keys()].join() !== 'k') throw new Error('Invalid share key fragment');
    keyBytes = decodeBase64(fragment.get('k'), 32);
    if (keyBytes.length !== 32) throw new Error('Share key must contain 32 bytes');
    let response;
    try {
      // Fragments stay local; redirects must not move the request to another origin.
      response = await fetchImpl('https://mdread.app/api/share/' + match[1], {
        redirect: 'error',
        signal: AbortSignal.timeout(timeoutMs),
      });
    } catch {
      throw new Error('Share download failed or timed out; check connectivity and the share link');
    }
    if (response.status === 404 || response.status === 410) {
      throw new Error('This share has expired or been revoked');
    }
    if (!response.ok) throw new Error('Could not load share (HTTP ' + response.status + ')');
    try {
      payload = await readResponse(response, maxBytes);
    } catch {
      throw new Error('Share body is unavailable, timed out, or exceeds the download limit');
    }
  }

  // v1: version, flags, 12-byte IV, ciphertext, 16-byte authentication tag.
  if (payload.length < 30) throw new Error('Share payload is truncated');
  if (payload[0] !== 1) throw new Error('Unsupported share format version');
  if (payload[1] & ~1) throw new Error('Unsupported share format flags');
  const key = await webcrypto.subtle.importKey('raw', keyBytes, 'AES-GCM', false, ['decrypt']);
  let plain;
  try {
    plain = Buffer.from(await webcrypto.subtle.decrypt(
      { name: 'AES-GCM', iv: payload.subarray(2, 14) }, key, payload.subarray(14)
    ));
  } catch {
    throw new Error('Could not decrypt share; key is wrong or payload is damaged');
  }
  if (payload[1] & 1) {
    try {
      plain = gunzipSync(plain, { maxOutputLength: maxPlainBytes });
    } catch {
      throw new Error('Compressed share is invalid or exceeds the decoded size limit');
    }
  }
  if (plain.length > maxPlainBytes) throw new Error('Share exceeds the decoded size limit');
  let doc;
  try {
    doc = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(plain));
  } catch {
    throw new Error('Share does not contain valid UTF-8 JSON');
  }
  if (!doc || doc.v !== 1 || !['file', 'folder'].includes(doc.kind) ||
      typeof doc.name !== 'string' || !Array.isArray(doc.files) ||
      !doc.files.length || doc.files.length > 1000 ||
      doc.files.some(file => !file || typeof file.content !== 'string' ||
        !(typeof file.path === 'string' || typeof file.name === 'string'))) {
    throw new Error('Share document has an unsupported or incomplete structure');
  }
  return doc;
}

export function renderMarkdown(doc) {
  if (doc.files.length === 1) return doc.files[0].content;
  return doc.files.map(file => {
    const label = String(file.path || file.name).replace(/[\r\n]/g, ' ').replace(/-->/g, '-- >');
    return '<!-- mdread file: ' + label + ' -->\n\n' + file.content;
  }).join('\n\n---\n\n');
}

async function main(args) {
  let link;
  let outPath;
  let wantJson = false;
  for (let index = 0; index < args.length; index++) {
    const arg = args[index];
    if (arg === '--json' && !wantJson) {
      wantJson = true;
    } else if (arg === '--out' && !outPath) {
      outPath = args[++index];
      if (!outPath || outPath.startsWith('--')) throw new Error('--out requires a file path');
    } else if (!arg.startsWith('--') && !link) {
      link = arg;
    } else {
      throw new Error('Unknown or repeated argument');
    }
  }
  if (!link) throw new Error('Usage: mdread-fetch.mjs <share-url> [--json] [--out file]');
  const doc = await loadShare(link);
  const output = wantJson ? JSON.stringify(doc, null, 2) + '\n' : renderMarkdown(doc);
  if (outPath) {
    try {
      writeFileSync(outPath, output, { encoding: 'utf8', mode: 0o600, flag: 'wx' });
    } catch {
      throw new Error('Cannot save output; use a new file in an existing writable scratch directory');
    }
    process.stderr.write('Saved ' + Buffer.byteLength(output) + ' bytes from ' + doc.files.length + ' file(s)\n');
  } else {
    process.stdout.write(output);
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  main(process.argv.slice(2)).catch(error => {
    process.stderr.write('mdread-fetch: ' + error.message + '\n');
    process.exitCode = 1;
  });
}
