export const GALLERY = 'fluent-cart/product-gallery';
export const CONTENT = 'fluent-cart/gallery-content';
export const CONTROLS = 'fluent-cart/gallery-controls';

// When a lone Gallery Content or Controls goes into an empty gallery: the layout its saved settings draw, else null.
export const firstChildLayout = (attributes, insertedNames) => {
    if (insertedNames.length !== 1 || ![CONTENT, CONTROLS].includes(insertedNames[0])) return null;

    const position = attributes.thumbPosition;
    const side = position === 'left' || position === 'right';
    const content = [CONTENT, {enableImageZoom: attributes.enableImageZoom}];
    const controls = [CONTROLS, {
        scrollableThumbs: attributes.scrollableThumbs,
        maxThumbnails: attributes.maxThumbnails,
        thumbnailMode: attributes.thumbnailMode,
        ...(side ? {orientation: 'vertical'} : {}),
    }];

    // The 14px gap the old top and bottom positions drew between image and strip.
    if (position === 'top') return [[CONTROLS, {...controls[1], style: {spacing: {margin: {bottom: '14px'}}}}], content];
    if (!side) return [content, [CONTROLS, {...controls[1], style: {spacing: {margin: {top: '14px'}}}}]];

    return [['core/group', {
        layout: {type: 'flex', flexWrap: 'nowrap', verticalAlignment: 'top'},
        style: {spacing: {blockGap: '14px'}},
    }, position === 'left' ? [controls, content] : [content, controls]]];
};

// A pasted or moved block has a setting off its default; a fresh one from the inserter has none.
export const isConfigured = (attributes, defaults) => Object.entries(attributes).some(([key, value]) => value !== defaults[key]);

// Put the inserted block in place of its layout copy. A configured (pasted, moved) block keeps every setting;
// only a fresh one, all at defaults, takes the layout's settings.
export const keepInsertedBlock = (blocks, inserted, defaults) => blocks.map((block) => {
    if (block.name !== inserted.name) {
        return {...block, innerBlocks: keepInsertedBlock(block.innerBlocks, inserted, defaults)};
    }
    return isConfigured(inserted.attributes, defaults) ? inserted : {...inserted, attributes: {...inserted.attributes, ...block.attributes}};
});

// The gallery settings a child takes over, with the child's default for each.
const SEEDED = {
    [CONTENT]: {enableImageZoom: 'yes'},
    [CONTROLS]: {scrollableThumbs: 'no', maxThumbnails: '', thumbnailMode: 'all'},
};

// For a child just inserted into a gallery: the gallery settings for each key still at its default, else null.
export const seedAttributes = (galleryAttributes, name, attributes) => {
    const seed = {};
    Object.entries(SEEDED[name] || {}).forEach(([key, fallback]) => {
        const value = galleryAttributes[key];
        if (attributes[key] === fallback && value !== undefined && value !== fallback) {
            seed[key] = value;
        }
    });

    return Object.keys(seed).length ? seed : null;
};
