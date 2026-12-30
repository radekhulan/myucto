<script setup lang="ts">
import { ref, computed, nextTick, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { licenseApi, type AnnualSwitchQuote, type LicenseStatus, type LicenseStateKind, type PayrollPaymentRetry, type PayrollQuote, type TierQuote, type UpgradeQuote } from '@/api/license'
import { mergeLicenseStatus, needsNewCard, nextUserCount } from '@/api/licenseUsers'
import { formatQuotaBytes } from '@/api/storageQuota'
import { ensureInstanceDunning, instanceStatus } from '@/api/instanceStatus'
import { resolveBillingNarrative } from '@/api/instanceHealth'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import ChangePayNotice from './ChangePayNotice.vue'
import { navigateFullPage } from '@/workspace/fullPageNavigation'
import { useRoute, useRouter } from 'vue-router'
import { pageLocation, replacePageLocation } from '@/workspace/pageLocation'

const { t, te, tm, rt, locale } = useI18n()
const auth = useAuthStore()
const supplierStore = useSupplierStore()
const route = useRoute()
const router = useRouter()

const status = ref<LicenseStatus | null>(null)
function receiveStatus(next: LicenseStatus): void {
  status.value = mergeLicenseStatus(status.value, next)
}
const loading = ref(true)
const errorMsg = ref<string | null>(null)

const keyInput = ref('')
const activating = ref(false)
const deactivating = ref(false)
const activateError = ref<string | null>(null)
// Klíč obsazený na jiné instalaci — nabídneme přenos (takeover).
const alreadyBound = ref(false)
const transfersRemaining = ref<number | null>(null)

const isAdmin = computed(() => auth.isSuperadmin)

// ─────────────────────────────────────────────────────────────────────────────
//  Spravovaná instalace (SaaS)
//
//  Přepínač je PŘÍTOMNOST bloku `instance` v odpovědi, ne příznak z /me:
//  backend ho posílá jen když `app.managed` platí, takže self-hosted instalace
//  se na tuhle větev nedostane ani ve chvíli, kdy setup-status ještě nedorazil.
//  Self-hosted obrazovka je hlavní cesta k nákupu licence a nesmí se změnit.
// ─────────────────────────────────────────────────────────────────────────────
const managedInstance = computed(() => status.value?.instance ?? null)
const isManaged = computed(() => managedInstance.value !== null)
const storage = computed(() => managedInstance.value?.storage ?? null)
const performanceRecommended = computed(() => {
  const performance = managedInstance.value?.performance
  return performance?.usage.recommended === true && !performance.enabled
})

/**
 * ⚠️ Tři stavy místa, které se nesmí slít do jednoho:
 *  - `unmeasured` — spotřeba se ještě neměřila. NENÍ to nula: prázdná
 *    a nezměřená instalace vypadají v datech stejně a znamenají opak.
 *  - `unknown_quota` — víme, kolik je obsazeno, ale ne z kolika. Procenta ani
 *    pruh se nekreslí; vydělit něčím, co neznáme, znamená vymyslet si číslo.
 *  - `known` — obojí známe, teprve tady má smysl poměr.
 */
const storageMode = computed<'unmeasured' | 'unknown_quota' | 'known'>(() => {
  const s = storage.value
  if (!s || !s.measured || s.usage_bytes === null) return 'unmeasured'
  if (s.quota_bytes === null || s.percent === null) return 'unknown_quota'
  return 'known'
})

/** Úroveň pro barvu a výzvu. Skutečné vynucení (blocks_writes) přebíjí poměr. */
const storageLevel = computed<'none' | 'ok' | 'warning' | 'exhausted'>(() => {
  const s = storage.value
  if (!s) return 'none'
  if (s.blocks_writes) return 'exhausted'
  if (storageMode.value !== 'known' || s.percent === null) return 'none'
  if (s.percent >= s.read_only_percent) return 'exhausted'
  if (s.percent >= s.warn_percent) return 'warning'
  return 'ok'
})

const STORAGE_STYLE: Record<'none' | 'ok' | 'warning' | 'exhausted', { card: string; bar: string }> = {
  none:      { card: 'border-neutral-200 bg-surface',            bar: 'bg-neutral-300' },
  ok:        { card: 'border-neutral-200 bg-surface',            bar: 'bg-success-500' },
  warning:   { card: 'border-warning-300 bg-warning-50/40',      bar: 'bg-warning-500' },
  exhausted: { card: 'border-danger-300 bg-danger-50/40',        bar: 'bg-danger-500' },
}
const storageStyle = computed(() => STORAGE_STYLE[storageLevel.value])

/** Šířka pruhu. Přes 100 % se pruh nepřetáčí, poměr v textu zůstává pravdivý. */
const storageBarWidth = computed(() => {
  const p = storage.value?.percent
  if (storageMode.value !== 'known' || p === null || p === undefined) return 0
  return Math.max(0, Math.min(100, p))
})

const usedLabel = computed(() => formatQuotaBytes(storage.value?.usage_bytes ?? null))
const quotaLabel = computed(() => formatQuotaBytes(storage.value?.quota_bytes ?? null))

function fmtPercent(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  return `${new Intl.NumberFormat(undefined, { maximumFractionDigits: 1 }).format(value)} %`
}

/** Tarif provozu. Neznámý kód se ukáže tak, jak přišel — nevymýšlíme mu název. */
const planLabel = computed(() => {
  const plan = managedInstance.value?.plan
  if (!plan) return t('license.managed_plan_unknown')
  const key = `license.managed_plan_${plan}`
  return te(key) ? t(key) : plan
})

/** Správa předplatného na webu; null = adresa není nakonfigurovaná → kontakt. */
const subscriptionUrl = computed(() => managedInstance.value?.subscription_url ?? null)

const managedSinceLabel = computed(() => {
  const raw = managedInstance.value?.managed_since
  if (!raw) return null
  const parsed = new Date(raw)
  return Number.isNaN(parsed.getTime()) ? raw : parsed.toLocaleDateString()
})

/** Co provoz zahrnuje / co v něm není — pole překladů přes tm() + rt(). */
const managedIncluded = computed(() => (tm('license.managed_included') as unknown[]).map(item => rt(item as string)))
const managedExcluded = computed(() => (tm('license.managed_excluded') as unknown[]).map(item => rt(item as string)))

/** Veřejný portál podpory — fallback, když identita přes licenční server nevyjde. */
const SUPPORT_PORTAL_URL = 'https://myucto.cz/support'

// In-place navýšení počtu uživatelů (poměrný doplatek z uložené karty).
const upgradeUsers = ref<number>(1)
const quoting = ref(false)
const upgrading = ref(false)
const quote = ref<UpgradeQuote | null>(null)
const upgradeError = ref<string | null>(null)
const upgradeSuccess = ref<string | null>(null)
const targetTier = ref('single')
const tierQuote = ref<TierQuote | null>(null)
const tierBusy = ref(false)
const tierError = ref<string | null>(null)
const tierSuccess = ref<string | null>(null)
const annualQuote = ref<AnnualSwitchQuote | null>(null)
const annualBusy = ref(false)
const annualError = ref<string | null>(null)
const annualSuccess = ref<string | null>(null)
const annualPayLink = ref<string | null>(null)
const annualPrevious = ref(false)
const payrollQuote = ref<PayrollQuote | null>(null)
const payrollBusy = ref(false)
const payrollError = ref<string | null>(null)
/** Odkaz na objednávku na webu, když změna licence z aplikace není proveditelná. */
const payrollBuyUrl = ref<string | null>(null)
const payrollSuccess = ref<string | null>(null)
const payrollEmployeesTarget = ref<number | '' | null>(0)
const payrollUsersTarget = ref(0)
const payrollQuotedEmployeesTarget = ref<number | null>(0)
const payrollQuotedUsersTarget = ref(0)
const payrollKeepsUnlimited = computed(() => {
  const current = status.value
  return !!current?.payroll_enabled && current.payroll_max_employees === null
    && (payrollEmployeesTarget.value === null || payrollEmployeesTarget.value === '')
})
const payrollTargetsValid = computed(() => {
  const current = status.value
  const employees = payrollEmployeesTarget.value
  return !!current
    && (payrollKeepsUnlimited.value || (typeof employees === 'number'
      && Number.isInteger(employees)
      && employees >= current.payroll_employees_active
      && employees <= 4294967295))
    && Number.isInteger(payrollUsersTarget.value)
    && payrollUsersTarget.value >= current.payroll_users_active
    && payrollUsersTarget.value >= 1
    && payrollUsersTarget.value <= 100
})

// Automatické prodlužování předplatného (vypnutí = licence doběhne do valid_until).
const cancellingRenewal = ref(false)
const resumingRenewal = ref(false)
const renewalSuccess = ref<string | null>(null)
const renewalError = ref<string | null>(null)
const purchasing = ref(false)
const purchaseSuccess = ref<string | null>(null)
const purchaseError = ref<string | null>(null)

/**
 * Fragment se odstraní synchronně při vytvoření komponenty, ještě před prvním
 * await nebo síťovým voláním. Token se tak nedostane do historie, logů ani
 * případné diagnostiky stránky.
 */
const purchaseReturn = (() => {
  const url = pageLocation(route)
  const raw = url.hash.slice(1)
  const params = new URLSearchParams(raw)
  if (!params.has('purchase') && !params.has('state')) return null
  const purchase = params.get('purchase') ?? ''
  const state = params.get('state') ?? ''
  url.hash = ''
  replacePageLocation(router, url)
  return { purchase, state }
})()

/** Stav předplatného z licenčního serveru; null = licence se neprodlužuje. */
const subscription = computed(() => status.value?.subscription ?? null)
const oneTimeAnnual = computed(() => subscription.value?.one_time_annual === true)
const canStartPurchase = computed(() => subscription.value === null || subscription.value.state === 'expired')
/** Konec zaplaceného období — do něj licence poběží i po zrušení obnovy. */
const paidUntil = computed(() => subscription.value?.valid_until ?? status.value?.valid_until ?? null)
const paidUntilLabel = computed(() => fmtDate(paidUntil.value, oneTimeAnnual.value ? locale.value : undefined))
const hasPaidUntil = computed(() => subscription.value?.valid_until != null)
const periodLabel = computed(() => {
  if (subscription.value?.period === 'year') return t('license.renewal_period_year')
  if (subscription.value?.period === 'month') return t('license.renewal_period_month')
  return t('license.renewal_period_unknown')
})

/**
 * Zrušené, ale zaplacené předplatné (typicky roční placené fakturou, bez karty).
 * Změnu rozsahu v něm server nestrhne, ale nabídne jednorázovou platbu kartou;
 * konec období ani způsob placení se tím nemění.
 */
const paidCancelledSubscription = computed(() => {
  const sub = subscription.value
  return !!sub
    && sub.state === 'cancelled'
    && sub.comped !== true
    && sub.valid_until !== null
    && sub.valid_until * 1000 > Date.now()
})

const savesNewCard = computed(() => needsNewCard(subscription.value))
/** Změna se platí na platební bráně, ne stržením z uložené karty. */
const paysAtCheckout = computed(() => paidCancelledSubscription.value || savesNewCard.value)

/** Navýšení má smysl jen u placeného předplatného (aktivní klíč). */
const canUpgrade = computed(() => {
  const s = status.value
  return !!s
    && !!s.license_key_masked
    && (s.state === 'active' || s.state === 'overage')
    && (s.subscription?.state === 'active' || paidCancelledSubscription.value)
})

/** Přečerpání rozsahu licence — víc aktivních uživatelů / firem, než licencuje klíč. */
const usersOverage = computed(() => {
  const s = status.value
  return !!s && s.users_licensed > 0 && s.users_active > s.users_licensed
})
const companiesOverage = computed(() => {
  const s = status.value
  return !!s && s.max_companies !== null && s.companies_active > s.max_companies
})
const payrollOverage = computed(() => {
  const s = status.value
  if (auth.payrollModuleDisabled || !s?.payroll_enabled) return false
  return (s.payroll_max_employees !== null && s.payroll_employees_active > s.payroll_max_employees)
    || s.payroll_users_active > s.payroll_users_licensed
})
const hasOverage = computed(() => usersOverage.value || companiesOverage.value || payrollOverage.value)

/** Barevný akcent karty stavu dle stavu licence. */
const STATE_STYLE: Record<LicenseStateKind, { card: string; badge: string }> = {
  active:        { card: 'border-success-300 bg-success-50/40', badge: 'bg-success-100 text-success-700' },
  trial:         { card: 'border-primary-300 bg-primary-50/40',  badge: 'bg-primary-100 text-primary-700' },
  overage:       { card: 'border-warning-300 bg-warning-50/40',  badge: 'bg-warning-100 text-warning-800' },
  trial_expired: { card: 'border-danger-300 bg-danger-50/40',    badge: 'bg-danger-100 text-danger-700' },
  degraded:      { card: 'border-danger-300 bg-danger-50/40',    badge: 'bg-danger-100 text-danger-700' },
}

const stateStyle = computed(() => status.value ? STATE_STYLE[status.value.state] : STATE_STYLE.trial)

const tierLabel = computed(() => {
  const tier = status.value?.tier
  if (!tier) return '—'
  const map: Record<string, string> = {
    single: t('license.tier_single'),
    multi10: t('license.tier_multi10'),
    unlimited: t('license.tier_unlimited'),
  }
  return map[tier] ?? tier
})

/**
 * Doplní jen pohodlné předvyplnění. Vazbu na instanci nese serverový handoff.
 *
 * `withPayroll` se předává VÝSLOVNĚ, neodvozuje se z rozepsaných políček.
 * Cílové počty se plní z aktuálního stavu hned při načtení obrazovky, takže
 * podle nich nejde poznat, jestli zákazník Mzdy opravdu chce — a objednávka
 * s předzapnutými Mzdami tomu, kdo o ně nestojí, je horší než žádné
 * předvyplnění. Mzdy jsou v objednávce ve výchozím stavu vypnuté.
 */
function checkoutUrl(base: string, withPayroll = false): string {
  const s = status.value
  if (!s) return base
  const c = s.company
  const raw: Record<string, string> = {
    users: String(s.users_active),
    companies: String(s.companies_active),
    company: c?.name ?? '',
    ico: c?.ic ?? '',
    dic: c?.dic ?? '',
    street: c?.street ?? '',
    city: c?.city ?? '',
    zip: c?.zip ?? '',
    email: c?.email ?? '',
  }
  if (withPayroll) {
    // ⚠️ Posílá se POČET ZAMĚSTNANCŮ, ne kód mzdového pásma. Hranice pásem
    // patří ceníku na webu; instalace je nezná a znát nemá — jinak by po
    // jejich posunu odkazovala na variantu, která už neexistuje.
    raw.payroll_employees = String(Math.max(payrollEmployeesTarget.value || 0, s.payroll_employees_active, 0))
    raw.payroll_users = String(Math.max(payrollUsersTarget.value || 0, s.payroll_users_active, 1))
  }
  const params = new URLSearchParams()
  for (const [k, v] of Object.entries(raw)) {
    if (v !== '') params.set(k, v)
  }
  const query = params.toString()
  return query === '' ? base : `${base}${base.includes('?') ? '&' : '?'}${query}`
}

async function startPurchase(): Promise<void> {
  if (purchasing.value || !canStartPurchase.value) return
  purchasing.value = true
  purchaseError.value = null
  purchaseSuccess.value = null
  try {
    const result = await licenseApi.startPurchase()
    navigateFullPage(checkoutUrl(result.buy_url))
  } catch (e: unknown) {
    const err = e as { response?: { data?: { error?: { message?: string } } } }
    purchaseError.value = err.response?.data?.error?.message ?? t('license.purchase_start_failed')
    purchasing.value = false
  }
}

async function completePurchase(): Promise<void> {
  if (!purchaseReturn) return
  if (!/^[a-f0-9]{32,64}$/i.test(purchaseReturn.purchase)
    || !/^[A-Za-z0-9_-]{43}$/.test(purchaseReturn.state)) {
    purchaseError.value = t('license.purchase_return_invalid')
    return
  }
  try {
    receiveStatus(await licenseApi.completePurchase(purchaseReturn.purchase, purchaseReturn.state))
    purchaseSuccess.value = t('license.purchase_auto_success')
    await auth.refresh()
  } catch (e: unknown) {
    const err = e as { response?: { data?: { error?: { message?: string } } } }
    purchaseError.value = err.response?.data?.error?.message ?? t('license.purchase_auto_failed')
  }
}

function fmtDate(ts: number | null, language?: string): string {
  if (!ts) return '—'
  return new Date(ts * 1000).toLocaleDateString(language)
}
function fmtDateTime(s: string | null): string {
  if (!s) return '—'
  try { return new Date(s).toLocaleString() } catch { return s }
}

/**
 * Vyžádání nového licenčního tokenu ze serveru.
 *
 * ⚠️ Rozsah se do instalace propíše až novým tokenem, a ten se běžně obnovuje
 * jednou denně. Po platbě, která proběhla jinde než tady — odkaz z e-mailu,
 * ruční potvrzení obsluhou, objednávka na webu — koukal zákazník do zítřka na
 * staré počty a nechápal, za co zaplatil. Hostovaná instalace tohle tlačítko
 * má pod Hostingem; self-hosted obrazovku Hosting nemá, takže tady bylo jediné
 * východisko počkat do rána.
 */
const refreshing = ref(false)

async function refreshEntitlement(): Promise<void> {
  refreshing.value = true
  errorMsg.value = null
  try {
    // ⚠️ Stav se čte AŽ POTOM běžnou cestou. Odpověď obnovy ho nenese —
    // payload `/license/status` je bohatší a jeho druhá, chudší podoba by
    // obrazovku shodila.
    await licenseApi.refresh()
    await load()
    await auth.refresh()
  } catch (e: unknown) {
    errorMsg.value = (e as Error)?.message ?? t('license.refresh_failed')
  } finally {
    refreshing.value = false
  }
}

async function load() {
  loading.value = true
  errorMsg.value = null
  try {
    // ⚠️ Bez superadmin práv je `/license/status` zavřený. Dřív se tím obrazovka
    // vyčerpala („nemáte oprávnění") a admin, který instalaci spravuje, neměl
    // z aplikace jak doplatit. Dunning stav je proto vlastní, užší dotaz.
    if (!isAdmin.value) {
      await ensureInstanceDunning({ managed: auth.isManagedInstallation })
      return
    }
    const current = await licenseApi.status(undefined, true)
    status.value = current
    upgradeUsers.value = nextUserCount(status.value)
    targetTier.value = status.value.tier ?? 'single'
    // Výchozí hodnota drží zaplacené pásmo, jinak by ho změna počtu uživatelů snížila.
    payrollEmployeesTarget.value = !status.value.payroll_enabled
      ? status.value.payroll_employees_active
      : status.value.payroll_max_employees === null
        ? null
        : Math.max(status.value.payroll_employees_active, status.value.payroll_max_employees)
    payrollUsersTarget.value = Math.max(status.value.payroll_users_active, status.value.payroll_users_licensed, 1)
    const previous = auth.license
    if (previous && (previous.payroll_enabled !== current.payroll_enabled
      || previous.payroll_tier !== current.payroll_tier
      || previous.payroll_users_licensed !== current.payroll_users_licensed)) {
      await auth.refresh({ reuseDomainContext: true })
    }
  } catch (e: unknown) {
    errorMsg.value = (e as Error)?.message ?? 'Nepodařilo se načíst stav licence.'
  } finally {
    loading.value = false
  }
}

// ─────────────────────────────────────────────────────────────────────────────
//  Neuhrazená platba — rekapitulace a přímá cesta zaplatit
//
//  „Z aplikace musí jít doplatit." Dřív odsud vedl jediný odkaz na správu
//  předplatného na webu, bez částky a bez termínů — tři skoky, než se zákazník
//  dostal k platbě. Tahle sekce říká, co se stalo, kolik se dluží a dokdy,
//  a dává jedno primární tlačítko, které jde rovnou na úhradu.
// ─────────────────────────────────────────────────────────────────────────────

/** Dunning stav. Plný z `/license/status`, jinak užší z `/license/billing`. */
const dunning = computed(() => status.value?.instance?.billing ?? instanceStatus.dunning.value)

/** Co se stalo a co bude. `null` = není co hlásit → sekce se nekreslí. */
const narrative = computed(() => resolveBillingNarrative(dunning.value))

const dunningMilestones = computed(() => narrative.value?.milestones ?? [])

/** Věta „co se stalo" (+ kolikátý pokus, když to server poslal). */
const happenedText = computed(() => {
  const n = narrative.value
  if (!n) return null
  const base = t(n.happenedKey)
  if (n.attempt === null || n.maxAttempts === null) return base

  return `${base} ${t('hosting.phase.attempt_of', { attempt: n.attempt, max: n.maxAttempts })}`
})

/** Věta „co bude a kdy". Bez termínu varianta, která žádný neslibuje. */
const nextText = computed(() => {
  const n = narrative.value

  return n ? t(n.nextKey, { date: fmtDate(n.nextAt) }) : null
})

/** Dlužná částka. `null` = server ji neposlal a obrazovka o ní MLČÍ. */
const amountDueText = computed(() => {
  const amount = dunning.value?.amount_due
  if (amount === null || amount === undefined) return null

  return fmtAmount(amount, dunning.value?.currency ?? null)
})

/**
 * Kam vede „Zaplatit". Podepsaný odkaz z licenčního serveru; backend za něj
 * v nejhorším dosadí správu předplatného, takže tlačítko má kam vést vždycky.
 */
const payUrl = computed(() => dunning.value?.pay_url ?? subscriptionUrl.value ?? null)

/** Sekundárně „Změnit kartu" — jen když se liší od hlavního cíle. */
const changeCardUrl = computed(() => {
  const url = subscriptionUrl.value
  return url !== null && url !== payUrl.value ? url : null
})

const dunningCritical = computed(() => narrative.value?.severity === 'critical')

function fmtAmount(amount: number | null, currency: string | null): string {
  if (amount === null || amount === undefined) return '—'
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency || 'CZK' }).format(amount)
  } catch {
    return `${amount} ${currency ?? ''}`.trim()
  }
}

