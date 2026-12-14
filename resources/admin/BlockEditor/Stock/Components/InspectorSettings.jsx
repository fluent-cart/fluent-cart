import SelectVariationModal from "@/BlockEditor/Components/ProductPicker/SelectVariationModal";
import EditorPanel from "@/BlockEditor/Components/EditorPanel";
import EditorPanelRow from "@/BlockEditor/Components/EditorPanelRow";
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";

const {InspectorControls} = wp.blockEditor;

// Standalone only: the block picks a product and one of its variations.
const InspectorSettings = ({
    attributes,
    setAttributes,
    selectedProduct,
    setSelectedProduct,
    selectedVariations,
    setSelectedVariations,
}) => (
    <InspectorControls>
        <div className="fct-inspector-control-wrap fct-inspector-control-wrap--product-card">
            <div className="fct-inspector-control-group">
                <div className="fct-inspector-control-body">
                    <EditorPanel title={blocktranslate('Product')}>
                        <EditorPanelRow className="flex-col">

                            <SelectVariationModal
                                preSelectedVariations={selectedVariations}
                                onModalClosed={(selected) => {
                                    if (!selected || Object.keys(selected).length === 0) {
                                        setAttributes({variant_id: '', product_id: ''});
                                        setSelectedVariations({});
                                        setSelectedProduct({});
                                        return;
                                    }

                                    const firstVariant = Object.values(selected)[0];

                                    setAttributes({
                                        variant_id: String(firstVariant?.id ?? ''),
                                        product_id: String(firstVariant?.post_id ?? ''),
                                    });
                                    setSelectedVariations({...selected});
                                }}
                                selectedVariations={selectedVariations}
                                setSelectedVariations={setSelectedVariations}
                                button={true}
                                isMultiple={false}
                            />

                            {Object.keys(selectedVariations).length > 0 && (
                                <div className="fct-selected-products">
                                    <span className="fct-selected-products__label">
                                        {blocktranslate('Selected Variation')}
                                    </span>
                                    <div className="fct-selected-products__list">
                                        <div className="fct-product-chip-group">
                                            {selectedProduct?.post_title && (
                                                <span className="fct-product-chip fct-product-chip--parent">
                                                    {selectedProduct.post_title}
                                                </span>
                                            )}
                                            {Object.values(selectedVariations).map((variant) => (
                                                <span key={variant.id} className="fct-variation-chip">
                                                    {variant.variation_title || variant.title}
                                                </span>
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            )}

                        </EditorPanelRow>
                    </EditorPanel>
                </div>
            </div>
        </div>
    </InspectorControls>
);

export default InspectorSettings;
