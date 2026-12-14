import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import J6ReceiptPicker from '../J6ReceiptPicker.vue'

const mocks = vi.hoisted(() => ({ receiptCandidates: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values?: Record<string, unknown>) => values ? `${key}:${JSON.stringify(values)}` : key, locale: ref('cs') }) }))

function candidate(line: number, extra: Record<string, unknown> = {}) {
  return { id: `line:${line}`, line_id: line, date: '2026-03-01', entry_id: 900 + line, document_no: `PD-${line}`, description: 'Synthetic gift',
    partner: null, account_id: 91, account_code: '911100', account_name: 'Fond darů', amount_cents: 50000, period_id: 6, fiscal_year: 2026,
    confirmed: true, decided_in_draft: false, needs_treatment_evidence: false, receipt_title: 'gift', receipt_claim_exemption: false,
    from_profit: false, remaining_cents: 40000, ...extra }
}
function render(props: Record<string, unknown> = {}) {
  return mount(J6ReceiptPicker, { props: { supplierId: 22, periodId: 7, draftId: 11, draftRevision: 1, sourceId: 'line:5', title: 'gift', modelValue: '', label: 'Řádek', ...props } })
}
/** SearchableSelect je generická komponenta: props('x') má v testu typ never, čte se proto přes objekt props(). */
function selectProps(component: { props: () => unknown }): Record<string, unknown> {
  return component.props() as Record<string, unknown>
}
type Option = { value: string; label: string; secondary?: string; keywords?: string }
/** Výběr řádku přijetí je sdílený SearchableSelect: nabídka jsou jeho options. */
function select(wrapper: ReturnType<typeof render>) {
  return wrapper.getComponent(SearchableSelect)
}
function options(wrapper: ReturnType<typeof render>): Option[] {
  return selectProps(select(wrapper))['options'] as Option[]
}

beforeEach(() => { vi.resetAllMocks() })

