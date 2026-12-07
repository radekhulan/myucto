import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ start: vi.fn() }))

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/api/imports', () => ({
  IMPORT_JOB_MAX_FILES: 5000,
  startImportJob: m.start,
  fetchImportJob: vi.fn().mockResolvedValue({ id: 1, status: 'completed' }),
  fetchImportJobReport: vi.fn().mockResolvedValue({ summary: {}, results: [] }),
  cancelImportJob: vi.fn(),
}))

import { useFileImportJob } from '../useFileImportJob'

function setup() {
  let api!: ReturnType<typeof useFileImportJob>
  mount(defineComponent({ setup() { api = useFileImportJob('issued'); return () => h('div') } }))
  return api
}

describe('useFileImportJob: režim převzetí vydaných dokladů', () => {
  it('výchozí je přísný režim a posílá se se spuštěním importu', async () => {
    m.start.mockResolvedValue({ job_id: 1, status: 'queued', files: 1, kind: 'issued' })
    const job = setup()
    expect(job.issuedMode.value).toBe('strict')
    job.files.value = [new File(['<dataPack/>'], 'synthetic.xml')]
    await job.start(() => 'chyba')
    expect(m.start.mock.calls[0]![4]).toBe('strict')

    job.issuedMode.value = 'auto'
    await job.start(() => 'chyba')
    expect(m.start.mock.calls[1]![4]).toBe('auto')
  })
})
