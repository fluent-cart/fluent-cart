/**
 * Block new TODO / FIXME markers in PHP, JS-like, and stylesheet files.
 * Open work items belong in a tracker, not in source.
 */

const {
  PHP_EXT, JS_LIKE, STYLE_EXT,
  DEBUG_ALLOWED_PATHS,
  pathAllowedFor,
} = require('./_shared');

const PATTERNS = [
  { re: /\/\/\s*TODO\b/i,   name: '// TODO' },
  { re: /\/\/\s*FIXME\b/i,  name: '// FIXME' },
  { re: /\/\*\s*TODO\b/i,   name: '/* TODO' },
  { re: /#\s*TODO\b/i,      name: '# TODO' },
  { re: /<!--\s*TODO\b/i,   name: '<!-- TODO' },
];

module.exports = function checkNoTodoFixme({ filePath, content }) {
  if (!content) return [];
  if (!PHP_EXT.test(filePath) && !JS_LIKE.test(filePath) && !STYLE_EXT.test(filePath)) return [];
  if (pathAllowedFor(filePath, DEBUG_ALLOWED_PATHS)) return [];

  const violations = [];
  for (const p of PATTERNS) {
    if (p.re.test(content)) violations.push({ rule: 'no-todo', pattern: p.name });
  }
  return violations;
};
