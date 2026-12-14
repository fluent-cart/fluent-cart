import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import useThemeUnits from "@/BlockEditor/Components/useThemeUnits";

const {InspectorControls, PanelColorSettings} = wp.blockEditor;
const {PanelBody, SelectControl, ToggleControl, __experimentalNumberControl: NumberControl, __experimentalUnitControl: UnitControl} = wp.components;


const InspectorSettings = ({attributes, setAttributes}) => {
    const units = useThemeUnits();

    return (
    <>
        <InspectorControls>
            <PanelBody title={blocktranslate('Gallery Controls Settings')}>
                <SelectControl
                    __next40pxDefaultSize
                    __nextHasNoMarginBottom
                    label={blocktranslate('Orientation')}
                    value={attributes.orientation}
                    options={[
                        {label: blocktranslate('Horizontal'), value: 'horizontal'},
                        {label: blocktranslate('Vertical'), value: 'vertical'},
                    ]}
                    onChange={(val) => setAttributes({orientation: val})}
                />
                <ToggleControl
                    __nextHasNoMarginBottom
                    label={blocktranslate('Scrollable thumbnails')}
                    checked={attributes.scrollableThumbs === 'yes'}
                    onChange={(val) => setAttributes({scrollableThumbs: val ? 'yes' : 'no'})}
                />
                <NumberControl
                    __next40pxDefaultSize
                    label={blocktranslate('Max thumbnails')}
                    value={attributes.maxThumbnails}
                    onChange={(val) => setAttributes({maxThumbnails: val ?? ''})}
                    min={1}
                    max={50}
                    placeholder={blocktranslate('No limit')}
                />
                <SelectControl
                    __next40pxDefaultSize
                    __nextHasNoMarginBottom
                    label={blocktranslate('Thumbnails')}
                    value={attributes.thumbnailMode}
                    options={[
                        {label: blocktranslate('All images'), value: 'all'},
                        {label: blocktranslate('Selected variation only'), value: 'by-variants'},
                    ]}
                    onChange={(val) => setAttributes({thumbnailMode: val})}
                />
            </PanelBody>
        </InspectorControls>

        <InspectorControls group="styles">
            <PanelBody title={blocktranslate('Thumbnails')}>
                <UnitControl
                    __next40pxDefaultSize
                    label={blocktranslate('Thumbnail Size')}
                    value={attributes.thumb_size}
                    units={units}
                    onChange={(val) => setAttributes({thumb_size: val || ''})}
                />
                <UnitControl
                    __next40pxDefaultSize
                    label={blocktranslate('Gap')}
                    value={attributes.gap}
                    units={units}
                    onChange={(val) => setAttributes({gap: val || ''})}
                />
                <UnitControl
                    __next40pxDefaultSize
                    label={blocktranslate('Border Radius')}
                    value={attributes.border_radius}
                    units={units}
                    onChange={(val) => setAttributes({border_radius: val || ''})}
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
                        label: blocktranslate('Active Border Color'),
                        value: attributes.active_border_color,
                        onChange: (val) => setAttributes({active_border_color: val || ''}),
                    },
                ]}
            />
        </InspectorControls>
    </>
    );
};

export default InspectorSettings;
