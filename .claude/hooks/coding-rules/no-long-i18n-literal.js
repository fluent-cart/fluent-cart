/**
 * Long admin sentences ship under a short key from reservedWords.json.
 *
 * Wrong (admin Vue/JS):
 *   translate('Coupons will be calculated based on their priority. The lower the number the higher the priority is.')
 *
 * Right:
 *   reservedWords.json: "Coupon_Coupons_Calculated": "Coupons will be calculated ..."
 *   translate('Coupon_Coupons_Calculated')
 *   then npm run translate (the map writes 'Key' => __('sentence'), so translators still see the sentence)
 *
 * Only admin bundles: the block editor, customer portal and checkout ship their own maps without reserved keys.
 * Diff-aware: a literal already in the old content does not block an unrelated edit.
 */

const { JS_LIKE } = require('./_shared');

const MAX_LENGTH = 80;
const ADMIN_DIRS = /\/resources\/(admin|withdrawal|order-bump|addon-assets|attributes|accounting-export)\//;
const CALL = /(?:(?<![\w$.])translate|\$t)\(\s*(['"`])((?:\\.|(?!\1)[^\\])*)\1/g;

function longLiterals(content) {
    const found = [];
    let match;
    CALL.lastIndex = 0;
    while ((match = CALL.exec(content)) !== null) {
        if (match[1] === '`' && match[2].includes('${')) {
            continue;
        }
        const text = match[2].replace(/\\(.)/g, '$1');
        // Characters, not UTF-16 units: an arrow or an accent is one
        if (Array.from(text).length >= MAX_LENGTH) {
            found.push(text);
        }
    }
    return found;
}

module.exports = function checkLongI18nLiteral({ filePath, content, oldContent }) {
    if (!content || !JS_LIKE.test(filePath) || !ADMIN_DIRS.test(filePath.replace(/\\/g, '/')) || /\/BlockEditor\//.test(filePath)) {
        return [];
    }

    const old = new Set(longLiterals(oldContent || ''));
    const added = longLiterals(content).filter((text) => !old.has(text));
    if (!added.length) {
        return [];
    }

    return [{
        rule: 'no-long-i18n-literal',
        pattern: `admin translate() literal of ${MAX_LENGTH}+ chars ("${added[0].slice(0, 50)}...") — add it to reservedWords.json under an Area_Short_Words key, call translate('Key'), then npm run translate`,
    }];
};
