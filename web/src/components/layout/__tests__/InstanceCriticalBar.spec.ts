import { describe, it, expect, beforeEach, vi } from 'vitest'
import { reactive, nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { cs } from '../../../../tests/locales'
import { readStorageQuotaHeaders } from '@/api/storageQuota'
import { startPreview, stopPreview } from '@/api/instancePreview'

/**
 * Červená linka nad aplikací (H-31) — tvrzení nad KOMPONENTOU, ne nad snímkem.
 *
 * Hlídá se to, co se dá pokazit v provozu:
 *  - self-hosted instalace ji nesmí dostat (hlavní riziko),
 *  - vyčerpaná kvóta ji zobrazí, varování na 90 % ne,
 *  - neúspěšný dotaz ji nesmí schovat,
 *  - degradovaná licence ji zobrazí,
 *  - nemá zavírací prvek — nejde ji odklikat.
 *
 * `t()` sahá do SKUTEČNÝCH českých textů, takže test zároveň hlídá, že klíče
 * existují; chybějící klíč se propíše do porovnání jako holý klíč.
 */

const auth = reactive({
  isManagedInstallation: true,
  license: null as { state: string; subscription_state?: string; trial_ends_at?: number; max_companies?: number | null; companies_active?: number; users_active?: number; users_licensed?: number
    write_token_seats?: number; write_tokens_read_only_from?: number | null; overage_deadline?: number | null } | null,
  isDemo: false,
})

vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/api/license', () => ({ licenseApi: { dunning: async () => null } }))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: { value: 'cs' },
    t: (key: string) => {
      const value = key.split('.').reduce<unknown>(
        (node, part) => (node && typeof node === 'object' ? (node as Record<string, unknown>)[part] : undefined),
        cs,
      )
      return typeof value === 'string' ? value : key
    },
  }),
}))

// Dynamický import až tady: mock výše se odkazuje na `auth`, které musí být
// inicializované dřív, než se komponenta (a s ní store) natáhne.
const InstanceCriticalBar = (await import('../InstanceCriticalBar.vue')).default
const LicenseBanner = (await import('../LicenseBanner.vue')).default

function mountLicense(canManage = true) {
  return mount(LicenseBanner, {
    props: { canManage },
    global: { stubs: { WorkspaceNavLink: {
      props: ['to', 'external'],
      template: '<a :href="to" :data-external="external"><slot /></a>',
    } } },
  })
}

async function mountBar() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/hosting', component: { template: '<div />' } },
      { path: '/activation/purchase', component: { template: '<div />' } },
    ],
  })
  await router.push('/')
  await router.isReady()

  const wrapper = mount(InstanceCriticalBar, { global: { plugins: [router] } })
  await nextTick()
  return wrapper
}

const BAR = '[data-instance-critical-bar]'

beforeEach(() => {
  readStorageQuotaHeaders({})
  auth.isManagedInstallation = true
  auth.isDemo = false
  auth.license = null
  stopPreview()
})

