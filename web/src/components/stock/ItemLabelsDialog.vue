<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { stockApi } from '@/api/stock'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, ICONS } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'

const props = defineProps<{ itemId: number, itemName: string }>()
defineEmits<{ close: [] }>()

const { t } = useI18n()
const id = useId()
const paper = ref<'A4' | '58'>('A4')
const copies = ref<number | ''>(1)
const validCopies = computed(() => typeof copies.value === 'number' && Number.isInteger(copies.value) && copies.value >= 1 && copies.value <= 42)
const url = computed(() => validCopies.value ? stockApi.itemLabelUrl(props.itemId, paper.value, Number(copies.value)) : undefined)
</script>

<template>
  <Modal :title="t('stock.item_labels.title')" width-class="max-w-md" @close="$emit('close')">
    <div class="grid min-w-0 gap-4">
      <p class="break-words font-semibold">{{ itemName }}</p>
      <div class="grid grid-cols-1 gap-3 min-[400px]:grid-cols-2">
        <div class="grid min-w-0 gap-1">
          <label :for="`${id}-paper`" class="text-sm font-medium">{{ t('stock.item_labels.paper') }}</label>
          <select :id="`${id}-paper`" v-model="paper" :class="[formInput, 'min-h-11 min-w-0']">
            <option value="A4">{{ t('stock.item_labels.a4') }}</option>
            <option value="58">{{ t('stock.item_labels.roll') }}</option>
          </select>
        </div>
        <div class="grid min-w-0 gap-1">
          <label :for="`${id}-copies`" class="text-sm font-medium">{{ t('stock.item_labels.copies') }}</label>
          <input :id="`${id}-copies`" v-model.number="copies" type="number" inputmode="numeric" min="1" max="42" step="1"
            :aria-invalid="!validCopies" :class="[formInput, 'min-h-11 min-w-0']" />
        </div>
      </div>
      <p class="text-sm text-neutral-600">{{ t('stock.item_labels.hint') }}</p>
      <div class="flex flex-wrap justify-end gap-2">
        <a v-if="url" :href="url" target="_blank" rel="noopener" :class="[btnFilled('primary'), 'min-h-11 whitespace-nowrap']">
          <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.printer" /></svg>
          {{ t('stock.item_labels.print') }}
        </a>
        <p v-else role="status" class="text-sm text-danger-700">{{ t('stock.item_labels.invalid_copies') }}</p>
      </div>
    </div>
  </Modal>
</template>