describe('J6ReceiptPicker', () => {
  it('offers the server candidates by document, date, account and remaining amount and emits the line id', async () => {
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledWith(22, 7, 11, 'line:5', 'gift', {}, null, null)
    expect(select(wrapper).attributes('data-test')).toBe('receipt-line')
    const [first] = options(wrapper)
    expect(first!.value).toBe('40')
    // Doklad a popis v hlavním řádku, datum, účet a zbývající částka ve druhém; hledat jde i podle účtu.
    expect(first!.label).toBe('PD-40 · Synthetic gift')
    expect(first!.secondary).toContain('911100 Fond darů')
    expect(first!.secondary).toContain('nonprofitTaxJ6.receiptPicker.remaining')
    expect(first!.keywords).toContain('911100')
    expect([first!.label, first!.secondary].join(' ')).not.toMatch(/line:|#40/)
    // Výběr ze seznamu (SearchableSelect) pošle číslo řádku, zrušení výběru prázdný odkaz.
    await wrapper.get('[data-test="receipt-line"] input').trigger('focus')
    await wrapper.get('[role=option]').trigger('click')
    expect(wrapper.emitted('update:modelValue')).toEqual([['40']])
    select(wrapper).vm.$emit('update:modelValue', null)
    expect(wrapper.emitted('update:modelValue')).toEqual([['40'], ['']])
  })

  it('asks without a title for another release title and reloads when the title becomes a gift', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [], after: null })
    const wrapper = render({ title: 'other_taxable' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'other_taxable', {}, null, null)
    expect(wrapper.find('[data-test="receipt-line-empty"]').exists()).toBe(true)
    await wrapper.setProps({ title: 'gif' })
    await wrapper.setProps({ title: 'gift', facts: { claim_exemption: false } })
    await flushPromises()
    // Psaní titulu a faktů nenačítá nabídku po každém znaku.
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(1)
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: false }, null, null)
  })

  it('keeps reading past empty pages and loads more on request', async () => {
    mocks.receiptCandidates
      .mockResolvedValueOnce({ rows: [], after: 'c1' })
      .mockResolvedValueOnce({ rows: [candidate(40)], after: 'c2' })
      .mockResolvedValueOnce({ rows: [candidate(41)], after: null })
    const wrapper = render()
    await flushPromises()
    expect(options(wrapper).map(option => option.value)).toEqual(['40'])
    // Další stránka ze serveru: nabídka přizná, že není úplná, a dočíst ji jde tlačítkem.
    expect(selectProps(select(wrapper))['truncated']).toBe(true)
    await wrapper.get('[data-test="receipt-line-more"]').trigger('click')
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', {}, 'c2', null)
    expect(options(wrapper).map(option => option.value)).toEqual(['40', '41'])
    expect(selectProps(select(wrapper))['truncated']).toBe(false)
    expect(wrapper.find('[data-test="receipt-line-more"]').exists()).toBe(false)
  })

  it('reads further pages to find a stored line and flags a stored line the rules no longer offer', async () => {
    mocks.receiptCandidates
      .mockResolvedValueOnce({ rows: [candidate(40)], after: 'c1' })
      .mockResolvedValueOnce({ rows: [candidate(41)], after: null })
    const wrapper = render({ modelValue: '99' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(options(wrapper).at(-1)).toEqual({ value: '99', label: 'nonprofitTaxJ6.receiptPicker.unlisted' })
    expect(selectProps(select(wrapper))['modelValue']).toBe('99')
    expect((wrapper.get('[data-test="receipt-line"] input').element as HTMLInputElement).value).toBe('nonprofitTaxJ6.receiptPicker.unlisted')
    expect(wrapper.find('[data-test="receipt-line-unlisted-hint"]').exists()).toBe(true)
  })

  it('reloads from the start when the draft revision changes (the cursor is bound to it)', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40)], after: 'c1' })
    const wrapper = render()
    await flushPromises()
    await wrapper.setProps({ draftRevision: 2 })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', {}, null, null)
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
  })

  it('marks an unconfirmed gift receipt and a profit allocation, and locks a module fund receipt', async () => {
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40, { confirmed: false, needs_treatment_evidence: true })], after: null })
    const gift = render({ modelValue: '40' })
    await flushPromises()
    expect(gift.find('[data-test="receipt-line-unconfirmed"]').exists()).toBe(true)
    expect(gift.find('[data-test="receipt-line-draft"]').exists()).toBe(false)
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40, { from_profit: true })], after: null })
    const other = render({ modelValue: '40', title: 'other_taxable', locked: true })
    await flushPromises()
    expect(other.find('[data-test="receipt-line-unconfirmed"]').exists()).toBe(false)
    expect(other.find('[data-test="receipt-line-profit"]').exists()).toBe(true)
    expect((other.get('[data-test="receipt-line"] input').element as HTMLInputElement).disabled).toBe(true)
    // Přijetí rozhodnuté darem v tomto konceptu není potvrzené, ale doložení nepotřebuje (o hlášce rozhoduje server).
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40, { confirmed: false, decided_in_draft: true })], after: null })
    const draftDecided = render({ modelValue: '40' })
    await flushPromises()
    expect(draftDecided.find('[data-test="receipt-line-unconfirmed"]').exists()).toBe(false)
    expect(draftDecided.find('[data-test="receipt-line-draft"]').exists()).toBe(true)
  })
  it('explains a failed offer at the field, keeps the stored line pending without looping and retries the failed page', async () => {
    mocks.receiptCandidates
      .mockResolvedValueOnce({ rows: [candidate(40)], after: 'c1' })
      .mockRejectedValueOnce(new Error('network'))
      .mockResolvedValueOnce({ rows: [candidate(99)], after: null })
    const wrapper = render({ modelValue: '99' })
    await flushPromises()
    expect(wrapper.emitted('failed')).toHaveLength(1)
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="receipt-line-failed"]').text()).toContain('nonprofitTaxJ6.receiptPicker.failed')
    expect(wrapper.emitted('update:listing')!.at(-1)).toEqual(['pending'])
    await wrapper.get('[data-test="receipt-line-retry"]').trigger('click')
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', {}, 'c1', null)
    expect(wrapper.find('[data-test="receipt-line-failed"]').exists()).toBe(false)
    expect(wrapper.emitted('update:listing')!.at(-1)).toEqual(['listed'])
  })

  it('empties the offer on a stale draft source, reports it as stale and offers the draft restore instead of a retry', async () => {
    const stale = { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_source_stale', message: 'Synthetic stale' } } } }
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: 'c1' }).mockRejectedValueOnce(stale)
    const wrapper = render({ modelValue: '41', canRestore: true })
    await flushPromises()
    // Uložený řádek je až na další stránce: její dočtení server odmítne nad zastaralými podklady.
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(options(wrapper)).toEqual([])
    expect(wrapper.emitted('update:listing')!.at(-1)).toEqual(['stale'])
    expect(wrapper.emitted('failed')).toEqual([[stale]])
    expect(wrapper.get('[data-test="receipt-line-stale"]').text()).toContain('nonprofitTaxJ6.receiptPicker.sourceStale')
    expect(wrapper.find('[data-test="receipt-line-failed"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="receipt-line-more"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="receipt-line-empty"]').exists()).toBe(false)
    await wrapper.get('[data-test="receipt-line-restore"]').trigger('click')
    expect(wrapper.emitted('restore')).toHaveLength(1)
    // Žádné další dočítání ze zastaralé nabídky.
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    // Obnovený koncept (nová revize) nabídku načte znovu.
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(41)], after: null })
    await wrapper.setProps({ draftRevision: 2 })
    await flushPromises()
    expect(options(wrapper).map(option => option.value)).toEqual(['41'])
    expect(wrapper.emitted('update:listing')!.at(-1)).toEqual(['listed'])
    expect(wrapper.find('[data-test="receipt-line-stale"]').exists()).toBe(false)
  })

  it('passes the source check of the row to the reload with other answers and drops it with a new revision', async () => {
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: null, source_check: 'chk-1' })
      .mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', {}, null, null)
    await wrapper.setProps({ facts: { claim_exemption: false } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    // Ověření podkladů na odpovědích nezávisí: server ho nepočítá znovu, dokud token platí.
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: false }, null, 'chk-1')
    await wrapper.setProps({ draftRevision: 2 })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: false }, null, null)
  })

  it('starts from the source check the editor kept and drops it when the editor does', async () => {
    mocks.receiptCandidates.mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = render({ sourceCheck: { token: 'chk-kept', tokenAt: Date.now(), pending: null, refused: null } })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', {}, null, 'chk-kept')
    await wrapper.setProps({ sourceCheck: { token: null, tokenAt: 0, pending: null, refused: null } })
    await wrapper.setProps({ facts: { claim_exemption: true } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: true }, null, null)
  })

  it('waits for the source check of a first offer still loading instead of checking the sources again', async () => {
    let answer: (value: unknown) => void = () => undefined
    mocks.receiptCandidates.mockReturnValueOnce(new Promise(resolve => { answer = resolve }))
      .mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    await wrapper.setProps({ facts: { claim_exemption: false } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    // Druhé načtení čeká na ověření prvního, nevyšle další požadavek bez tokenu.
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(1)
    answer({ rows: [candidate(40)], after: null, source_check: 'chk-1' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: false }, null, 'chk-1')
    expect(options(wrapper).map(option => option.value)).toEqual(['40'])
  })

  it('treats a source check older than the server window as none and lets parallel reloads wait for the new check', async () => {
    const now = vi.spyOn(Date, 'now').mockReturnValue(1_000_000)
    let answer: (value: unknown) => void = () => undefined
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: null, source_check: 'chk-1' })
      .mockReturnValueOnce(new Promise(resolve => { answer = resolve }))
      .mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    now.mockReturnValue(1_000_000 + 121_000)
    await wrapper.setProps({ facts: { claim_exemption: false } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await wrapper.setProps({ facts: { claim_exemption: true } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    // Propadlý token se neposílá a druhé načtení čeká na nové ověření.
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: false }, null, null)
    answer({ rows: [candidate(40)], after: null, source_check: 'chk-2' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: true }, null, 'chk-2')
    now.mockRestore()
  })

  it('counts the window of a carried-over source check from the check itself, not from the last response', async () => {
    const now = vi.spyOn(Date, 'now').mockReturnValue(1_000_000)
    // Odpověď s převzatým ověřením starým 100 s.
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: null, source_check: 'chk-1', source_check_age: 100 })
      .mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    now.mockReturnValue(1_000_000 + 15_000)
    await wrapper.setProps({ facts: { claim_exemption: false } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    // 115 s od ověření: token už ověření nenese, načtení ověřuje znovu.
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: false }, null, null)
    now.mockRestore()
  })

  it('reads the next page by its cursor alone, without the source check token', async () => {
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [], after: 'c1', source_check: 'chk-1' })
      .mockResolvedValue({ rows: [candidate(40)], after: null, source_check: 'chk-2' })
    render()
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', {}, 'c1', null)
  })

  it('lets only one waiting reload check the sources again after the first check failed', async () => {
    let fail: (error: unknown) => void = () => undefined
    let answer: (value: unknown) => void = () => undefined
    mocks.receiptCandidates.mockReturnValueOnce(new Promise((_, reject) => { fail = reject }))
      .mockReturnValueOnce(new Promise(resolve => { answer = resolve }))
      .mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    await wrapper.setProps({ facts: { claim_exemption: false } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await wrapper.setProps({ facts: { claim_exemption: true } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(1)
    fail({ response: { status: 500, data: { error: { code: 'internal', message: 'Synthetic failure' } } } })
    await flushPromises()
    // Pokračuje jediné čekající načtení (s aktuálními fakty), druhé čeká na jeho ověření.
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: true }, null, null)
    answer({ rows: [candidate(40)], after: null, source_check: 'chk-2' })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(3)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: true }, null, 'chk-2')
  })

  it('keeps the refusal for a draft restore until a new revision instead of checking the sources again', async () => {
    const stale = { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_source_stale', message: 'Synthetic stale' } } } }
    mocks.receiptCandidates.mockResolvedValueOnce({ rows: [candidate(40)], after: null, source_check: 'chk-1' })
      .mockRejectedValueOnce(stale).mockResolvedValue({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    await wrapper.setProps({ facts: { claim_exemption: false } })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', { claim_exemption: false }, null, 'chk-1')
    expect(wrapper.find('[data-test="receipt-line-stale"]').exists()).toBe(true)
    await wrapper.setProps({ title: 'other_taxable' })
    await new Promise(resolve => setTimeout(resolve, 450))
    await flushPromises()
    // Jiný titul: odmítnutí platí dál, žádný další požadavek (otisk podkladů) a výstraha s obnovou zůstává.
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-test="receipt-line-stale"]').exists()).toBe(true)
    // Obnova konceptu (nová revize) načte nabídku znovu bez tokenu.
    await wrapper.setProps({ draftRevision: 2 })
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(3)
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'other_taxable', { claim_exemption: false }, null, null)
    expect(wrapper.find('[data-test="receipt-line-stale"]').exists()).toBe(false)
  })

  it('lets a reload waiting for a check refused for a draft restore take the refusal without another request', async () => {
    const stale = { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_source_stale', message: 'Synthetic stale' } } } }
    let refuse: (error: unknown) => void = () => undefined
    mocks.receiptCandidates.mockReturnValueOnce(new Promise((_, reject) => { refuse = reject }))
    const wrapper = render()
    await flushPromises()
    await wrapper.setProps({ facts: { claim_exemption: false } })
    await new Promise(resolve => setTimeout(resolve, 450))
    refuse(stale)
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="receipt-line-stale"]').exists()).toBe(true)
  })

  it('offers the draft restore instead of a retry when the draft was captured under earlier rules', async () => {
    const rules = { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_rules_changed', message: 'Synthetic rules' } } } }
    mocks.receiptCandidates.mockRejectedValueOnce(rules)
    const wrapper = render({ modelValue: '41', canRestore: true })
    await flushPromises()
    expect(wrapper.emitted('update:listing')!.at(-1)).toEqual(['stale'])
    expect(wrapper.get('[data-test="receipt-line-stale"]').text()).toContain('nonprofitTaxJ6.receiptPicker.rulesChanged')
    expect(wrapper.find('[data-test="receipt-line-retry"]').exists()).toBe(false)
    await wrapper.get('[data-test="receipt-line-restore"]').trigger('click')
    expect(wrapper.emitted('restore')).toHaveLength(1)
  })

  it('retries the first page of a failed offer from the start', async () => {
    mocks.receiptCandidates.mockRejectedValueOnce(new Error('network')).mockResolvedValueOnce({ rows: [candidate(40)], after: null })
    const wrapper = render()
    await flushPromises()
    expect(wrapper.find('[data-test="receipt-line-failed"]').exists()).toBe(true)
    await wrapper.get('[data-test="receipt-line-retry"]').trigger('click')
    await flushPromises()
    expect(mocks.receiptCandidates).toHaveBeenLastCalledWith(22, 7, 11, 'line:5', 'gift', {}, null, null)
    expect(options(wrapper).map(option => option.value)).toEqual(['40'])
    expect(wrapper.find('[data-test="receipt-line-failed"]').exists()).toBe(false)
  })
})
