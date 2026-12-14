#!/usr/bin/env node
// Lists a PR's review findings and marks which ones this skill already covers.
//
//   node harvest-reviews.mjs WPManageNinja/fluent-cart#3156 WPManageNinja/fluent-cart-pro#482
//
// Covered = matches an entry in references/lessons.md or references/audit-rules.md.
// Every NEW finding must be learned (SKILL.md → "Learn from every run").
import {execFileSync} from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const SKILL = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const known = ['references/lessons.md', 'references/audit-rules.md']
    .map((file) => fs.readFileSync(path.join(SKILL, file), 'utf8'))
    .join('\n');

const STOP = new Set(['the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'for', 'is', 'are', 'still', 'with', 'use', 'uses', 'get', 'gets', 'receive', 'existing']);
const words = (text) => text.toLowerCase().replace(/[^a-z0-9/ -]/g, ' ').split(/\s+/).filter((w) => w.length > 2 && !STOP.has(w));
const knownWords = new Set(words(known));

// Share of the finding's significant words already present in the skill.
const coverage = (title) => {
    const list = words(title);
    return list.length ? list.filter((w) => knownWords.has(w)).length / list.length : 1;
};

const gh = (args) => JSON.parse(execFileSync('gh', ['api', '--paginate', ...args], {encoding: 'utf8'}) || '[]');

const targets = process.argv.slice(2);
if (!targets.length) {
    console.error('usage: harvest-reviews.mjs owner/repo#PR [owner/repo#PR …]');
    process.exit(2);
}

let fresh = 0;
for (const target of targets) {
    const [repo, number] = target.split('#');
    const comments = gh([`repos/${repo}/pulls/${number}/comments`]);
    const findings = comments
        .filter((c) => !c.in_reply_to_id)
        .map((c) => ({
            title: (c.body.split('\n')[0] || '').replace(/<[^>]+>/g, '').replace(/^[^A-Za-z]*(Critical|Important|Minor|Nit)\s*·\s*/i, '').trim(),
            where: `${c.path}:${c.line || c.original_line || '?'}`,
            url: c.html_url,
        }))
        .filter((f) => f.title);

    console.log(`\n${target}: ${findings.length} finding(s)`);
    for (const f of findings) {
        const score = coverage(f.title);
        const isNew = score < 0.6;
        fresh += isNew ? 1 : 0;
        console.log(`  ${isNew ? 'NEW    ' : 'covered'} ${(score * 100).toFixed(0).padStart(3)}%  ${f.title}  (${f.where})`);
        if (isNew) {
            console.log(`          ${f.url}`);
        }
    }
}

console.log(`\n${fresh} new finding(s) to learn.`);
process.exit(fresh ? 1 : 0);