describe('Licenční upozornění', () => {
  it.each(['trial_expired', 'degraded'])('vlastní instalace %s ukáže jediný odkaz a informaci o fakturaci zdarma', async state => {
    auth.isManagedInstallation = false
    auth.license = { state }
    const wrapper = mountLicense()
    expect((await mountBar()).find(BAR).exists()).toBe(false)
    expect(wrapper.get('[data-license-free] strong').text()).toBe(cs.license.banner_free)
    expect(wrapper.findAll('a')).toHaveLength(1)
    expect(wrapper.get('a').attributes('href')).toBe('/activation/purchase')
    expect(wrapper.get('a').text()).toBe(state === 'trial_expired' ? cs.license.banner_modules : cs.license.banner_renew)
    expect(wrapper.find('button').exists()).toBe(false)
    const external = mountLicense(false).get('a')
    expect(external.attributes('data-external')).toBe('true')
    expect(external.attributes('href')).toBe('https://myucto.cz/objednavka')
  })

  it.each(['trial_expired', 'degraded'])('hosting %s zobrazí jen horní výzvu k úhradě', async state => {
    auth.license = { state }
    expect((await mountBar()).findAll('[data-instance-critical-reason="unpaid"]')).toHaveLength(1)
    expect(mountLicense().text()).toBe('')
  })

  it('při neúspěšné platbě rozliší dosud přístupné moduly i bez detailu platby', async () => {
    auth.license = { state: 'active', subscription_state: 'past_due' }
    const wrapper = await mountBar()
    expect(wrapper.text()).toContain(cs.instance_alert.unpaid_desc_open)
    expect(wrapper.text()).not.toContain(cs.instance_alert.unpaid_desc)
    expect(mountLicense().text()).toBe('')
  })

  it('při vypršení předplatného zachová termín uchování dat a přímou platbu', async () => {
    startPreview('expired')
    const wrapper = await mountBar()
    expect(wrapper.text()).toContain(cs.instance_alert.expired_title)
    expect(wrapper.text()).not.toContain(cs.hosting.phase.happened_expired)
    expect(wrapper.text()).toContain(cs.hosting.phase.next_data_end)
    expect(wrapper.find('[data-instance-critical-pay]').exists()).toBe(true)
  })

  it('překročení jen API tokeny oznámí termín a nehrozí pozastavením licence', async () => {
    auth.isManagedInstallation = false
    const now = Math.floor(Date.now() / 1000)
    const license = {
      state: 'overage', overage_deadline: now + 14 * 86400, max_companies: null, companies_active: 1,
      users_active: 6, users_licensed: 5, write_token_seats: 2, write_tokens_read_only_from: now + 10 * 86400,
    }
    auth.license = license
    const wrapper = mountLicense()
    expect(wrapper.text()).toContain(cs.license.write_tokens_grace_title)
    expect(wrapper.text()).not.toContain(cs.license.banner_overage)
    expect(wrapper.get('[data-write-tokens-buy]').attributes('href')).toBe('/activation/purchase#upgrade')
    expect(wrapper.get('[data-write-tokens-users]').attributes('href')).toBe('/admin/users?tab=licence')
    expect(mountLicense(false).find('[data-write-tokens-notice]').exists()).toBe(false)

    auth.license = { ...license, state: 'active', write_tokens_read_only_from: now - 60 }
    await nextTick()
    expect(wrapper.text()).toContain(cs.license.write_tokens_paused_title)

    auth.license = { ...license, users_active: 8 }
    await nextTick()
    expect(wrapper.text()).toContain(cs.license.write_tokens_grace_title)
    expect(wrapper.text()).toContain(cs.license.banner_overage)
  })

  it('zachová odpočet, posledních pět dní, překročení limitu a skrytí po aktivaci', async () => {
    auth.isManagedInstallation = false
    const now = Math.floor(Date.now() / 1000)
    auth.license = { state: 'trial', trial_ends_at: now + 6 * 86400 }
    const wrapper = mountLicense()
    expect(wrapper.get('div').classes()).toContain('bg-primary-50')
    auth.license.trial_ends_at = now + 5 * 86400
    await nextTick()
    expect(wrapper.get('div').classes()).toContain('bg-warning-50')
    auth.license = { state: 'overage', max_companies: null }
    await nextTick()
    expect(wrapper.text()).toContain(cs.license.banner_overage_nodeadline)
    auth.license = { state: 'active' }
    await nextTick()
    expect(wrapper.text()).toBe('')
    auth.isDemo = true
    auth.license = { state: 'trial_expired' }
    await nextTick()
    expect(wrapper.text()).toBe('')
  })
})

