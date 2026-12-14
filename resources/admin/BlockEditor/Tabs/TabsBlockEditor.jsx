import {Tabs} from "@/BlockEditor/Icons";
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import "@/BlockEditor/Tabs/InnerBlocks/InnerBlocks.jsx";
import InspectorSettings from "@/BlockEditor/Tabs/Components/InspectorSettings.jsx";

const {useBlockProps, useInnerBlocksProps, InnerBlocks, BlockControls, store: blockEditorStore} = wp.blockEditor;
const {registerBlockType, createBlock} = wp.blocks;
const {useSelect, useDispatch} = wp.data;
const {useState, useEffect, useMemo} = wp.element;
const {ToolbarGroup, ToolbarButton} = wp.components;
const {isRTL} = wp.i18n;

const blockEditorData = window.fluent_cart_tabs_data;

const TEMPLATE = [['fluent-cart/tab'], ['fluent-cart/tab']];

// A new tab with its header (the title paragraph) and content, the same as the Tab block's template.
function newTab() {
    return createBlock('fluent-cart/tab', {}, [
        createBlock('fluent-cart/tab-header', {}, [createBlock('core/paragraph', {placeholder: blocktranslate('Tab title')})]),
        createBlock('fluent-cart/tab-content', {}, [createBlock('core/paragraph')]),
    ]);
}

// Add and remove are in the Tabs panel; the toolbar only moves the open tab.
function TabsToolbar({canEarlier, canLater, onMove}) {
    // "Left" is the visual left: on a right-to-left site the earlier tab is on the right.
    const leftIsEarlier = !isRTL();

    return (
        <BlockControls>
            <ToolbarGroup>
                <ToolbarButton
                    icon="arrow-left-alt2"
                    label={blocktranslate('Move tab left')}
                    onClick={() => onMove(leftIsEarlier ? -1 : 1)}
                    disabled={leftIsEarlier ? !canEarlier : !canLater}
                />
                <ToolbarButton
                    icon="arrow-right-alt2"
                    label={blocktranslate('Move tab right')}
                    onClick={() => onMove(leftIsEarlier ? 1 : -1)}
                    disabled={leftIsEarlier ? !canLater : !canEarlier}
                />
            </ToolbarGroup>
        </BlockControls>
    );
}

