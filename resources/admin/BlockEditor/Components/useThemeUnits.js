const {useSettings} = wp.blockEditor;
const {__experimentalUseCustomUnits: useCustomUnits} = wp.components;

// The units the theme allows (theme.json spacing.units), as core blocks offer them.
export default function useThemeUnits() {
    const [availableUnits] = useSettings('spacing.units');

    return useCustomUnits({availableUnits: availableUnits || ['%', 'px', 'em', 'rem', 'vh', 'vw']});
}
