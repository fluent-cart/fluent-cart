import SelectVariationModal from "@/BlockEditor/Components/ProductPicker/SelectVariationModal";
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";

const {InspectorControls} = wp.blockEditor;
const {ToggleControl} = wp.components;

import EditorPanel from "@/BlockEditor/Components/EditorPanel";
import EditorPanelRow from "@/BlockEditor/Components/EditorPanelRow";

const InspectorSettings = ({
    attributes,
    setAttributes,
    insideParent = false,
    selectedProduct,
    setSelectedProduct,
    selectedVariations,
    setSelectedVariations,
}) => {
    return (
        <InspectorControls>
            <div className="fct-inspector-control-wrap fct-inspector-control-wrap--package-description">
                <div className="fct-inspector-control-group">
                    <div className="fct-inspector-control-body">

                        <EditorPanel title={blocktranslate('Display Settings')}>
                            <EditorPanelRow className="flex-col">
                                <ToggleControl
                                    label={blocktranslate('Show Name')}
                                    checked={attributes.show_name}
                                    onChange={(val) => setAttributes({show_name: val})}
                                />
                                <ToggleControl
                                    label={blocktranslate('Show Dimensions')}
                                    checked={attributes.show_dimensions}
                                    onChange={(val) => setAttributes({show_dimensions: val})}
                                />
                                <ToggleControl
                                    label={blocktranslate('Show Product Weight')}
                                    checked={attributes.show_product_weight}
                                    onChange={(val) => setAttributes({show_product_weight: val})}
                                />
                                <ToggleControl
                                    label={blocktranslate('Show Total Weight')}
                                    checked={attributes.show_total_weight}
                                    onChange={(val) => setAttributes({show_total_weight: val})}
                                />

                            </EditorPanelRow>
                        </EditorPanel>


                        {!insideParent && (
                            <EditorPanel title={blocktranslate('Product')}>
                                <EditorPanelRow className="flex-col">
                                    <SelectVariationModal
                                        preSelectedVariations={selectedVariations}
                                        onModalClosed={(selected) => {
                                            const first = selected && Object.values(selected)[0];
                                            if (!first) {
                                                setAttributes({variant_id: '', product_id: ''});
                                                setSelectedVariations({});
                                                setSelectedProduct({});
                                                return;
                                            }
                                            setAttributes({variant_id: String(first.id), product_id: String(first.post_id)});
                                            setSelectedVariations({...selected});
                                        }}
                                        selectedVariations={selectedVariations}
                                        setSelectedVariations={setSelectedVariations}
                                        button={true}
                                        isMultiple={false}
                                    />
                                    {Object.keys(selectedVariations).length > 0 && (
                                        <div className="fct-product-chip-group">
                                            {selectedProduct?.post_title && (
                                                <span className="fct-product-chip fct-product-chip--parent">{selectedProduct.post_title}</span>
                                            )}
                                            {Object.values(selectedVariations).map((variant) => (
                                                <span key={variant.id} className="fct-variation-chip">
                                                    {variant.variation_title || variant.title}
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                </EditorPanelRow>
                            </EditorPanel>
                        )}
                    </div>
                </div>
            </div>
        </InspectorControls>
    );
};

export default InspectorSettings;
