import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { i18n } from '@/i18n'

afterEach(() => {
  document.body.innerHTML = ''
})

function mountBar(actions: ActionItem[]) {
  return mount(ActionBar, {
    props: { actions },
    global: { plugins: [i18n] },
  })
}

/*
 * Zašedlé tlačítko bez věty „proč" je slepá ulička: uživatel vidí akci, ale
 * nemá jak zjistit, co pro ni musí udělat. Tooltip sám nestačí — na dotykovém
 * displeji se nedá vyvolat a u `disabled` prvku ho přeskočí i čtečka.
 */
describe('ActionBar — důvod u zašedlé akce', () => {
  it('ukáže důvod tooltipem i viditelnou větou', () => {
    const wrapper = mountBar([{
      key: 'post',
      label: 'Zaúčtovat',
      tier: 'primary',
      disabled: true,
      disabledReason: 'Nejdřív schvalte revizi za toto období.',
      run: () => {},
    }])

    expect(wrapper.get('button').attributes('title'))
      .toBe('Nejdřív schvalte revizi za toto období.')
    expect(wrapper.get('[data-test="action-disabled-reason"]').text())
      .toBe('Nejdřív schvalte revizi za toto období.')
  })

  it('mlčí, dokud je akce použitelná', () => {
    const wrapper = mountBar([{
      key: 'post',
      label: 'Zaúčtovat',
      tier: 'primary',
      disabled: false,
      disabledReason: 'Nejdřív schvalte revizi za toto období.',
      run: () => {},
    }])

    expect(wrapper.get('button').attributes('title')).toBeUndefined()
    expect(wrapper.find('[data-test="action-disabled-reason"]').exists()).toBe(false)
  })

  it('nechá přednost výslovnému title a stejný důvod nepíše dvakrát', () => {
    const wrapper = mountBar([
      {
        key: 'a',
        label: 'A',
        tier: 'primary',
        disabled: true,
        title: 'Vlastní tooltip',
        disabledReason: 'Chybí revize.',
        run: () => {},
      },
      { key: 'b', label: 'B', disabled: true, disabledReason: 'Chybí revize.', run: () => {} },
    ])

    expect(wrapper.get('button').attributes('title')).toBe('Vlastní tooltip')
    expect(wrapper.findAll('[data-test="action-disabled-reason"]')).toHaveLength(1)
  })
})

describe('ActionBar — počet akcí v hlavičce', () => {
  const four: ActionItem[] = [
    { key: 'a', label: 'A', tier: 'primary', run: () => {} },
    { key: 'b', label: 'B', run: () => {} },
    { key: 'c', label: 'C', run: () => {} },
    { key: 'd', label: 'D', run: () => {} },
  ]
  const desktopOnly = (wrapper: ReturnType<typeof mountBar>) =>
    wrapper.findAll('button.sm\\:inline-flex').map(b => b.text())

  it('na desktopu ukáže nejvýš tři akce', () => {
    expect(desktopOnly(mountBar(four))).toEqual(['C'])
  })

  it('stránka si může povolit víc', () => {
    const wrapper = mount(ActionBar, { props: { actions: four, desktopInline: 4 }, global: { plugins: [i18n] } })
    expect(desktopOnly(wrapper)).toEqual(['C', 'D'])
  })

  it('limit tří akcí platí včetně hlavních, zbytek je v nabídce', () => {
    const wrapper = mount(ActionBar, {
      props: { desktopInline: 3, actions: [
        ...four.map(action => ({ ...action, tier: 'primary' as const })),
        { key: 'e', label: 'E', run: () => {} },
      ] },
      global: { plugins: [i18n] },
    })
    expect(wrapper.findAll('button').map(button => button.text())).toEqual(['A', 'B', 'C', ''])
  })

  it('při limitu dvou akcí přesune do nabídky i další primární akce', async () => {
    const openConversation = vi.fn()
    const wrapper = mount(ActionBar, {
      props: { desktopInline: 2, actions: [
        ...four.map(action => ({ ...action, tier: 'primary' as const })),
        { key: 'conversation', label: 'Konverzace', tier: 'overflow', run: openConversation },
      ] },
      attachTo: document.body,
      global: { plugins: [i18n] },
    })
    expect(wrapper.findAll('button').map(button => button.text())).toEqual(['A', 'B', ''])
    await wrapper.get('button[aria-expanded]').trigger('click')
    await nextTick()
    const menu = document.querySelector('[data-test="action-bar-menu"]')
    const items = Array.from(menu?.querySelectorAll('button') ?? [])
    expect(items.map(button => button.textContent?.trim())).toEqual(['C', 'D', 'Konverzace'])
    items[2]!.click()
    expect(openConversation).toHaveBeenCalledOnce()
    wrapper.unmount()
  })
})

