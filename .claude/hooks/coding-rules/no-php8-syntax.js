/**
 * Block PHP 8+ syntax in this PHP 7.4 codebase: null-safe operator (?->)
 * and match expressions. Use ternary / null-coalescing / switch instead.
 */

const { PHP_EXT, DEBUG_ALLOWED_PATHS, pathAllowedFor } = require('./_shared');

const PATTERNS = [
  { re: /\?->/m,           name: 'PHP 8 null-safe (?->)' },
  { re: /\bmatch\s*\(/m,   name: 'PHP 8 match expression' },
];

module.exports = function checkNoPhp8Syntax({ filePath, content }) {
  if (!content || !PHP_EXT.test(filePath)) return [];
  if (pathAllowedFor(filePath, DEBUG_ALLOWED_PATHS)) return [];

  const violations = [];
  for (const p of PATTERNS) {
    if (p.re.test(content)) violations.push({ rule: 'no-php8-syntax', pattern: p.name });
  }
  return violations;
};