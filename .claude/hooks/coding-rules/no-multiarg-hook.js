/**
 * Diff-aware enforcement of the codebase convention:
 *   apply_filters($tag, $value)        — exactly two args
 *   do_action($tag, $payload)          — exactly two args
 *
 * The codebase already has ~235 legacy multi-arg calls, so blocking on
 * every occurrence would prevent any safe edit of files that contain one.
 * Instead we only flag NEWLY introduced multi-arg calls:
 *   - Edit:  compare old_string vs new_string
 *   - Write: compare on-disk content (if present) vs new content
 *   - New file: every multi-arg call is new → flag
 */

const {
  PHP_EXT,
  DEBUG_ALLOWED_PATHS,
  pathAllowedFor,
  findMultiArgHookCalls,
} = require('./_shared');

module.exports = function checkNoMultiargHook({ filePath, content, oldContent }) {
  if (!PHP_EXT.test(filePath)) return [];
  if (pathAllowedFor(filePath, DEBUG_ALLOWED_PATHS)) return [];

  const oldCalls = findMultiArgHookCalls(oldContent || '');
  const newCalls = findMultiArgHookCalls(content || '');
  if (newCalls.length <= oldCalls.length) return [];

  // Identify net-new calls by snippet match. If snippets shifted (e.g. pure
  // reformat) but count went up, fall back to the last new entry so the
  // operator still gets a hint.
  const oldKeys = new Set(oldCalls.map((c) => c.fn + '|' + c.snippet));
  const introduced = newCalls.filter((c) => !oldKeys.has(c.fn + '|' + c.snippet));
  const reportable = introduced.length > 0 ? introduced : newCalls.slice(-1);

  return reportable.map((v) => ({
    rule: 'no-multiarg-hook',
    pattern: `${v.fn}(...) with ${v.argCount} args — ${v.fn === 'apply_filters' ? 'max 3 (tag + value + context array)' : 'max 2 (tag + payload)'}. Snippet: ${v.snippet}`,
  }));
};