/*
 * Prázdný stav a selhání načtení jsou dva různé stavy. Prázdno smí tvrdit
 * „nic tu není"; selhání o obsahu neví nic a smí jen nabídnout opakování.
 */
describe('EmptyState — varianta failed', () => {
  it('nabídne opakování a nevydává se za prázdnou agendu', async () => {
    const wrapper = mount(EmptyState, {
      props: { variant: 'failed' },
      global: { plugins: [i18n] },
    })

    expect(wrapper.get('[data-empty-state]').attributes('data-empty-state')).toBe('failed')
    const cta = wrapper.get('[data-test="empty-state-cta"]')
    expect(cta.text()).toBe(i18n.global.t('common.empty_state.retry'))
    expect(wrapper.text()).not.toContain(i18n.global.t('common.empty_state.title'))

    await cta.trigger('click')
    expect(wrapper.emitted('action')).toHaveLength(1)
  })

  it('u prázdné agendy žádné opakování nenabízí', () => {
    const wrapper = mount(EmptyState, {
      props: { variant: 'empty' },
      global: { plugins: [i18n] },
    })

    expect(wrapper.get('[data-empty-state]').attributes('data-empty-state')).toBe('empty')
    expect(wrapper.find('[data-test="empty-state-cta"]').exists()).toBe(false)
    expect(wrapper.text()).toContain(i18n.global.t('common.empty_state.title'))
  })
})

