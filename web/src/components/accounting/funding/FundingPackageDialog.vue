<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import JournalDocumentPackage from '@/components/accounting/JournalDocumentPackage.vue'
import type { PackageOptions, PackageStarted } from '@/api/nonprofitFunding'

/** Podklady k vyúčtování zdroje (#356): balíček ZIP jako v Účetním deníku, jen výběr dokladů dává zdroj. */
defineProps<{ title: string; launch: (options: PackageOptions) => Promise<PackageStarted> }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const id = useId()
</script>
<template>
 <Modal :title="t('nonprofitFunding.package')" width-class="max-w-lg" @close="emit('close')">
  <p class="mb-1 break-words font-medium" data-section="package-source">{{ title }}</p>
  <p class="mb-4 text-sm text-neutral-600">{{ t('nonprofitFunding.packageHelp') }}</p>
  <JournalDocumentPackage :launch="launch" :id-prefix="id" />
 </Modal>
</template>
