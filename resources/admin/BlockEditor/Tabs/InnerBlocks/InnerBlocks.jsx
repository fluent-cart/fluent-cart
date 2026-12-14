import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import {Tabs} from "@/BlockEditor/Icons";

const {useBlockProps, useInnerBlocksProps, InnerBlocks, store: blockEditorStore} = wp.blockEditor;
const {registerBlockType} = wp.blocks;
const {useSelect, useDispatch} = wp.data;
const {useEffect, useRef} = wp.element;

const save = () => <InnerBlocks.Content/>;

// Must match InnerBlocks.php: header and content come from the Tab's locked template.
const lockedSupports = {html: false, reusable: false, inserter: false};

const TAB_TEMPLATE = [['fluent-cart/tab-header'], ['fluent-cart/tab-content']];
const HEADER_TEMPLATE = [['core/paragraph', {placeholder: blocktranslate('Tab title')}]];
const CONTENT_TEMPLATE = [['core/paragraph']];

registerBlockType('fluent-cart/tab', {
    apiVersion: 3,
    title: blocktranslate('Tab'),
    icon: {src: Tabs},
    category: 'fluent-cart',
    parent: ['fluent-cart/tabs'],
    // Must match InnerBlocks.php. anchor: the HTML anchor field, so a link to #that-id opens the tab.
    // Declared, so WordPress before 7.0 keeps it in the block comment: a tab saves no wrapper to read it from.
    attributes: {anchor: {type: 'string'}},
    supports: {html: false, reusable: false, anchor: true},
    edit: () => {
        const innerBlocksProps = useInnerBlocksProps(useBlockProps({className: 'fct-tab'}), {
            template: TAB_TEMPLATE,
            templateLock: 'all',
        });

        return <div {...innerBlocksProps}/>;
    },
    save,
});

registerBlockType('fluent-cart/tab-header', {
    apiVersion: 3,
    title: blocktranslate('Tab Header'),
    icon: 'heading',
    category: 'fluent-cart',
    parent: ['fluent-cart/tab'],
    supports: lockedSupports,
    edit: ({clientId}) => {
        // An image picked for a title starts at icon size, not its full size. Only once, when it is picked:
        // an empty image block keeps its full upload area, and a size changed or reset later stays.
        // Each image with a picture, as "id:sized" or "id:unsized".
        const images = useSelect((select) => {
            const editor = select(blockEditorStore);
            return editor.getClientIdsOfDescendants([clientId])
                .filter((id) => editor.getBlockName(id) === 'core/image' && editor.getBlockAttributes(id)?.url)
                .map((id) => {
                    const {width, height} = editor.getBlockAttributes(id);
                    return id + (width || height ? ':sized' : ':unsized');
                })
                .join(',');
        }, [clientId]);
        // Every image that already has a picture when the header loads, sized or not, keeps its size.
        const seen = useRef(null);
        const {updateBlockAttributes, __unstableMarkNextChangeAsNotPersistent} = useDispatch(blockEditorStore);
        useEffect(() => {
            const list = images ? images.split(',').map((item) => item.split(':')) : [];
            if (seen.current === null) {
                seen.current = new Set(list.map(([id]) => id));
                return;
            }
            const picked = list.filter(([id, size]) => !seen.current.has(id) && size === 'unsized').map(([id]) => id);
            list.forEach(([id]) => seen.current.add(id));
            if (picked.length) {
                // Part of the pick, so one undo removes the image, not only its size.
                __unstableMarkNextChangeAsNotPersistent();
                updateBlockAttributes(picked, {width: '32px'});
            }
        }, [images]);

        // Like Tab Content: a title paragraph by default, and any blocks can be added.
        const innerBlocksProps = useInnerBlocksProps(useBlockProps({className: 'fct-tab__header'}), {
            template: HEADER_TEMPLATE,
            templateLock: false,
        });

        return <div {...innerBlocksProps}/>;
    },
    save,
});

registerBlockType('fluent-cart/tab-content', {
    apiVersion: 3,
    title: blocktranslate('Tab Content'),
    icon: 'text',
    category: 'fluent-cart',
    parent: ['fluent-cart/tab'],
    supports: lockedSupports,
    edit: () => {
        const innerBlocksProps = useInnerBlocksProps(useBlockProps({className: 'fct-tab__content'}), {
            template: CONTENT_TEMPLATE,
            templateLock: false,
        });

        return <div {...innerBlocksProps}/>;
    },
    save,
});