function upgradeErrMsg(e: unknown): string {
  const err = e as { response?: { data?: { error?: { code?: string; message?: string } } } }
  const error = err.response?.data?.error
  if (error?.code === 'recurrence_daily_limit') return t('license.recurrence_daily_limit')
  if (error?.code === 'annual_checkout_pending') return t('license.annual_checkout_pending')
  if (error?.code === 'annual_checkout_failed') return t('license.annual_checkout_failed')
  return error?.message ?? t('license.upgrade_failed')
}

/**
 * Odkaz na objednávku, který server přiložil k chybě. Posílá ho tam, kde
 * změna z aplikace není proveditelná — typicky u předplatného bez uložené
 * karty; opakovat totéž by nepomohlo, koupit na webu ano.
 */
function errBuyUrl(e: unknown): string | null {
  const err = e as { response?: { data?: { error?: { buy_url?: string } } } }
  const url = err.response?.data?.error?.buy_url
  return typeof url === 'string' && url !== '' ? url : null
}

/**
 * Odkaz na zaplacení změny, který server přiložil k odmítnutí.
 *
 * `card_payment_required`: předplatné placené fakturou nemá uloženou kartu,
 * změna se zaplatí jednorázově kartou. `charge_failed`: uložená karta neprošla.
 * V obou případech je to jediná cesta dál — opakování vrátí tutéž objednávku.
 */
