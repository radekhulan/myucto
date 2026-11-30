<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import { useSessionStorage } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useCloudInboxAccess } from '@/composables/useCloudInboxAccess'
import { useSupplierStore } from '@/stores/supplier'
import CloudInboxSettings from './CloudInboxSettings.vue'
import EmailDocuments from './EmailDocuments.vue'
import IncomingDocuments from './IncomingDocuments.vue'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { available } = useCloudInboxAccess()
const supplier = useSupplierStore()
const consentSupplier = useSessionStorage('purchaseCloudMicrosoftConsentSupplier', 0)
const returnedFromMicrosoft = route.query.tab === 'cloud' && route.query.microsoft === 'business'
const businessConsentReturned = computed(() => supplier.currentSupplierId > 0 && consentSupplier.value === supplier.currentSupplierId)
const initialMicrosoftBusiness = ref(route.query.tab === 'cloud' && (returnedFromMicrosoft || businessConsentReturned.value))
onMounted(() => {
  if (returnedFromMicrosoft) {
    consentSupplier.value = supplier.currentSupplierId
    void router.replace({ query: { ...route.query, microsoft: undefined }, hash: route.hash })
  }
})
type Tab = 'queue' | 'cloud' | 'email'
const tabs = computed<Tab[]>(() => available.value
  ? ['queue', 'cloud', 'email']
  : ['queue', 'email'])

const active = computed<Tab>(() => {
  const tab = route.query.tab
  return (tab === 'cloud' || tab === 'email') && tabs.value.includes(tab) ? tab : 'queue'
})
const labels = {
  queue: 'purchase_submissions.inbox_title',
  cloud: 'purchase_cloud.tab',
  email: 'purchase_email.title',
} as const

function select(tab: Tab) {
  if (tab === active.value) return
  initialMicrosoftBusiness.value = false
  void router.replace({ query: { ...route.query, tab: tab === 'queue' ? undefined : tab } })
}

async function onTabKey(event: KeyboardEvent, tab: Tab) {
  const visibleTabs = tabs.value
  const index = visibleTabs.indexOf(tab)
  const target = ({
    ArrowLeft: (index + visibleTabs.length - 1) % visibleTabs.length,
    ArrowRight: (index + 1) % visibleTabs.length,
    Home: 0,
    End: visibleTabs.length - 1,
  } as Record<string, number>)[event.key]
  if (target === undefined) return
  event.preventDefault()
  const next = visibleTabs[target]!
  const nav = (event.currentTarget as HTMLElement).parentElement
  select(next)
  await nextTick()
  nav?.querySelector<HTMLButtonElement>(`[data-inbox-tab="${next}"]`)?.focus()
}
</script>

<template>
  <div class="space-y-4">
    <nav role="tablist" :aria-label="t('purchase_submissions.inbox_title')"
      class="flex gap-1 overflow-x-auto border-b border-neutral-200">
      <button v-for="tab in tabs" :id="`incoming-tab-${tab}`" :key="tab" type="button" role="tab"
        :data-inbox-tab="tab" :tabindex="active === tab ? 0 : -1"
        :aria-selected="active === tab" :aria-controls="`incoming-panel-${tab}`"
        class="shrink-0 cursor-pointer border-b-2 px-3 py-2.5 text-sm font-medium whitespace-nowrap hover:bg-neutral-100 sm:px-4"
        :class="active === tab ? 'border-primary-600 text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
        @click="select(tab)" @keydown="onTabKey($event, tab)">
        {{ t(labels[tab]) }}
      </button>
    </nav>

    <section v-for="tab in tabs" v-show="active === tab" :id="`incoming-panel-${tab}`" :key="tab"
      role="tabpanel" :aria-labelledby="`incoming-tab-${tab}`">
      <template v-if="active === tab">
        <IncomingDocuments v-if="tab === 'queue'" />
        <CloudInboxSettings v-else-if="tab === 'cloud'" :initial-microsoft-business="initialMicrosoftBusiness"
          :business-consent-returned="businessConsentReturned" />
        <EmailDocuments v-else />
      </template>
    </section>
  </div>
</template>
