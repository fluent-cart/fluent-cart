import Input from '@/BlockEditor/Components/Input';
import {Cross} from "@/BlockEditor/Icons";
import React from "react";
import VariationSelector from "@/BlockEditor/Components/ProductPicker/VariationSelector";
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";


const {useEffect, useState, useRef, createPortal} = wp.element;

// Stable per-instance suffix for aria-labelledby ids.
let modalInstanceCount = 0;

const SelectVariationModal = (props) => {

    const {
        preSelectedVariations,
        setAttributes,
        // Called with the picks when the author confirms. Not called when the dialog is dismissed.
        onModalClosed,
        // Called when the author cancels, closes or presses Escape; the picks are discarded.
        onModalDismissed,
        isMultiple = true,
        buttonLabel,
        // Label of the button that opens the modal; buttonLabel is the confirm button inside it.
        triggerLabel,
        allow_subscription = true,
        button = false,
        not_subscribable = false,
        allowMultipleProducts = false
    } = props;



    const [isPopupOpen, setIsPopupOpen] = useState(false);
    const [portalTarget, setPortalTarget] = useState(null);
    const [titleId] = useState(() => 'fct-select-variation-modal-title-' + (++modalInstanceCount));
    const dialogRef = useRef(null);
    const restoreFocusRef = useRef(null);

    // const [selectedVariations, setSelectedVariations] = useState(preSelectedVariations);
    const [selectedVariations, setSelectedVariations] = useState(preSelectedVariations || {});
    // What the selector shows as ticked on open. Changes only when the picks are re-seeded, so a
    // caller re-render (often a new object) cannot reset the ticks on screen.
    const [selectorSeed, setSelectorSeed] = useState(preSelectedVariations || {});
    const hasPickedRef = useRef(false);


    const openPopup = (event) => {
        // Same Safari sidebar clipping as SelectProductModal.
        setPortalTarget(event?.currentTarget?.ownerDocument?.body || document.body);
        // The trigger can sit in the editor iframe, where document.activeElement
        // would only be the iframe itself.
        restoreFocusRef.current = event?.currentTarget || document.activeElement;
        hasPickedRef.current = false;
        // Seed before the dialog renders, so its first paint is not the last session's ticks.
        setSelectedVariations(preSelectedVariations || {});
        setSelectorSeed(preSelectedVariations || {});
        setIsPopupOpen(true);
    };

    // Cancel, X, overlay click and Escape. The picks stay in the dialog's own state and are
    // reset from preSelectedVariations the next time it opens.
    const dismissPopup = () => {
        setIsPopupOpen(false);
        if (typeof onModalDismissed === 'function') {
            onModalDismissed();
        }
    };

    const confirmPopup = () => {
        setIsPopupOpen(false);
        if (typeof onModalClosed === 'function') {
            onModalClosed({ ...selectedVariations });
        }
    };

    // Emptying a selection the caller already holds is a change worth confirming.
    const canConfirm = Object.keys(selectedVariations).length > 0
        || Object.keys(preSelectedVariations || {}).length > 0;

    const resolvedButtonLabel = buttonLabel || (isMultiple ? blocktranslate('Add Items') : blocktranslate('Add Item'));

    // Keyed by ids: a caller's saved selection can load while the dialog is open, and callers
    // rebuild the same selection as a new object on every render.
    const preSelectedKey = Object.keys(preSelectedVariations || {}).sort().join(',');

    // Seed on open, and adopt a late-loaded selection only until the author picks something.
    useEffect(() => {
        if (isPopupOpen && !hasPickedRef.current) {
            setSelectedVariations(preSelectedVariations || {});
            setSelectorSeed(preSelectedVariations || {});
        }
    }, [isPopupOpen, preSelectedKey]);

    // Same focus lifecycle as SelectProductModal: into the dialog on open,
    // back to the trigger on close.
    useEffect(() => {
        if (isPopupOpen) {
            window.requestAnimationFrame(() => {
                if (dialogRef.current) {
                    dialogRef.current.focus();
                }
            });
        } else if (restoreFocusRef.current && typeof restoreFocusRef.current.focus === 'function') {
            restoreFocusRef.current.focus();
            restoreFocusRef.current = null;
        }
    }, [isPopupOpen]);

    const handleDialogKeyDown = (e) => {
        if (e.key === 'Escape') {
            e.stopPropagation();
            dismissPopup();
            return;
        }

        if (e.key !== 'Tab' || !dialogRef.current) {
            return;
        }

        const focusable = [...dialogRef.current.querySelectorAll(
            'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )].filter((el) => el.getClientRects().length);
        if (!focusable.length) {
            return;
        }

        // Move focus ourselves on every Tab: in the editor iframe, Gutenberg's
        // writing-flow listener would otherwise send focus out of the canvas.
        e.preventDefault();
        // The dialog's own document: in the editor iframe the top one only sees the iframe.
        const index = focusable.indexOf(dialogRef.current.ownerDocument.activeElement);
        const step = e.shiftKey ? -1 : 1;
        const next = index === -1
            ? (e.shiftKey ? focusable.length - 1 : 0)
            : (index + step + focusable.length) % focusable.length;
        focusable[next].focus();
    };

    return (
        <>
            {button && (
                <button className="fct-button fct-button-secondary" onClick={openPopup}>
                    {triggerLabel || blocktranslate('Select Product')}
                </button>
            )}

            {!button && (
                <Input icon placeholder={blocktranslate('Search Products')} onClick={openPopup}/>
            )}

            {isPopupOpen && createPortal(
                <div className="fct-popup-container">
                    <div className="fct-popup-overlay" onClick={dismissPopup}></div>

                    <div
                        className="fct-popup-inner-container"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby={titleId}
                        tabIndex={-1}
                        ref={dialogRef}
                        onKeyDownCapture={handleDialogKeyDown}
                    >
                        <div className="fct-popup-head">
                            <h4 className="fct-popup-head-title" id={titleId}>{isMultiple ?
                                blocktranslate('Select Products') : blocktranslate('Select Product')
                            }</h4>
                            <button
                                type="button"
                                className="fct-popup-close"
                                onClick={dismissPopup}
                                aria-label={blocktranslate('Close')}
                            >
                                <Cross/>
                            </button>
                        </div>

                        <div className="fct-popup-body">

                            <VariationSelector
                                not_subscribable={not_subscribable}
                                allow_subscription={allow_subscription}
                                preSelectedVariations={selectorSeed}
                                setAttributes={setAttributes}
                                onVariationSelectionUpdated={(updatedVariation) => {
                                    hasPickedRef.current = true;
                                    setSelectedVariations(updatedVariation);
                                }}
                                isMultiple={isMultiple}
                                allowMultipleProducts={allowMultipleProducts}
                            />
                        </div>

                        <div className="fct-popup-footer">
                            <button className="fct-button fct-button-info-soft" onClick={dismissPopup}>{blocktranslate('Cancel')}</button>
                            <button className="fct-button fct-button-primary" onClick={confirmPopup}
                                    disabled={!canConfirm}
                            >
                                {resolvedButtonLabel}
                            </button>
                        </div>

                    </div>
                </div>,
                portalTarget || document.body
            )}
        </>
    );
}

// Lets add-ons tell this core apart from older ones, where Cancel also called onModalClosed.
SelectVariationModal.discardsOnDismiss = true;

export default SelectVariationModal;
