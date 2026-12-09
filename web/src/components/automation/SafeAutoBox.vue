<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { automationApi, type SafeAutoCandidate } from '@/api/automation'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled } from '@/components/ui/buttonStyles'

/**
 * Bezpečné kategorie (poplatky, vlastní převody) s bezchybnou historií: přepnutí na
 * automatiku jedním klikem. Platí politika automatického zaúčtování firmy; kde
 * automatiku nepovoluje, karta odkáže na její nastavení v boxu nad pravidly.
 */
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const items = ref<SafeAutoCandidate[]>([])
const busyId = ref<number | null>(null)

async function load() {
  try { items.value = await automationApi.safeAuto() } catch { items.value = [] }
}

async function enable(item: SafeAutoCandidate) {
  busyId.value = item.rule_id
  try {
    await automationApi.enableSafeAuto(item.rule_id)
    toast.success(t('automation.safe_auto.enabled', { name: item.name }))
    await load()
    emit('changed')
  } catch {
    toast.error(t('automation.safe_auto.failed'))
  } finally { busyId.value = null }
}

onMounted(load)
</script>

<template>
  <section v-if="items.length" class="rounded-lg border border-success-200 bg-success-50/60 p-4" data-test="safe-auto-box">
    <h2 class="text-sm font-semibold text-success-800">{{ t('automation.safe_auto.title') }}</h2>
    <p class="mt-1 text-sm text-success-700">{{ t('automation.safe_auto.description') }}</p>
    <ul class="mt-3 divide-y divide-success-100">
      <li v-for="item in items" :key="item.rule_id" class="flex flex-wrap items-center justify-between gap-3 py-2">
        <div class="min-w-0 text-sm">
          <strong>{{ item.name }}</strong>
          <span class="ml-2 rounded bg-surface px-2 py-0.5 text-xs text-neutral-600">{{ t(`automation.safe_auto.category_${item.category.replaceAll('.', '_')}`) }}</span>
          <span class="ml-2 font-mono text-xs text-neutral-500">{{ item.debit_account_code }} / {{ item.credit_account_code }}</span>
          <span class="ml-2 text-xs text-neutral-500">{{ t('automation.safe_auto.hits', { n: item.hit_count }) }}</span>
          <p v-if="!item.can_enable" class="text-xs text-warning-700">{{ t('automation.safe_auto.policy_blocks', { level: t(`automation.safe_auto.level_${item.policy_level}`) }) }}</p>
        </div>
        <button v-if="item.can_enable && auth.canWrite('bank.rules')" type="button" :class="btnFilled('success')" :disabled="busyId === item.rule_id" data-test="safe-auto-enable" @click="enable(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>{{ t('automation.safe_auto.enable') }}</button>
      </li>
    </ul>
  </section>
</template>
