/**
 * Enforce numbered placeholders in translatable strings and block concatenation
 * of translation function calls.
 *
 * Wrong (PHP):
 *   __('%s VAT', 'fluent-cart')                        — unnumbered %s
 *   __('VAT', 'fluent-cart') . ' - ' . $countryName   — concat of __() output
 *   . __('rate', 'fluent-cart')                        — concat of __() output
 *
 * Wrong (Vue/JS):
 *   translate('%s VAT', code)                          — unnumbered %s
 *   translate('VAT') + ' - ' + x                      — concat of translate() output
 *
 * Right (PHP):
 *   /* translators: 1: country code, 2: country name, 3: tax type *\/
 *   sprintf(__('%1$s VAT - %2$s - %3$s rate', 'fluent-cart'), $code, $name, $type)
 *
 * Right (Vue/JS):
 *   /* translators: %1$s: country code, %2$s: country name *\/
 *   translate('%1$s VAT - %2$s - %3$s rate', code, name, type)
 */

const { PHP_EXT, JS_LIKE, pathAllowedFor, DEBUG_ALLOWED_PATHS } = require('./_shared');

// PHP: __( or _e( with an unnumbered %s inside the string
const PHP_UNNUMBERED = /\b(?:__|_e|_x|_n|esc_html__|esc_attr__)\s*\(\s*(['"])(?:(?!\1).)*%s(?:(?!\1).)*\1\s*,/;

// PHP: . __( — a dot (concatenation) immediately before a __(  call
const PHP_DOT_BEFORE = /\.\s*__\s*\(\s*['"]/;

// PHP: __(  ...) . — a __(  call's closing paren followed by a dot
// Matches __, 'text-domain') .   allowing the domain arg to appear before ).
const PHP_DOT_AFTER = /\b__\s*\([^;{}]*?['"]fluent-cart[^;{}]*?\)\s*\./;

// JS/Vue: translate( with an unnumbered %s inside the first string arg
const JS_UNNUMBERED = /\btranslate\s*\(\s*(['"`])(?:(?!\1).)*%s(?:(?!\1).)*\1/;

// JS/Vue: + translate(  — a + (concatenation) immediately before a translate( call
const JS_PLUS_BEFORE = /\+\s*translate\s*\(\s*['"` ]/;

// JS/Vue: translate(...)  +  — a translate( call followed by +
// Simplified: closing ) of translate followed by +
// Unrolled loop: the nested (?:[^()]+|...)* form backtracked exponentially on long templates
const JS_PLUS_AFTER = /\btranslate\s*\([^()]*(?:\([^()]*\)[^()]*)*\)\s*\+/;

module.exports = function checkI18nFormat({ filePath, content }) {
    if (!content) return [];
    if (pathAllowedFor(filePath, DEBUG_ALLOWED_PATHS)) return [];

    const violations = [];

    if (PHP_EXT.test(filePath)) {
        if (PHP_UNNUMBERED.test(content)) {
            violations.push({
                rule: 'no-bare-i18n-concat',
                pattern: 'PHP: use numbered placeholders — sprintf(__("%1$s ... %2$s", "fluent-cart"), $a, $b) not __("%s", "fluent-cart")',
            });
        }
        if (PHP_DOT_BEFORE.test(content) || PHP_DOT_AFTER.test(content)) {
            violations.push({
                rule: 'no-bare-i18n-concat',
                pattern: 'PHP: don\'t concatenate __() calls — use sprintf(__("%1$s - %2$s", "fluent-cart"), $a, $b) with a translators comment',
            });
        }
    }

    if (JS_LIKE.test(filePath)) {
        if (JS_UNNUMBERED.test(content)) {
            violations.push({
                rule: 'no-bare-i18n-concat',
                pattern: 'Vue/JS: use numbered placeholders — translate("%1$s ... %2$s", a, b) not translate("%s", a)',
            });
        }
        if (JS_PLUS_BEFORE.test(content) || JS_PLUS_AFTER.test(content)) {
            violations.push({
                rule: 'no-bare-i18n-concat',
                pattern: 'Vue/JS: don\'t concatenate translate() calls — use translate("%1$s - %2$s", a, b) with a translators comment',
            });
        }
    }

    return violations;
};