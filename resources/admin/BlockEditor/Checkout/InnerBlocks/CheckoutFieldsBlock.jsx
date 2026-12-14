import blocktranslate from "@/BlockEditor/BlockEditorTranslator";

const {useBlockProps} = wp.blockEditor;
const CheckoutFieldsBlock = {
    edit: () => {
        const blockProps = useBlockProps({
            className: 'fc-checkout-name-fields-block',
        });

        // Placeholder only: the front end renders the cards in the order set in Settings → Checkout Fields.
        return <div {...blockProps}>
            <input type="text" readOnly disabled placeholder={blocktranslate('Name')}/>
            <input type="text" readOnly disabled placeholder={blocktranslate('Email')}/>
            <input type="text" readOnly disabled placeholder={blocktranslate('Address')}/>
            <label>
                <input type="checkbox" readOnly disabled/>
                <span>{blocktranslate('I agree to the terms and conditions.')}</span>
            </label>
        </div>;
    },
    save: () => null,
};

export default CheckoutFieldsBlock;
