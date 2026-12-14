const {
    useSettings,
    InspectorControls,
    __experimentalColorGradientSettingsDropdown: ColorGradientSettingsDropdown,
    __experimentalUseMultipleOriginColorsAndGradients: useMultipleOriginColorsAndGradients,
} = wp.blockEditor;
const {FontSizePicker, BaseControl, __experimentalToolsPanelItem: ToolsPanelItem} = wp.components;

const presetVar = (slug) => 'var(--wp--preset--font-size--' + slug + ')';

// A theme preset is saved as its CSS variable, so the picker gets the preset's size back to show it selected.
const PartFontSize = ({label, value, onChange, fontSizes}) => {
    const preset = fontSizes.find((size) => presetVar(size.slug) === value);
    return (
        <BaseControl __nextHasNoMarginBottom>
            <BaseControl.VisualLabel>{label}</BaseControl.VisualLabel>
            <FontSizePicker
                __nextHasNoMarginBottom
                fontSizes={fontSizes}
                value={preset ? preset.size : value}
                onChange={(size, selected) => {
                    const css = typeof size === 'number' ? size + 'px' : (size || '');
                    onChange(selected?.slug ? presetVar(selected.slug) : css);
                }}
            />
        </BaseControl>
    );
};

// Editor preview style for one part, from its {part}_color and {part}_font_size attributes.
export const partStyle = (attributes, part) => ({
    color: attributes[part + '_color'] || undefined,
    fontSize: attributes[part + '_font_size'] || undefined,
});

/**
 * Per-part colours in the Colour panel and font sizes in the Typography panel.
 * colors and sizes are [label, attributeKey] pairs.
 */
const PartStyleSettings = ({attributes, setAttributes, clientId, colors, sizes}) => {
    const colorGradientSettings = useMultipleOriginColorsAndGradients();
    const [fontSizes] = useSettings('typography.fontSizes');

    return (
        <>
            <InspectorControls group="color">
                <ColorGradientSettingsDropdown
                    panelId={clientId}
                    settings={colors.map(([label, key]) => ({
                        label,
                        colorValue: attributes[key],
                        onColorChange: (value) => setAttributes({[key]: value || ''}),
                    }))}
                    {...colorGradientSettings}
                />
            </InspectorControls>
            <InspectorControls group="typography">
                {/* Without isShownByDefault the item hides behind the panel's options menu. */}
                {sizes.map(([label, key]) => (
                    <ToolsPanelItem
                        key={key}
                        label={label}
                        hasValue={() => !!attributes[key]}
                        onDeselect={() => setAttributes({[key]: ''})}
                        isShownByDefault
                        panelId={clientId}
                    >
                        <PartFontSize
                            label={label}
                            value={attributes[key]}
                            fontSizes={fontSizes || []}
                            onChange={(value) => setAttributes({[key]: value})}
                        />
                    </ToolsPanelItem>
                ))}
            </InspectorControls>
        </>
    );
};

export default PartStyleSettings;
