<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import { useAuthStore } from '@/stores/auth'
import { documentCloneRoute, type CloneDocumentKind } from '@/utils/documentClone'

const props = defineProps<{ kind: CloneDocumentKind; id: number }>()
const { t } = useI18n()
const auth = useAuthStore()
const actions = computed<RowAction[]>(() => [{
  key: 'clone',
  label: t('common.clone_document'),
  icon: 'copy',
  to: documentCloneRoute(props.kind, props.id),
  show: props.kind === 'purchase' ? auth.canWrite('purchase_invoices.create')
    : auth.canWrite(props.kind === 'cash' ? 'cash.document.write' : 'accounting.journal.write'),
}])
</script>

<template>
  <RowActionsMenu :actions="actions" :inline-count="0" @click.stop />
</template>
