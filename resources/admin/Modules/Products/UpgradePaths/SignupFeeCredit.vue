<script setup>
import AppConfig from '@/utils/Config/AppConfig';
import translate from '@/utils/translator/Translator';

defineProps({
  modelValue: {type: String, default: '1'},
  validationErrors: {type: Object, default: undefined},
});

const emit = defineEmits(['update:modelValue']);
const supported = AppConfig.get('app_config.signupFeeCreditChoice', false);
</script>

<template>
  <div class="fct-form-group">
    <fct-choice
        :model-value="modelValue"
        true-value="1"
        false-value="0"
        :disabled="!supported && modelValue !== '0'"
        :help="supported ? translate('Upgrade_Signup_Help') : translate('Update FluentCart Pro to change signup fee credit.')"
        :validation-errors="validationErrors"
        field-key="include_signup_fee"
        @update:model-value="emit('update:modelValue', $event)"
    >
      {{ translate('Include signup fee in prorated credit') }}
    </fct-choice>
  </div>
</template>
