import translate from "@/utils/translator/Translator";

export const COLOR_NAME_MAP = {
    'dark navy':    '#1A2332',
    'dark slate':   '#374151',
    'slate gray':   '#6b7280',
    'light gray':   '#9CA3AF',
    'pearl':        '#D1D5DB',
    'white':        '#ffffff',
    'red':          '#ef4444',
    'orange':       '#F97316',
    'yellow':       '#eab308',
    'amber':        '#CA8A04',
    'green':        '#22c55e',
    'dark green':   '#4D7C0F',
    'teal':         '#0D9488',
    'blue':         '#3b82f6',
    'navy':         '#1E3A8A',
    'purple':       '#7C3AED',
    'pink':         '#EC4899',
    'dark red':     '#991B1B',
    'brown':        '#92400E',
    'cream':        '#FEF3C7',
    'mint':         '#5EEAD4',
    'steel':        '#475569',
    'burnt orange': '#EA580C',
    'forest':       '#15803D',
    // aliases — point to nearest swatch; deduplicated out of COLOR_SWATCHES by Set
    'black':        '#000000',
    'grey':         '#6b7280',
    'gray':         '#6b7280',
    'violet':       '#7C3AED',
    'indigo':       '#1E3A8A',
    'cyan':         '#0D9488',
    'turquoise':    '#0D9488',
    'lime':         '#15803D',
    'coral':        '#F97316',
    'maroon':       '#991B1B',
    'olive':        '#4D7C0F',
    'magenta':      '#EC4899',
    'gold':         '#d4af37',
    'silver':       '#c0c0c0',
    'beige':        '#f5f5dc',
};

export const COLOR_SWATCHES = [...new Set(Object.values(COLOR_NAME_MAP))];

// Reverse lookup: hex → canonical name. First occurrence wins so aliases
// like "indigo" → "navy" or "violet" → "purple" don't overwrite the
// canonical label. Hex keys are normalised to lowercase.
export const COLOR_HEX_TO_NAME = Object.entries(COLOR_NAME_MAP).reduce((acc, [name, hex]) => {
    const key = (hex || '').toLowerCase();
    if (key && !acc[key]) acc[key] = name;
    return acc;
}, {});

export function getSuggestedColor(title) {
    if (!title) return null;
    return COLOR_NAME_MAP[title.trim().toLowerCase()] || null;
}

export function getColorName(hex) {
    if (!hex) return null;
    return COLOR_HEX_TO_NAME[hex.trim().toLowerCase()] || null;
}

// The name a swatch shows in its tooltip. One literal call per name, so the translation scan finds each.
// The title a term saves, and the keys above, stay English.
const COLOR_LABELS = {
    'dark navy':    () => translate('Dark Navy'),
    'dark slate':   () => translate('Dark Slate'),
    'slate gray':   () => translate('Slate Gray'),
    'light gray':   () => translate('Light Gray'),
    'pearl':        () => translate('Pearl'),
    'white':        () => translate('White'),
    'red':          () => translate('Red'),
    'orange':       () => translate('Orange'),
    'yellow':       () => translate('Yellow'),
    'amber':        () => translate('Amber'),
    'green':        () => translate('Green'),
    'dark green':   () => translate('Dark Green'),
    'teal':         () => translate('Teal'),
    'blue':         () => translate('Blue'),
    'navy':         () => translate('Navy'),
    'purple':       () => translate('Purple'),
    'pink':         () => translate('Pink'),
    'dark red':     () => translate('Dark Red'),
    'brown':        () => translate('Brown'),
    'cream':        () => translate('Cream'),
    'mint':         () => translate('Mint'),
    'steel':        () => translate('Steel'),
    'burnt orange': () => translate('Burnt Orange'),
    'forest':       () => translate('Forest'),
    'black':        () => translate('Black'),
    'gold':         () => translate('Gold'),
    'silver':       () => translate('Silver'),
    'beige':        () => translate('Beige'),
};

export function getColorLabel(hex) {
    const name = getColorName(hex);
    if (!name) return hex;
    return COLOR_LABELS[name] ? COLOR_LABELS[name]() : name;
}