describe('InstanceCriticalBar', () => {
  /**
   * ⚠️ PROČ BY TENHLE TEST BEZ OPRAVY PADAL: linka navázaná jen na stav kvóty
   * a licence se objeví i na self-hosted instalaci — a to je nejhorší možná
   * regrese. Kvótu tam nikdo nenastavil a degradovaná licence tam znamená
   * legitimní provoz MIT jádra, ne dluh.
   */
  it('self-hosted instalace linku nedostane, ani když by oba důvody platily', async () => {
    auth.isManagedInstallation = false
    auth.license = { state: 'degraded' }
    readStorageQuotaHeaders({ 'x-storage-quota-state': 'exhausted' })

    const wrapper = await mountBar()

    expect(wrapper.find(BAR).exists()).toBe(false)
  })

  it('vyčerpaná kvóta linku zobrazí a řekne, co se děje i co s tím', async () => {
    readStorageQuotaHeaders({ 'x-storage-quota-state': 'exhausted' })

    const wrapper = await mountBar()

    expect(wrapper.find(BAR).exists()).toBe(true)
    expect(wrapper.find('[data-instance-critical-reason="storage_exhausted"]').exists()).toBe(true)
    const text = wrapper.text()
    expect(text).toContain(cs.instance_alert.storage_exhausted_title)
    expect(text).toContain(cs.instance_alert.storage_exhausted_desc)
    // Proklik na stránku s vysvětlením a cestou k nápravě.
    expect(wrapper.find('a[href="/hosting"]').exists()).toBe(true)
  })

  /** Varování na 90 % zůstává žlutým, neblokujícím pruhem — červená linka ne. */
  it('varování na 90 % linku nezobrazí', async () => {
    readStorageQuotaHeaders({ 'x-storage-quota-state': 'warning', 'x-storage-quota-percent': '90.0' })

    const wrapper = await mountBar()

    expect(wrapper.find(BAR).exists()).toBe(false)
  })

  /**
   * ⚠️ PROČ BY TENHLE TEST BEZ OPRAVY PADAL: stav kvóty se čte z hlaviček
   * odpovědí a původní implementace ho mazala při každé odpovědi bez hlaviček.
   * Jeden 401 nebo 500 by tak zhasl jedinou zprávu o tom, že se nic neukládá.
   */
  it('selhání dotazu linku neschová', async () => {
    readStorageQuotaHeaders({ 'x-storage-quota-state': 'exhausted' })
    const wrapper = await mountBar()
    expect(wrapper.find(BAR).exists()).toBe(true)

    // Chybová odpověď bez hlaviček (401 / 500 / chyba s odpovědí).
    readStorageQuotaHeaders({}, { trusted: false })
    await nextTick()

    expect(wrapper.find(BAR).exists()).toBe(true)
  })

  it('degradovaná licence linku zobrazí a vede na úhradu', async () => {
    auth.license = { state: 'degraded' }

    const wrapper = await mountBar()

    expect(wrapper.find('[data-instance-critical-reason="unpaid"]').exists()).toBe(true)
    expect(wrapper.text()).toContain(cs.instance_alert.unpaid_title)
    expect(wrapper.find('a[href="/activation/purchase"]').exists()).toBe(true)
  })

  it('prošlý trial linku zobrazí taky', async () => {
    auth.license = { state: 'trial_expired' }

    const wrapper = await mountBar()

    expect(wrapper.find('[data-instance-critical-reason="unpaid"]').exists()).toBe(true)
  })

  it('zdravá spravovaná instalace linku nemá', async () => {
    auth.license = { state: 'active' }

    const wrapper = await mountBar()

    expect(wrapper.find(BAR).exists()).toBe(false)
  })

  /**
   * ⚠️ Linka se nesmí dát odklikat. Kdo si ji zavře, dozví se o zastavených
   * zápisech až u ztraceného dokladu — proto žádný křížek, žádné „rozumím"
   * a žádné zapamatování v localStorage.
   */
  it('nemá žádný zavírací prvek', async () => {
    readStorageQuotaHeaders({ 'x-storage-quota-state': 'exhausted' })
    auth.license = { state: 'degraded' }

    const wrapper = await mountBar()
    const line = wrapper.find(BAR)

    expect(line.exists()).toBe(true)
    expect(line.findAll('button')).toHaveLength(0)
    expect(line.findAll('[data-close], [data-dismiss]')).toHaveLength(0)
    expect(line.html()).not.toMatch(/dismiss|zavřít|rozumím/i)
  })

  /**
   * ⚠️ PROČ BY TENHLE TEST BEZ OPRAVY PADAL: linka dřív vedla jen na vnitřní
   * obrazovku, ta na správu předplatného a teprve odtud se dalo doplatit —
   * tři skoky bez jediné částky. Kdo se v nich ztratil, nezaplatil. Když
   * licenční server pošle podepsaný odkaz, musí být hlavní tlačítko PŘÍMO on.
   */
  it('u neuhrazení vede hlavní tlačítko rovnou na platbu', async () => {
    startPreview('past_due')

    const wrapper = await mountBar()
    const pay = wrapper.find('[data-instance-critical-pay]')

    expect(pay.exists()).toBe(true)
    expect(pay.attributes('href')).toBe('https://myucto.cz/platba/nahled')
    // Částka na tlačítku — bez ní se člověk nedozví, o kolik jde. (Mock `t()`
    // interpolaci nedělá, takže se hlídá zvolená varianta klíče.)
    expect(pay.text()).toBe(cs.instance_alert.pay_cta_amount)
    // Proklik na rekapitulaci zůstává vedle jako sekundární.
    expect(wrapper.find('a[href="/activation/purchase"]').exists()).toBe(true)
  })

  /** Oba důvody najednou = dva řádky, ne jeden schovaný. */
  it('dva důvody ukáže oba', async () => {
    readStorageQuotaHeaders({ 'x-storage-quota-state': 'exhausted' })
    auth.license = { state: 'degraded' }

    const wrapper = await mountBar()

    expect(wrapper.findAll('[data-instance-critical-reason]')).toHaveLength(2)
  })
})
