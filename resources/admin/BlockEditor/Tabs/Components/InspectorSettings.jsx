import {Cross, DragHandle, Plus} from "@/BlockEditor/Icons";
import EditorPanel from "@/BlockEditor/Components/EditorPanel";
import EditorPanelRow from "@/BlockEditor/Components/EditorPanelRow";
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";

const {InspectorControls, store: blockEditorStore} = wp.blockEditor;
const {Button, TextControl} = wp.components;
const {useSelect, useDispatch} = wp.data;
const {useState, useEffect, useRef} = wp.element;

// The text of the tab's header (every block in it), or "Tab N" while it has none.
function useTabName(tabId, number) {
    const content = useSelect((select) => {
        const editor = select(blockEditorStore);
        const header = editor.getBlockOrder(tabId).find((id) => editor.getBlockName(id) === 'fluent-cart/tab-header');
        if (!header) {
            return '';
        }
        return editor.getClientIdsOfDescendants([header])
            .map((id) => editor.getBlockAttributes(id)?.content)
            .filter(Boolean)
            .map(String)
            .join(' ');
    }, [tabId]);

    // DOMParser reads the text without running anything in the title's markup.
    const text = content ? (new DOMParser().parseFromString(String(content), 'text/html').body.textContent || '').trim() : '';

    /* translators: %d is the tab's position, e.g. 2 */
    return text || blocktranslate('Tab %d', number);
}

function TabRow({tabId, number, hidden, isOpen, canRemove, drag, onOpen, onRemove, onDragStart, onDragEnd, onDragOver, onDrop}) {
    const name = useTabName(tabId, number);

    let className = 'fct-tabs-panel__row';
    if (isOpen) {
        className += ' is-active';
    }
    if (drag && drag.id === tabId) {
        className += ' is-dragging';
    }
    if (drag && drag.overId === tabId) {
        className += ' is-drop-' + drag.side;
    }

    return (
        <li className={className} onDragOver={onDragOver} onDrop={onDrop}>
            {canRemove && (
                // Pointer only: the keyboard way is the toolbar's Move tab left / right.
                <span
                    className="fct-tabs-panel__drag"
                    draggable="true"
                    aria-hidden="true"
                    title={blocktranslate('Drag to move')}
                    onDragStart={onDragStart}
                    onDragEnd={onDragEnd}
                >
                    <DragHandle/>
                </span>
            )}
            <Button
                className="fct-tabs-panel__name"
                onClick={onOpen}
                disabled={hidden}
                accessibleWhenDisabled
                aria-current={isOpen ? 'true' : undefined}
            >
                <span className="fct-tabs-panel__title">{name}</span>
                {hidden && <span className="fct-tabs-panel__hidden">{blocktranslate('Hidden')}</span>}
            </Button>
            <Button
                icon={<Cross/>}
                size="small"
                data-action="remove"
                /* translators: %s is the name of what is removed, e.g. a tab title */
                label={blocktranslate('Remove %s', name)}
                onClick={onRemove}
                disabled={!canRemove}
                accessibleWhenDisabled
            />
        </li>
    );
}

