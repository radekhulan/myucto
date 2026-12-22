import { purchaseApprovalsApi } from '@/api/purchaseApprovals'
import { confirmDialog } from '@/composables/useConfirmDialog'
import type { PurchaseInvoice } from '@/api/purchaseInvoices'

type Translate = (key: string, params?: Record<string, unknown>) => string

export async function confirmApprovalPath(invoiceId: number, t: Translate): Promise<boolean> {
  const overview = await purchaseApprovalsApi.forInvoice(invoiceId)
  const plan = overview.workflow?.preview
  if (!plan?.managed) return false
  const path = plan.groups.map(group => group.name + ' (' + group.participants.map(person => person.name).join(', ') + ')').join(' → ')
  return confirmDialog({
    title: t('flow_detail.request'),
    message: plan.errors.length ? t('flow_detail.blocked') : path + '. ' + t(plan.accountant_review ? 'flow_detail.manual' : 'flow_detail.automatic'),
    confirmLabel: t(plan.errors.length ? 'flow_detail.record_block' : 'flow_detail.request'),
    cancelLabel: t('flow_detail.keep_draft'),
    variant: 'primary',
  })
}

/** Minimální rozhraní toastu, aby šel util testovat bez celé komposable. */
interface ToastLike {
  info: (message: string) => unknown
}

/**
 * Odpověď přechodu draft → received u dokladu, který vyžaduje schválení: doklad zůstal
 * konceptem a čeká na schvalovatele. Místo „přijato" se ukáže toast „odesláno ke schválení".
 * Vrací true, když šlo o tento případ (volající pak nehlásí úspěšný přechod).
 */
export function announceApprovalRequested(
  result: Pick<PurchaseInvoice, 'approval_requested'> | null | undefined,
  toast: Pick<ToastLike, 'info'>,
  t: Translate,
): boolean {
  if (result?.approval_requested !== true) return false
  toast.info(t('purchase_approval.toast.requested'))
  return true
}
