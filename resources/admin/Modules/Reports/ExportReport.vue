<template>
  <fct-button @click="exportCSV" size="small">
    <DynamicIcon name="Download"/>
    {{ $t("Export") }}
  </fct-button>
</template>

<script>
import DynamicIcon from "@/Bits/Components/Icons/DynamicIcon.vue";
import {exportCSV as writeCSV} from "@/utils/Export";

export default {
  components: {
    DynamicIcon
  },
  props: {
    data: {
      type: Array,
      required: true,
    },
    filename: {
      type: String,
      default: "data.csv",
    },
  },
  methods: {
    exportCSV() {
      return writeCSV(this.data, this.filename);
    },
  },
};
</script>
