const DESTINATION_FIELDS = ['country', 'state', 'postcode', 'city', 'address_id'];

/**
 * Whether saving this checkout field can change the shipping rates.
 * Billing is the destination unless "ship to a different address" is on.
 */
export function isShippingDestinationKey(key, shipToDifferent) {
    if (key === 'ship_to_different') {
        return true;
    }

    const prefix = shipToDifferent ? 'shipping_' : 'billing_';
    if (!key || !key.startsWith(prefix)) {
        return false;
    }

    return DESTINATION_FIELDS.includes(key.slice(prefix.length));
}

/**
 * The destination a save posts, as the server reads it: the posted form with
 * `data_key` set to `data_value`, then billing or shipping per ship_to_different.
 * Mirrors the fields ShippingModule::maybeRecalculateShippingCharges() re-quotes on,
 * contact included.
 */
/**
 * A field a live carrier builds its rate request from (only listed while such a
 * carrier is on): saving it re-quotes, so Place Order waits.
 */
export function isShippingQuoteFormKey(key) {
    const fields = window.fluentcart_checkout_vars?.shipping_quote_form_fields;
    return Array.isArray(fields) && !!key && fields.includes(key);
}

export function destinationSignature(formData, column, value, shipToDifferent) {
    const read = (key) => {
        if (key === column) {
            return String(value ?? '');
        }
        const values = formData.getAll(key);
        return values.length ? String(values[values.length - 1]) : '';
    };

    const toDifferent = column === 'ship_to_different' ? value === 'yes' : !!shipToDifferent;
    const prefix = toDifferent ? 'shipping_' : 'billing_';

    return JSON.stringify([toDifferent, ...DESTINATION_FIELDS.map((field) => read(prefix + field)), quoteContact(read, toDifferent)]);
}

/**
 * The contact a live carrier quotes with, as AddressHelper::quoteContact() reads it:
 * none until every field the checkout shows for it is filled.
 */
function quoteContact(read, toDifferent) {
    const fields = window.fluentcart_checkout_vars?.shipping_quote_fields?.[toDifferent ? 'shipping' : 'billing'] || [];
    const values = fields.map((key) => read(key).trim());

    return values.includes('') ? [] : values;
}

/**
 * The destination the server last stored. Any save whose posted destination
 * differs can re-quote shipping, whatever field triggered it.
 */
export class DestinationTracker {
    #confirmed = null;
    #confirmedAt = 0;

    reset(signature) {
        this.#confirmed = signature;
        this.#confirmedAt = 0;
    }

    needsHold(signature) {
        return this.#confirmed === null || signature !== this.#confirmed;
    }

    confirm(signature, sequence) {
        if (sequence >= this.#confirmedAt) {
            this.#confirmed = signature;
            this.#confirmedAt = sequence;
        }
    }

    // A failed save may or may not have been stored, so hold until one succeeds.
    forget(sequence) {
        if (sequence >= this.#confirmedAt) {
            this.#confirmed = null;
            this.#confirmedAt = sequence;
        }
    }
}

export const destinationTracker = new DestinationTracker();

/**
 * Orders checkout save responses. A response that re-renders fragments is
 * dropped when a later request's fragments are already on the page, so a
 * slow quote for an old postcode cannot replace the rates for the new one.
 * Responses without fragments never block an older one.
 * Custom cards are tracked apart: coupon and summary answers carry them too,
 * and must not mark a save in flight as stale.
 */
export class SaveResponseSequence {
    #issued = 0;
    #applied = 0;
    #cardsApplied = 0;

    next() {
        this.#issued += 1;
        return this.#issued;
    }

    // For saves only.
    shouldApply(sequence, data) {
        if (!data?.fragments) {
            return true;
        }

        if (sequence < this.#applied) {
            return false;
        }

        this.#applied = sequence;
        return true;
    }

    // A later save's fragments are on the page.
    isStale(sequence) {
        return sequence < this.#applied;
    }

