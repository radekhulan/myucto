import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const get = vi.hoisted(() => vi.fn())
vi.mock('@/api/payrollDocumentAccess', () => ({
  payrollDocumentAccessApi: { get, requestCode: vi.fn(), verify: vi.fn(), downloadUrl: () => '/x' },
}))
vi.mock('vue-router', async importOriginal => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ params: { token: 'a'.repeat(64) } }),
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key }),
}))

import PayrollDocumentAccessPublic from '@/pages/PayrollDocumentAccessPublic.vue'

describe('PayrollDocumentAccessPublic', () => {
  beforeEach(() => get.mockReset())

  it('ukáže zaměstnanci mzdové období, ne první den měsíce', async () => {
    get.mockResolvedValue({
      verified: true, recipient_masked: 'z•••@example.invalid', code_ttl_seconds: 600, resend_cooldown_seconds: 60,
      document: { kind: 'payslip', period_start: '2027-01-01', created_at: '2027-02-15 10:20:00', size_bytes: 47000, suggested_filename: 'paska.pdf' },
    })
    const wrapper = mount(PayrollDocumentAccessPublic)
    await flushPromises()

    expect(wrapper.text()).toContain('leden 2027')
    expect(wrapper.text()).not.toMatch(/1\.\s1\.\s2027/)
  })
})
