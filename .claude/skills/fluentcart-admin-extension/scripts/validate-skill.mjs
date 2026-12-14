#!/usr/bin/env node
// Keeps the skill healthy after it edits itself. Run after every "Learn" step:
//   node .claude/skills/fluentcart-admin-extension/scripts/validate-skill.mjs
import {execFileSync} from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const SKILL = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const LIMITS = {'SKILL.md': 200, 'references/*.md': 150, 'inventory.md': 80};
const problems = [];
const read = (file) => fs.readFileSync(path.join(SKILL, file), 'utf8');
const walk = (dir) => fs.readdirSync(path.join(SKILL, dir), {withFileTypes: true})
    .flatMap((e) => e.isDirectory() ? walk(path.join(dir, e.name)) : [path.join(dir, e.name)]);

// Frontmatter: name and description within Claude's limits.
const skill = read('SKILL.md');
const front = (skill.match(/^---\n([\s\S]*?)\n---/) || [])[1] || '';
const name = (front.match(/^name:\s*(.+)$/m) || [])[1] || '';
const description = (front.match(/^description:\s*(.+)$/m) || [])[1] || '';
if (!/^[a-z0-9-]{1,64}$/.test(name)) problems.push(`name "${name}" must be lowercase letters, digits, hyphens, max 64`);
if (name !== path.basename(SKILL)) problems.push(`name "${name}" must match the folder "${path.basename(SKILL)}"`);
if (!description || description.length > 1024) problems.push(`description is ${description.length} chars (1–1024)`);

// Line budgets: progressive disclosure only works while files stay short.
for (const file of walk('.').filter((f) => f.endsWith('.md'))) {
    const limit = LIMITS[file] || (file.startsWith('references/') ? LIMITS['references/*.md'] : null);
    const lines = read(file).split('\n').length;
    if (limit && lines > limit) problems.push(`${file} has ${lines} lines (limit ${limit}); consolidate or split`);

    // Links resolve.
    for (const [, link] of read(file).matchAll(/\]\(([^)#\s]+)(?:#[^)]*)?\)/g)) {
        if (/^https?:/.test(link)) continue;
        if (!fs.existsSync(path.join(SKILL, path.dirname(file), link))) problems.push(`${file}: broken link ${link}`);
    }

    // Dates rot: only the lessons log may carry them.
    if (file !== 'references/lessons.md' && /\b20\d\d-\d\d-\d\d\b/.test(read(file))) {
        problems.push(`${file}: contains a date; keep dates in references/lessons.md only`);
    }
}

// Eval files parse and keep their shape.
for (const [file, check] of [
    ['evals/evals.json', (data) => Array.isArray(data.evals) && data.evals.every((e) => e.id && e.prompt && e.expected_output)],
    ['evals/trigger-evals.json', (data) => Array.isArray(data) && data.every((q) => q.query && typeof q.should_trigger === 'boolean')],
]) {
    try {
        if (!check(JSON.parse(read(file)))) problems.push(`${file}: unexpected shape`);
    } catch (error) {
        problems.push(`${file}: ${error.message}`);
    }
}

// Templates still parse.
const tryRun = (cmd, args, label) => {
    try {
        execFileSync(cmd, args, {stdio: 'pipe'});
    } catch (error) {
        problems.push(`${label}: ${String(error.stderr || error.message).trim().split('\n')[0]}`);
    }
};
for (const file of walk('assets/templates')) {
    const full = path.join(SKILL, file);
    if (file.endsWith('.php')) tryRun('php', ['-l', full], file);
    if (/\.(m?js)$/.test(file)) tryRun('node', ['--check', full], file);
}

if (problems.length) {
    console.error(`Skill check failed:\n- ${problems.join('\n- ')}`);
    process.exit(1);
}
console.log(`Skill check passed: ${name} (${description.length}-char description, ${walk('.').length} files).`);
