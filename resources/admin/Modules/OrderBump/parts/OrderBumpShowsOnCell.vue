<script setup>
import {computed} from "vue";
import translate from "@/utils/translator/Translator";

const props = defineProps({
    bump: {
        type: Object,
        required: true
    }
});

const position = computed(() => props.bump.config?.position ?? '');

// One sentence per spot, so a translator sets the capitals. Lowercasing a translated label broke German nouns.
const checkoutSpots = () => ({
    '': translate('Checkout · under order notes'),
    above_customer: translate('Checkout · above customer details'),
    below_customer: translate('Checkout · below customer details'),
    above_summary: translate('Checkout · above order summary'),
    below_summary: translate('Checkout · below order summary'),
    above_payment: translate('Checkout · above payment gateways'),
    below_payment: translate('Checkout · below payment gateways'),
});

// '' is the Default placement, which sits under the order notes. A disabled one is not at the checkout.
const checkoutSpot = computed(() => checkoutSpots()[position.value] ?? '');

const inCart = computed(() => props.bump.config?.show_in_cart === 'yes');
</script>

<template>
    <div class="fct-order-bump-shows-on">
        <span v-if="checkoutSpot" class="fct-order-bump-chip">{{ checkoutSpot }}</span>
        <span v-if="inCart" class="fct-order-bump-chip" :title="translate('Cart drawer and cart page')">{{ translate('Cart') }}</span>
        <span v-if="!checkoutSpot && !inCart" aria-hidden="true">—</span>
    </div>
</template>
