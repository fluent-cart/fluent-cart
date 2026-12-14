import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import EditorPanel from "@/BlockEditor/Components/EditorPanel";
import EditorPanelRow from "@/BlockEditor/Components/EditorPanelRow";

const {InspectorControls} = wp.blockEditor;
const {TextControl, ToggleControl, __experimentalUnitControl: UnitControl} = wp.components;

const InspectorSettings = ({attributes, setAttributes}) => (
    <InspectorControls>
        <div className="fct-inspector-control-wrap fct-inspector-control-wrap--quantity">
            <div className="fct-inspector-control-group">
                <div className="fct-inspector-control-body">
                    <EditorPanel title={blocktranslate('Quantity Settings')}>
                        <EditorPanelRow className="flex-col">
                            <ToggleControl
                                label={blocktranslate('Show Label')}
                                checked={attributes.show_label}
                                onChange={(val) => setAttributes({show_label: val})}
                            />

                            {attributes.show_label && (
                                <TextControl
                                    label={blocktranslate('Label Text')}
                                    value={attributes.label}
                                    onChange={(val) => setAttributes({label: val})}
                                />
                            )}

                            <UnitControl
                                label={blocktranslate('Border Radius')}
                                value={attributes.border_radius}
                                units={[{value: 'px', label: 'px'}, {value: 'rem', label: 'rem'}, {value: '%', label: '%'}]}
                                onChange={(val) => setAttributes({border_radius: val || ''})}
                            />
                        </EditorPanelRow>
                    </EditorPanel>
                </div>
            </div>
        </div>
    </InspectorControls>
);

export default InspectorSettings;
