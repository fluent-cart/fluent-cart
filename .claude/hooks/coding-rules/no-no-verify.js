/**
 * Block --no-verify on git commit/push/merge/rebase.
 * Pre-commit hooks exist for a reason — bypassing them silently ships
 * broken code. If a hook is failing, fix the underlying issue.
 *
 * Strips heredoc bodies and quoted strings BEFORE matching so commit
 * message text containing the literal "--no-verify" (e.g. when documenting
 * this rule) is not flagged as the actual flag.
 */

module.exports = function checkNoNoVerify({ command }) {
  if (!command) return [];

  const stripped = command
    .replace(/<<\s*'?(\w+)'?[\s\S]*?\n\1\b/g, '')
    .replace(/'[^']*'/g, '')
    .replace(/"(\\.|[^"\\])*"/g, '');

  if (/^git\s+(commit|push|merge|rebase)\b/.test(stripped)
      && /--no-verify\b/.test(stripped)) {
    return [{
      rule: 'no-no-verify',
      pattern: '--no-verify on a git command — pre-commit hooks exist for a reason; fix the underlying issue, do not bypass',
    }];
  }
  return [];
};
