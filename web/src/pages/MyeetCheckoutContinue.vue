<script setup lang="ts">
import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { navigateFullPage } from '@/workspace/fullPageNavigation'

const { t } = useI18n()
const route = useRoute()

onMounted(() => {
  const query = new URLSearchParams()
  for (const key of ['challenge', 'expires', 'signature']) {
    const value = route.query[key]
    if (typeof value === 'string') query.set(key, value)
  }
  navigateFullPage(`/api/auth/myeet/checkout?${query}`, 'replace')
})
</script>

<template>
  <p role="status">{{ t('myeet_subscription.returning_to_checkout') }}</p>
</template>