describe('ActionBar — skupina v nabídce', () => {
  it('akce jedné skupiny stojí v „…" pod jedním nadpisem a od ostatních je dělí čára', async () => {
    const wrapper = mount(ActionBar, {
      props: { actions: [
        { key: 'edit', label: 'Upravit', tier: 'secondary', run: () => {} },
        { key: 'schedule', label: 'Nastavit opakování', tier: 'overflow', group: 'Plány', run: () => {} },
        { key: 'split', label: 'Rozložit na splátky', tier: 'overflow', group: 'Plány', run: () => {} },
        { key: 'delete', label: 'Smazat', tier: 'overflow', variant: 'danger', run: () => {} },
      ] },
      global: { plugins: [i18n] },
      attachTo: document.body,
    })
    await wrapper.get('button[aria-expanded]').trigger('click')
    await nextTick()
    const menu = document.querySelector('[data-test="action-bar-menu"]')!
    const groups = menu.querySelectorAll('[data-test="action-bar-group"]')
    expect(Array.from(groups).map(group => group.textContent?.trim())).toEqual(['Plány'])
    // Akce skupiny jsou pro čtečku v jednom role=group pojmenovaném nadpisem.
    const group = menu.querySelector('[data-test="action-bar-group-items"]')!
    expect(group.getAttribute('role')).toBe('group')
    expect(group.getAttribute('aria-label')).toBe('Plány')
    expect(Array.from(group.querySelectorAll('button')).map(button => button.textContent?.trim())).toEqual(['Nastavit opakování', 'Rozložit na splátky'])
    // Jediná čára stojí mezi skupinou a Smazat, ne před skupinou.
    const rules = menu.querySelectorAll('[data-test="action-bar-group-rule"]')
    expect(rules).toHaveLength(1)
    expect(rules[0].previousElementSibling).toBe(group)
    expect(rules[0].nextElementSibling?.textContent).toContain('Smazat')
    wrapper.unmount()
  })

  it('zamčenou akci v nabídce nespustí ani klávesa', async () => {
    const run = vi.fn()
    const wrapper = mount(ActionBar, {
      props: { actions: [{ key: 'reverse', label: 'Stornovat', tier: 'overflow', disabled: true, disabledReason: 'Položka má úhrady.', run }] },
      global: { plugins: [i18n] },
      attachTo: document.body,
    })
    await wrapper.get('button[aria-expanded]').trigger('click')
    await nextTick()
    const item = Array.from(document.querySelectorAll('[data-test="action-bar-menu"] button')).find(button => button.textContent?.includes('Stornovat'))!
    expect(item.getAttribute('aria-disabled')).toBe('true')
    ;(item as HTMLButtonElement).click()
    expect(run).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('zamčená akce v Pokročilých nese aria-disabled', async () => {
    const wrapper = mount(ActionBar, {
      props: { actions: [
        { key: 'purge', label: 'Vymazat', tier: 'advanced', disabled: true, disabledReason: 'Nejdřív uzávěrka.', run: () => {} },
        { key: 'refresh', label: 'Obnovit', tier: 'advanced', run: () => {} },
      ] },
      global: { plugins: [i18n] },
      attachTo: document.body,
    })
    await wrapper.get('button[aria-expanded]').trigger('click')
    await nextTick()
    const toggle = document.querySelector('[data-test="action-bar-advanced-toggle"]')!
    ;(toggle as HTMLButtonElement).click()
    await nextTick()
    const item = Array.from(document.querySelectorAll('[data-test="action-bar-menu"] button')).find(button => button.textContent?.includes('Vymazat'))!
    expect(item.getAttribute('aria-disabled')).toBe('true')
    wrapper.unmount()
  })

  it('zamčená akce s cílem se vykreslí jako tlačítko, ne odkaz', async () => {
    const wrapper = mount(ActionBar, {
      props: { actions: [{ key: 'open', label: 'Otevřít', tier: 'overflow', disabled: true, disabledReason: 'Nejdřív uložte.', to: '/other-items/1' }] },
      global: { plugins: [i18n], stubs: { RouterLink: { template: '<a data-test="router-link"><slot /></a>' } } },
      attachTo: document.body,
    })
    await wrapper.get('button[aria-expanded]').trigger('click')
    await nextTick()
    const menu = document.querySelector('[data-test="action-bar-menu"]')!
    expect(menu.querySelector('[data-test="router-link"]')).toBeNull()
    expect(Array.from(menu.querySelectorAll('button')).some(button => button.textContent?.includes('Otevřít'))).toBe(true)
    wrapper.unmount()
  })
})

/*
 * Na nízkém displeji (15" notebook) přesahuje nabídka „…“ s rozbaleným „Pokročilé“
 * dolní hranu okna. Kdyby ji scroll zavřel, ke spodním položkám se nedá dostat.
 */
describe('ActionBar — nabídka „…“ při posouvání stránky', () => {
  it('zůstane otevřená i s Pokročilými a posouvá se s tlačítkem', async () => {
    const wrapper = mount(ActionBar, {
      props: { actions: [
        { key: 'copy', label: 'Kopírovat', tier: 'overflow', run: () => {} },
        { key: 'purge', label: 'Vymazat', tier: 'advanced', run: () => {} },
        { key: 'refresh', label: 'Obnovit', tier: 'advanced', run: () => {} },
      ] },
      global: { plugins: [i18n] },
      attachTo: document.body,
    })
    let triggerTop = window.innerHeight - 80
    const trigger = wrapper.get('button[aria-expanded]').element as HTMLElement
    trigger.getBoundingClientRect = () => ({
      top: triggerTop, bottom: triggerTop + 36, left: 464, right: 500, width: 36, height: 36, x: 464, y: triggerTop, toJSON: () => ({}),
    })
    const menu = () => document.querySelector<HTMLElement>('[data-test="action-bar-menu"]')

    await trigger.click()
    await nextTick()
    Object.defineProperty(menu(), 'offsetHeight', { value: 120 })
    const advancedToggle = Array.from(menu()!.querySelectorAll('button')).find(button => button.textContent?.includes(i18n.global.t('common.advanced')))!
    advancedToggle.click()
    await nextTick()
    await nextTick()
    const offset = parseFloat(menu()!.style.top) - triggerTop

    triggerTop = 200
    window.dispatchEvent(new Event('scroll'))
    await nextTick()

    expect(menu()).not.toBeNull()
    expect(menu()!.textContent).toContain('Vymazat')
    expect(parseFloat(menu()!.style.top)).toBe(triggerTop + offset)

    triggerTop = 50
    window.dispatchEvent(new Event('scroll'))
    await nextTick()
    expect(parseFloat(menu()!.style.top)).toBe(8)

    triggerTop = -37
    window.dispatchEvent(new Event('scroll'))
    await nextTick()
    expect(menu()).toBeNull()
    expect(trigger.getAttribute('aria-expanded')).toBe('false')
    wrapper.unmount()
  })
})

describe('ActionBar — sekundární akce ve skupině a destruktivní akce', () => {
  async function openMenu(actions: ActionItem[], desktopInline?: number) {
    const wrapper = mount(ActionBar, { props: { actions, desktopInline }, global: { plugins: [i18n] }, attachTo: document.body })
    await wrapper.get('button[aria-expanded]').trigger('click')
    await nextTick()
    const menu = document.querySelector('[data-test="action-bar-menu"]')!
    return { wrapper, menu }
  }

  it('sekundární akce se skupinou, která se nevešla do hlavičky, stojí v nabídce pod svou skupinou', async () => {
    const { wrapper, menu } = await openMenu([
      { key: 'pay', label: 'Uhradit', tier: 'primary', run: () => {} },
      { key: 'edit', label: 'Upravit', run: () => {} },
      { key: 'send', label: 'Odeslat', group: 'Komunikace', run: () => {} },
      { key: 'match', label: 'Spárovat', group: 'Platby', run: () => {} },
      { key: 'top', label: 'Bez skupiny', run: () => {} },
      { key: 'pdf', label: 'PDF', tier: 'overflow', group: 'Doklady', run: () => {} },
      { key: 'offset', label: 'Zápočet', tier: 'overflow', group: 'Platby', run: () => {} },
      { key: 'chat', label: 'Konverzace', tier: 'overflow', group: 'Komunikace', run: () => {} },
    ])
    // Skupiny drží pořadí prvního výskytu v poli, i když jejich akce leží v poli na přeskáčku.
    expect(Array.from(menu.querySelectorAll('[data-test="action-bar-group"]')).map(g => g.textContent?.trim()))
      .toEqual(['Komunikace', 'Platby', 'Doklady'])
    const groupItems = Array.from(menu.querySelectorAll('[data-test="action-bar-group-items"]'))
      .map(g => Array.from(g.querySelectorAll('button')).map(b => b.textContent?.trim()))
    expect(groupItems).toEqual([['Odeslat', 'Konverzace'], ['Spárovat', 'Zápočet'], ['PDF']])
    // Odeslat je na desktopu třetí akcí v hlavičce: v nabídce ho ukáže jen úzký displej.
    const send = Array.from(menu.querySelectorAll('button')).find(b => b.textContent?.includes('Odeslat'))!
    expect(send.className).toContain('sm:hidden')
    // Akce bez skupiny zůstává jako dosud nahoře nad skupinami.
    expect(menu.querySelector('button')?.textContent?.trim()).toBe('Bez skupiny')
    wrapper.unmount()
  })

  it('skupina jen z akcí, které jsou na desktopu inline, se tam skryje i s nadpisem', async () => {
    const { wrapper, menu } = await openMenu([
      { key: 'a', label: 'A', tier: 'primary', run: () => {} },
      { key: 'b', label: 'B', run: () => {} },
      { key: 'c', label: 'C', group: 'Komunikace', run: () => {} },
      { key: 'pdf', label: 'PDF', tier: 'overflow', group: 'Doklady', run: () => {} },
    ])
    const group = Array.from(menu.querySelectorAll('[data-test="action-bar-group-items"]'))
      .find(g => g.getAttribute('aria-label') === 'Komunikace')!
    expect(group.className).toContain('sm:hidden')
    expect(menu.querySelector('[data-test="action-bar-group-items"][aria-label="Doklady"]')?.className ?? '').not.toContain('sm:hidden')
    wrapper.unmount()
  })

  it('destruktivní akce stojí úplně dole pod Pokročilými a od nich je dělí čára', async () => {
    const remove = vi.fn()
    const { wrapper, menu } = await openMenu([
      { key: 'delete', label: 'Smazat', tier: 'destructive', variant: 'danger', run: remove },
      { key: 'pdf', label: 'PDF', tier: 'overflow', group: 'Doklady', run: () => {} },
      { key: 'admin', label: 'Přegenerovat', tier: 'advanced', run: () => {} },
    ])
    const texts = Array.from(menu.querySelectorAll('button')).map(b => b.textContent?.trim())
    expect(texts.at(-1)).toBe('Smazat')
    expect(texts.indexOf('Přegenerovat')).toBeGreaterThan(-1)
    expect(texts.indexOf('Přegenerovat')).toBeLessThan(texts.indexOf('Smazat'))
    const rule = menu.querySelector('[data-test="action-bar-destructive-rule"]')!
    expect(rule.nextElementSibling?.textContent).toContain('Smazat')
    const item = Array.from(menu.querySelectorAll('button')).find(b => b.textContent?.includes('Smazat'))!
    expect(item.className).toContain('text-danger-600')
    ;(item as HTMLButtonElement).click()
    expect(remove).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('jediná pokročilá akce stojí v nabídce rovnou, víc jich schová „Pokročilé“', async () => {
    const run = vi.fn()
    const single = await openMenu([
      { key: 'pdf', label: 'PDF', tier: 'overflow', run: () => {} },
      { key: 'refresh', label: 'Obnovit údaje', tier: 'advanced', run },
    ])
    expect(single.menu.querySelector('[data-test="action-bar-advanced-toggle"]')).toBeNull()
    const item = Array.from(single.menu.querySelectorAll('button')).find(b => b.textContent?.includes('Obnovit údaje'))!
    ;(item as HTMLButtonElement).click()
    expect(run).toHaveBeenCalledOnce()
    single.wrapper.unmount()

    const many = await openMenu([
      { key: 'pdf', label: 'PDF', tier: 'overflow', run: () => {} },
      { key: 'refresh', label: 'Obnovit údaje', tier: 'advanced', run: () => {} },
      { key: 'purge', label: 'Vymazat', tier: 'advanced', run: () => {} },
    ])
    expect(many.menu.querySelector('[data-test="action-bar-advanced-toggle"]')).not.toBeNull()
    expect(many.menu.textContent).not.toContain('Obnovit údaje')
    many.wrapper.unmount()
  })

  it('samotná destruktivní akce otevře „…“ i bez čáry nad sebou', async () => {
    const { wrapper, menu } = await openMenu([
      { key: 'delete', label: 'Smazat', tier: 'destructive', variant: 'danger', run: () => {} },
    ])
    expect(menu.querySelector('[data-test="action-bar-destructive-rule"]')).toBeNull()
    expect(menu.textContent).toContain('Smazat')
    wrapper.unmount()
  })
})
