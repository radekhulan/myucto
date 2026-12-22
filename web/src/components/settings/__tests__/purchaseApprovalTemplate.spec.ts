import { describe, expect, it } from 'vitest'
import type { PurchaseApprovalWorkflowInput } from '@/api/purchaseApprovalWorkflow'
import { exportApprovalTemplate, instantiateApprovalTemplate, parseApprovalTemplate } from '../purchaseApprovalTemplate'

const configuration: PurchaseApprovalWorkflowInput = {
  revision: 12, enabled: true, managed: true,
  rules: [{
    id: 8, name: 'Středisko', dimension_value_id: 14, document_kind: 'invoice',
    vendor_id: 62, min_amount_czk: 12500, additional: false,
    steps: [{ name: 'Ověřit', mode: 'all', approvers: [{ kind: 'user', id: 88 }, { kind: 'dimension_owner' }] }],
  }],
  groups: [{ id: 5, name: 'Interní členové', user_ids: [88] }],
  delegations: [{ user_id: 88, delegate_user_id: 124, from: '2026-01-01', to: '2026-01-02' }],
  fallback_steps: [{ name: 'Výchozí', mode: 'any', approvers: [{ kind: 'group', id: 5 }] }],
}

describe('Přenos šablony řízeného oběhu', () => {
  it('přepíše identifikátory a vyžádá nové místní vazby', () => {
    const exported = exportApprovalTemplate(configuration)
    const serialized = JSON.stringify(exported)
    expect(serialized).not.toContain('"id"')
    expect(serialized).not.toMatch(/vendor_id|dimension_value_id|delegations|user_ids|88|124/)
    const parsed = parseApprovalTemplate(serialized, ['invoice'])
    expect(parsed).not.toBeNull()
    if (!parsed) throw new Error('Šablona musí projít vlastním importerem.')
    const imported = instantiateApprovalTemplate(parsed, () => 190)
    expect(imported.rules[0]).toMatchObject({
      id: 190, dimension_value_id: null, vendor_id: null, min_amount_czk: 12500, document_kind: 'invoice',
      steps: [{ name: 'Ověřit', mode: 'all', approvers: [{ kind: 'user' }, { kind: 'dimension_owner' }] }],
    })
    expect(imported.requirements.get(190)).toEqual({ scope: 'dimension_value', requires_vendor: true })
    expect(imported.fallback[0]?.approvers).toEqual([{ kind: 'group' }])
  })

  it('odmítne neznámou verzi, místní ID a neplatné druhy dokladů', () => {
    const exported = exportApprovalTemplate(configuration)
    expect(parseApprovalTemplate(JSON.stringify({ ...exported, version: 2 }), ['invoice'])).toBeNull()
    expect(parseApprovalTemplate(JSON.stringify({ ...exported, rules: [{ ...exported.rules[0], vendor_id: 62 }] }), ['invoice'])).toBeNull()
    expect(parseApprovalTemplate(JSON.stringify(exported), ['receipt'])).toBeNull()
  })
})
