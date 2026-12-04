<template>
  <div :class="`fct-fluid-tab ${hasIcon ? 'is-icon' : ''} ${small ? 'small' : ''}`" ref="tab">
    <div class="fct-fluid-tab-active-bar" :style="barStyle" ref="bar"></div>
    <slot/>
  </div>
</template>

<script setup>
import {ref, computed, provide, onMounted, nextTick, onBeforeUnmount} from 'vue';

const props = defineProps({
  activeIndex: null,
  hasIcon: {
    type: Boolean,
    default: false,
  },
  small: {
    type: Boolean,
    default: false,
  }
})

const tab = ref(null);
const bar = ref(null);
const barLeft = ref(0);
const barTop = ref(0);
const barWidth = ref(0);
const barHeight = ref(0);
const activeEl = ref(null);
let resizeObserver = null;

const updateBarFromElement = (el) => {
  if (!tab.value || !el) return;

  const tabRect = tab.value.getBoundingClientRect();
  const {left, width, height, top} = el.getBoundingClientRect();
  // The on-screen rect includes a running animation, so a click mid-slide starts from where the bar is.
  const barRect = bar.value ? bar.value.getBoundingClientRect() : null;
  const from = barRect
      ? {x: barRect.left - tabRect.left, y: barRect.top - tabRect.top, w: barRect.width, h: barRect.height}
      : {};

  barLeft.value = left - tabRect.left;
  barTop.value = top - tabRect.top;
  barWidth.value = width;
  barHeight.value = height;

  animateBar(from);
};

// Transform-only (FLIP) so the slide keeps running while the table re-renders; animating width stalled and snapped.
const animateBar = (from) => {
  const to = {x: barLeft.value, y: barTop.value, w: barWidth.value, h: barHeight.value};
  const unchanged = Math.abs(from.x - to.x) < 0.5 && Math.abs(from.y - to.y) < 0.5
      && Math.abs(from.w - to.w) < 0.5 && Math.abs(from.h - to.h) < 0.5;
  if (!bar.value || !from.w || !to.w || !to.h || unchanged || !bar.value.animate
      || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return;
  }

  // The scale assumes the new size; apply it now instead of waiting for Vue's render.
  Object.assign(bar.value.style, barStyle.value);
  bar.value.getAnimations().forEach(running => running.cancel());
  bar.value.animate([
    {transform: `translate(${from.x}px, ${from.y}px) scale(${from.w / to.w}, ${from.h / to.h})`},
    {transform: `translate(${to.x}px, ${to.y}px)`}
  ], {duration: 300, easing: 'ease'});
};

const handleWindowResize = () => {
  if (activeEl.value) {
    updateBarFromElement(activeEl.value);
  }
};

const barStyle = computed(() => ({
  transform: `translate(${barLeft.value}px, ${barTop.value}px)`,
  width: `${barWidth.value}px`,
  height: `${barHeight.value}px`,
}));

const setActiveItem = (el) => {
  if (!tab.value || !el) return;

  updateBarFromElement(el);
  activeEl.value = el;

  if (typeof ResizeObserver !== 'undefined') {
    if (!resizeObserver) {
      resizeObserver = new ResizeObserver(() => {
        if (activeEl.value) {
          updateBarFromElement(activeEl.value);
        }
      });
    }

    resizeObserver.disconnect();
    resizeObserver.observe(el);
  }
}

const setActiveByIndex = (index) => {
  if (!tab.value) return;

  const items = tab.value.children;
  if (items[index]) {
    setActiveItem(items[index])
  }
}

const setActiveByActiveClass = () => {
  nextTick(() => {
    if (!tab.value) return;
    
    const items = tab.value.children;
    const activeItem = Array.from(items).find(item => item.classList.contains('active'));
    if (activeItem) {
      setActiveItem(activeItem);
    }
  })
}


const isActiveItem = (el) => {
  return activeEl.value === el;
}

defineExpose({
  setActiveByActiveClass,
  setActiveByIndex
})

provide('setActiveItem', setActiveItem);
provide('isActiveItem', isActiveItem);

window.addEventListener('resize', handleWindowResize);

onMounted(() => {
  nextTick(() => {
    if (props.activeIndex) {
      setActiveByIndex(props.activeIndex - 1)
    } else {
      setActiveByActiveClass()
    }
  });
});

onBeforeUnmount(() => {
  window.removeEventListener('resize', handleWindowResize);
  if (resizeObserver) {
    resizeObserver.disconnect();
  }
});
</script>
