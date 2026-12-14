<script setup>
import {computed} from 'vue';
import Alert from '@/Bits/Components/Alert.vue';
import translate from '@/utils/translator/Translator';

const props = defineProps({merge: {type: Object, default: () => ({})}});
const failed = computed(() => ['failed', 'cancelled', 'blocked_storage', 'incomplete'].includes(props.merge.status));
</script>

<template>
  <Alert v-if="merge.target_id || merge.status === 'pending' || failed"
         :type="failed ? 'warning' : 'info'" class="mb-4" role="status">
    <template #content>
      <div>
        <p v-if="failed">{{ translate('Customer merge needs attention. Some history may still be separate.') }}</p>
        <p v-else-if="merge.status === 'pending'">{{ translate('Customer history is being merged in the background.') }}</p>
        <p v-else-if="merge.has_remaining_resources">{{ translate('More history arrived on this merged profile and needs recovery.') }}</p>
        <p v-else>{{ translate('This profile has been merged. Its history is on the retained customer.') }}</p>
        <router-link v-if="merge.target_id"
                     :to="{name: 'view_customer', params: {customer_id: merge.target_id}}">
          <!-- translators: %1$s is the retained customer ID. -->
          {{ translate('View retained customer #%1$s', merge.target_id) }}
        </router-link>
      </div>
    </template>
  </Alert>
</template>
