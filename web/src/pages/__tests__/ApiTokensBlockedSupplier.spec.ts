import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

/**
 * Token firmy se skončeným předplatným MyEET nefunguje, ale v přehledu zůstává
 * s příznakem a jde zrušit i bez práva ke správě tokenů v jiné firmě.
 */
const m = vi.hoisted(() => ({
  list: vi.fn(),
  revoke: vi.fn(),
  tokens: [] as Array<Record<string, unknown>>,
}))

vi.mock('@/api/tokens', () => ({
  tokensApi: {
    list: m.list,
    overview: async () => ({ tokens: await m.list(), systemWriteAvailable: false, roles: [] }),
    create: vi.fn(),
    revoke: m.revoke,
    purge: vi.fn(),
    setEetExternal: vi.fn(),
    listIps: vi.fn(),
    addIp: vi.fn(),
    removeIp: vi.fn(),
  },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { id: 1, totp_enabled: false, is_superadmin: false, mfa_methods: [], passkey_count: 0 },
    setupStatus: null,
    payrollModuleDisabled: true,
    canWrite: () => false,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplierId: null, availableSuppliers: [] }),
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }),
}))
vi.mock('@/api/auth', () => ({ authApi: {} }))
vi.mock('@/security/webauthn', () => ({
  getCredential: vi.fn(),
  isWebAuthnAvailable: () => false,
  webAuthnErrorKey: () => null,
}))
vi.mock('@/security/oidc', () => ({
  takeSsoStepUpProof: () => null,
  ssoEnforcementPolicy: () => ({ provider: null, strong: false }),
}))
vi.mock('@/components/settings/WriteTokensLicenseNotice.vue', () => ({ default: { template: '<div />' } }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))

import ApiTokens from '../ApiTokens.vue'

const token = (id: number, blocked: boolean) => ({
  id, supplier_id: 7, supplier_name: 'Syntetická firma', supplier_company: null, name: `Token ${id}`,
  prefix: `mi_pat_${id}`, scope: 'read_write', allow_payroll_submission_docs: false,
  allow_issued_invoice_edit: false, allow_system_write: false, eet_external_by_default: false,
  last_used_at: null, last_used_ip: null, expires_at: null, revoked_at: null,
  created_at: '2026-11-12 10:00:00', is_revoked: false, is_expired: false, ip_rule_count: 0,
  supplier_blocked: blocked,
})

beforeEach(() => {
  vi.clearAllMocks()
  m.list.mockImplementation(async () => m.tokens)
})

describe('ApiTokens - firma se skončeným předplatným', () => {
  it('ukáže příznak zablokované firmy a dovolí token zrušit', async () => {
    m.tokens = [token(1, true), token(2, false)]
    const wrapper = mount(ApiTokens, {
      global: { stubs: { SsoStepUpOption: true, EmptyState: true, DateInput: true } },
    })
    await flushPromises()
    const statuses = wrapper.findAll('[data-token-status]').map((s) => s.text())
    expect(statuses).toEqual(['api_tokens.status_supplier_blocked', 'api_tokens.status_active'])
    expect(wrapper.findAll('[data-token-revoke]')).toHaveLength(1)
    wrapper.unmount()
  })
})
