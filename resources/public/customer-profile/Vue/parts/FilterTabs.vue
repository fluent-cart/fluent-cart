<script setup>
import {onBeforeUnmount, onMounted, ref, watch} from 'vue';

const props = defineProps({
    // [{key, label}]
    tabs: {
        type: Array,
        required: true
    },
    ariaLabel: {
        type: String,
        default: ''
    }
});

const active = defineModel({type: String, default: ''});

const root = ref(null);
const pill = ref(null);
const animate = ref(false);
let observer = null;

// Measured from the active button, so the pill follows wrapped rows, RTL and label widths.
// Only a tab change slides; a resize or wrap jumps, so the pill never trails its tab.
const place = (slide = false) => {
    animate.value = slide;
    const rect = root.value?.querySelector('.fct-customer-filter-tab.is-active')?.getBoundingClientRect();
    // Hidden tabs measure 0: keep the fallback until they show, then the pill appears without sliding.
    if (!rect || !rect.width) {
        pill.value = null;
        return;
    }
    const box = root.value.getBoundingClientRect();
    pill.value = {x: rect.left - box.left, y: rect.top - box.top, w: rect.width, h: rect.height};
};

const observe = () => {
    if (!observer) {
        return;
    }
    observer.disconnect();
    observer.observe(root.value);
    root.value.querySelectorAll('.fct-customer-filter-tab').forEach((button) => observer.observe(button));
};

watch(active, () => place(true), {flush: 'post'});
watch(() => props.tabs, () => {
    observe();
    place();
}, {flush: 'post'});

onMounted(() => {
    place();
    if (window.ResizeObserver) {
        observer = new ResizeObserver(() => place());
        observe();
    }
});

onBeforeUnmount(() => {
    observer?.disconnect();
});
</script>

<template>
  <div
      ref="root"
      class="fct-customer-filter-tabs"
      :class="{ 'has-pill': pill, 'is-animated': animate }"
      role="group"
      :aria-label="ariaLabel || undefined"
  >
    <span
        v-if="pill"
        class="fct-customer-filter-tabs-pill"
        aria-hidden="true"
        :style="{ width: `${pill.w}px`, height: `${pill.h}px`, transform: `translate(${pill.x}px, ${pill.y}px)` }"
    ></span>
    <button
        v-for="tab in tabs"
        :key="tab.key"
        type="button"
        class="fct-customer-filter-tab"
        :class="{ 'is-active': active === tab.key }"
        :aria-pressed="active === tab.key ? 'true' : 'false'"
        @click="active = tab.key"
    >
      {{ tab.label }}
    </button>
  </div>
</template>
