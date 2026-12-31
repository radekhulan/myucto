import { beforeEach, describe, expect, it } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { effectScope, nextTick } from 'vue'
import { useRememberedSubmissionEnvironment } from '@/composables/useSubmissionEnvironment'
import { useAuthStore } from '@/stores/auth'

const KEY = 'myinvoice.payroll.submissionEnvironment'

function open(requested?: string) {
  return effectScope().run(() => useRememberedSubmissionEnvironment(requested))!
}

describe('useRememberedSubmissionEnvironment', () => {
  beforeEach(() => {
    sessionStorage.clear()
    setActivePinia(createPinia())
    useAuthStore().submissionTestEnvironmentAllowed = true
  })

  it('test zvolený na jedné obrazovce platí i na další', async () => {
    const submissions = open()
    expect(submissions.environment.value).toBe('production')
    submissions.environment.value = 'test'
    await nextTick()
    expect(open().environment.value).toBe('test')
  })

  it('prostředí z odkazu má přednost před uloženou volbou', () => {
    sessionStorage.setItem(KEY, 'test')
    expect(open('production').environment.value).toBe('production')
    expect(open('nesmysl').environment.value).toBe('test')
  })

  it('mimo vývojovou instalaci platí vždy produkce', () => {
    sessionStorage.setItem(KEY, 'test')
    useAuthStore().submissionTestEnvironmentAllowed = false
    expect(open('test').environment.value).toBe('production')
    expect(sessionStorage.getItem(KEY)).toBeNull()
  })
})