function TabsEdit({clientId}) {
    // The order keeps its reference until tabs are added, removed or moved.
    const tabIds = useSelect((select) => select(blockEditorStore).getBlockOrder(clientId), [clientId]);

    // The same Hide rules as the page: hiding the tab, its header, its content or every block in its header
    // leaves the tab out there. An empty title stays, so it can be filled.
    const hiddenIds = useSelect((select) => {
        const editor = select(blockEditorStore);
        const isHidden = (id) => editor.getBlockAttributes(id)?.metadata?.blockVisibility === false;
        const child = (id, name) => editor.getBlockOrder(id).find((childId) => editor.getBlockName(childId) === name);

        // Like the page: a block shows in the title when it is not hidden and draws something itself
        // (a background, a Cover's image or overlay), holds no blocks, or holds a block that shows.
        const drawsItself = (id) => {
            const attributes = editor.getBlockAttributes(id) || {};
            const color = (attributes.style && attributes.style.color) || {};
            const cover = editor.getBlockName(id) === 'core/cover'
                && (attributes.url || attributes.overlayColor || attributes.customOverlayColor || attributes.gradient || attributes.customGradient);
            return !!(cover || attributes.backgroundColor || attributes.gradient || color.background || color.gradient);
        };
        const shows = (id) => {
            if (isHidden(id)) {
                return false;
            }
            const inner = editor.getBlockOrder(id);
            return drawsItself(id) || inner.length === 0 || inner.some(shows);
        };

        return tabIds.filter((id) => {
            const header = child(id, 'fluent-cart/tab-header');
            const content = child(id, 'fluent-cart/tab-content');
            const titleBlocks = header ? editor.getBlockOrder(header) : [];

            return isHidden(id) || !header || !content || isHidden(header) || isHidden(content)
                || (titleBlocks.length > 0 && !titleBlocks.some(shows));
        }).join(',');
    }, [tabIds]);
    const hiddenList = useMemo(() => (hiddenIds ? hiddenIds.split(',') : []), [hiddenIds]);
    const shownIds = useMemo(() => tabIds.filter((id) => !hiddenList.includes(id)), [tabIds, hiddenList]);

    // The tab that holds the selection is open; otherwise the last one opened, else the first shown.
    const selectedTab = useSelect((select) => {
        const editor = select(blockEditorStore);
        return tabIds.find((id) => editor.isBlockSelected(id) || editor.hasSelectedInnerBlock(id, true)) || null;
    }, [tabIds]);

    const [lastOpen, setLastOpen] = useState(null);
    useEffect(() => {
        if (selectedTab) {
            setLastOpen(selectedTab);
        }
    }, [selectedTab]);

    const openId = selectedTab || (shownIds.includes(lastOpen) ? lastOpen : shownIds[0]);

    // Neighbours are the tabs shown on the page; a hidden tab (open from List View) uses the full order.
    const openOrder = shownIds.includes(openId) ? shownIds : tabIds;
    const openIndex = openOrder.indexOf(openId);

    const {insertBlock, removeBlock, moveBlockToPosition} = useDispatch(blockEditorStore);

    // A new tab opens; the Tabs block stays selected, so the panel stays for the next one.
    const addTab = () => {
        const tab = newTab();
        insertBlock(tab, tabIds.length, clientId, false);
        setLastOpen(tab.clientId);
    };

    // Remove a tab; if it was open, open the tab next to it (for a hidden tab, in the full order).
    // Returns the tab that is open after. The last tab is never removed here.
    const removeTab = (tabId) => {
        const order = shownIds.includes(tabId) ? shownIds : tabIds;
        const index = order.indexOf(tabId);
        if (index < 0 || tabIds.length < 2) {
            return null;
        }
        const nextOpen = tabId === openId ? order[index - 1] || order[index + 1] || null : openId;
        setLastOpen(nextOpen);
        removeBlock(tabId, false);
        return nextOpen;
    };

    // Sidebar drag: put a tab before or after another, hidden tabs included. The open tab stays open.
    // The editor removes the tab, then inserts it at this index in the shorter list.
    const moveTabTo = (tabId, overId, side) => {
        const others = tabIds.filter((id) => id !== tabId);
        const index = others.indexOf(overId) + (side === 'after' ? 1 : 0);
        if (others.indexOf(overId) < 0 || index === tabIds.indexOf(tabId)) {
            return;
        }
        setLastOpen(openId);
        moveBlockToPosition(tabId, clientId, clientId, index);
    };

    // -1 moves the open tab past the previous shown tab, 1 past the next; it stays open.
    // The editor removes the tab, then inserts it at this index, so it lands on the far side of the neighbour.
    const moveTab = (step) => {
        const neighbour = openOrder[openIndex + step];
        if (openIndex < 0 || !neighbour) {
            return;
        }
        setLastOpen(openId);
        moveBlockToPosition(openId, clientId, clientId, tabIds.indexOf(neighbour));
    };

    const {children, ...wrapperProps} = useInnerBlocksProps(useBlockProps({className: 'fct-tabs'}), {
        allowedBlocks: ['fluent-cart/tab'],
        template: TEMPLATE,
        // The Add tab button in the Tabs panel adds tabs. With none left, the appender keeps the block clickable.
        renderAppender: tabIds.length ? false : undefined,
    });

    return (
        <div {...wrapperProps}>
            <TabsToolbar
                canEarlier={openIndex > 0}
                canLater={openIndex > -1 && openIndex < openOrder.length - 1}
                onMove={moveTab}
            />

            <InspectorSettings
                tabIds={tabIds}
                hiddenIds={hiddenList}
                openId={openId}
                onOpen={setLastOpen}
                onMove={moveTabTo}
                onRemove={removeTab}
                onAdd={addTab}
            />

            {children}

            {openId && (
                // The frontend CSS shows .is-active content; the editor marks the open tab by its block id instead.
                <style>{`#block-${openId} > .fct-tab__content{display:block}#block-${openId} > .fct-tab__header{border-bottom-color:currentColor}`}</style>
            )}
        </div>
    );
}

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {src: Tabs},
    category: 'fluent-cart',
    // Must match TabsBlockEditor::supports().
    supports: {html: false, align: ['wide', 'full'], renaming: false},
    edit: TabsEdit,
    save: () => <InnerBlocks.Content/>,
});
