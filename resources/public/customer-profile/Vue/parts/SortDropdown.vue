<script setup>
import IconButton from "@/Bits/Components/Buttons/IconButton.vue";
import DynamicIcon from "@/Bits/Components/Icons/DynamicIcon.vue";
import translate from "../../translator/Translator";

defineProps({
    // [{value, label}]
    fields: {
        type: Array,
        required: true
    },
    buttonLabel: {
        type: String,
        default: ''
    }
});

const sortBy = defineModel('sortBy', {type: String, default: ''});
const sortType = defineModel('sortType', {type: String, default: 'DESC'});

const directions = [
    {value: 'ASC', label: translate('Ascending')},
    {value: 'DESC', label: translate('Descending')}
];
</script>

<template>
  <fct-popover
      trigger="click"
      placement="bottom-end"
      :width="240"
      popper-class="fct-customer-sort-popover"
      role="dialog"
  >
    <h3 class="fct-customer-sort-title">{{ translate('Sort By') }}</h3>
    <fct-choice
        type="radio"
        class="fct-customer-sort-fields"
        v-model="sortBy"
        :options="fields"
        :aria-label="translate('Sort By')"
    />
    <hr class="fct-customer-sort-divider">
    <fct-choice
        type="radio"
        button
        size="small"
        class="fct-customer-sort-direction"
        v-model="sortType"
        :options="directions"
        :aria-label="translate('Sort direction')"
    />
    <!-- No wrapper: Element Plus puts aria-expanded on the first child, so it must be the button. -->
    <template #reference>
      <IconButton tag="button" size="small" :aria-label="buttonLabel || translate('Sort')">
        <DynamicIcon name="ArrowUpDown" aria-hidden="true"/>
      </IconButton>
    </template>
  </fct-popover>
</template>
