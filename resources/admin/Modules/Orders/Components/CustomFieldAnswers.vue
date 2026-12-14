<template>
  <Card.Container v-if="answers.length" class="fct-order-custom-fields">
    <Card.Header :title="translate('Custom fields')" border_bottom title_size="small"/>
    <Card.Body>
      <ul class="fct-admin-summary-item-list">
        <li
            v-for="(answer, index) in answers"
            :key="index"
            :class="['fct-admin-summary-item', {'is-stacked': answer.type === 'textarea'}]"
        >
          <span class="fct-order-custom-fields__label">
            {{ answer.label }}
            <Badge v-if="answer.type === 'hidden'" size="small" :text="translate('Hidden')"/>
          </span>
          <span v-if="answer.type === 'file'" class="fct-order-custom-fields__value">
            <template v-for="(file, fileIndex) in fileList(answer)" :key="fileIndex">
              <a :href="fileHref(answer, fileIndex)" download>{{ file.name }}</a><br v-if="fileIndex < fileList(answer).length - 1">
            </template>
            <template v-if="!fileList(answer).length">—</template>
          </span>
          <span v-else class="fct-order-custom-fields__value">{{ formatValue(answer) }}</span>
        </li>
      </ul>
    </Card.Body>
  </Card.Container>
</template>

<script setup>
import dayjs from 'dayjs';
import * as Card from '@/Bits/Components/Card/Card.js';
import Badge from '@/Bits/Components/Badge.vue';
import translate from '@/utils/translator/Translator';
import {resolveDateFormat, fluentDayjsLocale} from '@/utils/dateFormats';

const props = defineProps({
  answers: {type: Array, default: () => []},
  orderId: {type: [Number, String], default: 0}
});

const fileList = ({value}) => (Array.isArray(value) ? value : []).filter(file => file && typeof file === 'object');

// A plain link: WordPress reads the cookie-auth nonce from `_wpnonce` when no X-WP-Nonce header is sent.
const fileHref = (answer, index) => {
  const rest = window.fluentCartRestVars?.rest || {};
  const query = new URLSearchParams({field: answer.name || '', index: String(index), _wpnonce: rest.nonce || ''});
  const url = `${rest.url}/orders/${props.orderId}/custom-field-file`;
  return url + (url.includes('?') ? '&' : '?') + query;
};

const formatValue = ({type, value}) => {
  const text = Array.isArray(value) ? value.join(', ') : String(value ?? '').trim();
  if (!text) {
    return '—';
  }

  // Y-m-d has no time, so it is not moved into the store timezone.
  const date = type === 'date' ? dayjs(text) : null;
  return date && date.isValid() ? date.locale(fluentDayjsLocale()).format(resolveDateFormat('date')) : text;
};
</script>
