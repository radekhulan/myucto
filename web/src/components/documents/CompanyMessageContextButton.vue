<script setup lang="ts">
import type { CompanyMessageContextKind } from '@/api/companyMessageContext'
import ActionBar from '@/components/ui/ActionBar.vue'
import { useCompanyMessageContextActions } from '@/composables/useCompanyMessageContextActions'

const props = defineProps<{ kind: CompanyMessageContextKind; targetId: number }>()
const actions = useCompanyMessageContextActions(props.kind, () => props.targetId, { conversationOnly: true })
</script>

<template>
  <ActionBar v-if="actions.length" :actions="actions" />
</template>