    // The fragments to apply: custom cards only when no later save or card answer is on the page.
    freshFragments(sequence, fragments) {
        const isCard = (fragment) => /^\[data-fct-(custom-card|cf-slot)/.test(String(fragment?.selector || ''));
        if (!(fragments || []).some(isCard)) {
            return fragments || [];
        }
        if (sequence < Math.max(this.#applied, this.#cardsApplied)) {
            return fragments.filter((fragment) => !isCard(fragment));
        }
        this.#cardsApplied = sequence;
        return fragments;
    }
}

export const saveResponseSequence = new SaveResponseSequence();

/**
 * Starts a save_checkout_data request: takes its sequence and holds the
 * place-order button while the save may re-quote shipping or move the tax to a gateway.
 */
export function needsCheckoutHold(formData, column, value, shipToDifferent) {
    return isShippingDestinationKey(column, shipToDifferent)
        || isShippingQuoteFormKey(column)
        || destinationTracker.needsHold(destinationSignature(formData, column, value, shipToDifferent))
        || (column === '_fct_pay_method' && !!document.querySelector('#fluent_payment_methods[data-fct-tax-by-gateway]'));
}

// heldOwner: a hold taken while the save waited its turn; it carries on until this save settles.
export function startCheckoutSave(formData, column, value, shipToDifferent, uiService, heldOwner = null) {
    const sequence = saveResponseSequence.next();
    checkoutSaveQueue().stamp(formData);
    const destination = destinationSignature(formData, column, value, shipToDifferent);
    const holdOwner = heldOwner || (needsCheckoutHold(formData, column, value, shipToDifferent) ? 'shipping_destination_' + sequence : null);

    if (holdOwner && !heldOwner && uiService?.holdCheckoutButton) {
        uiService.holdCheckoutButton(holdOwner);
    }

    return {
        sequence,
        settled(stored) {
            if (stored) {
                destinationTracker.confirm(destination, sequence);
            } else {
                destinationTracker.forget(sequence);
            }
        },
        release() {
            if (holdOwner && uiService?.releaseCheckoutButton) {
                uiService.releaseCheckoutButton(holdOwner);
            }
        },
    };
}

/**
 * One checkout save at a time: each posts the whole form and the server replaces the stored answers with it, so an
 * older save landing last would undo a newer one. A save asked for meanwhile waits, the latest per key, and then
 * posts the form as it is then. A waiting save that may re-quote shipping holds the button from the start.
 */
export class CheckoutSaveQueue {
    // A save with no answer by then is aborted, so its own chain releases its hold; the next save posts the latest form.
    static TIMEOUT_MS = 20000;

    #busy = false;
    #queued = new Map();
    #holds = 0;
    #page = Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
    #stamped = 0;

    // The server skips a save numbered below one it already applied from this page: an aborted fetch can still land.
    stamp(params) {
        params.append('fct_save_page', this.#page);
        params.append('fct_save_seq', String(++this.#stamped));
        return params;
    }

    // send(heldOwner, signal) starts the save, passing signal to fetch, and returns its promise; needsHold() is asked only when the save has to wait.
    run(key, send, needsHold, uiService) {
        if (!this.#busy) {
            this.#start(send, null);
            return;
        }
        let holdOwner = this.#queued.get(key)?.holdOwner || null;
        if (!holdOwner && needsHold()) {
            holdOwner = 'shipping_destination_queued_' + (++this.#holds);
            uiService?.holdCheckoutButton?.(holdOwner);
        }
        this.#queued.set(key, {send, holdOwner, uiService});
    }

    #start(send, holdOwner, uiService = null, waited = false) {
        this.#busy = true;
        const controller = new AbortController();
        let done;
        try {
            done = Promise.resolve(send(holdOwner, controller.signal));
        } catch (error) {
            if (!waited) {
                this.#busy = false;
                throw error;
            }
            // A waiting save that cannot start gives back any hold it took and lets the next one run.
            if (holdOwner) {
                uiService?.releaseCheckoutButton?.(holdOwner);
            }
            done = Promise.resolve();
        }
        let timer;
        const timeout = new Promise((resolve) => {
            timer = setTimeout(() => {
                controller.abort();
                resolve();
            }, CheckoutSaveQueue.TIMEOUT_MS);
        });
        // A failed save must not stall the ones waiting; its own chain already settled the button and tracker.
        Promise.race([done.catch(() => {}), timeout]).finally(() => {
            clearTimeout(timer);
            this.#busy = false;
            const next = this.#queued.entries().next().value;
            if (next) {
                this.#queued.delete(next[0]);
                this.#start(next[1].send, next[1].holdOwner, next[1].uiService, true);
            }
        });
    }
}

// One queue per page, shared by every module that saves the checkout.
export function checkoutSaveQueue() {
    return window.fluentCartCheckoutSaveQueue || (window.fluentCartCheckoutSaveQueue = new CheckoutSaveQueue());
}
