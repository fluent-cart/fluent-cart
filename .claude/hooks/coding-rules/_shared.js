/**
 * Shared helpers for the coding-rules hook modules.
 * - File-extension regexes (PHP, JS-like, style)
 * - Path allowlists (debug, error_log)
 * - pathAllowedFor (handles absolute + relative paths)
 * - findMultiArgHookCalls (depth-balanced PHP arg counter)
 */

const PHP_EXT = /\.php$/i;
const JS_LIKE = /\.(js|jsx|ts|tsx|vue|mjs|cjs)$/i;
const STYLE_EXT = /\.(scss|css|sass|less)$/i;

const DEBUG_ALLOWED_PATHS = [
  '/vendor/',
  '/node_modules/',
  '/dev/',
  '/tests/',
  '/Tests/',
  '/.claude/',
  '/dev-docs/',
];

// Files where error_log() is acceptable (CLI tasks, cron, dedicated loggers)
const ERROR_LOG_ALLOWED_PATHS = [
  '/vendor/',
  '/node_modules/',
  '/dev/',
  '/.claude/',
  '/Hooks/CLI/',
  '/CronHandler.php',
  '/ErrorHandler',
  '/Logger',
];

function pathAllowedFor(filePath, allowList) {
  // Match both absolute (/Volumes/.../vendor/foo.php) and relative (vendor/foo.php).
  return allowList.some((p) => {
    if (filePath.includes(p)) return true;
    if (p.startsWith('/') && filePath.startsWith(p.slice(1))) return true;
    return false;
  });
}

/**
 * Find apply_filters / do_action calls with more than 2 arguments.
 * Skips apply_filters_deprecated, do_action_deprecated, do_action_ref_array,
 * add_filter, add_action — those legitimately take more args.
 *
 * Walks each call balancing (), [], {} and skipping commas inside string literals,
 * so commas inside arrays / nested calls do not produce false positives.
 */
function findMultiArgHookCalls(content) {
  const results = [];
  const callRegex = /\b(apply_filters|do_action)\s*\(/g;
  let m;
  while ((m = callRegex.exec(content)) !== null) {
    const fnName = m[1];
    let i = m.index + m[0].length;
    let depth = 1;
    let topLevelCommas = 0;
    let inString = null;
    while (i < content.length && depth > 0) {
      const ch = content[i];
      const prev = i > 0 ? content[i - 1] : '';
      if (inString) {
        if (ch === inString && prev !== '\\') inString = null;
      } else if (ch === '"' || ch === "'") {
        inString = ch;
      } else if (ch === '(' || ch === '[' || ch === '{') {
        depth++;
      } else if (ch === ')' || ch === ']' || ch === '}') {
        depth--;
        if (depth === 0) break;
      } else if (ch === ',' && depth === 1) {
        topLevelCommas++;
      }
      i++;
    }
    const argCount = topLevelCommas + 1;
    // apply_filters allows 3 args: tag + primary value + context array.
    // do_action stays at 2: tag + payload.
    const maxArgs = fnName === 'apply_filters' ? 3 : 2;
    if (argCount > maxArgs) {
      const snippet = content
        .substring(m.index, Math.min(m.index + 100, content.length))
        .split('\n')[0]
        .trim();
      results.push({ fn: fnName, argCount, snippet });
    }
  }
  return results;
}

module.exports = {
  PHP_EXT,
  JS_LIKE,
  STYLE_EXT,
  DEBUG_ALLOWED_PATHS,
  ERROR_LOG_ALLOWED_PATHS,
  pathAllowedFor,
  findMultiArgHookCalls,
};
