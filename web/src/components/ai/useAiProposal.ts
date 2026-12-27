import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { aiErrorMessage } from '@/api/aiAssistant'
import { aiAssistantProposalsApi, type AiProposalKind, type AiProposalMode, type AiProposalStatus } from '@/api/aiAssistantProposals'
import { documentsApi } from '@/api/documents'
import { useAuthStore } from '@/stores/auth'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'
import { formatMoney } from '@/composables/useFormat'

export interface AiProposalProps {
  messageId?: number | null
  proposalIndex?: number
  appliedId?: number | null
  sourceBlocked?: boolean
  documentAnalysisId?: number
}

export function useAiProposal(
  props: AiProposalProps,
  kind: AiProposalKind,
  applied: (id: number) => void,
  createFromDocumentAnalysis?: () => Promise<number>,
) {
  const { t } = useI18n()
  const auth = useAuthStore()
  const toast = useToast()
  const { blockDemoMutation } = useDemoMode()
  const busy = ref(false)
  const status = ref<AiProposalStatus | null>(null)
  const targetId = computed(() => status.value?.target_id ?? props.appliedId ?? null)
  const reference = computed(() => props.messageId && props.proposalIndex != null ? {
    messageId: props.messageId,
    index: props.proposalIndex,
    kind,
  } : null)
  const canRetryAttachments = computed(() => !!status.value?.pending_attachment_ids.length && auth.canWrite('documents.move'))
  const unavailable = computed(() => {
    if (props.sourceBlocked || status.value?.source_blocked) return t('accounting.ai_assistant.apply.source_blocked')
    if (!reference.value && !(props.documentAnalysisId && createFromDocumentAnalysis)) {
      return t('accounting.ai_assistant.apply.no_message')
    }
    return null
  })

  watch([reference, () => props.appliedId], ([value, id]) => {
    if (!value || !id || status.value?.target_id === id) return
    void aiAssistantProposalsApi.preview(value).then(result => { status.value = result }).catch(() => undefined)
  }, { immediate: true })

  async function apply(mode: AiProposalMode, confirmation: string, success: (result: AiProposalStatus) => string) {
    const proposal = reference.value
    if (busy.value || targetId.value || unavailable.value || blockDemoMutation()) return
    busy.value = true
    try {
      if (!proposal && props.documentAnalysisId && createFromDocumentAnalysis) {
        if (!window.confirm(confirmation)) return
        const id = await createFromDocumentAnalysis()
        const result: AiProposalStatus = {
          target_id: id, target_kind: kind, mode, proposal_id: '', revision: '', source_blocked: false,
          attachment_count: 1, pending_attachment_ids: [], dimension_warnings: [], posting_problem: null,
        }
        status.value = result
        applied(id)
        toast.success(success(result))
        try {
          await documentsApi.addLink(props.documentAnalysisId, kind, id)
        } catch {
          toast.warning(t('accounting.ai_assistant.apply.legacy_attachment_failed'))
        }
        return
      }
      if (!proposal) return
      const preview = await aiAssistantProposalsApi.preview(proposal)
      status.value = preview
      if (preview.target_id) {
        applied(preview.target_id)
        return
      }
      if (preview.source_blocked) return
      if (mode === 'post' && preview.posting_problem) {
        toast.warning(preview.posting_problem)
        return
      }
      const effect = mode === 'post' ? preview.effect?.lines ?? [] : []
      const lines = effect.slice(0, 12).map(row =>
        `${t('accounting.ai_assistant.proposal.' + row.side)} ${row.account_code ?? '—'} · ${formatMoney(Number(row.amount))}`)
      const details = [confirmation, ...lines]
      if (effect.length > lines.length) details.push(t('accounting.ai_assistant.apply.more_lines', { count: effect.length - lines.length }))
      if (preview.attachment_count) details.push(t('accounting.ai_assistant.apply.attachments', { count: preview.attachment_count }))
      if (!window.confirm(details.join('\n'))) return
      const result = await aiAssistantProposalsApi.apply(proposal, preview.revision, mode)
      status.value = result
      if (result.target_id) applied(result.target_id)
      toast.success(success(result))
      if (result.pending_attachment_ids.length) toast.warning(t('accounting.ai_assistant.apply.attachment_pending'))
      for (const warning of result.dimension_warnings) toast.warning(t('dimensions.rules.posting_warning', { message: warning.message }))
    } catch (e) {
      toast.error(aiErrorMessage(e, t('common.error')))
    } finally {
      busy.value = false
    }
  }

  async function retryAttachments() {
    const proposal = reference.value
    const result = status.value
    if (!proposal || !result?.mode || busy.value || !canRetryAttachments.value || blockDemoMutation()) return
    busy.value = true
    try {
      status.value = await aiAssistantProposalsApi.apply(proposal, result.revision, result.mode)
      if (status.value.pending_attachment_ids.length) toast.warning(t('accounting.ai_assistant.apply.attachment_pending'))
      else toast.success(t('accounting.ai_assistant.apply.attachments_done'))
    } catch (e) {
      toast.error(aiErrorMessage(e, t('common.error')))
    } finally {
      busy.value = false
    }
  }

  return { apply, busy, canRetryAttachments, reference, retryAttachments, targetId, unavailable }
}
