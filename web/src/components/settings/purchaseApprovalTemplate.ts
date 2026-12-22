import type {
  ApprovalRule,
  ApprovalSelectorKind,
  ApprovalStep,
  PurchaseApprovalWorkflowInput,
} from '@/api/purchaseApprovalWorkflow'

export const MAX_WORKFLOW_TEMPLATE_BYTES = 1024 * 1024

type Scope = 'invoice' | 'dimension_value' | 'dimension_type'
type TemplateStep = { name: string; mode: 'any' | 'all'; approvers: ApprovalSelectorKind[] }
export type TemplateRule = {
  name: string
  scope: Scope
  requires_vendor: boolean
  document_kind: string | null
  min_amount_czk: number | null
  additional: boolean
  steps: TemplateStep[]
}
type WorkflowTemplate = {
  format: 'myucto-purchase-workflow'
  version: 1
  rules: TemplateRule[]
  fallback: TemplateStep[]
}

function exportSteps(steps: ApprovalStep[]): TemplateStep[] {
  return steps.map(step => ({
    name: step.name, mode: step.mode, approvers: step.approvers.map(approver => approver.kind),
  }))
}

export function exportApprovalTemplate(configuration: PurchaseApprovalWorkflowInput): WorkflowTemplate {
  return {
    format: 'myucto-purchase-workflow',
    version: 1,
    rules: configuration.rules.map(rule => ({
      name: rule.name,
      scope: rule.dimension_value_id != null ? 'dimension_value' : rule.dimension_type_id != null ? 'dimension_type' : 'invoice',
      requires_vendor: rule.vendor_id != null,
      document_kind: rule.document_kind,
      min_amount_czk: rule.min_amount_czk,
      additional: rule.additional === true,
      steps: exportSteps(rule.steps),
    })),
    fallback: exportSteps(configuration.fallback_steps ?? []),
  }
}

function exactKeys(value: unknown, keys: string[]): value is Record<string, unknown> {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) return false
  return Object.keys(value).length === keys.length && keys.every(key => Object.hasOwn(value, key))
}

function isName(value: unknown): value is string {
  return typeof value === 'string' && value.trim().length > 0 && [...value].length <= 120
}

function isStepList(value: unknown, allowOwner: boolean, min: number): value is TemplateStep[] {
  return Array.isArray(value) && value.length >= min && value.length <= 12 && value.every(step =>
    exactKeys(step, ['name', 'mode', 'approvers']) && isName(step.name) && (step.mode === 'any' || step.mode === 'all')
      && Array.isArray(step.approvers) && step.approvers.length > 0 && step.approvers.length <= 40
      && step.approvers.every(kind => kind === 'user' || kind === 'group' || (allowOwner && kind === 'dimension_owner')),
  )
}

function isRule(value: unknown, kinds: string[]): value is TemplateRule {
  if (!exactKeys(value, ['name', 'scope', 'requires_vendor', 'document_kind', 'min_amount_czk', 'additional', 'steps'])) return false
  const { name, scope, requires_vendor, document_kind, min_amount_czk, additional, steps } = value
  return isName(name) && (scope === 'invoice' || scope === 'dimension_value' || scope === 'dimension_type')
    && typeof requires_vendor === 'boolean' && typeof additional === 'boolean'
    && (document_kind === null || (typeof document_kind === 'string' && kinds.includes(document_kind)))
    && (min_amount_czk === null || (typeof min_amount_czk === 'number' && Number.isFinite(min_amount_czk) && min_amount_czk >= 0 && min_amount_czk <= 999999999999.99))
    && isStepList(steps, scope !== 'invoice', 1)
}

export function parseApprovalTemplate(raw: string, documentKinds: string[]): WorkflowTemplate | null {
  try {
    const value: unknown = JSON.parse(raw)
    if (!exactKeys(value, ['format', 'version', 'rules', 'fallback'])
      || value.format !== 'myucto-purchase-workflow' || value.version !== 1
      || !Array.isArray(value.rules) || value.rules.length > 80 || !value.rules.every(rule => isRule(rule, documentKinds))
      || !isStepList(value.fallback, false, 0)
      || (value.rules.length === 0 && value.fallback.length === 0)) return null
    return { format: value.format, version: value.version, rules: value.rules, fallback: value.fallback }
  } catch {
    return null
  }
}

function importSteps(steps: TemplateStep[]): ApprovalStep[] {
  return steps.map(step => ({
    name: step.name.trim(),
    mode: step.mode,
    approvers: step.approvers.map(kind => ({ kind })),
  }))
}

export function instantiateApprovalTemplate(template: WorkflowTemplate, newId: (used: ApprovalRule[]) => number) {
  const rules: ApprovalRule[] = []
  const requirements = new Map<number, { scope: Scope; requires_vendor: boolean }>()
  for (const source of template.rules) {
    const id = newId(rules)
    rules.push({
      id, name: source.name.trim(), steps: importSteps(source.steps), min_amount_czk: source.min_amount_czk,
      document_kind: source.document_kind, additional: source.additional, dimension_value_id: null, dimension_type_id: null, vendor_id: null,
    })
    requirements.set(id, { scope: source.scope, requires_vendor: source.requires_vendor })
  }
  return { rules, fallback: importSteps(template.fallback), requirements }
}
