#!/usr/bin/env node

/**
 * Claude Code PreToolUse Hook: Enforce FluentCart Coding Rules
 *
 * Fires DURING coding (not at PR time). Each rule lives in its own module
 * under ./coding-rules/. This entry script:
 *   1. Reads the tool call from stdin (JSON).
 *   2. Builds the context (filePath, content, oldContent for diff-aware rules).
 *   3. Runs every applicable rule, collects { rule, pattern } violations.
 *   4. Exits 0 if clean, 2 with a formatted block message otherwise.
 *
 * Add a new rule by dropping a module in ./coding-rules/ that exports a
 * function returning a violation array, and registering it below.
 */

const fs = require('fs');

const FILE_RULES = [
  require('./coding-rules/no-debug-code'),
  require('./coding-rules/no-todo-fixme'),
  require('./coding-rules/no-php8-syntax'),
  require('./coding-rules/no-remove-deprecated'),
  require('./coding-rules/no-multiarg-hook'),
  require('./coding-rules/no-bare-i18n-concat'),
  require('./coding-rules/no-long-i18n-literal'),
  require('./coding-rules/no-rewire-hook'),
];

const BASH_RULES = [
  require('./coding-rules/no-no-verify'),
];

let input = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (c) => (input += c));
process.stdin.on('end', () => {
  try {
    const data = JSON.parse(input);
    const tool = data.tool_name || '';
    const ti = data.tool_input || {};
    if (tool === 'Edit' || tool === 'Write') runFileRules(tool, ti);
    else if (tool === 'Bash') runBashRules(ti);
    else process.exit(0);
  } catch (e) {
    process.exit(0); // never break Claude on hook crash
  }
});

function runFileRules(tool, ti) {
  const filePath = ti.file_path || '';
  const content = tool === 'Edit' ? (ti.new_string || '') : (ti.content || '');

  // Empty Write = nothing to check. Empty Edit new_string IS meaningful
  // (it represents a deletion) — must keep checking, especially for the
  // apply_filters_deprecated removal rule.
  if (tool === 'Write' && !content) process.exit(0);

  let oldContent = '';
  if (tool === 'Edit') {
    oldContent = ti.old_string || '';
  } else if (tool === 'Write') {
    try {
      if (fs.existsSync(filePath)) oldContent = fs.readFileSync(filePath, 'utf8');
    } catch (e) {
      oldContent = '';
    }
  }

  const ctx = { tool, filePath, content, oldContent, ti };
  const violations = FILE_RULES.flatMap((rule) => rule(ctx));
  if (violations.length === 0) process.exit(0);

  blockWith(`File: ${filePath}`, violations);
}

function runBashRules(ti) {
  const command = (ti.command || '').trim();
  if (!command) process.exit(0);

  const violations = BASH_RULES.flatMap((rule) => rule({ command, ti }));
  if (violations.length === 0) process.exit(0);

  blockWith(`Command: ${command.split('\n')[0].slice(0, 100)}`, violations);
}

function blockWith(label, violations) {
  const lines = [
    'BLOCKED by .claude/hooks/enforce-coding-rules.js',
    '',
    label,
    '',
    'Violations:',
    ...violations.map((v) => `  - ${v.rule}: ${v.pattern}`),
    '',
    'Each rule above is defined in .claude/hooks/coding-rules/<rule>.js.',
    '',
    'If you genuinely need this (rare):',
    '  - error_log → use Logger / activity log, OR move file under an allow-listed path',
    '  - debug code → remove BEFORE the edit lands; do not commit and clean up later',
    '  - apply_filters_deprecated → keep the bridge until the new hook has shipped a release',
    '  - PHP 8 syntax → this codebase targets PHP 7.4. Use ternary / null coalescing.',
    '  - multi-arg hook → apply_filters: max 3 args (tag + value + context array); do_action: max 2 args (tag + payload)',
    '  - --no-verify → fix the failing hook, do not bypass',
    '  - i18n concat/unnumbered → PHP: sprintf(__("%1$s - %2$s", "fluent-cart"), $a, $b) with /* translators: 1: … */ comment',
    '                             Vue: translate("%1$s - %2$s", a, b) with /* translators: %1$s: … */ comment',
    '  - long admin i18n literal → reservedWords.json "Area_Short_Words": "sentence", translate("Area_Short_Words"), npm run translate',
  '  - rewired hook → STOP. Present backward-compat options to the developer FIRST.',
    '    Options: (1) register on BOTH hooks  (2) apply_filters_deprecated bridge  (3) confirmed-zero-consumers removal with changelog  (4) keep old hook name',
  ];
  process.stderr.write(lines.join('\n') + '\n');
  process.exit(2);
}
