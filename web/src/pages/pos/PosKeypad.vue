<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { moneyInput } from './posModel'

const model = defineModel<string>({ required: true })
const props = defineProps<{ disabled?: boolean; compact?: boolean }>()
const emit = defineEmits<{ submit: [amount: string] }>()
const { locale, t } = useI18n()
const currency = computed(() => new Intl.NumberFormat(locale.value, {
  style: 'currency', currency: 'CZK',
}).formatToParts(0).find(part => part.type === 'currency')?.value ?? 'CZK')

const keys = [
  '7', '8', '9', 'clear',
  '4', '5', '6', 'backspace',
  '1', '2', '3', 'add',
  ',', '0', '00', 'equals',
] as const
type Key = typeof keys[number]

const maxCents = 9_999_999_999
const term = ref(model.value.replace('.', ','))
const addition = ref<number | null>(null)
let lastPublished = model.value

watch(model, value => {
  if (value === lastPublished) return
  lastPublished = value
  term.value = value.replace('.', ',')
  addition.value = null
})

function readTerm(value: string) {
  return moneyInput(value.replace(/,$/, ''))
}

function decimalText(cents: number) {
  return (cents / 100).toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1')
}

const totalCents = computed(() => (addition.value ?? 0) + (readTerm(term.value) ?? 0))
const displayed = computed(() => addition.value === null
  ? term.value || '0'
  : decimalText(totalCents.value).replace('.', ','))
const expression = computed(() => addition.value === null
  ? ''
  : `${decimalText(addition.value).replace('.', ',')} + ${term.value}`)

function publish() {
  const value = addition.value !== null
    ? decimalText(totalCents.value)
    : term.value.replace(/,$/, '')
  lastPublished = value
  model.value = value
}

function enterTerm(next: string) {
  const cents = readTerm(next)
  if ((next !== '' && cents === null) || (addition.value ?? 0) + (cents ?? 0) > maxCents) return
  term.value = next
  publish()
}

function calculate() {
  if (addition.value === null) return
  term.value = decimalText(totalCents.value).replace('.', ',')
  addition.value = null
  publish()
}

function press(key: Key) {
  if (props.disabled) return

  switch (key) {
    case 'clear':
      addition.value = null
      enterTerm('')
      return
    case 'backspace':
      if (!term.value && addition.value !== null) {
        calculate()
      } else {
        enterTerm(term.value.slice(0, -1))
      }
      return
    case 'add':
      if (readTerm(term.value) === null) return
      addition.value = totalCents.value
      enterTerm('')
      return
    case 'equals':
      calculate()
      return
    case ',':
      if (!term.value.includes(',')) enterTerm(`${term.value || '0'},`)
      return
    default:
      enterTerm(`${term.value}${key}`.replace(/^0+(?=\d)/, ''))
  }
}

function keyLabel(key: Key) {
  if (key === ',') return t('pos.keypad.decimal')
  if (key === 'clear') return t('pos.keypad.clear')
  if (key === 'backspace') return t('pos.keypad.backspace')
  if (key === 'add') return t('pos.keypad.add')
  if (key === 'equals') return t('pos.keypad.equals')
  return key
}

const keyboardCommands: Partial<Record<string, Key>> = {
  '.': ',',
  ',': ',',
  '+': 'add',
  '=': 'equals',
  Backspace: 'backspace',
  Delete: 'clear',
}

function onKeydown(event: KeyboardEvent) {
  if (props.disabled || event.altKey || event.ctrlKey || event.metaKey || event.isComposing) return
  if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
    event.preventDefault()
    calculate()
    const amount = term.value.replace(/,$/, '')
    if (moneyInput(amount) !== null) emit('submit', amount)
    return
  }
  const key = /^[0-9]$/.test(event.key) ? event.key as Key : keyboardCommands[event.key]
  if (!key) return
  event.preventDefault()
  press(key)
}
</script>

<template>
  <div class="grid min-w-0" :class="compact ? 'gap-2' : 'gap-2.5'" role="group" :aria-label="t('pos.keypad.amount')" @keydown="onKeydown">
    <div data-pos-keypad-display class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-end gap-x-2 rounded-xl border border-neutral-200 bg-surface px-3 py-2 focus-within:ring-2 focus-within:ring-primary-500/40">
      <span v-if="expression" class="col-span-2 min-h-4 break-all text-right text-xs font-medium text-neutral-500 tabular-nums" aria-hidden="true">{{ expression }}</span>
      <input :value="displayed" type="text" inputmode="none" readonly :disabled="disabled"
        class="w-full min-w-0 bg-transparent text-right font-semibold leading-tight text-neutral-900 outline-none tabular-nums"
        :class="compact ? 'text-2xl' : 'text-3xl'"
        :aria-label="t('pos.keypad.amount')" data-pos-keypad-input />
      <span class="mb-1 text-sm font-medium text-neutral-500" aria-hidden="true">{{ currency }}</span>
      <output class="sr-only" aria-live="polite">{{ displayed }}</output>
    </div>
    <div data-pos-keypad-keys class="grid grid-cols-4 gap-1.5" :class="{ 'sm:gap-2': !compact }">
      <button v-for="key in keys" :key="key" type="button" :disabled="disabled"
        :aria-label="keyLabel(key)" :data-keypad-key="key"
        class="inline-flex min-h-[var(--pos-key-height,3rem)] min-w-0 touch-manipulation select-none items-center justify-center rounded-lg border font-semibold tabular-nums transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500 disabled:cursor-not-allowed disabled:opacity-45"
        :class="{
          'sm:min-h-[var(--pos-key-height,3.25rem)]': !compact,
          'border-neutral-200 bg-surface text-xl text-neutral-900 hover:bg-neutral-50 active:bg-neutral-100': key !== 'clear' && key !== 'backspace' && key !== 'add' && key !== 'equals',
          'border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-neutral-100 active:bg-neutral-200': key === 'clear' || key === 'backspace',
          'border-primary-200 bg-primary-50 text-2xl text-primary-700 hover:bg-primary-100 active:bg-primary-200': key === 'add',
          'border-primary-600 bg-primary-600 text-2xl text-white hover:bg-primary-700 active:bg-primary-800': key === 'equals',
        }"
        @click="press(key)">
        <span v-if="key === 'clear'" class="text-sm" aria-hidden="true">C</span>
        <svg v-else-if="key === 'backspace'" viewBox="0 0 24 24" fill="none" stroke="currentColor"
          stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-5" aria-hidden="true">
          <path d="M21 7a2 2 0 0 0-2-2H8l-6 7 6 7h11a2 2 0 0 0 2-2zM11 9l6 6m0-6-6 6" />
        </svg>
        <span v-else aria-hidden="true">{{ key === 'add' ? '+' : key === 'equals' ? '=' : key }}</span>
      </button>
    </div>
  </div>
</template>
