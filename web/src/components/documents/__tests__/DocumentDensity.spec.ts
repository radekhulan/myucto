import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import type { TablePrefs } from '@/api/preferences'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import DocumentFieldHint from '../DocumentFieldHint.vue'

const preferences = ref<Record<string, TablePrefs>>({})
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: async () => undefined,
    getPagePrefs: (page: string) => computed(() => preferences.value[page] ?? {}),
    patchPagePrefs: (page: string, patch: TablePrefs) => {
      preferences.value = { ...preferences.value, [page]: { ...preferences.value[page], ...patch } }
    },
  }
})
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const Fixture = defineComponent({
  props: { view: { type: String, required: true } },
  setup(props) {
    const { control, density } = useDocumentDensity(props.view)
    const note = ref('')
    return () => h('section', { 'data-document-density': density.value }, [
      h(DensityToggle, { ctrl: control, documentAppearance: true, 'data-test': 'toggle' }),
      h('input', { value: note.value,
        onInput: (event: Event) => { note.value = (event.target as HTMLInputElement).value } }),
      h(DocumentFieldHint, { 'data-test': 'hint' }, () => 'Datum podle účetního případu'),
    ])
  },
})

describe('volitelná hustota dokladů', () => {
  it('uchová rozepsané hodnoty, nápovědu a nezávislé nastavení editoru, detailu i seznamu', async () => {
    preferences.value = { invoices: { density: 'compact' } }
    const editor = mount(Fixture, { props: { view: 'sales-editor' } })
    const button = editor.get('[data-test="toggle"] button')
    const mode = editor.get(`[id="${button.attributes('aria-describedby')}"]`)
    expect(button.attributes('aria-label')).toBe('common.change_document_appearance')
    expect(button.attributes('aria-pressed')).toBe('false')
    expect(mode.text()).toBe('common.document_appearance_classic')
    expect(editor.attributes('data-document-density')).toBe('comfortable')
    expect(editor.get('[data-test="hint"]').isVisible()).toBe(true)
    const input = editor.get('input')
    await input.setValue('Rozpracovaná položka')
    const inputNode = input.element
    await button.trigger('click')
    expect(editor.attributes('data-document-density')).toBe('compact')
    expect(button.attributes('aria-pressed')).toBe('true')
    expect(mode.text()).toBe('common.density_compact')
    expect(editor.get('input').element).toBe(inputNode)
    expect((inputNode as HTMLInputElement).value).toBe('Rozpracovaná položka')
    expect(editor.get('[data-test="hint"]').attributes('style')).toContain('display: none')
    await editor.get('[data-test="info-toggle"]').trigger('click')
    expect(editor.get('[data-test="hint"]').attributes('style') ?? '').not.toContain('display: none')
    expect(editor.get('[data-test="info-toggle"]').attributes('aria-controls')).toBe(editor.get('[data-test="hint"]').attributes('id'))
    const detail = mount(Fixture, { props: { view: 'sales-detail' } })
    expect(detail.attributes('data-document-density')).toBe('comfortable')
    expect(preferences.value.invoices?.density).toBe('compact')
    await button.trigger('click')
    expect(editor.attributes('data-document-density')).toBe('comfortable')
    expect(editor.get('[data-test="hint"]').isVisible()).toBe(true)
    editor.unmount()
    detail.unmount()
  })
})
