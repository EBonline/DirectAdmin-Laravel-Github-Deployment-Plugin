<script setup lang="ts">
import { computed } from 'vue'
import type { Environment } from '../api/types'

const props = defineProps<{ environment: Environment }>()

const info = computed(() => {
  switch (props.environment) {
    case 'production':
      return { label: 'Production', title: 'Deploys GitHub releases' }
    case 'staging':
      return { label: 'Staging', title: 'Deploys GitHub pre-releases' }
    default:
      return { label: 'Testing', title: 'Deploys every commit on a branch' }
  }
})
</script>

<template>
  <span class="gd-env" :class="`gd-env-${environment}`" :title="info.title">
    {{ info.label }}
  </span>
</template>
