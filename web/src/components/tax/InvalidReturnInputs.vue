<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import type { InvalidReturnInput } from '@/api/taxReturn'
import { btnOutline, btnFilled, ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatMoney } from '@/composables/useFormat'

/**
 * Uložené vstupy přiznání 504, které zneplatnila pozdější změna jinde: výpočet je bez nich a jen předběžný.
 * Vadná příloha ztrát (`loss_register`, `loss_period`) uložené vstupy nemění a nemá co odstranit.
 * Hodnotu odstraní až potvrzená akce uživatele; uložení řeší nadřazená stránka.
 */
const props = defineProps<{ items: InvalidReturnInput[]; canEdit: boolean; busy: boolean; /** Obrazovka, kde se upravuje snížení základu; bez ní se odkaz neukáže. */ reductionRoute?: RouteLocationRaw; reductionTarget?: string; /** Odstranění uloží i rozepsané změny stránky. */ savesPage?: boolean }>()
const emit = defineEmits<{ remove: [removal: Record<string, unknown>] }>()
const { t, te } = useI18n()
const confirming = ref('')
const keyOf = (item: InvalidReturnInput) => `${item.kind}:${item.id}`
watch(() => props.items, () => { confirming.value = '' })

function reason(item: InvalidReturnInput): string {
  const key = `taxReturn.invalid_inputs.reason.${item.code}`
  return te(key) ? t(key) : item.message
}
function source(item: InvalidReturnInput): string {
  const s = item.source
  if (s) return [s.asset, s.document, s.date && formatDate(s.date), s.account].filter(Boolean).join(' · ')
  if (item.kind !== 'documented_line' && item.kind !== 'adjustment') return ''
  // Zdrojový zápis už neexistuje: položku odliší řádek přiznání a doložení, které uživatel zadal.
  const value = (item.value ?? {}) as { line?: number; evidence?: string }
  return [value.line && t('taxReturn.invalid_inputs.return_line', { line: value.line }), value.evidence].filter(Boolean).join(' · ')
}
function remove(item: InvalidReturnInput) {
  confirming.value = ''
  if (item.removal) emit('remove', item.removal)
}
</script>

<template>
  <section v-if="items.length" role="alert" class="bg-warning-50 border border-warning-500/40 text-warning-800 rounded-lg p-4 mb-4 text-sm" data-test="invalid-inputs">
    <h2 class="font-semibold">{{ t('taxReturn.invalid_inputs.title') }}</h2>
    <p v-if="items.some(item => item.removal)" class="mt-1">{{ t('taxReturn.invalid_inputs.intro') }}</p>
    <p v-if="items.some(item => item.kind === 'loss_register')" class="mt-1">{{ t('taxReturn.invalid_inputs.intro_appendix') }}</p>
    <p v-if="items.some(item => item.kind === 'loss_period')" class="mt-1">{{ t('taxReturn.invalid_inputs.intro_period') }}</p>
    <ul class="mt-3 space-y-2">
      <li v-for="item in items" :key="keyOf(item)" class="border border-warning-500/40 rounded-md p-2.5" :data-test="`invalid-input-${item.kind}`">
        <div class="font-medium">{{ t(`taxReturn.invalid_inputs.kind.${item.kind}`) }}<span v-if="source(item)" class="font-normal"> · {{ source(item) }}</span></div>
        <div>{{ reason(item) }}</div>
        <div v-if="item.amount !== null">
          {{ t('taxReturn.invalid_inputs.saved', { amount: formatMoney(item.amount, 'CZK') }) }}<template v-if="item.limit !== null"> · {{ t('taxReturn.invalid_inputs.limit', { limit: formatMoney(item.limit, 'CZK') }) }}</template>
          <div v-if="item.limit !== null && items.length > 1" class="text-xs">{{ t('taxReturn.invalid_inputs.limit_note') }}</div>
        </div>
        <div v-if="canEdit && item.removal" class="mt-2 flex flex-wrap items-center gap-2">
          <RouterLink v-if="item.kind === 'reduction' && reductionRoute && confirming !== keyOf(item)" :to="reductionRoute" :target="reductionTarget" :class="[btnOutline('primary'), 'whitespace-nowrap']" data-test="invalid-input-edit-reduction">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
            {{ t('taxReturn.invalid_inputs.edit_reduction') }}
          </RouterLink>
          <button v-if="confirming !== keyOf(item)" type="button" :disabled="busy" :class="[btnOutline('danger'), 'whitespace-nowrap']" :data-test="`invalid-input-remove-${item.kind}`" @click="confirming = keyOf(item)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
            {{ t('taxReturn.invalid_inputs.remove') }}
          </button>
          <template v-else>
            <span>{{ t(savesPage ? 'taxReturn.invalid_inputs.confirm_page' : 'taxReturn.invalid_inputs.confirm') }}</span>
            <button type="button" :disabled="busy" :class="[btnFilled('danger'), 'whitespace-nowrap']" :data-test="`invalid-input-confirm-${item.kind}`" @click="remove(item)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
              {{ t('taxReturn.invalid_inputs.remove') }}
            </button>
            <button type="button" :disabled="busy" :class="[btnOutline('neutral'), 'whitespace-nowrap']" @click="confirming = ''">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
          </template>
        </div>
      </li>
    </ul>
  </section>
</template>