// The open tab's HTML anchor, shown here so it is found without opening Advanced on the Tab block.
function TabIdField({tabId, number}) {
    const name = useTabName(tabId, number);
    const anchor = useSelect((select) => select(blockEditorStore).getBlockAttributes(tabId)?.anchor || '', [tabId]);
    // Another block on the page with this id, e.g. after a copied Tabs block: a link opens only the first.
    const repeated = useSelect((select) => {
        const editor = select(blockEditorStore);
        return anchor !== '' && editor.getClientIdsWithDescendants()
            .some((id) => id !== tabId && editor.getBlockAttributes(id)?.anchor === anchor);
    }, [tabId, anchor]);
    const {updateBlockAttributes} = useDispatch(blockEditorStore);

    let help = blocktranslate('Optional. Add an ID, so a link ending in #that-id opens this tab.');
    if (anchor) {
        /* translators: %s is the tab ID, e.g. shipping */
        help = blocktranslate('A link ending in #%s opens this tab.', anchor);
    }
    if (repeated) {
        help = blocktranslate('Another block on this page uses this ID. A link opens only the first one, so use a different ID.');
    }

    return (
        <TextControl
            __next40pxDefaultSize
            __nextHasNoMarginBottom
            className="fct-tabs-panel__id"
            autoCapitalize="none"
            autoComplete="off"
            /* translators: %s is the tab title, e.g. Shipping */
            label={blocktranslate('Tab ID (%s)', name)}
            help={help}
            value={anchor}
            // Same clean-up as the HTML anchor field in Advanced: no spaces or #.
            onChange={(value) => {
                const next = value.replace(/[\s#]/g, '-');
                updateBlockAttributes(tabId, {anchor: next !== '' ? next : undefined});
            }}
        />
    );
}

// Every tab in order, hidden ones included: drag a row to move it, ✕ to remove it, and add a tab.
const InspectorSettings = ({tabIds, hiddenIds, openId, onOpen, onMove, onRemove, onAdd}) => {
    const listRef = useRef(null);
    // A removed row unmounts, so put focus on the ✕ of the row that takes its place.
    // The count tells a real removal from one the editor refused (a locked tab).
    const [pendingFocus, setPendingFocus] = useState(null);
    const [drag, setDrag] = useState(null);

    useEffect(() => {
        if (!pendingFocus) {
            return;
        }
        setPendingFocus(null);
        if (tabIds.length !== pendingFocus.count || !listRef.current) {
            return;
        }
        const buttons = listRef.current.querySelectorAll('[data-action="remove"]');
        const button = buttons[Math.min(pendingFocus.index, buttons.length - 1)];
        if (button) {
            button.focus();
        }
    }, [tabIds]);

    const remove = (id, index) => {
        setPendingFocus({index, count: tabIds.length - 1});
        onRemove(id);
    };

    const startDrag = (event, id) => {
        event.dataTransfer.effectAllowed = 'move';
        // Firefox starts a drag only with data. A type of our own, so the editor canvas does not take it as text.
        event.dataTransfer.setData('application/x-fct-tab', id);
        const row = event.currentTarget.closest('li');
        const rect = row.getBoundingClientRect();
        event.dataTransfer.setDragImage(row, event.clientX - rect.left, event.clientY - rect.top);
        setDrag({id, overId: null, side: null});
    };

    const overRow = (event, id) => {
        if (!drag) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        let overId = null;
        let side = null;
        if (id !== drag.id) {
            const rect = event.currentTarget.getBoundingClientRect();
            overId = id;
            side = event.clientY < rect.top + rect.height / 2 ? 'before' : 'after';
        }
        if (overId !== drag.overId || side !== drag.side) {
            setDrag({...drag, overId, side});
        }
    };

    // Off the list, a drop does nothing, so the line goes.
    const leaveList = (event) => {
        if (drag && drag.overId && !event.currentTarget.contains(event.relatedTarget)) {
            setDrag({...drag, overId: null, side: null});
        }
    };

    const dropRow = (event) => {
        if (!drag) {
            return;
        }
        event.preventDefault();
        if (drag.overId) {
            onMove(drag.id, drag.overId, drag.side);
        }
        setDrag(null);
    };

    return (
        <InspectorControls>
            <div className="fct-inspector-control-wrap">
                <div className="fct-inspector-control-group">
                    <div className="fct-inspector-control-body">
                        <EditorPanel title={blocktranslate('Tabs')}>
                            <EditorPanelRow className="flex-col">
                                <ul className="fct-tabs-panel" ref={listRef} onDragLeave={leaveList}>
                                    {tabIds.map((id, index) => (
                                        <TabRow
                                            key={id}
                                            tabId={id}
                                            number={index + 1}
                                            hidden={hiddenIds.includes(id)}
                                            isOpen={id === openId}
                                            canRemove={tabIds.length > 1}
                                            drag={drag}
                                            onOpen={() => onOpen(id)}
                                            onRemove={() => remove(id, index)}
                                            onDragStart={(event) => startDrag(event, id)}
                                            onDragEnd={() => setDrag(null)}
                                            onDragOver={(event) => overRow(event, id)}
                                            onDrop={dropRow}
                                        />
                                    ))}
                                </ul>
                                <Button icon={<Plus/>} onClick={onAdd} className="fct-tabs-panel__add">
                                    {blocktranslate('Add tab')}
                                </Button>
                                {openId && <TabIdField tabId={openId} number={tabIds.indexOf(openId) + 1}/>}
                            </EditorPanelRow>
                        </EditorPanel>
                    </div>
                </div>
            </div>
        </InspectorControls>
    );
};

export default InspectorSettings;
