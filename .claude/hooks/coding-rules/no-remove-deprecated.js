/**
 * Block Edits that strip a line containing apply_filters_deprecated(.
 * That bridge keeps consumers of the old hook name working after rename;
 * removing it silently breaks them.
 *
 * Only applies on Edit (we need both old_string and new_string to detect
 * a removal — Write rewrites the whole file and the same signal is harder
 * to define there).
 */

const { PHP_EXT } = require('./_shared');

module.exports = function checkNoRemoveDeprecated({ tool, filePath, ti }) {
  if (tool !== 'Edit' || !PHP_EXT.test(filePath)) return [];
  const oldStr = ti.old_string || '';
  const newStr = ti.new_string || '';
  if (/apply_filters_deprecated\s*\(/.test(oldStr)
      && !/apply_filters_deprecated\s*\(/.test(newStr)) {
    return [{
      rule: 'no-remove-deprecated-bridge',
      pattern: 'removed apply_filters_deprecated(...) — kills new-prefix consumers',
    }];
  }
  return [];
};
