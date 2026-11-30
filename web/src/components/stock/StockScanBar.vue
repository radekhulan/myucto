<script setup lang="ts">
import { ref, onMounted, nextTick } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'

/**
 * Pole pro čtečku čárových kódů (Zebra DataWedge v klávesnicovém režimu: kód + Enter)
 * i ruční zadání. Po každém skenu zůstává fokus v poli, takže skladník skenuje dál.
 * Přepínač klávesnice skryje dotykovou klávesnici (`inputmode="none"`), ať nezakrývá
 * půl displeje, když se kódy jen načítají; volba se pamatuje v zařízení.
 */
const props = defineProps<{
  busy?: boolean
  /** Výsledek posledního skenu pod polem. */
  status?: { ok: boolean; text: string } | null
  autofocus?: boolean
  /** Nápověda pod polem, když ještě není výsledek skenu (výchozí platí pro doklad). */
  hint?: string
}>()
const emit = defineEmits<{ scan: [raw: string] }>()

const { t } = useI18n()
const KEYBOARD_KEY = 'myinvoice.stock_scan_keyboard'
const input = ref<HTMLInputElement | null>(null)
const code = ref('')
const keyboard = ref(readKeyboard())

function readKeyboard(): boolean {
  try { return localStorage.getItem(KEYBOARD_KEY) !== '0' } catch { return true }
}

function toggleKeyboard() {
  keyboard.value = !keyboard.value
  try { localStorage.setItem(KEYBOARD_KEY, keyboard.value ? '1' : '0') } catch { /* soukromý režim */ }
  focus()
}

function submit() {
  const raw = code.value
  code.value = ''
  if (raw.trim() !== '') emit('scan', raw)
  focus()
}

function focus() {
  void nextTick(() => input.value?.focus({ preventScroll: true }))
}

onMounted(() => { if (props.autofocus) focus() })

defineExpose({ focus })
</script>

<template>
  <form class="flex flex-col gap-1" data-test="stock-scan-bar" @submit.prevent="submit">
    <div class="flex items-center gap-2">
      <div class="relative flex-1 min-w-0">
        <svg class="w-5 h-5 absolute left-3 top-1/2 -translate-y-1/2 text-neutral-400 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.barcode" />
        </svg>
        <input
          ref="input"
          v-model="code"
          data-test="stock-scan-input"
          type="text"
          enterkeyhint="done"
          autocomplete="off"
          autocapitalize="off"
          autocorrect="off"
          spellcheck="false"
          :inputmode="keyboard ? 'text' : 'none'"
          :aria-label="t('stock.scan.label')"
          :placeholder="t('stock.scan.placeholder')"
          class="w-full h-12 pl-10 pr-3 border-2 border-primary-300 rounded-md bg-surface text-base font-mono focus:border-primary-600 focus:ring-2 focus:ring-primary-200 outline-none"
        />
      </div>
      <button type="button" :title="t(keyboard ? 'stock.scan.keyboard_hide' : 'stock.scan.keyboard_show')" :aria-label="t(keyboard ? 'stock.scan.keyboard_hide' : 'stock.scan.keyboard_show')"
        :aria-pressed="!keyboard" data-test="stock-scan-keyboard"
        :class="[keyboard ? btnOutline('neutral') : btnFilled('neutral'), 'h-12! px-3! shrink-0']" @click="toggleKeyboard">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.keyboard" /></svg>
      </button>
      <button type="submit" :disabled="busy" :class="[btnFilled('primary'), 'h-12! shrink-0 whitespace-nowrap']" data-test="stock-scan-submit">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
        <span class="hidden sm:inline">{{ t('stock.scan.add') }}</span>
      </button>
    </div>
    <p v-if="status" role="status" aria-live="polite" data-test="stock-scan-status"
      class="text-sm font-medium px-1" :class="status.ok ? 'text-success-600' : 'text-danger-600'">
      {{ status.text }}
    </p>
    <p v-else class="text-xs text-neutral-400 px-1">{{ hint ?? t('stock.scan.hint') }}</p>
  </form>
</template>