interface ChangePayLink { url: string; cardRequired: boolean; keepSavedCard: boolean; previous?: boolean; orderId?: string }

function errPayLink(e: unknown): ChangePayLink | null {
  const err = e as { response?: { data?: { error?: { code?: string; pay_url?: string; order_id?: string } } } }
  const error = err.response?.data?.error
  const url = error?.pay_url
  if (typeof url !== 'string' || url === '') return null
  const keepSavedCard = error?.code === 'recurrence_daily_limit'
  const previous = error?.code === 'previous_payment_open'
  return { url, cardRequired: keepSavedCard || previous || error?.code === 'card_payment_required', keepSavedCard, previous, orderId: error?.order_id }
}

/** Bez uložené karty se platí na bráně; okno musí vzniknout hned po kliknutí. */
function openChangeTab(amount: number | null): Window | null {
  if (!paysAtCheckout.value || !amount || amount <= 0) return null
  const tab = window.open('', '_blank')
  if (tab) tab.opener = null
  return tab
}

function sendTabToCheckout(tab: Window | null, link: ChangePayLink | null): void {
  if (!tab) return
  if (link && !link.previous && !tab.closed) tab.location.replace(link.url)
  else tab.close()
}

const upgradePayLink = ref<ChangePayLink | null>(null)
const tierPayLink = ref<ChangePayLink | null>(null)
const payrollPayLink = ref<ChangePayLink | null>(null)

async function calcQuote() {
  if (quoting.value) return
  const n = Math.floor(Number(upgradeUsers.value))
  if (!n || n < 1) return
  quoting.value = true
  upgradeError.value = null
  upgradePayLink.value = null
  upgradeSuccess.value = null
  quote.value = null
  try {
    quote.value = await licenseApi.upgradeQuote(n)
  } catch (e: unknown) {
    upgradeError.value = upgradeErrMsg(e)
  } finally {
    quoting.value = false
  }
}

async function doUpgrade() {
  if (upgrading.value || !quote.value) return
  const n = quote.value.new_users
  if (!confirm(t(quote.value.scheduled ? 'license.capacity_schedule_confirm' : paysAtCheckout.value ? 'license.upgrade_confirm_once' : 'license.upgrade_confirm', { n }))) return
  const tab = openChangeTab(quote.value.amount)
  upgrading.value = true
  upgradeError.value = null
  upgradePayLink.value = null
  upgradeSuccess.value = null
  try {
    let res = await licenseApi.upgrade(n, quote.value.quote_token)
    tab?.close()
    if (res.pending && res.order_id) {
      const settled = await licenseApi.waitForChange(res.order_id)
      if (settled.applied && settled.license) res = { ...res, pending: false, state: settled.license }
    }
    receiveStatus(res.state)
    quote.value = null
    upgradeSuccess.value = res.scheduled
      ? t('license.change_scheduled', { date: fmtEffective(res.effective_at) })
      : res.pending
        ? t('license.change_pending')
        : t('license.upgrade_success', { n: res.new_users })
    upgradeUsers.value = nextUserCount(res.state)
    // Obnov /me, ať zmizí overage banner a projeví se nový limit.
    await auth.refresh()
  } catch (e: unknown) {
    upgradeError.value = upgradeErrMsg(e)
    upgradePayLink.value = errPayLink(e)
    const link = upgradePayLink.value
    sendTabToCheckout(tab, link)
    if (link?.orderId) {
      void licenseApi.waitForCheckout(link.orderId).then(async result => {
        if (!result.applied || !result.license) return
        receiveStatus(result.license)
        if (upgradePayLink.value === link) {
          quote.value = null
          upgradeError.value = null
          upgradePayLink.value = null
          upgradeUsers.value = nextUserCount(result.license)
          upgradeSuccess.value = t('license.upgrade_success', { n: result.license.users_licensed })
        }
        await auth.refresh()
      }).catch(() => undefined)
    }
  } finally {
    upgrading.value = false
  }
}

function fmtEffective(value: number | string | null): string {
  if (!value) return '—'
  const date = new Date(typeof value === 'number' ? value * 1000 : value)
  return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleDateString()
}

async function calcTierQuote(): Promise<void> {
  if (tierBusy.value || targetTier.value === status.value?.tier) return
  tierBusy.value = true
  tierError.value = null
  tierPayLink.value = null
  tierSuccess.value = null
  try {
    tierQuote.value = await licenseApi.tierQuote(targetTier.value)
  } catch (e: unknown) {
    tierError.value = upgradeErrMsg(e)
  } finally {
    tierBusy.value = false
  }
}

async function applyTierChange(): Promise<void> {
  const quote = tierQuote.value
  if (!quote || tierBusy.value) return
  if (!confirm(t(quote.scheduled ? 'license.tier_schedule_confirm' : paysAtCheckout.value ? 'license.tier_change_confirm_once' : 'license.tier_change_confirm'))) return
  const tab = openChangeTab(quote.amount)
  tierBusy.value = true
  tierError.value = null
  tierPayLink.value = null
  try {
    let result = await licenseApi.changeTier(quote.new_tier, quote.quote_token)
    tab?.close()
    if (result.pending && result.order_id) {
      const settled = await licenseApi.waitForChange(result.order_id)
      if (settled.applied && settled.license) result = { ...result, pending: false, state: settled.license }
    }
    receiveStatus(result.state)
    targetTier.value = result.state.tier ?? quote.new_tier
    tierQuote.value = null
    tierSuccess.value = result.scheduled
      ? t('license.change_scheduled', { date: fmtEffective(result.effective_at) })
      : result.pending ? t('license.change_pending') : t('license.tier_change_success')
    await auth.refresh()
  } catch (e: unknown) {
    tierError.value = upgradeErrMsg(e)
    tierPayLink.value = errPayLink(e)
    const link = tierPayLink.value
    sendTabToCheckout(tab, link)
    if (link?.orderId) {
      void licenseApi.waitForCheckout(link.orderId).then(async result => {
        if (!result.applied || !result.license) return
        receiveStatus(result.license)
        if (tierPayLink.value === link) {
          targetTier.value = result.license.tier ?? quote.new_tier
          tierQuote.value = null
          tierError.value = null
          tierPayLink.value = null
          tierSuccess.value = t('license.tier_change_success')
        }
        await auth.refresh()
      }).catch(() => undefined)
    }
  } finally {
    tierBusy.value = false
  }
}

/**
 * Přechod na roční předplatné se nabízí jen tam, kde má smysl: běžící měsíční
 * předplatné s uloženou kartou. Roční se nenabízí znovu - zaplacený rok se
 * dopředu prodloužit nedá a server takový pokus stejně odmítne.
 */
const canSwitchToAnnual = computed(() => canUpgrade.value
  && subscription.value?.state === 'active'
  && subscription.value?.period === 'month'
  && subscription.value?.auto_renew === true)

async function calcAnnualQuote(): Promise<void> {
  if (annualBusy.value) return
  annualBusy.value = true
  annualError.value = null
  annualSuccess.value = null
  annualPayLink.value = null
  try {
    annualQuote.value = await licenseApi.annualSwitchQuote()
  } catch (e: unknown) {
    annualError.value = upgradeErrMsg(e)
  } finally {
    annualBusy.value = false
  }
}

async function applyAnnualSwitch(): Promise<void> {
  const quote = annualQuote.value
  if (!quote || annualBusy.value) return
  if (!confirm(t('license.annual_confirm', {
    amount: fmtAmount(quote.amount, quote.currency),
    date: fmtEffective(quote.new_period_end),
  }))) return
  const tab = quote.amount > 0 ? window.open('', '_blank') : null
  if (tab) tab.opener = null
  annualBusy.value = true
  annualError.value = null
  annualPayLink.value = null
  try {
    let result = await licenseApi.switchToAnnual(quote.quote_token)
    if (result.pay_url && result.order_id) {
      followAnnualCheckout(result.pay_url, result.order_id, tab)
      return
    }
    tab?.close()
    if (result.pending && result.order_id) {
      const settled = await licenseApi.waitForChange(result.order_id)
      if (settled.applied && settled.license) result = { ...result, pending: false, state: settled.license }
    }
    receiveStatus(result.state)
    annualQuote.value = null
    annualSuccess.value = result.pending
      ? t('license.change_pending')
      : t('license.annual_success', { date: fmtEffective(result.valid_until) })
    await auth.refresh()
  } catch (e: unknown) {
    annualError.value = upgradeErrMsg(e)
    const link = errPayLink(e)
    annualPrevious.value = link?.previous === true
    if (link?.orderId && !link.previous) {
      followAnnualCheckout(link.url, link.orderId, tab)
    } else {
      tab?.close()
      annualPayLink.value = link?.url ?? null
    }
  } finally {
    annualBusy.value = false
  }
}

