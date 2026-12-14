/**
 * Blocks Edit operations that remove or rename an add_action / add_filter
 * registration for a fluent_cart/ hook without leaving a backward-compat bridge.
 *
 * Root cause this was added for:
 *   A listener was moved from add_action('fluent_cart/before_payment_methods', ...)
 *   to add_action('fluent_cart/checkout/b2b_extra_fields', ...).
 *   The old do_action() call site still fired but nothing listened — the VAT
 *   field silently disappeared from any checkout template using the
 *   fluent-cart/checkout-eu-vat block. 10k+ sites affected.
 *
 * Only applies on Edit (we need old_string vs new_string to detect a removal).
 * Scoped to fluent_cart/ prefixed hooks to avoid noise from WP core hooks.
 */

const { PHP_EXT, pathAllowedFor } = require('./_shared');

// Paths where the rewire-hook guard should not apply (test probes, scaffolding, etc.)
const REWIRE_SKIP_PATHS = [
  '/mu-plugins/',
  '/vendor/',
  '/node_modules/',
  '/dev/',
  '/tests/',
  '/Tests/',
  '/.claude/',
];

function extractHookRegistrations(str) {
  const regex = /\b(?:add_action|add_filter)\s*\(\s*['"]([^'"]+)['"]/g;
  const names = new Set();
  let m;
  while ((m = regex.exec(str)) !== null) {
    if (m[1].startsWith('fluent_cart')) {
      names.add(m[1]);
    }
  }
  return names;
}

// Strip PHP/JS comments so a hook name inside a comment is not matched.
function stripComments(str) {
  return str
    .replace(/\/\/[^\n]*/g, '')
    .replace(/#[^\n]*/g, '')
    .replace(/\/\*[\s\S]*?\*\//g, '');
}

// A valid bridge must be one of the four recognised function calls with the
// hook name as first argument. Any other mention (log, variable, string, echo)
// does not count as a bridge.
const BRIDGE_FNS = '(?:add_action|add_filter|apply_filters_deprecated|do_action_deprecated)';

function hasBridge(hookName, str) {
  const escaped = hookName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const re = new RegExp(`\\b${BRIDGE_FNS}\\s*\\(\\s*['"]${escaped}['"]`);
  return re.test(stripComments(str));
}

module.exports = function checkNoRewireHook({ tool, filePath, content, oldContent, ti }) {
  if (!PHP_EXT.test(filePath)) return [];
  if (pathAllowedFor(filePath, REWIRE_SKIP_PATHS)) return [];

  let oldStr, newStr;
  if (tool === 'Edit') {
    oldStr = ti.old_string || '';
    newStr = ti.new_string || '';
  } else if (tool === 'Write') {
    oldStr = oldContent || '';
    newStr = content || '';
  } else {
    return [];
  }

  const oldHooks = extractHookRegistrations(oldStr);
  const newHooks = extractHookRegistrations(newStr);

  const removed = [...oldHooks].filter((h) => !newHooks.has(h));
  if (removed.length === 0) return [];

  // Allow through if a real code bridge for the old hook name exists in
  // new_string (shim add_action, apply_filters_deprecated, do_action_deprecated,
  // etc.). Comment-only mentions do not qualify as a bridge.
  const trulyOrphaned = removed.filter((h) => !hasBridge(h, newStr));
  if (trulyOrphaned.length === 0) return [];

  return trulyOrphaned.map((hookName) => ({
    rule: 'no-rewire-hook-without-bridge',
    pattern: `add_action/add_filter('${hookName}', ...) was removed — third-party listeners will silently break (10k+ users). Keep a shim registration on the old hook OR use apply_filters_deprecated. See backward-compat.md → STOP AND INTERVIEW.`,
  }));
};
