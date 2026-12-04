<script setup>
import {onBeforeMount, ref} from "vue";
import Rest from "@/utils/http/Rest";
import Notify from "@/utils/Notify";
import ValidationError from "@/Bits/Components/Inputs/ValidationError.vue";
import IconButton from "@/Bits/Components/Buttons/IconButton.vue";
import DynamicIcon from "@/Bits/Components/Icons/DynamicIcon.vue";
import labelHint from "@/Bits/Components/LabelHint.vue";

import SignupFeeCredit from "./SignupFeeCredit.vue";

const props = defineProps({
  fromName: String,
  preSelectedFromVariant: {
    type: [String, Number]
  },

  preSelectedToVariants: {
    type: Array
  },
  preSelectedIsProrate: {
    type: [String, Number]
  },
  preSelectedIncludeSignupFee: {
    type: [String, Number],
    default: '1'
  },
  preSelectedDiscountAmount: {
    type: [String, Number]
  },
  pathOptions: Object,
  allVariants: Object,
  existingUpgradePathMap: Object,
  pathId: {
    type: [Number, String]
  }
})

const existingUpgradePathMapClone = ref({
  ...props.existingUpgradePathMap
});

const emit = defineEmits(['pathGenerated']);

const showModal = ref(false);
const openModal = () => {
  showModal.value = true;
}

const dummyForm = {
  from_variant: '',
  to_variants: [],
  is_prorate: '0',
  include_signup_fee: '1',
  discount_amount: '0'
};

const form = ref({...dummyForm});


const validationErrors = ref({});

const updatePath = () => {
  validationErrors.value = {};
  const data = {...form.value};
  if (!Array.isArray(data.to_variants) || data.to_variants.length === 0) {
    data['to_variants'] = [];
  }

  Rest.post(`products/upgrade-path/${props.pathId}/update`, {
    ...data
  })
      .then((response) => {
        Notify.success(response.message);
        form.value = {...dummyForm};
        showModal.value = false;
        emit('pathGenerated');
      })
      .catch((error) => {
        validationErrors.value = error;
        if (error.message) {
          return Notify.error(error.message);
        }
      })
}

const getVariantOption = () => {
  if (!form.value.from_variant) {
    return [];
  }

  return props.allVariants.filter(variant => {
    return !(
        existingUpgradePathMapClone[form.value.from_variant]?.includes(variant.id) ||
        existingUpgradePathMapClone[form.value.from_variant]?.includes(variant.id.toString())
    ) && variant.id.toString() !== form.value.from_variant.toString();
  });
}

const prefillData = () => {
  form.value.from_variant = props.preSelectedFromVariant;
  form.value.is_prorate = String(props.preSelectedIsProrate);
  form.value.include_signup_fee = String(props.preSelectedIncludeSignupFee ?? '1');
  form.value.discount_amount = props.preSelectedDiscountAmount;
  form.value.to_variants = [];
  for (const variantId of props.preSelectedToVariants) {
    form.value.to_variants.push(parseInt(variantId));
  }
}
const handleDiscountInput = (value) => {
  // Remove leading zeros unless the value is just "0"
  let val = value?.toString().replace(/^0+(?=\d)/, '');
  if (val === '') val = '0';
  if (parseInt(val) < 0) val = '0';
  form.value.discount_amount = val;
};

onBeforeMount(() => {
  prefillData();
})


</script>

<template>
  <IconButton size="x-small" tag="button" @click="() =>{showModal = true;}">
    <DynamicIcon name="Edit"/>
  </IconButton>


  <fct-dialog
      drawer
      v-model="showModal"
      :title="$t('Update Upgrade Path')"
      @closed="()=>{
        showModal = false;
        form = {...dummyForm};
      }"
      @open="prefillData"
      append-to-body
  >
    <div class="fct-upgrade-path-drawer-content">
      <div class="fct-form-group">
        <label>{{ $t('From Plan') }}</label>
        <div class="text">
          {{ fromName }}
        </div>
      </div>

      <div class="fct-form-group">
        <label>{{ $t('To Plan(s)') }}</label>
        <fct-select
            :disabled="!form.from_variant"
            v-model="form.to_variants"
            multiple
            :placeholder="$t('Select')"
            clearable
            :options="getVariantOption().map(variant => ({label: variant.variation_title, value: variant.id, disabled: variant.id == form.from_variant}))"
        />
        <ValidationError
            v-if="validationErrors.hasOwnProperty('to_variants')"
            :validation-errors="validationErrors"
            field-key="to_variants"
        />
      </div>

      <div class="fct-form-group">
        <fct-choice class="m-2" true-value="1" false-value="0" v-model="form.is_prorate">
          <label-hint class="flex items-center" :title="$t('Prorate')"
                      content="The prorated amount, based on the remaining days, will be credited to the new plan. Upgrading from one-time payment, the full amount will be credited.
          "/>
        </fct-choice>
      </div>

      <SignupFeeCredit
          v-if="String(form.is_prorate) === '1'"
          v-model="form.include_signup_fee"
          :validation-errors="validationErrors"
      />

      <div class="fct-form-group">
        <label>{{ $t('Discount Amount') }}</label>
        <fct-input v-model="form.discount_amount" type="number" :controls="false" min="0" @input="handleDiscountInput"/>

        <ValidationError
            v-if="validationErrors.hasOwnProperty('discount_amount')"
            :validation-errors="validationErrors"
            field-key="discount_amount"
        />
      </div>

    </div>

    <template #footer>
      <fct-button @click="showModal = false" size="small">
        {{ $t('Cancel') }}
      </fct-button>

      <fct-button @click="updatePath" size="small" type="primary">
        {{ $t('Update') }}
      </fct-button>
    </template>

  </fct-dialog>

</template>
<style lang="scss">
.fct-form-group {
  .fct-label-hint span {
    margin: 0;
  }
}
</style>