function followAnnualCheckout(url: string, orderId: string, tab: Window | null): void {
  annualQuote.value = null
  annualPayLink.value = url
  annualPrevious.value = false
  if (tab && !tab.closed) tab.location.replace(url)
  void licenseApi.waitForCheckout(orderId).then(async result => {
    if (!result.applied || !result.license || annualPayLink.value !== url) return
    receiveStatus(result.license)
    annualPayLink.value = null
    annualError.value = null
    annualSuccess.value = t('license.annual_success', { date: fmtEffective(result.license.valid_until) })
    await auth.refresh()
  }).catch(() => undefined)
}

async function calcPayrollQuote(enabled: boolean): Promise<void> {
  if (payrollBusy.value || !status.value || (enabled && !payrollTargetsValid.value)) return
  payrollBusy.value = true
  payrollError.value = null
  payrollBuyUrl.value = null
  payrollPayLink.value = null
  payrollSuccess.value = null
  try {
    payrollQuotedEmployeesTarget.value = enabled
      ? payrollKeepsUnlimited.value ? null : Number(payrollEmployeesTarget.value)
      : status.value.payroll_employees_active
    payrollQuotedUsersTarget.value = enabled
      ? payrollUsersTarget.value
      : Math.max(status.value.payroll_users_active, 1)
    payrollQuote.value = await licenseApi.payrollQuote(
      enabled,
      payrollQuotedEmployeesTarget.value,
      payrollQuotedUsersTarget.value,
    )
  } catch (e: unknown) {
    payrollError.value = upgradeErrMsg(e)
    payrollBuyUrl.value = errBuyUrl(e)
  } finally {
    payrollBusy.value = false
  }
}

function watchPayrollCheckout(): void {
  const orderId = payrollPayLink.value?.orderId
  if (!orderId) return
  void licenseApi.waitForCheckout(orderId).then(async result => {
    if (!result.applied || !result.license || payrollPayLink.value?.orderId !== orderId) return
    receiveStatus(result.license)
    payrollQuote.value = null
    payrollError.value = null
    payrollPayLink.value = null
    payrollSuccess.value = t('license.payroll_change_success')
    await auth.refresh()
  }).catch(() => undefined)
}

function showPayrollPaymentFailure(retry: PayrollPaymentRetry | null): void {
  payrollQuote.value = null
  payrollError.value = t('license.payroll_payment_failed')
  if (!retry) return
  payrollPayLink.value = { url: retry.pay_url, cardRequired: false, keepSavedCard: false, orderId: retry.order_id }
  watchPayrollCheckout()
}

async function restorePayrollCheckout(): Promise<void> {
  if (auth.payrollModuleDisabled || !canUpgrade.value) return
  const retry = await licenseApi.payrollPaymentRetry().catch(() => null)
  if (retry && !payrollBusy.value && !payrollQuote.value && !payrollError.value && !payrollSuccess.value) {
    showPayrollPaymentFailure(retry)
  }
}

async function applyPayrollChange(): Promise<void> {
  const quote = payrollQuote.value
  if (!quote || payrollBusy.value) return
  const tab = openChangeTab(quote.amount)
  payrollBusy.value = true
  payrollError.value = null
  payrollBuyUrl.value = null
  payrollPayLink.value = null
  payrollSuccess.value = null
  try {
    let result = await licenseApi.changePayroll(
      quote.new_enabled,
      quote.quote_token,
      payrollQuotedEmployeesTarget.value,
      payrollQuotedUsersTarget.value,
    )
    tab?.close()
    if (result.pending && result.order_id) {
      const settled = await licenseApi.waitForChange(result.order_id)
      if (settled.state === 'failed') {
        receiveStatus(result.state)
        showPayrollPaymentFailure(result.pay_url ? { pay_url: result.pay_url, order_id: result.order_id } : null)
        return
      }
      if (settled.applied && settled.license) result = { ...result, pending: false, state: settled.license }
    }
    receiveStatus(result.state)
    payrollQuote.value = null
    payrollSuccess.value = result.scheduled
      ? t('license.change_scheduled', { date: fmtEffective(result.effective_at) })
      : result.pending ? t('license.change_pending') : t('license.payroll_change_success')
    await auth.refresh()
  } catch (e: unknown) {
    payrollError.value = upgradeErrMsg(e)
    payrollBuyUrl.value = errBuyUrl(e)
    payrollPayLink.value = errPayLink(e)
    sendTabToCheckout(tab, payrollPayLink.value)
    watchPayrollCheckout()
  } finally {
    payrollBusy.value = false
  }
}

/**
 * Vypnutí automatického prodlužování. Není to deaktivace — licence běží dál do
 * konce zaplaceného období, jen se nestrhne další platba.
 */
async function cancelRenewal() {
  if (cancellingRenewal.value) return
  const confirmKey = isManaged.value
    ? 'license.renewal_cancel_confirm_managed'
    : 'license.renewal_cancel_confirm'
  if (!confirm(t(confirmKey, { date: fmtDate(paidUntil.value) }))) return
  cancellingRenewal.value = true
  renewalError.value = null
  renewalSuccess.value = null
  try {
    const res = await licenseApi.cancelRenewal()
    receiveStatus(res.state)
    const date = fmtDate(res.valid_until ?? paidUntil.value)
    renewalSuccess.value = res.already_cancelled
      ? t('license.renewal_cancel_already', { date })
      : t('license.renewal_cancel_success', { date })
  } catch (e: unknown) {
    const err = e as { response?: { data?: { error?: { message?: string } } } }
    renewalError.value = err.response?.data?.error?.message ?? t('license.renewal_cancel_failed')
  } finally {
    cancellingRenewal.value = false
  }
}

/**
 * Obnova zrušeného předplatného.
 *
 * ⚠️ Nejde jen přepnout příznak zpátky. Zrušením se u platební brány zneplatnil
 * mandát, takže bez nové karty by se příští obnova jen znovu nestrhla — a
 * zákazník by se to dozvěděl až tím, že mu přestane fungovat instalace. Server
 * proto vrací adresu platby a předplatné se rozeběhne, teprve až projde.
 *
 * ⚠️ Bez potvrzovacího dialogu schválně: potvrzením je sama platební brána,
 * ze které se dá odejít. Dvě potvrzení nad jednou akcí se dřív nebo později
 * rozejdou v tom, co slibují.
 */
async function resumeRenewal() {
  if (resumingRenewal.value) return
  resumingRenewal.value = true
  renewalError.value = null
  renewalSuccess.value = null
  try {
    const res = await licenseApi.resumeRenewal()
    if (!res.pay_url) throw new Error('missing pay_url')
    navigateFullPage(res.pay_url)
  } catch (e: unknown) {
    const err = e as { response?: { data?: { error?: { message?: string } } } }
    renewalError.value = err.response?.data?.error?.message ?? t('license.renewal_resume_failed')
    // ⚠️ Odemknout JEN při chybě. Po úspěchu se odchází na bránu a odemčené
    // tlačítko by svádělo k druhému kliknutí, tedy k druhé platbě.
    resumingRenewal.value = false
  }
}

async function activate(takeover = false) {
  const key = keyInput.value.trim()
  if (!key || activating.value) return
  // Přenos vazby z jiné instalace potvrdíme (počítá se do limitu 2/30 dní).
  if (takeover && !confirm(t('license.takeover_confirm'))) return
  // ⚠️ Licence se NESČÍTAJÍ. Instalace nese vždy jeden klíč; aktivací dalšího
  // ten původní přestane platit. Kdo si koupil druhou licenci v domnění, že tím
  // získá dalšího uživatele, by jinak o tu první tiše přišel — a zjistil by to
  // až podle toho, že má míst pořád stejně.
  if (!takeover && status.value?.license_key_masked && !confirm(t('license.replace_confirm'))) return
  activating.value = true
  activateError.value = null
  try {
    receiveStatus(await licenseApi.activate(key, takeover))
    keyInput.value = ''
    alreadyBound.value = false
    transfersRemaining.value = null
    // Obnov /me, ať zmizí bannery a zpřístupní se komerční moduly.
    await auth.refresh()
  } catch (e: unknown) {
    const err = e as { response?: { data?: { error?: { code?: string; message?: string; transfers_remaining?: number } } } }
    const errObj = err.response?.data?.error
    const code = errObj?.code
    if (code === 'already_bound') {
      // Klíč je aktivní jinde → nabídneme tlačítko „přenést" (takeover).
      alreadyBound.value = true
      transfersRemaining.value = typeof errObj?.transfers_remaining === 'number' ? errObj.transfers_remaining : null
      activateError.value = null
    } else {
      alreadyBound.value = false
      activateError.value = errObj?.message ?? t('license.activate_failed')
    }
  } finally {
    activating.value = false
  }
}

async function deactivate() {
  if (deactivating.value) return
  if (!confirm(t('license.deactivate_confirm'))) return
  deactivating.value = true
  errorMsg.value = null
  try {
    const res = await licenseApi.deactivate()
    receiveStatus(res.state)
    await auth.refresh()
  } catch (e: unknown) {
    errorMsg.value = (e as Error)?.message ?? t('license.deactivate_failed')
  } finally {
    deactivating.value = false
  }
}

/**
 * Přechod na portál podpory. Okno se otevírá synchronně (jinak ho blokátor
 * vyskakovacích oken zahodí) a cíl se doplní až po odpovědi serveru, který
 * u placené licence vrátí odkaz s jednorázovým přihlašovacím tokenem.
 */
const supportLinkBusy = ref(false)
async function openSupportPortal() {
  if (supportLinkBusy.value) return
  const tab = window.open('', '_blank')
  if (tab) tab.opener = null

  supportLinkBusy.value = true
  let url = SUPPORT_PORTAL_URL
  try {
    url = (await licenseApi.supportLink()).url || SUPPORT_PORTAL_URL
  } catch {
    url = SUPPORT_PORTAL_URL
  } finally {
    supportLinkBusy.value = false
  }

  if (tab) tab.location.replace(url)
  else window.open(url, '_blank', 'noopener')
}

/** Oddíly vznikají až po načtení licence, router na ně při otevření stránky nemá kam posunout. */
async function scrollToHash(): Promise<void> {
  const id = route.hash.slice(1)
  if (!id) return
  await nextTick()
  document.getElementById(id)?.scrollIntoView({ block: 'start' })
}
watch(() => route.hash, () => { if (!loading.value) void scrollToHash() })

onMounted(async () => {
  await completePurchase()
  await load()
  void scrollToHash()
  if (!isAdmin.value) return
  void restorePayrollCheckout()
  await licenseApi.resumePendingChanges(async () => {
    await load()
    await auth.refresh()
  })
})
</script>

