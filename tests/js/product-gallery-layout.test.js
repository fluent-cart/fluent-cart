import {describe, expect, it} from 'vitest';
import {CONTENT, CONTROLS, firstChildLayout, isConfigured, keepInsertedBlock, seedAttributes} from '@/BlockEditor/ProductGallery/galleryLayout.js';

const saved = (thumbPosition) => ({thumbPosition, enableImageZoom: 'no', scrollableThumbs: 'yes', maxThumbnails: '4', thumbnailMode: 'by-variants'});
const content = [CONTENT, {enableImageZoom: 'no'}];
const controls = (extra = {}) => [CONTROLS, {scrollableThumbs: 'yes', maxThumbnails: '4', thumbnailMode: 'by-variants', ...extra}];

describe('Product Gallery first child layout', () => {
    it('draws the saved thumbnail position with the saved settings', () => {
        // The 14px gap the old top and bottom positions had.
        expect(firstChildLayout(saved('bottom'), [CONTENT])).toEqual([content, controls({style: {spacing: {margin: {top: '14px'}}}})]);
        expect(firstChildLayout(saved('top'), [CONTROLS])).toEqual([controls({style: {spacing: {margin: {bottom: '14px'}}}}), content]);

        const [[group, groupAttributes, left]] = firstChildLayout(saved('left'), [CONTENT]);
        expect(group).toBe('core/group');
        expect(groupAttributes.layout).toMatchObject({type: 'flex', flexWrap: 'nowrap'});
        expect(left).toEqual([controls({orientation: 'vertical'}), content]);
        expect(firstChildLayout(saved('right'), [CONTROLS])[0][2]).toEqual([content, controls({orientation: 'vertical'})]);
    });

    it('leaves any other first insert alone', () => {
        expect(firstChildLayout(saved('bottom'), ['core/heading'])).toBeNull();
        // A redo or paste of a whole layout.
        expect(firstChildLayout(saved('bottom'), [CONTENT, CONTROLS])).toBeNull();
        expect(firstChildLayout(saved('left'), ['core/group'])).toBeNull();
    });
});

describe('Product Gallery child seeding', () => {
    const gallery = saved('bottom');

    it('copies the gallery settings into a child still at its defaults', () => {
        expect(seedAttributes(gallery, CONTENT, {enableImageZoom: 'yes'})).toEqual({enableImageZoom: 'no'});
        expect(seedAttributes(gallery, CONTROLS, {scrollableThumbs: 'no', maxThumbnails: '', thumbnailMode: 'all'}))
            .toEqual({scrollableThumbs: 'yes', maxThumbnails: '4', thumbnailMode: 'by-variants'});
    });

    it('keeps what the user set and skips a gallery at its defaults', () => {
        expect(seedAttributes(gallery, CONTROLS, {scrollableThumbs: 'no', maxThumbnails: '2', thumbnailMode: 'all'})).toEqual({scrollableThumbs: 'yes', thumbnailMode: 'by-variants'});
        expect(seedAttributes({...gallery, thumbnailMode: 'all'}, CONTROLS, {scrollableThumbs: 'no', maxThumbnails: '2', thumbnailMode: 'all'})).toEqual({scrollableThumbs: 'yes'});
        expect(seedAttributes({enableImageZoom: 'yes'}, CONTENT, {enableImageZoom: 'yes'})).toBeNull();
        expect(seedAttributes(gallery, 'core/columns', {})).toBeNull();
    });
});

describe('Product Gallery first insert keeps the inserted block', () => {
    const block = (name, attributes, innerBlocks = []) => ({clientId: name + '-new', name, attributes, innerBlocks});
    const defaults = {scrollableThumbs: 'no', maxThumbnails: '', orientation: 'horizontal'};

    const layout = () => [block('core/group', {}, [block(CONTROLS, {scrollableThumbs: 'yes', maxThumbnails: '4', orientation: 'vertical'}), block(CONTENT, {})])];

    it('keeps a configured block as it is, even its values that equal a default', () => {
        const pasted = {clientId: 'pasted', name: CONTROLS, attributes: {scrollableThumbs: 'no', maxThumbnails: '2', orientation: 'horizontal', thumb_size: '60px'}, innerBlocks: []};

        const [group] = keepInsertedBlock(layout(), pasted, defaults);
        expect(group.innerBlocks[0]).toBe(pasted);
        expect(group.innerBlocks[1].clientId).toBe(CONTENT + '-new');
    });

    it('gives a fresh block the layout settings and keeps its id', () => {
        const fresh = {clientId: 'fresh', name: CONTROLS, attributes: {scrollableThumbs: 'no', maxThumbnails: '', orientation: 'horizontal'}, innerBlocks: []};

        const [group] = keepInsertedBlock(layout(), fresh, defaults);
        expect(group.innerBlocks[0].clientId).toBe('fresh');
        expect(group.innerBlocks[0].attributes).toEqual({scrollableThumbs: 'yes', maxThumbnails: '4', orientation: 'vertical'});
    });
});

describe('Product Gallery configured block check', () => {
    it('is true only when a setting is off its default', () => {
        const defaults = {scrollableThumbs: 'no', orientation: 'horizontal'};
        expect(isConfigured({scrollableThumbs: 'no', orientation: 'horizontal'}, defaults)).toBe(false);
        expect(isConfigured({scrollableThumbs: 'no', orientation: 'horizontal', style: {spacing: {}}}, defaults)).toBe(true);
    });
});
