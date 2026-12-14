/**
 * Block debug output left in real code: dd, var_dump, print_r(_, true),
 * error_log (outside dedicated loggers/CLI/cron), console.*, debugger.
 */

const {
  PHP_EXT, JS_LIKE,
  DEBUG_ALLOWED_PATHS, ERROR_LOG_ALLOWED_PATHS,
  pathAllowedFor,
} = require('./_shared');

const PHP_DEBUG = [
  { re: /(^|\W)dd\s*\(/m,                          name: 'dd(' },
  { re: /(^|\W)var_dump\s*\(/m,                    name: 'var_dump(' },
  { re: /(^|\W)print_r\s*\([^)]*,\s*true\s*\)/m,   name: 'print_r(..., true)' },
];

const JS_DEBUG = [
  { re: /\bconsole\.(log|warn|error|info|debug|trace)\s*\(/m, name: 'console.*(' },
  { re: /\bdebugger\s*;?/m,                                   name: 'debugger;' },
];

module.exports = function checkNoDebugCode({ filePath, content }) {
  if (!content) return [];
  const violations = [];

  if (PHP_EXT.test(filePath) && !pathAllowedFor(filePath, DEBUG_ALLOWED_PATHS)) {
    for (const p of PHP_DEBUG) {
      if (p.re.test(content)) violations.push({ rule: 'no-debug-php', pattern: p.name });
    }
    if (/(^|\W)error_log\s*\(/m.test(content)
        && !pathAllowedFor(filePath, ERROR_LOG_ALLOWED_PATHS)) {
      violations.push({ rule: 'no-debug-php', pattern: 'error_log(' });
    }
  }

  if (JS_LIKE.test(filePath) && !pathAllowedFor(filePath, DEBUG_ALLOWED_PATHS)) {
    for (const p of JS_DEBUG) {
      if (p.re.test(content)) violations.push({ rule: 'no-debug-js', pattern: p.name });
    }
  }

  return violations;
};