<template>
  <div class="max-w-3xl mx-auto">
    <header class="mb-6">
      <h1 class="text-2xl font-semibold text-neutral-900">
        {{ isManaged ? t('license.managed_title') : t('license.purchase_title') }}
      </h1>
      <p class="text-sm text-neutral-500 mt-0.5">
        {{ isManaged ? t('license.managed_subtitle') : t('license.purchase_subtitle') }}
      </p>
    </header>

    <!-- ═══ NEUHRAZENÁ PLATBA — rekapitulace a přímá cesta zaplatit ═══
         Vykresluje se PŘED vším ostatním a bez ohledu na práva: dluh je jediná
         věc, kvůli které tahle obrazovka opravdu spěchá, a doplatit ho musí jít
         i adminovi bez superadmin práv. Termíny počítá licenční server; co
         neposlal, se tu neobjeví ani náhodou. -->
    <section
      v-if="narrative"
      class="mb-6 rounded-lg border p-5"
      :class="dunningCritical ? 'border-danger-300 bg-danger-50/40' : 'border-warning-300 bg-warning-50/40'"
      data-purchase-dunning
    >
      <div class="flex items-start gap-3">
        <svg
          class="w-5 h-5 mt-0.5 shrink-0"
          :class="dunningCritical ? 'text-danger-600' : 'text-warning-600'"
          fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"
        ><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" /></svg>
        <div class="min-w-0">
          <h2 class="text-lg font-semibold text-neutral-900">{{ happenedText }}</h2>
          <p class="mt-1 text-sm" :class="dunningCritical ? 'text-danger-600' : 'text-warning-600'">
            {{ nextText }}
          </p>
        </div>
      </div>

      <!-- Kolik se dluží. Bez čísla ze serveru se řádek nekreslí — vymyšlená
           částka u tlačítka „Zaplatit" je horší než žádná. -->
      <p v-if="amountDueText" class="mt-4 text-sm text-neutral-700">
        {{ t('license.dunning_amount_due') }}
        <span class="ml-1 text-2xl font-semibold text-neutral-900">{{ amountDueText }}</span>
      </p>

      <!-- Časová osa: dokdy to jde zaplatit, kdy se instalace pozastaví a kdy
           se smažou data. Chybějící milník se prostě nevykreslí. -->
      <ol v-if="dunningMilestones.length" class="mt-4 space-y-1.5 text-sm" data-purchase-milestones>
        <li v-for="m in dunningMilestones" :key="m.kind" class="flex flex-wrap items-baseline gap-x-2">
          <span class="inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-neutral-400" aria-hidden="true"></span>
          <span class="text-neutral-700">{{ t(`hosting.phase.milestone_${m.kind}`) }}</span>
          <span class="font-medium text-neutral-900 whitespace-nowrap">{{ fmtDate(m.at) }}</span>
        </li>
      </ol>

      <div class="mt-5 flex flex-wrap gap-2">
        <a
          v-if="payUrl" :href="payUrl" target="_blank" rel="noopener"
          :class="btnFilled(dunningCritical ? 'danger' : 'warning')"
          data-purchase-pay
        >
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
          {{ amountDueText ? t('license.dunning_pay_amount', { amount: amountDueText }) : t('license.dunning_pay') }}
        </a>
        <a
          v-if="changeCardUrl" :href="changeCardUrl" target="_blank" rel="noopener"
          :class="btnOutline('primary')"
        >
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
          {{ t('license.dunning_change_card') }}
        </a>
      </div>

      <!-- Nenakonfigurovaná adresa → kontakt, ne mrtvé tlačítko. -->
      <p v-if="!payUrl" class="mt-3 text-sm text-neutral-600">
        {{ t('license.managed_subscription_contact') }}
      </p>
    </section>

    <!-- Zbytek obrazovky (klíč, tarif, počty míst) zůstává superadminovi.
         Doplatit ale musí jít i bez toho — sekce výš je nad touhle větví. -->
    <div v-if="!isAdmin" class="rounded-md bg-warning-50 border border-warning-200 p-4 text-sm text-warning-800">
      {{ t('license.no_admin') }}
    </div>

    <div v-else-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>

    <!-- ═══ Spravovaná instalace (SaaS) — stav služby místo nabídky koupit licenci ═══ -->
    <div v-else-if="status && managedInstance" class="space-y-6">
      <!-- Co spravovaný provoz znamená -->
      <section class="rounded-lg border border-primary-200 bg-primary-50/30 p-5">
        <div class="flex flex-wrap items-center gap-2">
          <span class="inline-flex items-center gap-1.5 rounded-full bg-primary-100 px-3 py-1 text-xs font-medium text-primary-700">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.badgeCheck" /></svg>
            {{ t('license.managed_badge') }}
          </span>
        </div>
        <p class="mt-3 text-sm text-neutral-700">{{ t('license.managed_intro') }}</p>

        <div class="mt-4 grid gap-4 sm:grid-cols-2">
          <div>
            <h3 class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.managed_included_title') }}</h3>
            <ul class="mt-2 space-y-1 text-sm text-neutral-700">
              <li v-for="(item, i) in managedIncluded" :key="'inc' + i" class="flex gap-2">
                <svg class="w-4 h-4 mt-0.5 shrink-0 text-success-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                <span>{{ item }}</span>
              </li>
            </ul>
          </div>
          <div>
            <h3 class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.managed_excluded_title') }}</h3>
            <ul class="mt-2 space-y-1 text-sm text-neutral-600">
              <li v-for="(item, i) in managedExcluded" :key="'exc' + i" class="flex gap-2">
                <svg class="w-4 h-4 mt-0.5 shrink-0 text-neutral-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                <span>{{ item }}</span>
              </li>
            </ul>
          </div>
        </div>
      </section>

      <!-- Rozsah služby -->
      <section class="rounded-lg border border-neutral-200 bg-surface p-5">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.managed_service_title') }}</h2>

        <dl class="mt-4 grid grid-cols-2 sm:grid-cols-3 gap-4 text-sm">
          <div>
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.managed_plan') }}</dt>
            <dd class="mt-0.5 font-medium text-neutral-900">{{ planLabel }}</dd>
          </div>
          <div>
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.managed_users') }}</dt>
            <dd class="mt-0.5 font-medium" :class="usersOverage ? 'text-danger-600' : 'text-neutral-900'">
              {{ status.users_active }} / {{ status.users_licensed > 0 ? status.users_licensed : '∞' }}
            </dd>
          </div>
          <div>
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.managed_valid_until') }}</dt>
            <dd class="mt-0.5 font-medium text-neutral-900">
              <template v-if="status.state === 'trial'">{{ fmtDate(status.trial_ends_at) }}</template>
              <template v-else-if="status.perpetual">{{ t('license.perpetual_validity') }}</template>
              <template v-else>{{ paidUntilLabel }}</template>
            </dd>
          </div>
          <div v-if="managedSinceLabel">
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.managed_since') }}</dt>
            <dd class="mt-0.5 text-neutral-700">{{ managedSinceLabel }}</dd>
          </div>
          <div v-if="subscription && !oneTimeAnnual">
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.renewal_title') }}</dt>
            <dd class="mt-0.5 font-medium" :class="subscription.auto_renew ? 'text-success-700' : 'text-warning-800'">
              {{ subscription.auto_renew ? t('license.renewal_on') : t('license.renewal_off') }}
            </dd>
          </div>
        </dl>

        <div v-if="usersOverage" class="mt-4 rounded-md border border-warning-300 bg-warning-50/60 p-3 text-sm text-warning-800">
          {{ t('license.managed_users_overage') }}
        </div>
      </section>

      <!-- Místo -->
      <section class="rounded-lg border p-5" :class="storageStyle.card">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.managed_storage_title') }}</h2>

        <!-- ⚠️ Nezměřeno NENÍ nula — žádná procenta, žádný pruh, žádné „vše v pořádku". -->
        <p v-if="storageMode === 'unmeasured'" class="mt-2 text-sm text-neutral-600">
          {{ t('license.managed_storage_unmeasured') }}
        </p>

        <!-- ⚠️ Neznámý zaplacený objem — jen absolutní obsazení, poměr si nevymýšlíme. -->
        <template v-else-if="storageMode === 'unknown_quota'">
          <p class="mt-2 text-2xl font-semibold text-neutral-900">{{ usedLabel }}</p>
          <p class="mt-1 text-sm text-neutral-600">{{ t('license.managed_storage_quota_unknown') }}</p>
        </template>

        <template v-else>
          <p class="mt-2 text-sm text-neutral-700">
            <span class="text-2xl font-semibold text-neutral-900">{{ usedLabel }}</span>
            <span class="text-neutral-500"> / {{ quotaLabel }}</span>
            <span class="ml-2 font-medium">{{ fmtPercent(storage?.percent) }}</span>
          </p>
          <div
            class="mt-3 h-2.5 w-full overflow-hidden rounded-full bg-neutral-200"
            role="progressbar" :aria-valuenow="Math.round(storageBarWidth)" aria-valuemin="0" aria-valuemax="100"
          >
            <div class="h-full rounded-full transition-all" :class="storageStyle.bar" :style="{ width: storageBarWidth + '%' }"></div>
          </div>
        </template>

        <p v-if="storage?.measured_at" class="mt-2 text-xs text-neutral-500">
          {{ t('license.managed_storage_measured_at', { at: fmtDateTime(storage?.measured_at ?? null) }) }}
        </p>

        <!-- 100 % — vysvětlení, proč nejde zapisovat a co s tím -->
        <div v-if="storageLevel === 'exhausted'" class="mt-4 rounded-md border border-danger-300 bg-danger-50/60 p-3 text-sm text-danger-700">
          <p class="font-medium">{{ t('license.managed_storage_exhausted_title') }}</p>
          <p class="mt-1 text-danger-600">{{ t('license.managed_storage_exhausted_desc') }}</p>
        </div>

        <!-- 90 % — výzva k rozšíření prostoru, zapisovat se zatím dál smí -->
        <div v-else-if="storageLevel === 'warning'" class="mt-4 rounded-md border border-warning-300 bg-warning-50/60 p-3 text-sm text-warning-800">
          <p class="font-medium">{{ t('license.managed_storage_warning_title') }}</p>
          <p class="mt-1">{{ t('license.managed_storage_warning_desc', { percent: storage?.read_only_percent ?? 100 }) }}</p>
        </div>

        <p v-if="performanceRecommended" class="mt-3 text-sm" data-performance-hint>
          <RouterLink to="/hosting#vykon" class="text-primary-600 hover:text-primary-800 hover:underline">{{ t('hosting.performance_hint') }}</RouterLink>
        </p>

        <div class="mt-5 flex flex-wrap gap-2">
          <!-- ⚠️ Hlavní akce vede DOVNITŘ aplikace. Rozšířit místo i navýšit
               uživatele jde tady; ven se odchází jen na to, co aplikace neumí
               (změna tarifu, faktury, platební karta), a to je sekundární. -->
          <RouterLink
            to="/hosting#misto"
            :class="btnFilled(storageLevel === 'exhausted' ? 'danger' : 'primary')"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.box" /></svg>
            {{ t('hosting.storage_order_title') }}
          </RouterLink>
          <!-- Odkaz jen když adresu opravdu známe — mrtvé tlačítko je horší než žádné. -->
          <a
            v-if="subscriptionUrl" :href="subscriptionUrl" target="_blank" rel="noopener"
            :class="btnOutline('primary')"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
            {{ t('license.managed_subscription_cta') }}
          </a>
          <button
            type="button" @click="openSupportPortal" :disabled="supportLinkBusy"
            :class="btnOutline('primary')" :title="t('support.help_title')"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.help" /></svg>
            {{ t('support.help_paid') }}
          </button>
        </div>

        <p v-if="!subscriptionUrl" class="mt-3 text-sm text-neutral-600">
          {{ t('license.managed_subscription_contact') }}
        </p>
      </section>

      <section
        v-if="subscription && !oneTimeAnnual"
        class="rounded-lg border p-5"
        :class="subscription.auto_renew ? 'border-neutral-200 bg-surface' : 'border-warning-200 bg-warning-50/30'"
        data-managed-renewal
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.renewal_title') }}</h2>
            <p class="mt-1 text-sm font-medium" :class="subscription.auto_renew ? 'text-success-700' : 'text-warning-800'">
              {{ subscription.auto_renew ? t('license.renewal_on') : t('license.renewal_off') }}
            </p>
          </div>
          <div v-if="subscription.auto_renew && subscription.next_charge_at" class="text-sm sm:text-right">
            <span class="block text-xs uppercase tracking-wider text-neutral-500">{{ t('license.renewal_next_charge') }}</span>
            <span class="mt-0.5 block font-medium text-neutral-900">{{ fmtDate(subscription.next_charge_at) }}</span>
          </div>
        </div>

        <p class="mt-2 text-sm text-neutral-600">
          {{ subscription.auto_renew
            ? t(savesNewCard ? 'license.renewal_no_card_desc' : 'license.renewal_on_desc', { period: periodLabel })
            : t('license.renewal_off_desc', { date: fmtDate(paidUntil) }) }}
        </p>

        <div
          v-if="subscription.auto_renew"
          class="mt-4 rounded-md border-2 border-danger-400 bg-danger-50 p-4 text-sm text-danger-800"
          data-managed-cancellation-warning
        >
          <p class="font-semibold">{{ t('license.renewal_managed_warning_title') }}</p>
          <p class="mt-1">{{ t('license.renewal_managed_warning_body', { date: fmtDate(paidUntil) }) }}</p>
          <p class="mt-2">{{ t('license.renewal_managed_retention') }}</p>
          <RouterLink to="/admin/instance-export" :class="[btnFilled('danger'), 'mt-3']">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
            {{ t('license.renewal_export_cta') }}
          </RouterLink>
        </div>

        <div v-if="subscription.auto_renew" class="mt-4 flex flex-wrap gap-2">
          <button type="button" @click="cancelRenewal" :disabled="cancellingRenewal" :class="btnOutline('warning')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.pause" /></svg>
            {{ cancellingRenewal ? t('license.renewal_cancelling') : t('license.renewal_cancel_cta') }}
          </button>
        </div>

        <!-- ⚠️ Zrušení nesmí být slepá ulička. Dokud tady nic nebylo, končila
             obrazovka větou „poté je znovu zpřístupní nový nákup předplatného"
             a zákazník neměl KUDY se vrátit — u hostované instalace navíc mezitím
             doběhl naplánovaný konec provozu a instalace zhasla. -->
        <div v-else-if="subscription.state === 'cancelled'" class="mt-4" data-renewal-resume>
          <p class="text-sm text-neutral-700">
            {{ isManaged
              ? t('license.renewal_resume_desc_managed', { date: fmtDate(paidUntil) })
              : t('license.renewal_resume_desc', { date: fmtDate(paidUntil) }) }}
          </p>
          <div v-if="subscription.resumable" class="mt-3 flex flex-wrap gap-2">
            <button type="button" @click="resumeRenewal" :disabled="resumingRenewal" :class="btnFilled('success')" data-renewal-resume-cta>
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
              {{ resumingRenewal ? t('license.renewal_resuming') : t('license.renewal_resume_cta') }}
            </button>
          </div>
          <p v-else class="mt-2 text-sm text-warning-800">{{ t('license.renewal_resume_unavailable') }}</p>
        </div>

        <div v-if="renewalSuccess" class="mt-3 rounded-md bg-success-50 border border-success-300 p-3 text-sm text-success-700">
          {{ renewalSuccess }}
        </div>
        <div v-if="renewalError" class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 p-3 text-sm text-danger-600">
          {{ renewalError }}
        </div>
      </section>

    </div>

    <div v-else-if="status" class="space-y-6">
      <!-- Karta stavu -->
      <section class="rounded-lg border p-5" :class="stateStyle.card">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium" :class="stateStyle.badge">
            {{ t('license.state_' + status.state) }}
          </span>
          <div class="flex flex-wrap items-center gap-3">
            <span class="text-sm text-neutral-500">{{ t('license.tier') }}: <strong class="text-neutral-700">{{ tierLabel }}</strong></span>
            <!-- ⚠️ Jen u self-hosted. Hostovaná instalace má totéž tlačítko na
                 obrazovce Hosting a dvě místa na tutéž akci by si jen říkala
                 o to, aby se jedno z nich přestalo udržovat. -->
            <button
              v-if="!isManaged"
              type="button"
              :class="btnOutline('primary')"
              :disabled="refreshing"
              data-license-refresh
              @click="refreshEntitlement"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.swap" /></svg>
              {{ refreshing ? t('license.refresh_busy') : t('license.refresh_cta') }}
            </button>
          </div>
        </div>

        <dl class="mt-4 grid grid-cols-2 sm:grid-cols-3 gap-4 text-sm">
          <div>
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.users') }}</dt>
            <dd class="mt-0.5 font-medium" :class="usersOverage ? 'text-danger-600' : 'text-neutral-900'">
              {{ status.users_active }} / {{ status.users_licensed > 0 ? status.users_licensed : '∞' }}
            </dd>
          </div>
          <div>
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.companies') }}</dt>
            <dd class="mt-0.5 font-medium" :class="companiesOverage ? 'text-danger-600' : 'text-neutral-900'">
              {{ status.companies_active }} / {{ status.max_companies === null ? '∞' : status.max_companies }}
            </dd>
          </div>
          <div v-if="status.state === 'trial'">
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.trial_ends') }}</dt>
            <dd class="mt-0.5 text-neutral-900 font-medium">{{ fmtDate(status.trial_ends_at) }}</dd>
          </div>
          <div v-else>
            <dt class="text-xs uppercase tracking-wider text-neutral-500">
              {{ t(hasPaidUntil || status.perpetual ? 'license.valid_until' : 'license.token_valid_until') }}
            </dt>
            <dd class="mt-0.5 text-neutral-900 font-medium" data-license-valid-until>
              {{ status.perpetual ? t('license.perpetual_validity') : paidUntilLabel }}
            </dd>
          </div>
          <div v-if="status.overage_deadline">
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.overage_deadline') }}</dt>
            <dd class="mt-0.5 text-warning-800 font-medium">{{ fmtDate(status.overage_deadline) }}</dd>
          </div>
          <div v-if="status.license_key_masked">
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.key') }}</dt>
            <dd class="mt-0.5 text-neutral-900 font-mono text-xs">{{ status.license_key_masked }}</dd>
          </div>
          <div>
            <dt class="text-xs uppercase tracking-wider text-neutral-500">{{ t('license.last_check') }}</dt>
            <dd class="mt-0.5 text-neutral-700">
              {{ fmtDateTime(status.last_check_at) }}
              <span v-if="!status.last_check_ok" class="text-danger-600">({{ t('license.check_failed') }})</span>
            </dd>
          </div>
        </dl>

        <!-- Přečerpání rozsahu — víc aktivních uživatelů / firem, než licence pokrývá. -->
        <div v-if="hasOverage" class="mt-4 rounded-md border border-danger-300 bg-danger-50/60 p-3 text-sm text-danger-700">
          <p class="font-medium">{{ t('license.overage_title') }}</p>
          <p class="mt-1 text-danger-600">{{ t(payrollOverage ? 'license.payroll_overage_desc' : 'license.overage_desc') }}</p>
          <a v-if="canUpgrade" :href="payrollOverage ? '#payroll-addon' : companiesOverage ? '#tier-change' : '#upgrade'" :class="[btnFilled('danger'), 'mt-3']">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ t('license.overage_cta') }}
          </a>
        </div>

        <div class="mt-5 flex flex-wrap gap-2">
          <button
            v-if="canStartPurchase"
            type="button"
            :disabled="purchasing"
            :class="btnFilled('primary')"
            data-license-purchase-start
            @click="startPurchase"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ purchasing ? t('license.purchase_starting') : t('license.buy_cta') }}
          </button>
          <button
            v-if="status.license_key_masked"
            type="button" @click="deactivate" :disabled="deactivating"
            :class="btnOutline('danger')"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
            {{ deactivating ? '…' : t('license.deactivate') }}
          </button>
          <button
            type="button" @click="openSupportPortal" :disabled="supportLinkBusy"
            :class="btnOutline('primary')" :title="t('support.help_title')"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.help" /></svg>
            {{ t('support.help_paid') }}
          </button>
        </div>
        <p v-if="!canStartPurchase && subscription" class="mt-3 text-sm text-neutral-600">
          {{ t('license.purchase_existing_subscription_hint') }}
        </p>
        <p v-if="purchaseSuccess" class="mt-3 rounded-md border border-success-300 bg-success-50 p-3 text-sm text-success-700" data-license-purchase-success>
          {{ purchaseSuccess }}
        </p>
        <p v-if="purchaseError" class="mt-3 rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-600" data-license-purchase-error>
          {{ purchaseError }}
        </p>
      </section>

      <!-- Automatické prodlužování předplatného -->
      <section
        v-if="subscription && !oneTimeAnnual"
        class="rounded-lg border p-5"
        :class="subscription.auto_renew ? 'border-neutral-200 bg-surface' : 'border-warning-200 bg-warning-50/30'"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.renewal_title') }}</h2>
            <p
              class="mt-1 text-sm font-medium"
              :class="subscription.auto_renew ? 'text-success-700' : 'text-warning-800'"
            >
              {{ subscription.auto_renew ? t('license.renewal_on') : t('license.renewal_off') }}
            </p>
          </div>
          <div v-if="subscription.auto_renew && subscription.next_charge_at" class="text-sm sm:text-right">
            <span class="block text-xs uppercase tracking-wider text-neutral-500">{{ t('license.renewal_next_charge') }}</span>
            <span class="mt-0.5 block font-medium text-neutral-900">{{ fmtDate(subscription.next_charge_at) }}</span>
          </div>
          <div v-else-if="subscription.cancelled_at" class="text-sm sm:text-right text-warning-800">
            {{ t('license.renewal_cancelled_at', { date: fmtDate(subscription.cancelled_at) }) }}
          </div>
        </div>

        <p class="mt-2 text-sm text-neutral-600">
          {{ subscription.auto_renew
            ? t(savesNewCard ? 'license.renewal_no_card_desc' : 'license.renewal_on_desc', { period: periodLabel })
            : t('license.renewal_off_desc', { date: fmtDate(paidUntil) }) }}
        </p>

        <div
          v-if="isManaged && subscription.auto_renew"
          class="mt-4 rounded-md border-2 border-danger-400 bg-danger-50 p-4 text-sm text-danger-800"
          data-managed-cancellation-warning
        >
          <p class="font-semibold">{{ t('license.renewal_managed_warning_title') }}</p>
          <p class="mt-1">{{ t('license.renewal_managed_warning_body', { date: fmtDate(paidUntil) }) }}</p>
          <p class="mt-2">{{ t('license.renewal_managed_retention') }}</p>
          <RouterLink to="/admin/instance-export" :class="[btnFilled('danger'), 'mt-3']">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
            {{ t('license.renewal_export_cta') }}
          </RouterLink>
        </div>

        <div v-if="subscription.auto_renew" class="mt-4 flex flex-wrap gap-2">
          <button type="button" @click="cancelRenewal" :disabled="cancellingRenewal" :class="btnOutline('warning')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.pause" /></svg>
            {{ cancellingRenewal ? t('license.renewal_cancelling') : t('license.renewal_cancel_cta') }}
          </button>
        </div>

        <!-- ⚠️ Zrušení nesmí být slepá ulička. Dokud tady nic nebylo, končila
             obrazovka větou „poté je znovu zpřístupní nový nákup předplatného"
             a zákazník neměl KUDY se vrátit — u hostované instalace navíc mezitím
             doběhl naplánovaný konec provozu a instalace zhasla. -->
        <div v-else-if="subscription.state === 'cancelled'" class="mt-4" data-renewal-resume>
          <p class="text-sm text-neutral-700">
            {{ isManaged
              ? t('license.renewal_resume_desc_managed', { date: fmtDate(paidUntil) })
              : t('license.renewal_resume_desc', { date: fmtDate(paidUntil) }) }}
          </p>
          <div v-if="subscription.resumable" class="mt-3 flex flex-wrap gap-2">
            <button type="button" @click="resumeRenewal" :disabled="resumingRenewal" :class="btnFilled('success')" data-renewal-resume-cta>
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
              {{ resumingRenewal ? t('license.renewal_resuming') : t('license.renewal_resume_cta') }}
            </button>
          </div>
          <p v-else class="mt-2 text-sm text-warning-800">{{ t('license.renewal_resume_unavailable') }}</p>
        </div>

        <div v-if="renewalSuccess" class="mt-3 rounded-md bg-success-50 border border-success-300 p-3 text-sm text-success-700">
          {{ renewalSuccess }}
        </div>
        <div v-if="renewalError" class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 p-3 text-sm text-danger-600">
          {{ renewalError }}
        </div>
      </section>


    </div>

    <section
      v-if="status && isAdmin && !loading && oneTimeAnnual"
      class="mt-6 rounded-lg border border-neutral-200 bg-surface p-5"
      data-one-time-annual
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.one_time_annual_title') }}</h2>
        <div v-if="paidUntil" class="text-sm sm:text-right">
          <span class="block text-xs uppercase tracking-wider text-neutral-500">{{ t('license.valid_until') }}</span>
          <span class="mt-0.5 block font-medium text-neutral-900">{{ paidUntilLabel }}</span>
        </div>
      </div>
      <p class="mt-2 text-sm text-neutral-600">{{ t('license.one_time_annual_desc') }}</p>
      <button
        v-if="subscription?.resumable"
        type="button" @click="resumeRenewal" :disabled="resumingRenewal" :class="[btnFilled('success'), 'mt-3']"
      >
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
        {{ resumingRenewal ? t('license.renewal_resuming') : t('license.one_time_annual_pay') }}
      </button>
      <p v-if="renewalError" class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 p-3 text-sm text-danger-600">
        {{ renewalError }}
      </p>
    </section>

    <!-- ═══ Nákupní akce — pro OBĚ instalace ═══
         ⚠️ Spravovaná instalace znamená „server řešíme my", NE „nemůžete si
         přikoupit". Dokud tyhle sekce visely jen ve self-hosted větvi, dostal
         hostovaný zákazník místo nákupu souhrn „Spravovaná instalace" a neměl
         KUDY navýšit uživatele ani opravit licenční klíč. Klíč navíc hostovaná
         instance dostává při zřízení automaticky — o důvod víc, aby šel opravit
         ručně, když se to nepovede. -->
    <div v-if="status && isAdmin && !loading" class="space-y-6 mt-6">
      <!-- ⚠️ Sekce se vykresluje VŽDY, i když licenci nejde měnit z aplikace.
           Výzva „Aktivovat mzdový doplněk" (nastavení firmy, blokované mzdové
           API) míří na kotvu #payroll-addon — a ta bez licence nebo ve zkušební
           době neexistovala, takže zákazník skončil na obrazovce, kde po Mzdách
           nebylo ani vidu. Bez předplatného se místo kalkulace nabídne
           objednávka na webu. Se SaaS to nesouvisí: rozhoduje aktivní placené
           předplatné, ne to, kdo instalaci provozuje. -->
      <section v-if="!auth.payrollModuleDisabled" id="payroll-addon" class="rounded-lg border border-payroll-200 bg-payroll-50/30 p-5">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.payroll_title') }}</h2>
        <p class="mt-1 text-sm text-neutral-600">{{ t('license.payroll_desc') }}</p>
        <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
          <div><dt class="text-neutral-500">{{ t('license.payroll_employees') }}</dt><dd class="font-medium">{{ status.payroll_employees_active }} / {{ status.payroll_max_employees ?? t('license.unlimited') }}</dd></div>
          <div><dt class="text-neutral-500">{{ t('license.payroll_users') }}</dt><dd class="font-medium">{{ status.payroll_users_active }} / {{ status.payroll_users_licensed }}</dd></div>
        </dl>

        <div v-if="status.payroll_enabled && status.payroll_features && supplierStore.currentSupplier?.payroll_enabled === false" class="mt-3 rounded-md border border-success-300 bg-success-50 p-3 text-sm text-success-700">
          <p>{{ t('license.payroll_company_setup') }}</p>
          <RouterLink to="/admin/settings?tab=accounting" :class="[btnOutline('success'), 'mt-2']">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.settings" /></svg>
            {{ t('license.payroll_company_setup_cta') }}
          </RouterLink>
        </div>

        <template v-if="!canUpgrade">
          <p class="mt-3 text-sm text-neutral-600">{{ t('license.payroll_needs_purchase') }}</p>
          <a :href="checkoutUrl(status.buy_url, true)" :class="[btnFilled('success'), 'mt-3']">
            {{ t('license.payroll_buy_on_web') }}
          </a>
        </template>

        <template v-else>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
          <label class="text-sm">
            <span class="mb-1 block text-xs uppercase tracking-wider text-neutral-500">{{ t('license.payroll_employees_target') }}</span>
            <input v-model.number="payrollEmployeesTarget" type="number" :min="status.payroll_employees_active" max="4294967295" step="1" :placeholder="status.payroll_enabled && status.payroll_max_employees === null ? t('license.unlimited') : undefined" class="h-9 w-full rounded-md border border-neutral-300 px-3 text-sm" @input="payrollQuote = null" />
          </label>
          <label class="text-sm">
            <span class="mb-1 block text-xs uppercase tracking-wider text-neutral-500">{{ t('license.payroll_users_target') }}</span>
            <input v-model.number="payrollUsersTarget" type="number" :min="Math.max(status.payroll_users_active, 1)" max="100" step="1" class="h-9 w-full rounded-md border border-neutral-300 px-3 text-sm" @input="payrollQuote = null" />
          </label>
        </div>
        <p v-if="!payrollTargetsValid" class="mt-2 text-xs text-danger-600">{{ t('license.payroll_target_invalid') }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <button type="button" :disabled="payrollBusy || !payrollTargetsValid" :class="btnFilled('success')" @click="calcPayrollQuote(true)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ payrollBusy ? t('license.upgrade_quoting') : t(status.payroll_enabled ? 'license.payroll_change' : 'license.payroll_enable') }}
          </button>
          <button v-if="status.payroll_enabled" type="button" :disabled="payrollBusy" :class="btnOutline('warning')" @click="calcPayrollQuote(false)">
            {{ t('license.payroll_disable') }}
          </button>
        </div>
        <div v-if="payrollQuote" class="mt-4 rounded-md border border-payroll-300 bg-surface p-3 text-sm">
          <p class="font-medium">{{ !payrollQuote.new_enabled ? t('license.payroll_disable_scheduled') : payrollQuote.scheduled ? t('license.payroll_reduce_scheduled') : t('license.upgrade_amount', { amount: fmtAmount(payrollQuote.amount, payrollQuote.currency) }) }}</p>
          <p v-if="payrollQuote.new_enabled" class="mt-1" data-test="payroll-new-scope">{{ t('license.payroll_new_scope', { employees: payrollQuote.new_max_employees ?? t('license.unlimited'), users: payrollQuotedUsersTarget }) }}</p>
          <p v-if="payrollQuote.recurring_delta !== null" class="mt-1 text-neutral-500">{{ t('license.payroll_recurring_delta', { amount: fmtAmount(payrollQuote.recurring_delta, payrollQuote.currency) }) }}</p>
          <button type="button" :disabled="payrollBusy" :class="[btnFilled(payrollQuote.scheduled ? 'warning' : 'success'), 'mt-3']" @click="applyPayrollChange">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t(payrollQuote.scheduled ? 'license.schedule_change_cta' : paysAtCheckout ? 'license.pay_once_cta' : 'license.upgrade_pay_cta') }}
          </button>
        </div>
        <p v-if="payrollSuccess" class="mt-3 rounded-md border border-success-300 bg-success-50 p-3 text-sm text-success-700">{{ payrollSuccess }}</p>
        <ChangePayNotice v-if="payrollError && payrollPayLink" :href="payrollPayLink.url" :saves-card="savesNewCard" :card-required="payrollPayLink.cardRequired" :previous="payrollPayLink.previous" :message="payrollError" />
        <div v-else-if="payrollError" class="mt-3 rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-600">
          <p>{{ payrollError }}</p>
          <a v-if="payrollBuyUrl" :href="checkoutUrl(payrollBuyUrl, true)" :class="[btnFilled('success'), 'mt-3']">
            {{ t('license.payroll_buy_on_web') }}
          </a>
        </div>
        </template>
      </section>

      <section v-if="canUpgrade" id="tier-change" class="rounded-lg border border-primary-200 bg-primary-50/30 p-5">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.tier_change_title') }}</h2>
        <p class="mt-1 text-sm text-neutral-600">{{ t('license.tier_change_desc') }}</p>
        <div class="mt-3 flex flex-wrap items-end gap-3">
          <label class="text-sm">
            <span class="mb-1 block text-xs uppercase tracking-wider text-neutral-500">{{ t('license.tier_target') }}</span>
            <select v-model="targetTier" class="h-9 rounded-md border border-neutral-300 px-3 text-sm" @change="tierQuote = null">
              <option value="single">{{ t('license.tier_single') }}</option>
              <option value="multi10">{{ t('license.tier_multi10') }}</option>
              <option value="unlimited">{{ t('license.tier_unlimited') }}</option>
            </select>
          </label>
          <button type="button" :disabled="tierBusy || targetTier === status.tier" :class="btnOutline('primary')" @click="calcTierQuote">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ tierBusy ? t('license.upgrade_quoting') : t('license.upgrade_quote_cta') }}
          </button>
        </div>
        <div v-if="tierQuote" class="mt-4 rounded-md border border-primary-300 bg-surface p-3 text-sm">
          <p class="font-medium text-neutral-900">{{ tierQuote.scheduled ? t('license.tier_decrease_next_period') : t('license.upgrade_amount', { amount: fmtAmount(tierQuote.amount, tierQuote.currency) }) }}</p>
          <p v-if="tierQuote.effective_at" class="mt-1 text-neutral-500">{{ t('license.effective_at', { date: fmtEffective(tierQuote.effective_at) }) }}</p>
          <button type="button" :disabled="tierBusy" :class="[btnFilled(tierQuote.scheduled ? 'warning' : 'success'), 'mt-3']" @click="applyTierChange">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ tierQuote.scheduled ? t('license.schedule_change_cta') : t(paysAtCheckout ? 'license.pay_once_cta' : 'license.upgrade_pay_cta') }}
          </button>
        </div>
        <p v-if="tierSuccess" class="mt-3 rounded-md border border-success-300 bg-success-50 p-3 text-sm text-success-700">{{ tierSuccess }}</p>
        <ChangePayNotice v-if="tierError && tierPayLink" :href="tierPayLink.url" :saves-card="savesNewCard" :card-required="tierPayLink.cardRequired" :previous="tierPayLink.previous" :message="tierError" />
        <p v-else-if="tierError" class="mt-3 rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-600">{{ tierError }}</p>
      </section>

      <!-- Přechod na roční předplatné (jen z měsíčního; zaplacený rok se dopředu neprodlužuje) -->
      <section v-if="canSwitchToAnnual" id="annual-switch" class="rounded-lg border border-success-200 bg-success-50/30 p-5" data-annual-switch>
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.annual_title') }}</h2>
        <p class="mt-1 text-sm text-neutral-600">{{ t('license.annual_desc') }}</p>
        <div class="mt-3 flex flex-wrap items-end gap-3">
          <button type="button" :disabled="annualBusy" :class="btnOutline('success')" @click="calcAnnualQuote" data-annual-quote-cta>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ annualBusy ? t('license.upgrade_quoting') : t('license.upgrade_quote_cta') }}
          </button>
        </div>
        <div v-if="annualQuote" class="mt-4 rounded-md border border-success-300 bg-surface p-3 text-sm" data-annual-quote>
          <p class="font-medium text-neutral-900">{{ t('license.annual_amount', { amount: fmtAmount(annualQuote.amount, annualQuote.currency) }) }}</p>
          <p class="mt-1 text-neutral-500">{{ t('license.annual_quote_detail', {
            months: annualQuote.months_charged,
            saving: fmtAmount(annualQuote.saving, annualQuote.currency),
          }) }}</p>
          <p class="mt-0.5 text-neutral-500">{{ t('license.annual_quote_valid_until', { date: fmtEffective(annualQuote.new_period_end) }) }}</p>
          <p v-if="annualQuote.amount > 0" class="mt-0.5 text-neutral-500">{{ t('license.annual_checkout_renewal') }}</p>
          <button type="button" :disabled="annualBusy" :class="[btnFilled('success'), 'mt-3']" @click="applyAnnualSwitch" data-annual-pay-cta>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ annualBusy ? t('license.annual_checkout_starting') : t(annualQuote.amount > 0 ? 'license.annual_pay_cta' : 'license.annual_activate_cta') }}
          </button>
        </div>
        <p v-if="annualError" class="mt-3 rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-600">{{ annualError }}</p>
        <div v-if="annualPayLink" class="mt-3 flex flex-wrap items-center gap-3">
          <a :href="annualPayLink" target="_blank" rel="noopener" :class="btnOutline('success')" data-annual-checkout-link>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ t(annualPrevious ? 'license.previous_payment_cta' : 'license.annual_checkout_continue') }}
          </a>
          <span class="text-sm text-neutral-600">{{ t(annualPrevious ? 'license.previous_payment_hint' : 'license.annual_checkout_status') }}</span>
        </div>
      </section>
      <p v-if="annualSuccess" class="mt-3 rounded-md border border-success-300 bg-success-50 p-3 text-sm text-success-700">{{ annualSuccess }}</p>

      <!-- In-place navýšení počtu uživatelů -->
      <section v-if="canUpgrade" id="upgrade" class="rounded-lg border border-primary-200 bg-primary-50/30 p-5">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.upgrade_title') }}</h2>
        <p class="text-sm text-neutral-600 mt-1">{{ t('license.upgrade_desc') }}</p>

        <div class="mt-3 flex flex-wrap items-end gap-3">
          <label class="text-sm">
            <span class="block text-xs uppercase tracking-wider text-neutral-500 mb-1">{{ t('license.upgrade_users_label') }}</span>
            <input
              v-model.number="upgradeUsers" type="number" min="1" step="1"
              class="w-28 h-9 px-3 text-sm rounded-md border border-neutral-300 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none"
            />
          </label>
          <button
            type="button" @click="calcQuote" :disabled="quoting || !upgradeUsers || upgradeUsers < 1"
            :class="btnOutline('primary')"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ quoting ? t('license.upgrade_quoting') : t('license.upgrade_quote_cta') }}
          </button>
        </div>

        <!-- Kalkulace poměrného doplatku -->
        <div v-if="quote" class="mt-4 rounded-md border border-primary-300 bg-surface p-3 text-sm">
          <p class="text-neutral-900 font-medium">
            {{ t('license.upgrade_amount', { amount: fmtAmount(quote.amount, quote.currency) }) }}
          </p>
          <p class="mt-0.5 text-neutral-500">
            {{ t('license.upgrade_from_to', { from: quote.current_users ?? '—', to: quote.new_users }) }}
          </p>
          <button
            type="button" @click="doUpgrade" :disabled="upgrading"
            :class="[btnFilled('success'), 'mt-3']"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ upgrading ? t('license.upgrading') : t(quote.scheduled ? 'license.schedule_change_cta' : paysAtCheckout ? 'license.pay_once_cta' : 'license.upgrade_pay_cta') }}
          </button>
        </div>

        <div v-if="upgradeSuccess" class="mt-3 rounded-md bg-success-50 border border-success-300 p-3 text-sm text-success-700">
          {{ upgradeSuccess }}
        </div>
        <ChangePayNotice v-if="upgradeError && upgradePayLink" :href="upgradePayLink.url" :saves-card="savesNewCard" :card-required="upgradePayLink.cardRequired" :previous="upgradePayLink.previous" :keep-saved-card="upgradePayLink.keepSavedCard" :message="upgradeError" />
        <div v-else-if="upgradeError" class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 p-3 text-sm text-danger-600">
          {{ upgradeError }}
        </div>
      </section>

      <!-- Aktivace klíče -->
      <section id="activate" class="rounded-lg border border-neutral-200 bg-surface p-5">
        <h2 class="text-lg font-semibold text-neutral-900">{{ t('license.activate_title') }}</h2>
        <p class="text-sm text-neutral-600 mt-1">{{ t('license.activate_desc') }}</p>
        <form class="mt-3 flex flex-wrap items-start gap-2" @submit.prevent="activate()">
          <input
            v-model="keyInput" type="text" :placeholder="t('license.key_placeholder')"
            class="flex-1 min-w-[240px] h-9 px-3 text-sm rounded-md border border-neutral-300 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none font-mono"
          />
          <button type="submit" :disabled="activating || !keyInput.trim()" :class="btnFilled('success')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ activating ? t('license.activating') : t('license.activate') }}
          </button>
        </form>

        <!-- Klíč je aktivní na jiné instalaci → nabídka přenosu (takeover). -->
        <div v-if="alreadyBound" class="mt-3 rounded-md bg-warning-50 border border-warning-300 p-3 text-sm text-warning-800">
          <p class="font-medium">{{ t('license.already_bound_title') }}</p>
          <p class="mt-1">{{ t('license.already_bound_desc') }}</p>
          <p v-if="transfersRemaining !== null" class="mt-1 text-warning-700">
            {{ t('license.transfers_remaining', { n: transfersRemaining }) }}
          </p>
          <button
            type="button" @click="activate(true)" :disabled="activating || !keyInput.trim()"
            :class="[btnFilled('warning'), 'mt-3']"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.swap" /></svg>
            {{ activating ? t('license.activating') : t('license.takeover_cta') }}
          </button>
        </div>

        <div v-if="activateError" class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 p-3 text-sm text-danger-600">
          {{ activateError }}
        </div>
      </section>

      <!-- Rozšíření místa i celý přehled provozu žijí na /hosting; tahle
           obrazovka zůstává u licence a předplatného. -->
      <p class="text-xs text-neutral-500">
        <RouterLink v-if="isManaged" to="/hosting" class="text-primary-600 hover:text-primary-800 hover:underline">{{ t('nav.hosting') }}</RouterLink>
        <span v-if="isManaged"> · </span>
        <RouterLink to="/activation/license" class="text-primary-600 hover:text-primary-800 hover:underline">{{ t('nav.license') }}</RouterLink>
        ·
        <RouterLink to="/activation/terms" class="text-primary-600 hover:text-primary-800 hover:underline">{{ t('nav.terms') }}</RouterLink>
      </p>
    </div>

    <div v-if="errorMsg" class="mt-4 rounded-md bg-danger-50 border border-danger-500/40 p-4 text-sm text-danger-600">
      {{ errorMsg }}
    </div>
  </div>
</template>
