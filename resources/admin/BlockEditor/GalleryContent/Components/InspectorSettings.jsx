import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import useThemeUnits from "@/BlockEditor/Components/useThemeUnits";

const {InspectorControls, PanelColorSettings} = wp.blockEditor;
const {PanelBody, ToggleControl, __experimentalUnitControl: UnitControl} = wp.components;

// CSS border-width takes no percentage.

const InspectorSettings = ({attributes, setAttributes}) => {
    const units = useThemeUnits();
    // CSS border-width takes no percentage.
    const borderWidthUnits = units.filter((unit) => unit.value !== '%');

    return (
    <>
        <InspectorControls>
            <PanelBody title={blocktranslate('Gallery Content Settings')}>
                <ToggleControl
                    __nextHasNoMarginBottom
                    label={blocktranslate('Enable image zoom')}
                    checked={attributes.enableImageZoom !== 'no'}
                    onChange={(val) => setAttributes({enableImageZoom: val ? 'yes' : 'no'})}
                />
            </PanelBody>
        </InspectorControls>

        <InspectorControls group="styles">
            <PanelBody title={blocktranslate('Image')}>
                <UnitControl
                    __next40pxDefaultSize
                    label={blocktranslate('Border Radius')}
                    value={attributes.border_radius}
                    units={units}
                    onChange={(val) => setAttributes({border_radius: val || ''})}
                />
                <UnitControl
                    __next40pxDefaultSize
                    label={blocktranslate('Border Width')}
                    value={attributes.border_width}
                    units={borderWidthUnits}
                    onChange={(val) => setAttributes({border_width: val || ''})}
                />
            </PanelBody>
            {/* Alpha stays off: RenderHelper::cssColor drops rgba values. */}
            <PanelColorSettings
                title={blocktranslate('Colors')}
                enableAlpha={false}
                colorSettings={[
                    {
                        label: blocktranslate('Border Color'),
                        value: attributes.border_color,
                        onChange: (val) => setAttributes({border_color: val || ''}),
                    },
                    {
                        label: blocktranslate('Background Color'),
                        value: attributes.bg_color,
                        onChange: (val) => setAttributes({bg_color: val || ''}),
                    },
                ]}
            />
        </InspectorControls>
    </>
    );
};

export default InspectorSettings;
