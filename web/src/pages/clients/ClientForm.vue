<script setup lang="ts">
import { useWindowTitle } from '@/composables/useWindowTitle'
import { ref, computed, nextTick, onMounted, watch } from 'vue'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { clientsApi, TAX_NUMBER_LABELS, type ClientPayload, type Client, type ClientEmailContact, type EmailContactUsageCode, type EmailContactRecipient, type ClientDuplicateMatch } from '@/api/clients'
import { PAYMENT_METHODS } from '@/api/invoices'
import { codebooksApi, type Country, type Currency } from '@/api/codebooks'
import { expenseCategoriesApi, type ExpenseCategory } from '@/api/expenseCategories'
import { revenueCategoriesApi, type RevenueCategory } from '@/api/revenueCategories'
import { useToast } from '@/composables/useToast'
import { useDemoMode } from '@/composables/useDemoMode'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import ChartAccountSelect from '@/components/accounting/ChartAccountSelect.vue'
import { settingsApi, type BrandingProfile } from '@/api/settings'
import { eshopApi, type PriceLevel } from '@/api/eshop'
import InvoiceCounterField from '@/components/settings/InvoiceCounterField.vue'
import EntityDimensionDefaults from '@/components/dimensions/EntityDimensionDefaults.vue'
import ClientDocumentDicDialog from '@/components/clients/ClientDocumentDicDialog.vue'
import { clientDocumentDicApi, type ClientDocumentDicPreview } from '@/api/partnerIdentity'
import { formatDate } from '@/composables/useFormat'
import { addDaysIso, appIsoDate } from '@/utils/date'
import NumberTemplateInput from '@/components/ui/NumberTemplateInput.vue'
import { numberTemplateState, type NumberTemplateOptions } from '@/utils/numberTemplate'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'
import {
  CLIENT_EMAIL_DEFAULT_ATTACHMENT_NAME,
  CLIENT_EMAIL_DEFAULT_SUBJECT,
  CLIENT_EMAIL_INVOICE_LABEL,
  clientEmailAttachmentName,
  clientEmailSubject,
  type ClientEmailFormatSample,
} from '@/utils/clientEmailFormat'

/**
 * V `embedded` módu komponenta nečte route, neredirektuje a vrací výsledek
 * přes `@created` event. Používá se v modal okně (InvoiceEditor, RecurringForm…).
 */
const props = withDefaults(defineProps<{ embedded?: boolean; defaults?: Partial<ClientPayload> }>(), {
  embedded: false,
  defaults: () => ({}),
})
const emit = defineEmits<{
  (e: 'created', client: Client): void
  (e: 'cancel'): void
}>()

const { t, locale } = useI18n()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const supplierStore = useSupplierStore()
const auth = useAuthStore()
const brandingProfiles = ref<BrandingProfile[]>([])

/** Volby předvolené formy úhrady (migrace 1128); null = „nemá názor". */
const paymentMethodOptions = PAYMENT_METHODS

const route = useRoute()
const router = useRouter()

const isEdit = computed(() =>
  !props.embedded && route.params.id !== undefined && route.params.id !== 'new'
)
const clientId = computed(() => (isEdit.value ? Number(route.params.id) : null))
/** Výchozí dimenze se ukládají zvlášť, až po uložení karty (nová karta id ještě nemá). */
const dimensionDefaults = ref<InstanceType<typeof EntityDimensionDefaults> | null>(null)

// Splatnost — UI preset selector. 'inherit' = dědit supplier default; ostatní hodnoty
// zapíšou do form pevnou dvojici (payment_due_default, payment_due_unit). 'custom'
// odhalí číselný input pro libovolný počet dnů (zachová dosavadní hodnotu, nebo 30 default).
type ClientDuePreset = 'inherit' | '7' | '14' | 'month' | 'custom'
// 'custom' musí být „sticky" i když hodnota odpovídá presetu (7/14) — jinak by getter
// spadl zpět na preset a číselný input by se nikdy neukázal.
const dueCustom = ref(false)
const clientDuePreset = computed<ClientDuePreset>({
  get() {
    if (dueCustom.value) return 'custom'
    const d = form.value.payment_due_default
    const u = form.value.payment_due_unit
    if (d == null && u == null) return 'inherit'
    // NULL jednotka = dědí se z dodavatele, ne „dny" — u legacy klientů (hodnota
    // zapsaná dřív, než jednotka existovala) proto preset vybíráme podle jednotky,
    // se kterou splatnost skutečně spočítá backend.
    const eff = u ?? supplierStore.currentSupplier?.default_payment_due_unit ?? 'days'
    if (eff === 'month' && d === 1) return 'month'
    if (eff === 'days' && d === 7) return '7'
    if (eff === 'days' && d === 14) return '14'
    return 'custom'
  },
  set(v: ClientDuePreset) {
    dueCustom.value = (v === 'custom')
    if (v === 'inherit') {
      form.value.payment_due_default = null
      form.value.payment_due_unit = null
    } else if (v === '7') {
      form.value.payment_due_default = 7
      form.value.payment_due_unit = 'days'
    } else if (v === '14') {
      form.value.payment_due_default = 14
      form.value.payment_due_unit = 'days'
    } else if (v === 'month') {
      form.value.payment_due_default = 1
      form.value.payment_due_unit = 'month'
    } else {
      if (form.value.payment_due_default == null) form.value.payment_due_default = 30
      form.value.payment_due_unit = 'days'
    }
  },
})

// Lidsky čitelná hodnota supplier defaultu pro „Použít výchozí (…)" option.
const supplierDueLabel = computed(() => {
  const sup = supplierStore.currentSupplier
  if (!sup) return t('client.payment_due_inherit_fallback')
  const d = sup.default_payment_due_days
  const u = sup.default_payment_due_unit
  if (u === 'month' && d === 1) return t('client.payment_due_preset_month').toLowerCase()
  if (u === 'days') return `${d} ${t('client.payment_due_custom_days_suffix')}`
  return `${d}× ${t('client.payment_due_preset_month').toLowerCase()}`
})

const form = ref<ClientPayload>({
  company_name: '',
  first_name: null,
  last_name: null,
  ic: null,
  dic: null,
  tax_number: null,
  street: '',
  city: '',
  zip: '',
  country_iso2: 'CZ',
  main_email: '',
  phone: null,
  language: 'cs',
  currency_default_id: 0,
  reverse_charge: false,
  // OSS (migrace 1298). Režim umí OSS jedině VYLOUČIT — o tom, jestli řádek do OSS
  // patří, rozhoduje derivace ze sazby, země a DIČ, ne karta odběratele.
  oss_mode: 'auto' as 'auto' | 'never',
  // null = odvodit z měrné jednotky / převažující činnosti dodavatele.
  oss_default_supply_type: null,
  // § 36a ZDPH / § 23 odst. 7 ZDP — spojení osob je právní vztah, z faktur ani z DIČ
  // ho odvodit nelze; označí ho uživatel.
  related_party: false,
  // Bez zvoleného typu by šlo do API prázdné pole; „jinak spojená" je nejobecnější
  // varianta a uživatel ji v selectu upřesní.
  related_party_type: 'otherwise' as 'capital' | 'otherwise' | 'close_person' | 'employment',
  related_party_note: '',
  is_vat_payer: true,
  // Default: customer. Override z ?role=vendor query (klik 'Nový dodavatel' v list).
  is_customer: route.query.role !== 'vendor',
  is_vendor: route.query.role === 'vendor',
  is_fuel_station: false,
  // Drobný zákazník (#310): bez adresy, jen zjednodušené daňové doklady (§ 30 ZDPH).
  simplified_only: false,
  auto_send_reminders: true,
  payment_due_default: null,
  payment_due_unit: null,
  default_payment_method: null,
  hourly_rate: 0,
  note: null,
  default_expense_category_id: null,
  default_revenue_category_id: null,
  invoice_number_format: null,
  proforma_number_format: null,
  credit_note_number_format: null,
  invoice_number_period: null,
  default_branding_profile_id: null,
  email_subject_format: null,
  email_attachment_name_format: null,
  email_attach_isdoc: null,
})
const personName = computed(() => [form.value.first_name, form.value.last_name].map((v) => (v ?? '').trim()).filter(Boolean).join(' '))

// Cenová hladina odběratele — jen se zapnutým skladem. Drží se mimo `form`, aby se bez
// skladu vůbec neposlala (backend pak hladinu nemění). null = hladina „Default".
const stockEnabled = computed(() => supplierStore.currentSupplier?.stock_enabled === true)

// E-mail s fakturou podle klienta (#277). Sekce se otevře sama jen při načtení
// vyplněného klienta nebo při chybě — ne podle hodnoty, jinak by se zavřela
// uprostřed psaní ve chvíli, kdy uživatel pole vymaže.
const emailFormatOpen = ref(false)
const emailFormatLocale = computed<'cs' | 'en'>(() => (form.value.language === 'en' ? 'en' : 'cs'))
// Ukázka počítá s měsíční fakturací: vystaveno dnes za předchozí měsíc, aby byl
// vidět rozdíl mezi {MM} (vystavení) a {DUZP_MM} (plnění).
const emailFormatSample = computed<ClientEmailFormatSample>(() => {
  const issueDate = appIsoDate()
  return {
    varsymbol: `${issueDate.slice(2, 4)}${issueDate.slice(5, 7)}001`,
    issueDate,
    taxDate: addDaysIso(`${issueDate.slice(0, 8)}01`, -1),
    client: form.value.company_name || '',
    supplier: supplierStore.currentSupplier?.company_name || '',
    typeLabel: CLIENT_EMAIL_INVOICE_LABEL[emailFormatLocale.value],
  }
})
const emailSubjectPreview = computed(() => clientEmailSubject(form.value.email_subject_format, emailFormatSample.value))
const emailAttachmentPreview = computed(() =>
  clientEmailAttachmentName(form.value.email_attachment_name_format, emailFormatSample.value))
const priceLevels = ref<PriceLevel[]>([])
const priceLevelsLoaded = ref(false)
const priceLevelId = ref<number | null>(null)
const priceLevelName = ref<string | null>(null)
const priceLevelOptions = computed(() => priceLevels.value.filter(l => l.is_active || l.id === priceLevelId.value))

// Účty poskytnutých záloh dodavatele (314) — jen podvojné účetnictví a role s právem
// zápisu do účetnictví. Drží se mimo `form`, aby se jinak vůbec neposlaly (server je
// pak nemění). Prázdné pole = předkontace firmy.
const advanceAccountsEnabled = computed(() => auth.hasCommercialFeatures
  && supplierStore.currentSupplier?.accounting_mode === 'double_entry'
  && auth.canWrite('accounting'))
const advanceAccounts = ref({ advance_paid_account_code: '', advance_paid_vat_account_code: '' })
const chartAccounts = ref<ChartAccount[]>([])
const advanceAccountOptions = computed(() => chartAccounts.value
  .filter(a => a.account_code === '314' || a.account_code.startsWith('314.')))
const advanceAccountsOpen = ref(false)

// Účet závazku (dodavatel) a pohledávky (odběratel) partnera — stejná pravidla jako
// účty záloh. Prázdné pole = předkontace dokladu, server ověří druh účtu.
const settlementAccounts = ref({ payable_account_code: '', receivable_account_code: '' })
const settlementAccountsOpen = ref(false)
const payableAccountOptions = computed(() => chartAccounts.value.filter(a => a.account_type === 'liability'
  && a.account_code.startsWith('3') && !a.account_code.startsWith('343') && !a.account_code.startsWith('314')))
const receivableAccountOptions = computed(() => chartAccounts.value
  .filter(a => a.account_code === '311' || a.account_code.startsWith('311.')))

async function loadAdvanceAccountOptions() {
  if (!advanceAccountsEnabled.value) return
  try {
    chartAccounts.value = (await accountingApi.listAccounts()).filter(a => a.is_active)
  } catch {
    // Bez osnovy zůstane pole prostým textem, kód ověří server.
    chartAccounts.value = []
  }
}

async function loadPriceLevels() {
  if (!stockEnabled.value) return
  try {
    priceLevels.value = await eshopApi.listPriceLevels()
    priceLevelsLoaded.value = true
  } catch {
    // Bez číselníku se hladina neposílá, ať se klientovi omylem nevynuluje.
    priceLevels.value = []
    priceLevelsLoaded.value = false
  }
}

// Pro lock UI — counts of issued/received invoices se hodí znát, aby user věděl
// proč nelze flag vypnout. Pro start: jen rely na backend error message.
const lockCustomer = ref(false)  // true pokud klient má vydané faktury (server enforces)
const lockVendor   = ref(false)  // true pokud má přijaté faktury

// ── E-mailové kontakty dle účelu (#86) ──────────────────────────────────────
// Replace-all model: pole se posílá celé; bez kontaktů platí dosavadní chování
// (vše na hlavní e-mail + e-maily zakázky). UI: per-kontakt checkboxy účelů
// + jedna role to/cc/bcc (datový model umí roli per účel, UI drží jednu na kontakt).
const USAGE_CODES: EmailContactUsageCode[] = ['documents', 'reminders', 'approvals', 'communication']
const MAX_EMAIL_CONTACTS = 10  // zrcadlí backend ClientEmailContactRepository::MAX_CONTACTS
const emailContacts = ref<ClientEmailContact[]>([])

function addEmailContact(prefillEmail = '') {
  if (emailContacts.value.length >= MAX_EMAIL_CONTACTS) return
  emailContacts.value.push({
    email: prefillEmail,
    label: null,
    contact_name: null,
    is_active: true,
    usages: [{ usage: 'documents', recipient: 'to' }],
  })
}
function removeEmailContact(idx: number) {
  emailContacts.value.splice(idx, 1)
}
function hasUsage(c: ClientEmailContact, code: EmailContactUsageCode): boolean {
  return c.usages.some(u => u.usage === code)
}
function toggleUsage(c: ClientEmailContact, code: EmailContactUsageCode) {
  if (hasUsage(c, code)) {
    c.usages = c.usages.filter(u => u.usage !== code)
  } else {
    c.usages.push({ usage: code, recipient: contactRecipient(c) })
  }
}
function contactRecipient(c: ClientEmailContact): EmailContactRecipient {
  return c.usages[0]?.recipient ?? 'to'
}
function setContactRecipient(c: ClientEmailContact, r: EmailContactRecipient) {
  c.usages = c.usages.map(u => ({ ...u, recipient: r }))
}

// Národní daňové číslo (#120): SK DIČ / DE+AT Steuernummer / PL NIP / HU Adószám.
// Pole se zobrazí jen pro země z TAX_NUMBER_LABELS; u SK se zároveň pole `dic`
// přejmenuje na „IČ DPH" (DIČ s prefixem SK = IČ DPH, samostatné DIČ je bez prefixu).
const taxNumberLabel = computed(() => TAX_NUMBER_LABELS[form.value.country_iso2] ?? null)
const isSkClient = computed(() => form.value.country_iso2 === 'SK')
/** Tuzemský partner má IČO o 8 číslicích, zahraniční identifikátor své země (Validation::icError). */
const isDomesticClient = computed(() => !form.value.country_iso2 || form.value.country_iso2 === 'CZ')

const countries = ref<Country[]>([])
const currencies = ref<Currency[]>([])
const expenseCategories = ref<ExpenseCategory[]>([])
const revenueCategories = ref<RevenueCategory[]>([])
const submitting = ref(false)
const error = ref('')
const errors = ref<Record<string, string[]>>({})
const formEl = ref<HTMLFormElement | null>(null)

// Pole, u kterých se serverová chyba vykresluje přímo pod vstupem. Co v seznamu
// není, vypíše se u tlačítka Uložit — jinak by uživatel viděl jen „Validace
// selhala" a netušil, které pole vadí (tak zapadala chyba IČO i povinné adresy).
const INLINE_ERROR_FIELDS = [
  'company_name', 'first_name', 'last_name', 'main_email', 'hourly_rate',
  'ic', 'street', 'zip', 'city', 'phone', 'price_level_id',
  'email_subject_format', 'email_attachment_name_format', 'email_attach_isdoc',
  'advance_paid_account_code', 'advance_paid_vat_account_code',
  'payable_account_code', 'receivable_account_code',
]
const unplacedErrors = computed(() =>
  Object.entries(errors.value)
    .filter(([field]) => !INLINE_ERROR_FIELDS.includes(field))
    .flatMap(([, messages]) => messages),
)
const aresLoading = ref(false)
// Chyby lookupů patří k příslušnému poli, ne do globálního `error` u tlačítka
// Uložit dole na stránce — tam je uživatel u dlouhého formuláře nevidí (#120).
const aresError = ref('')
const viesLoading = ref(false)
const viesError = ref('')
const viesResult = ref<import('@/api/clients').ViesLookupResult | null>(null)
const simplifiedHintOpen = ref(false)
/** Člen spolku: adresa není povinná, server ji u něj nevyžaduje. */
const nonprofitMember = ref(false)
const addressOptional = computed(() => form.value.simplified_only || nonprofitMember.value)
const duplicateIc = ref<{ id: number; name: string } | null>(null)
const duplicateDic = ref<{ id: number; name: string } | null>(null)

// Detaily plátce DPH — CZ DIČ jde do registru plátců DPH (CRPDPH/MFČR: účty + nespolehlivost),
// zahraniční EU DIČ (SK…) do VIES; CRPDPH je jen český registr a cizí DIČ by vždy
// vrátil nepravdivé „není evidován" (#120).
const vatInfoOpen = ref(false)
const vatInfoLoading = ref(false)
const vatInfo = ref<import('@/api/clients').BankLookupResult | null>(null)
const vatInfoVies = ref<import('@/api/clients').ViesLookupResult | null>(null)
const vatInfoError = ref('')

async function loadVatPayerDetails() {
  const raw = (form.value.dic || '').toUpperCase().replace(/[\s-]/g, '')
  if (!raw) return
  const prefix = raw.match(/^([A-Z]{2})\d/)?.[1] ?? null
  vatInfoOpen.value = true
  vatInfoLoading.value = true
  vatInfoError.value = ''
  vatInfo.value = null
  vatInfoVies.value = null
  try {
    if (prefix && prefix !== 'CZ') {
      vatInfoVies.value = await clientsApi.lookupVies(raw)
    } else {
      vatInfo.value = await clientsApi.lookupBank(raw.replace(/\D/g, ''))
    }
  } catch (e: any) {
    vatInfoError.value = e?.response?.data?.error?.message || t('client.vat_payer_details_failed')
  } finally {
    vatInfoLoading.value = false
  }
}

const formReady = ref(false)
onMounted(async () => {
  try { await prepareForm() } finally { formReady.value = true }
})

async function prepareForm() {
  void loadPriceLevels()
  void loadAdvanceAccountOptions()
  const [c, cur, ec, rc, bp] = await Promise.all([
    codebooksApi.countries(),
    codebooksApi.currencies(),
    expenseCategoriesApi.list(false).catch(() => [] as ExpenseCategory[]),  // jen aktivní
    revenueCategoriesApi.list(false).catch(() => [] as RevenueCategory[]),  // jen aktivní
    settingsApi.listAvailableBrandingProfiles().catch(() => [] as BrandingProfile[]),
  ])
  countries.value = c
  currencies.value = cur
  expenseCategories.value = ec
  revenueCategories.value = rc
  brandingProfiles.value = bp.filter(p => p.is_active)
  if (form.value.currency_default_id === 0) {
    const def = cur.find(x => x.is_default && x.code === 'CZK') || cur[0]
    if (def) form.value.currency_default_id = def.id
  }
  if (isEdit.value && clientId.value) {
    const c = await clientsApi.get(clientId.value)
    Object.assign(form.value, sanitize(c))
    nonprofitMember.value = c.is_nonprofit_member === true
    emailFormatOpen.value = !!(c.email_subject_format || c.email_attachment_name_format) || c.email_attach_isdoc != null
    priceLevelId.value = c.price_level_id ?? null
    priceLevelName.value = c.price_level_name ?? null
    advanceAccounts.value = {
      advance_paid_account_code: c.advance_paid_account_code ?? '',
      advance_paid_vat_account_code: c.advance_paid_vat_account_code ?? '',
    }
    advanceAccountsOpen.value = !!(c.advance_paid_account_code || c.advance_paid_vat_account_code)
    settlementAccounts.value = {
      payable_account_code: c.payable_account_code ?? '',
      receivable_account_code: c.receivable_account_code ?? '',
    }
    settlementAccountsOpen.value = !!(c.payable_account_code || c.receivable_account_code)
    emailContacts.value = (c.email_contacts ?? []).map(ec => ({
      ...ec,
      usages: (ec.usages ?? []).map(u => ({ usage: u.usage, recipient: u.recipient ?? 'to' })),
    }))
    lockCustomer.value = (c.invoices_count ?? 0) > 0
    lockVendor.value   = (c.purchase_invoices_count ?? 0) > 0
  } else if (props.embedded && props.defaults) {
    Object.assign(form.value, props.defaults)
  }
}

// Vložený formulář (modál nového klienta) hlídá modál, samostatná stránka sama.
const unsaved = props.embedded ? null : useUnsavedGuard({
  ready: () => formReady.value,
  state: () => ({ form: form.value, contacts: emailContacts.value, priceLevel: priceLevelId.value,
    advance: advanceAccounts.value, settlement: settlementAccounts.value, member: nonprofitMember.value }),
})

// Při přepnutí mezi „Klient" (/clients/new) a „Dodavatel" (/clients/new?role=vendor)
// se komponenta recykluje (stejná route) → setup neproběhne znovu. Bez tohoto watcheru
// by zůstala role z prvního otevření. Reagujeme jen v režimu nového záznamu.
watch(() => route.query.role, (role) => {
  if (isEdit.value || props.embedded) return
  const vendor = role === 'vendor'
  form.value.is_vendor = vendor
  form.value.is_customer = !vendor
})

// Drobný zákazník nesmí být v přenesené daňové povinnosti (§ 30 odst. 2 ZDPH), server
// by kombinaci odmítl.
function onSimplifiedOnlyToggle() {
  if (form.value.simplified_only) form.value.reverse_charge = false
}

function sanitize(c: Client): Partial<ClientPayload> {
  return {
    company_name: c.company_name,
    first_name: c.first_name ?? null,
    last_name: c.last_name ?? null,
    ic: c.ic ?? null,
    dic: c.dic ?? null,
    tax_number: c.tax_number ?? null,
    street: c.street,
    city: c.city,
    zip: c.zip,
    country_iso2: c.country_iso2,
    main_email: c.main_email,
    phone: c.phone ?? null,
    language: c.language,
    currency_default_id: c.currency_default_id,
    reverse_charge: c.reverse_charge,
    oss_mode: c.oss_mode === 'never' ? 'never' : 'auto',
    oss_default_supply_type: c.oss_default_supply_type ?? null,
    related_party: c.related_party === true,
    related_party_type: c.related_party_type ?? 'otherwise',
    related_party_note: c.related_party_note ?? '',
    is_vat_payer: c.is_vat_payer ?? true,
    is_customer: c.is_customer !== false,
    is_vendor:   c.is_vendor   === true,
    is_fuel_station: c.is_fuel_station === true,
    simplified_only: c.simplified_only === true,
    auto_send_reminders: c.auto_send_reminders ?? true,
    payment_due_default: c.payment_due_default ?? null,
    payment_due_unit: c.payment_due_unit ?? null,
    default_payment_method: c.default_payment_method ?? null,
    hourly_rate: c.hourly_rate ?? 0,
    note: c.note ?? null,
    default_expense_category_id: c.default_expense_category_id ?? null,
    default_revenue_category_id: c.default_revenue_category_id ?? null,
    invoice_number_format: c.invoice_number_format ?? null,
    proforma_number_format: c.proforma_number_format ?? null,
    credit_note_number_format: c.credit_note_number_format ?? null,
    invoice_number_period: c.invoice_number_period ?? null,
    default_branding_profile_id: c.default_branding_profile_id ?? null,
    email_subject_format: c.email_subject_format ?? null,
    email_attachment_name_format: c.email_attachment_name_format ?? null,
    email_attach_isdoc: c.email_attach_isdoc ?? null,
  }
}

async function loadFromAres() {
  if (!form.value.ic) return
  aresLoading.value = true
  aresError.value = ''
  try {
    const result = await clientsApi.lookupAres(form.value.ic)
    if (!result.found || !result.data) {
      aresError.value = t('supplier.ares_not_found')
      return
    }
    const d = result.data
    form.value.company_name = d.company_name
    form.value.dic = d.dic || null
    form.value.street = d.street
    form.value.city = d.city
    form.value.zip = d.zip
    form.value.country_iso2 = d.country_iso2 || 'CZ'
    form.value.is_vat_payer = d.is_vat_payer  // ARES: stav registrace DPH (autoritativní pro CZ)
    checkDuplicateIc()
    checkDuplicateDic()
  } catch (e: any) {
    aresError.value = e?.response?.data?.error?.message || t('supplier.ares_failed')
  } finally {
    aresLoading.value = false
  }
}

async function checkDuplicateIc() {
  if (isEdit.value) return
  const ic = (form.value.ic || '').trim()
  if (!ic) { duplicateIc.value = null; return }
  try {
    const res = await clientsApi.list({ q: ic, per_page: 5 })
    const match = res.data.find(c => (c.ic || '').trim() === ic)
    duplicateIc.value = match ? { id: match.id, name: match.company_name } : null
  } catch { /* tichý fail — jen pomocná hláška */ }
}

async function checkDuplicateDic() {
  if (isEdit.value) return
  const dic = (form.value.dic || '').trim()
  if (!dic) { duplicateDic.value = null; return }
  try {
    const res = await clientsApi.list({ q: dic, per_page: 5 })
    const match = res.data.find(c => (c.dic || '').trim() === dic)
    duplicateDic.value = match ? { id: match.id, name: match.company_name } : null
  } catch { /* tichý fail — jen pomocná hláška */ }
}

async function checkVies() {
  if (!form.value.dic) return
  viesLoading.value = true
  viesError.value = ''
  viesResult.value = null
  try {
    const result = await clientsApi.lookupVies(form.value.dic)
    viesResult.value = result
    // VIES: platné DIČ = registrovaný plátce DPH (autoritativní pro zahraniční EU).
    if (result.source !== 'error') form.value.is_vat_payer = result.valid
    if (result.valid) {
      // SK: DIČ = IČ DPH bez prefixu (#120) — předvyplnit, pokud ještě není.
      const vat = (result.vat_number || form.value.dic || '').toUpperCase().replace(/[\s-]/g, '')
      if (vat.startsWith('SK') && !form.value.tax_number) {
        form.value.tax_number = vat.slice(2)
      }
      if (result.name && !form.value.company_name) {
        form.value.company_name = result.name
      }
      if (result.country && !form.value.street) {
        form.value.country_iso2 = result.country
      }
      if (result.parsed && !form.value.street) {
        form.value.street = result.parsed.street
        form.value.city = result.parsed.city
        form.value.zip = result.parsed.zip
      }
    }
  } catch (e: any) {
    viesError.value = e?.response?.data?.error?.message || t('client.vies_lookup_failed')
  } finally {
    viesLoading.value = false
  }
}

/**
 * FR 2 (vendor bugreport 2026-08-06) — non-blocking upozornění, že karta se stejným
 * IČO/DIČ už existuje (typicky vznikne z mezery v DIČ nebo chybějící úvodní nuly
 * v IČO). Neblokuje uložení — jen dá obsluze šanci rozpoznat duplicitu hned.
 */
function warnDuplicateCandidates(candidates?: ClientDuplicateMatch[]) {
  for (const c of candidates ?? []) {
    toast.warning(t(c.archived ? 'client.duplicate_candidate_warning_archived' : 'client.duplicate_candidate_warning', { name: c.company_name }))
  }
}

/** Chybný tvar čísla v řadě klienta; do opravy nejde uložit. Období se posuzuje jen u vlastního přepsání. */
const numberingOptions = computed<NumberTemplateOptions>(() => ({ period: form.value.invoice_number_period || null }))
const numberingInvalid = computed(() =>
  [form.value.invoice_number_format, form.value.proforma_number_format, form.value.credit_note_number_format]
    .some((v) => numberTemplateState(t, v).invalid))

// Změna DIČ na kartě: doklady se starým DIČ se nabídnou k aktualizaci (nic se nemění samo).
const documentDic = ref<ClientDocumentDicPreview | null>(null)
let documentDicDone: (() => void) | null = null
async function offerDocumentDicSync(id: number, change: Client['_dic_change']): Promise<void> {
  if (!change?.old_dic || !change.new_dic) return
  try {
    const preview = await clientDocumentDicApi.preview(id, change.old_dic)
    if (preview.documents.length === 0) return
    documentDic.value = preview
    await new Promise<void>(resolve => { documentDicDone = resolve })
  } catch {
    // Nabídka je doplněk uložení karty, její chyba uložení nevrací.
  }
}
function closeDocumentDic(): void {
  documentDic.value = null
  documentDicDone?.()
  documentDicDone = null
}

async function submit() {
  if (blockDemoMutation()) return
  submitting.value = true
  error.value = ''
  errors.value = {}
  // Kontakty: vyřaď řádky bez e-mailu (rozpracované), pošli celé pole (replace-all).
  const payload: ClientPayload = {
    ...form.value,
    email_attach_isdoc: form.value.email_attach_isdoc ?? null,
    email_contacts: emailContacts.value
      .filter(c => (c.email || '').trim() !== '')
      .map(c => ({
        email: c.email.trim(),
        label: c.label || null,
        contact_name: c.contact_name || null,
        is_active: c.is_active,
        usages: c.usages,
      })),
  }
  if (stockEnabled.value && priceLevelsLoaded.value) payload.price_level_id = priceLevelId.value
  if (advanceAccountsEnabled.value && form.value.is_vendor) {
    payload.advance_paid_account_code = advanceAccounts.value.advance_paid_account_code.trim() || null
    payload.advance_paid_vat_account_code = advanceAccounts.value.advance_paid_vat_account_code.trim() || null
  }
  if (advanceAccountsEnabled.value && form.value.is_vendor) {
    payload.payable_account_code = settlementAccounts.value.payable_account_code.trim() || null
  }
  if (advanceAccountsEnabled.value && form.value.is_customer) {
    payload.receivable_account_code = settlementAccounts.value.receivable_account_code.trim() || null
  }
  try {
    if (isEdit.value && clientId.value) {
      const updated = await clientsApi.update(clientId.value, payload)
      await dimensionDefaults.value?.save(clientId.value)
      const backfilled = updated.expense_category_backfilled ?? 0
      if (backfilled > 0) {
        toast.success(t('client.default_expense_category_backfilled', { count: backfilled }))
      }
      const revBackfilled = updated.revenue_category_backfilled ?? 0
      if (revBackfilled > 0) {
        toast.success(t('client.default_revenue_category_backfilled', { count: revBackfilled }))
      }
      // Non-blocking varování ze serveru (IČO mod 11 / DIČ formát — audit 2026-07).
      for (const code of updated._warnings ?? []) {
        toast.warning(t(`client.warning.${code}`))
      }
      warnDuplicateCandidates(updated._duplicate_candidates)
      await offerDocumentDicSync(clientId.value, updated._dic_change)
      if (props.embedded) { emit('created', updated); return }
      unsaved?.markSaved()
      router.push(`/clients/${clientId.value}`)
    } else {
      const created = await clientsApi.create(payload)
      await dimensionDefaults.value?.save(created.id)
      for (const code of created._warnings ?? []) {
        toast.warning(t(`client.warning.${code}`))
      }
      warnDuplicateCandidates(created._duplicate_candidates)
      if (props.embedded) { emit('created', created); return }
      unsaved?.markSaved()
      router.push(`/clients/${created.id}`)
    }
  } catch (e: any) {
    const data = e?.response?.data?.error
    error.value = data?.message || t('errors.generic')
    if (data?.fields) {
      errors.value = data.fields
      if (data.fields.email_subject_format || data.fields.email_attachment_name_format || data.fields.email_attach_isdoc) {
        emailFormatOpen.value = true
      }
      if (data.fields.advance_paid_account_code || data.fields.advance_paid_vat_account_code) {
        advanceAccountsOpen.value = true
      }
      if (data.fields.payable_account_code || data.fields.receivable_account_code) {
        settlementAccountsOpen.value = true
      }
      // Uložit je na patě dlouhého formuláře, chybné pole bývá nahoře mimo
      // obraz — bez odskoku uživatel vidí jen „Validace selhala" (#120).
      // Hledá se uvnitř TOHOHLE formuláře: v embedded módu běží komponenta
      // v modálu nad jiným formulářem, takže dokumentový dotaz by mohl
      // odskočit na cizí chybu.
      // Bez `behavior: 'smooth'` schválně: plynulou animaci přeruší překreslení
      // formuláře a odskok skončí na půl cesty s chybou nad viewportem
      // (ověřeno v prohlížeči — zastavilo se 195 px nad cílem).
      await nextTick()
      formEl.value?.querySelector('[data-field-error]')?.scrollIntoView({ block: 'center' })
    }
  } finally {
    submitting.value = false
  }
}
if (!props.embedded) {
  useWindowTitle(
    () => form.value.company_name.trim() || personName.value || (isEdit.value ? t('client.edit_title') : t(form.value.is_vendor && !form.value.is_customer ? 'purchase_invoice.new_vendor' : 'client.new_title')),
    () => [form.value.is_customer ? t('client.is_customer_label') : null, form.value.is_vendor ? t('client.is_vendor_label') : null].filter(Boolean).join(', '),
  )
}
</script>

<template>
  <div :class="embedded ? '' : 'max-w-3xl'">
    <div v-if="!embedded" class="flex items-center justify-between mb-4">
      <h1 class="text-2xl font-semibold">
        {{ isEdit ? t('client.edit_title')
          : (route.query.role === 'vendor' ? t('purchase_invoice.new_vendor') : t('client.new_title')) }}
      </h1>
      <RouterLink to="/clients" class="text-sm text-neutral-600 hover:text-neutral-900">{{ t('client.back_to_list') }}</RouterLink>
    </div>

    <form ref="formEl" @submit.prevent="submit" autocomplete="off" class="bg-surface border border-neutral-200 rounded-lg shadow-sm">
      <div class="p-5 space-y-4">
        <!-- Lookup helpers -->
        <div class="bg-primary-50 border border-primary-200 rounded-md p-3">
          <div class="text-xs font-semibold text-primary-800 mb-2">{{ t('client.lookup_in_registries') }}</div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('client.ic') }}</label>
              <div class="flex gap-2">
                <input autocomplete="off" v-model="form.ic" :maxlength="isDomesticClient ? 8 : 20" :placeholder="isDomesticClient ? t('common.format_placeholder.ic') : ''"
                  @blur="checkDuplicateIc"
                  class="min-w-0 flex-1 h-9 px-3 border border-neutral-300 rounded-md font-mono text-sm max-md:h-10 max-md:text-base focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
                <button type="button" @click="loadFromAres" :disabled="!form.ic || aresLoading"
                  class="shrink-0 whitespace-nowrap px-3 h-9 text-sm max-md:h-10 max-md:px-4 bg-surface border border-primary-300 text-primary-700 rounded-md hover:bg-primary-100 disabled:opacity-50">
                  {{ aresLoading ? '…' : 'ARES' }}
                </button>
              </div>
              <p data-field-error v-if="errors.ic" class="text-xs text-danger-500 mt-1">{{ errors.ic[0] }}</p>
              <!-- Chyba ARES lookupu přímo u pole (#120) — ne v globálním erroru dole -->
              <p v-if="aresError" class="text-xs text-danger-500 mt-1">✗ {{ aresError }}</p>
              <p v-if="duplicateIc" class="text-xs text-warning-600 mt-1">
                ⚠ {{ t('client.duplicate_ic') }} <strong>{{ duplicateIc.name }}</strong>
                <RouterLink :to="`/clients/${duplicateIc.id}`" class="text-primary-700 hover:underline ml-1">{{ t('client.open_existing') }} →</RouterLink>
              </p>
            </div>
            <div>
              <!-- U SK klienta nese pole `dic` IČ DPH (s prefixem SK) — label dle země (#120) -->
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ isSkClient ? t('client.ic_dph') : t('client.dic') }}</label>
              <div class="flex gap-2">
                <input autocomplete="off" v-model="form.dic" :placeholder="isSkClient ? t('common.format_placeholder.ic_dph_sk') : t('common.format_placeholder.dic')"
                  @blur="checkDuplicateDic"
                  class="min-w-0 flex-1 h-9 px-3 border border-neutral-300 rounded-md font-mono text-sm max-md:h-10 max-md:text-base focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
                <button type="button" @click="checkVies" :disabled="!form.dic || viesLoading"
                  class="shrink-0 whitespace-nowrap px-3 h-9 text-sm max-md:h-10 max-md:px-4 bg-surface border border-primary-300 text-primary-700 rounded-md hover:bg-primary-100 disabled:opacity-50">
                  {{ viesLoading ? '…' : 'VIES' }}
                </button>
              </div>
              <!-- Chyba VIES lookupu přímo u pole (#120) -->
              <p v-if="viesError" class="text-xs text-danger-500 mt-1">✗ {{ viesError }}</p>
              <p v-if="duplicateDic" class="text-xs text-warning-600 mt-1">
                ⚠ {{ t('client.duplicate_dic') }} <strong>{{ duplicateDic.name }}</strong>
                <RouterLink :to="`/clients/${duplicateDic.id}`" class="text-primary-700 hover:underline ml-1">{{ t('client.open_existing') }} →</RouterLink>
              </p>
            </div>
            <!-- Národní daňové číslo (#120) — jen země z TAX_NUMBER_LABELS (SK/DE/AT/PL/HU) -->
            <div v-if="taxNumberLabel">
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ taxNumberLabel }}</label>
              <input autocomplete="off" v-model="form.tax_number" :placeholder="isSkClient ? t('common.format_placeholder.tax_number_sk') : ''"
                class="w-full h-9 px-3 border border-neutral-300 rounded-md font-mono text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
              <p class="text-xs text-neutral-500 mt-1">{{ isSkClient ? t('client.tax_number_hint_sk') : t('client.tax_number_hint') }}</p>
            </div>
          </div>
          <div v-if="viesResult" class="mt-2 text-xs">
            <span v-if="viesResult.valid" class="text-primary-700">✓ {{ t('client.dic_valid', { dic: t('client.dic'), name: viesResult.name }) }}</span>
            <span v-else class="text-danger-500">✗ {{ t('client.dic_invalid', { dic: t('client.dic') }) }}</span>
          </div>

          <!-- Plátcovství DPH (z ARES/VIES, editovatelné) + detaily z registru plátců DPH -->
          <div class="mt-3 flex flex-wrap items-center gap-4 pt-3 border-t border-neutral-100">
            <label class="inline-flex items-center gap-2 text-sm">
              <input v-model="form.is_vat_payer" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span :class="!form.is_vat_payer ? 'text-warning-700 font-medium' : ''">{{ t('client.vat_payer_label') }}</span>
            </label>
            <button v-if="form.dic" type="button" @click="loadVatPayerDetails" :disabled="vatInfoLoading"
              class="cursor-pointer px-3 h-9 text-sm border border-primary-500/40 rounded-md text-primary-700 hover:bg-primary-50 inline-flex items-center gap-1.5 disabled:opacity-50">
              <svg class="w-4 h-4 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/></svg>
              {{ vatInfoLoading ? t('common.loading') : t('client.vat_payer_details') }}
            </button>
          </div>

          <!-- Detaily plátce DPH (na vyžádání z registru plátců DPH / MFČR) -->
          <div v-if="vatInfoOpen" class="mt-3 bg-neutral-50 border border-neutral-200 rounded-lg p-4">
            <div class="flex items-center justify-between mb-2">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-neutral-500">{{ t('client.vat_payer_details') }}</h4>
              <button type="button" @click="vatInfoOpen = false" class="cursor-pointer text-neutral-400 hover:text-neutral-700 text-sm leading-none">✕</button>
            </div>
            <div v-if="vatInfoLoading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>
            <div v-else-if="vatInfoError" class="text-sm text-danger-500">{{ vatInfoError }}</div>
            <!-- Zahraniční EU DIČ → výsledek z VIES (#120) -->
            <template v-else-if="vatInfoVies">
              <div v-if="vatInfoVies.source === 'error'" class="text-sm text-warning-600">{{ t('client.vat_payer_vies_unavailable') }}</div>
              <div v-else-if="!vatInfoVies.valid" class="text-sm text-neutral-600">{{ t('client.vat_payer_vies_not_registered') }}</div>
              <div v-else class="space-y-2 text-sm">
                <div>
                  <span class="px-2 py-0.5 rounded bg-success-50 text-success-600 font-medium">{{ t('client.vat_payer_vies_registered') }}</span>
                </div>
                <div v-if="vatInfoVies.vat_number" class="font-mono text-neutral-900">{{ vatInfoVies.vat_number }}</div>
                <div v-if="vatInfoVies.name" class="text-neutral-900">{{ vatInfoVies.name }}</div>
                <div v-if="vatInfoVies.address" class="text-neutral-600 whitespace-pre-line">{{ vatInfoVies.address }}</div>
                <p class="text-xs text-neutral-400">{{ t('client.vat_payer_vies_source') }}</p>
              </div>
            </template>
            <template v-else-if="vatInfo">
              <div v-if="vatInfo.source === 'error'" class="text-sm text-warning-600">{{ t('client.vat_payer_unavailable') }}</div>
              <div v-else-if="!vatInfo.found" class="text-sm text-neutral-600">{{ t('client.vat_payer_not_registered') }}</div>
              <div v-else class="space-y-2 text-sm">
                <div class="flex items-center gap-2">
                  <span class="text-neutral-500">{{ t('client.vat_payer_reliability') }}:</span>
                  <span v-if="vatInfo.unreliable === true" class="px-2 py-0.5 rounded bg-danger-50 text-danger-600 font-medium">{{ t('client.vat_payer_unreliable') }}</span>
                  <span v-else-if="vatInfo.unreliable === false" class="px-2 py-0.5 rounded bg-success-50 text-success-600 font-medium">{{ t('client.vat_payer_reliable') }}</span>
                  <span v-else class="px-2 py-0.5 rounded bg-neutral-100 text-neutral-600">{{ t('client.vat_payer_unknown') }}</span>
                </div>
                <div>
                  <div class="text-neutral-500 mb-1">{{ t('client.vat_payer_accounts') }}:</div>
                  <ul v-if="vatInfo.accounts.length" class="space-y-0.5">
                    <li v-for="(a, i) in vatInfo.accounts" :key="i" class="font-mono text-neutral-900">{{ a.display }}</li>
                  </ul>
                  <div v-else class="text-neutral-500">{{ t('client.vat_payer_no_accounts') }}</div>
                </div>
                <p class="text-xs text-neutral-400">{{ t('client.vat_payer_source') }}</p>
              </div>
            </template>
          </div>
        </div>

        <!-- Drobný zákazník (#310) — karta jen se jménem a kontaktem. Server ji pak pustí
             jen na zjednodušený daňový doklad do limitu § 30 ZDPH. -->
        <div v-if="form.is_customer" class="rounded-md border border-neutral-200 p-3" data-test="client-simplified-only">
          <label class="flex items-center gap-2 text-sm font-medium text-neutral-700 cursor-pointer">
            <input v-model="form.simplified_only" type="checkbox" class="rounded border-neutral-300 text-primary-600"
              @change="onSimplifiedOnlyToggle" />
            <span>{{ t('client.simplified_only_label') }}</span>
          </label>
          <p class="text-xs text-neutral-500 mt-1 ml-6 max-md:cursor-pointer" :class="simplifiedHintOpen ? '' : 'max-md:line-clamp-2'"
            @click="simplifiedHintOpen = !simplifiedHintOpen">{{ t('client.simplified_only_hint') }}</p>
        </div>

        <!-- Základní -->
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.company_name') }}{{ personName ? '' : ' *' }}</label>
          <input autocomplete="off" v-model="form.company_name" :required="!personName" :placeholder="personName"
            class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
          <p data-field-error v-if="errors.company_name" class="text-xs text-danger-500 mt-1">{{ errors.company_name[0] }}</p>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="min-w-0">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.first_name') }}</label>
            <input autocomplete="off" v-model="form.first_name" maxlength="60"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p data-field-error v-if="errors.first_name" class="text-xs text-danger-500 mt-1">{{ errors.first_name[0] }}</p>
          </div>
          <div class="min-w-0">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.last_name') }}</label>
            <input autocomplete="off" v-model="form.last_name" maxlength="60"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p data-field-error v-if="errors.last_name" class="text-xs text-danger-500 mt-1">{{ errors.last_name[0] }}</p>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="min-w-0">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.main_email') }}{{ form.simplified_only ? ' *' : '' }}</label>
            <input autocomplete="off" v-model="form.main_email" type="email"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p data-field-error v-if="errors.main_email" class="text-xs text-danger-500 mt-1">{{ errors.main_email[0] }}</p>
          </div>
          <div class="min-w-0">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.phone') }}</label>
            <input autocomplete="off" v-model="form.phone"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p data-field-error v-if="errors.phone" class="text-xs text-danger-500 mt-1">{{ errors.phone[0] }}</p>
          </div>
          <p v-if="form.simplified_only" class="col-span-2 text-xs text-neutral-500 -mt-1">{{ t('client.simplified_only_contact_hint') }}</p>
        </div>

        <!-- E-mailové kontakty dle účelu (#86) — plný editor i embedded modal (faktura/new) -->
        <div class="border border-neutral-200 rounded-md p-3 space-y-3">
          <div class="flex items-center justify-between gap-2 flex-wrap">
            <div>
              <div class="text-sm font-medium text-neutral-700">{{ t('client.email_contacts.title') }}</div>
              <p class="text-xs text-neutral-500 mt-0.5">{{ t('client.email_contacts.hint') }}</p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <span v-if="emailContacts.length >= MAX_EMAIL_CONTACTS" class="text-xs text-neutral-400">
                {{ t('client.email_contacts.limit_reached', { max: MAX_EMAIL_CONTACTS }) }}
              </span>
              <button type="button" @click="addEmailContact(form.main_email)"
                v-if="form.main_email && !emailContacts.some(c => c.email === form.main_email)"
                :disabled="emailContacts.length >= MAX_EMAIL_CONTACTS"
                class="cursor-pointer h-8 px-2.5 text-xs border border-neutral-300 rounded-md text-neutral-600 hover:bg-neutral-50 disabled:opacity-50 disabled:cursor-not-allowed">
                {{ t('client.email_contacts.add_main') }}
              </button>
              <button type="button" @click="addEmailContact()"
                :disabled="emailContacts.length >= MAX_EMAIL_CONTACTS"
                class="cursor-pointer h-8 px-2.5 text-xs border border-primary-500/40 text-primary-700 rounded-md hover:bg-primary-50 font-medium disabled:opacity-50 disabled:cursor-not-allowed">
                + {{ t('client.email_contacts.add') }}
              </button>
            </div>
          </div>

          <div v-for="(c, idx) in emailContacts" :key="idx"
            :class="['rounded-md border p-3 space-y-2', c.is_active ? 'border-neutral-200 bg-neutral-50/50' : 'border-neutral-200 bg-neutral-100 opacity-60']">
            <div class="grid grid-cols-1 sm:grid-cols-[1fr_minmax(0,0.7fr)_minmax(0,0.7fr)_auto] gap-2 items-start">
              <input autocomplete="off" v-model="c.email" type="email" :placeholder="t('client.email_contacts.email_ph')"
                class="w-full h-9 px-2.5 border border-neutral-300 rounded-md text-sm bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
              <input autocomplete="off" v-model="c.contact_name" :placeholder="t('client.email_contacts.name_ph')"
                class="w-full h-9 px-2.5 border border-neutral-300 rounded-md text-sm bg-surface" />
              <input autocomplete="off" v-model="c.label" :placeholder="t('client.email_contacts.label_ph')"
                class="w-full h-9 px-2.5 border border-neutral-300 rounded-md text-sm bg-surface" />
              <button type="button" @click="removeEmailContact(idx)"
                class="cursor-pointer w-9 h-9 inline-flex items-center justify-center border border-danger-500/40 text-danger-500 hover:bg-danger-50 rounded-md text-lg leading-none shrink-0">×</button>
            </div>
            <div class="flex items-center gap-x-4 gap-y-2 flex-wrap text-sm">
              <label v-for="code in USAGE_CODES" :key="code" class="flex items-center gap-1.5 cursor-pointer">
                <input type="checkbox" :checked="hasUsage(c, code)" @change="toggleUsage(c, code)"
                  class="rounded border-neutral-300 text-primary-600" />
                <span class="text-neutral-700">{{ t(`client.email_contacts.usage.${code}`) }}</span>
              </label>
              <span class="grow"></span>
              <label class="flex items-center gap-1.5 text-xs text-neutral-600">
                {{ t('client.email_contacts.recipient_kind') }}
                <select :value="contactRecipient(c)" @change="setContactRecipient(c, ($event.target as HTMLSelectElement).value as any)"
                  class="h-8 px-1.5 border border-neutral-300 rounded-md bg-surface text-xs">
                  <option value="to">{{ t('client.email_contacts.kind_to') }}</option>
                  <option value="cc">{{ t('client.email_contacts.kind_cc') }}</option>
                  <option value="bcc">{{ t('client.email_contacts.kind_bcc') }}</option>
                </select>
              </label>
              <label class="flex items-center gap-1.5 text-xs text-neutral-600 cursor-pointer">
                <input type="checkbox" v-model="c.is_active" class="rounded border-neutral-300 text-primary-600" />
                {{ t('client.email_contacts.active') }}
              </label>
            </div>
          </div>

          <p v-if="emailContacts.some(c => c.is_active && c.email && c.usages.some(u => u.usage !== 'communication'))"
            class="text-xs text-warning-700 bg-warning-50 border border-warning-200 rounded-md px-2.5 py-1.5">
            {{ t('client.email_contacts.main_excluded_note') }}
          </p>
        </div>

        <p v-if="nonprofitMember && !form.simplified_only" class="text-xs text-neutral-500" data-test="client-nonprofit-member-hint">{{ t('client.nonprofit_member_address_hint') }}</p>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.street') }}{{ addressOptional ? '' : ' *' }}</label>
            <input autocomplete="off" v-model="form.street" :required="!addressOptional"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p data-field-error v-if="errors.street" class="text-xs text-danger-500 mt-1">{{ errors.street[0] }}</p>
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.zip') }}{{ addressOptional ? '' : ' *' }}</label>
            <input autocomplete="off" v-model="form.zip" :required="!addressOptional" maxlength="10"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p data-field-error v-if="errors.zip" class="text-xs text-danger-500 mt-1">{{ errors.zip[0] }}</p>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.city') }}{{ addressOptional ? '' : ' *' }}</label>
            <input autocomplete="off" v-model="form.city" :required="!addressOptional"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p data-field-error v-if="errors.city" class="text-xs text-danger-500 mt-1">{{ errors.city[0] }}</p>
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.country') }}</label>
            <select v-model="form.country_iso2"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
              <option v-for="c in countries" :key="c.iso2" :value="c.iso2">{{ locale === 'en' ? c.name_en : c.name_cs }}</option>
            </select>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.language') }}</label>
            <select v-model="form.language"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
              <option value="cs">Čeština</option>
              <option value="en">English</option>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.payment_due_label') }}</label>
            <div class="flex gap-2 items-center">
              <select v-model="clientDuePreset"
                class="flex-1 min-w-0 h-10 px-2 border border-neutral-300 rounded-md text-sm bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
                <option value="inherit">{{ t('client.payment_due_inherit', { default: supplierDueLabel }) }}</option>
                <option value="7">{{ t('client.payment_due_preset_7') }}</option>
                <option value="14">{{ t('client.payment_due_preset_14') }}</option>
                <option value="month">{{ t('client.payment_due_preset_month') }}</option>
                <option value="custom">{{ t('client.payment_due_preset_custom') }}</option>
              </select>
              <div v-if="clientDuePreset === 'custom'" class="flex items-center gap-1.5 shrink-0">
                <input autocomplete="off" v-model.number="form.payment_due_default" type="number" min="1" max="365"
                  class="w-20 h-10 px-2 border border-neutral-300 rounded-md text-sm font-mono focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
                <span class="text-xs text-neutral-500">{{ t('client.payment_due_custom_days_suffix') }}</span>
              </div>
            </div>
            <p v-if="clientDuePreset === 'month'" class="text-xs text-neutral-500 mt-1">{{ t('client.payment_due_month_hint') }}</p>
          </div>

          <!-- Předvolená forma úhrady (migrace 1128). Prázdné = „nemá názor" a doklad si
               nechá bankovní převod. Hlavní use case: dodavatel, kterému se platí inkasem
               (ČEZ, SIPO…) — nová faktura se pak sama vyřadí z platebních příkazů. -->
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('payment_method.vendor_default_label') }}</label>
            <select v-model="form.default_payment_method"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
              <option :value="null">{{ t('payment_method.vendor_default_none') }}</option>
              <option v-for="m in paymentMethodOptions" :key="m" :value="m">{{ t(`payment_method.${m}`) }}</option>
            </select>
            <p class="text-xs text-neutral-500 mt-1">{{ t('payment_method.vendor_default_hint') }}</p>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.currency_default') }}</label>
            <select v-model.number="form.currency_default_id"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
              <option v-for="c in currencies" :key="c.id" :value="c.id">{{ c.label }}</option>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.hourly_rate') }}</label>
            <input autocomplete="off" v-model.number="form.hourly_rate" type="number" step="0.000001" min="0" placeholder="0"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
            <p class="text-xs text-neutral-500 mt-1">{{ t('client.hourly_rate_hint') }}</p>
            <p data-field-error v-if="errors.hourly_rate" class="text-xs text-danger-500 mt-1">{{ errors.hourly_rate[0] }}</p>
          </div>
        </div>

        <div v-if="stockEnabled" data-test="client-price-level" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.price_level') }}</label>
            <select v-model="priceLevelId" :disabled="!priceLevelsLoaded"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none disabled:bg-neutral-100">
              <option :value="null">{{ t('client.price_level_default') }}</option>
              <option v-for="l in priceLevelOptions" :key="l.id" :value="l.id">{{ l.is_active ? l.name : t('client.price_level_inactive', { name: l.name }) }}</option>
              <option v-if="priceLevelId !== null && !priceLevelOptions.some(l => l.id === priceLevelId)" :value="priceLevelId">{{ priceLevelName ?? `#${priceLevelId}` }}</option>
            </select>
            <p data-field-error v-if="errors.price_level_id" class="text-xs text-danger-500 mt-1">{{ errors.price_level_id[0] }}</p>
          </div>
          <p class="text-xs text-neutral-500 sm:pt-7">{{ t('client.price_level_hint') }}</p>
        </div>

        <div class="space-y-2">
          <label class="flex items-center gap-2 text-sm">
            <input v-model="form.reverse_charge" type="checkbox" class="rounded border-neutral-300 text-primary-600"
              :disabled="form.simplified_only" />
            <span :class="form.simplified_only ? 'text-neutral-400' : ''">{{ t('client.reverse_charge') }}</span>
          </label>

          <!-- § 36a ZDPH / § 23 odst. 7 ZDP — spojená osoba. Typ vztahu se eviduje zvlášť,
               protože § 23/7 rozlišuje kapitálově spojené osoby (písm. a) od jinak
               spojených (písm. b) a doložení se u nich vede jinak. -->
          <div>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="form.related_party" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span>{{ t('client.related_party') }}</span>
            </label>
            <p class="text-xs text-neutral-500 mt-1 ml-6">{{ t('client.related_party_hint') }}</p>
            <div v-if="form.related_party" class="ml-6 mt-2 space-y-2">
              <select v-model="form.related_party_type"
                      class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
                <option value="capital">{{ t('client.related_party_types.capital') }}</option>
                <option value="otherwise">{{ t('client.related_party_types.otherwise') }}</option>
                <option value="close_person">{{ t('client.related_party_types.close_person') }}</option>
                <option value="employment">{{ t('client.related_party_types.employment') }}</option>
              </select>
              <input v-model="form.related_party_note" type="text"
                     :placeholder="t('client.related_party_note_placeholder')"
                     class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface" />
            </div>
          </div>
          <div>
            <label class="flex items-center gap-2 text-sm">
              <input v-model="form.auto_send_reminders" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span>{{ t('client.auto_send_reminders') }}</span>
            </label>
            <p class="text-xs text-neutral-500 mt-1 ml-6">{{ t('client.auto_send_reminders_hint') }}</p>
          </div>

          <!-- OSS: výchozí nastavení pro odběratele. Vědomě tu NENÍ „vždy OSS" ani
               výchozí země spotřeby — obojí by přebilo rozhodnutí o místě plnění,
               které stojí na sazbě, zemi odběratele a číselníku členských států. -->
          <div class="pt-3 border-t border-neutral-100">
            <p class="text-xs text-neutral-500 mb-2">{{ t('client.oss_section_hint') }}</p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.oss_mode') }}</label>
                <select v-model="form.oss_mode"
                        class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
                  <option value="auto">{{ t('client.oss_modes.auto') }}</option>
                  <option value="never">{{ t('client.oss_modes.never') }}</option>
                </select>
                <p class="text-xs text-neutral-500 mt-1">{{ t('client.oss_mode_hint') }}</p>
              </div>
              <div>
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.oss_default_supply_type') }}</label>
                <select v-model="form.oss_default_supply_type"
                        class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
                  <option :value="null">{{ t('client.oss_supply_types.auto') }}</option>
                  <option value="goods">{{ t('client.oss_supply_types.goods') }}</option>
                  <option value="services">{{ t('client.oss_supply_types.services') }}</option>
                </select>
                <p class="text-xs text-neutral-500 mt-1">{{ t('client.oss_default_supply_type_hint') }}</p>
              </div>
            </div>
          </div>
        </div>

        <!-- Role flagy: klient i dodavatel současně -->
        <div class="pt-3 border-t border-neutral-100">
          <p class="text-xs text-neutral-500 mb-2">{{ t('client.roles_hint') }}</p>
          <div class="flex flex-wrap gap-6">
            <label class="flex items-center gap-2 text-sm">
              <input
                v-model="form.is_customer"
                type="checkbox"
                :disabled="lockCustomer && form.is_customer"
                class="rounded border-neutral-300 text-primary-600 disabled:opacity-50"
              />
              <span>{{ t('client.is_customer_label') }}</span>
              <span v-if="lockCustomer" class="text-xs text-neutral-400 italic">
                ({{ t('client.locked_has_invoices') }})
              </span>
            </label>
            <label class="flex items-center gap-2 text-sm">
              <input
                v-model="form.is_vendor"
                type="checkbox"
                :disabled="lockVendor && form.is_vendor"
                class="rounded border-neutral-300 text-primary-600 disabled:opacity-50"
              />
              <span>{{ t('client.is_vendor_label') }}</span>
              <span v-if="lockVendor" class="text-xs text-neutral-400 italic">
                ({{ t('client.locked_has_purchases') }})
              </span>
            </label>
          </div>
          <p v-if="!form.is_customer && !form.is_vendor" class="text-xs text-danger-600 mt-1">
            {{ t('client.roles_required') }}
          </p>
          <label v-if="form.is_vendor" class="flex items-center gap-2 text-sm mt-3">
            <input v-model="form.is_fuel_station" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
            <span>{{ t('client.is_fuel_station_label') }}</span>
            <span class="text-xs text-neutral-400">{{ t('client.is_fuel_station_hint') }}</span>
          </label>
        </div>

        <!-- Výchozí kategorie nákladu (jen pro dodavatele) -->
        <div v-if="form.is_vendor" class="pt-3 border-t border-neutral-100">
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.default_expense_category') }}</label>
          <select v-model="form.default_expense_category_id"
            class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
            <option :value="null">— {{ t('client.default_expense_category_none') }} —</option>
            <option v-for="c in expenseCategories" :key="c.id" :value="c.id">
              {{ c.label }} ({{ c.code }})
            </option>
          </select>
          <p class="text-xs text-neutral-500 mt-1">{{ t('client.default_expense_category_hint') }}</p>
        </div>

        <!-- Účty poskytnutých záloh dodavatele (jen podvojné účetnictví) -->
        <details v-if="form.is_vendor && advanceAccountsEnabled" class="pt-3 border-t border-neutral-100" :open="advanceAccountsOpen"
          data-test="client-advance-accounts"
          @toggle="advanceAccountsOpen = ($event.target as HTMLDetailsElement).open">
          <summary class="cursor-pointer text-sm font-medium text-neutral-700">
            {{ t('client.advance_accounts_section') }}
          </summary>
          <p class="text-xs text-neutral-500 mt-1 mb-3">{{ t('client.advance_accounts_hint') }}</p>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label for="client-advance-paid-account" class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.advance_paid_account_code') }}</label>
              <ChartAccountSelect v-model="advanceAccounts.advance_paid_account_code" input-id="client-advance-paid-account"
                :accounts="advanceAccountOptions" placeholder="314" />
              <p class="text-xs text-neutral-500 mt-1">{{ t('client.advance_paid_account_code_hint') }}</p>
              <p data-field-error v-if="errors.advance_paid_account_code" class="text-xs text-danger-500 mt-1">{{ errors.advance_paid_account_code[0] }}</p>
            </div>
            <div>
              <label for="client-advance-paid-vat-account" class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.advance_paid_vat_account_code') }}</label>
              <ChartAccountSelect v-model="advanceAccounts.advance_paid_vat_account_code" input-id="client-advance-paid-vat-account"
                :accounts="advanceAccountOptions" placeholder="314" />
              <p class="text-xs text-neutral-500 mt-1">{{ t('client.advance_paid_vat_account_code_hint') }}</p>
              <p data-field-error v-if="errors.advance_paid_vat_account_code" class="text-xs text-danger-500 mt-1">{{ errors.advance_paid_vat_account_code[0] }}</p>
            </div>
          </div>
        </details>

        <!-- Účet závazku a pohledávky partnera (jen podvojné účetnictví) -->
        <details v-if="(form.is_vendor || form.is_customer) && advanceAccountsEnabled" class="pt-3 border-t border-neutral-100"
          :open="settlementAccountsOpen" data-test="client-settlement-accounts"
          @toggle="settlementAccountsOpen = ($event.target as HTMLDetailsElement).open">
          <summary class="cursor-pointer text-sm font-medium text-neutral-700">
            {{ t('client.settlement_accounts_section') }}
          </summary>
          <p class="text-xs text-neutral-500 mt-1 mb-3">{{ t('client.settlement_accounts_hint') }}</p>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div v-if="form.is_vendor">
              <label for="client-payable-account" class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.payable_account_code') }}</label>
              <ChartAccountSelect v-model="settlementAccounts.payable_account_code" input-id="client-payable-account"
                :accounts="payableAccountOptions" placeholder="321" />
              <p class="text-xs text-neutral-500 mt-1">{{ t('client.payable_account_code_hint') }}</p>
              <p data-field-error v-if="errors.payable_account_code" class="text-xs text-danger-500 mt-1">{{ errors.payable_account_code[0] }}</p>
            </div>
            <div v-if="form.is_customer">
              <label for="client-receivable-account" class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.receivable_account_code') }}</label>
              <ChartAccountSelect v-model="settlementAccounts.receivable_account_code" input-id="client-receivable-account"
                :accounts="receivableAccountOptions" placeholder="311" />
              <p class="text-xs text-neutral-500 mt-1">{{ t('client.receivable_account_code_hint') }}</p>
              <p data-field-error v-if="errors.receivable_account_code" class="text-xs text-danger-500 mt-1">{{ errors.receivable_account_code[0] }}</p>
            </div>
          </div>
        </details>

        <!-- Výchozí kategorie tržby (jen pro zákazníky) -->
        <div v-if="form.is_customer" class="pt-3 border-t border-neutral-100">
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.default_revenue_category') }}</label>
          <select v-model="form.default_revenue_category_id"
            class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
            <option :value="null">— {{ t('client.default_revenue_category_none') }} —</option>
            <option v-for="c in revenueCategories" :key="c.id" :value="c.id">
              {{ c.label }} ({{ c.code }})
            </option>
          </select>
          <p class="text-xs text-neutral-500 mt-1">{{ t('client.default_revenue_category_hint') }}</p>
        </div>

        <EntityDimensionDefaults ref="dimensionDefaults" entity="clients" :entity-id="clientId" />

        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.note') }}</label>
          <textarea autocomplete="off" v-model="form.note" rows="2"
            class="w-full px-3 py-2 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none"></textarea>
        </div>

        <div v-if="form.is_customer && brandingProfiles.length" class="pt-3 border-t border-neutral-100">
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('client.branding_profile') }}</label>
          <select v-model="form.default_branding_profile_id" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
            <option :value="null">{{ t('client.branding_profile_default') }}</option>
            <option v-for="profile in brandingProfiles" :key="profile.id" :value="profile.id">{{ profile.name }}</option>
          </select>
          <p class="text-xs text-neutral-500 mt-1">{{ t('client.branding_profile_hint') }}</p>
        </div>

        <!-- E-mail s fakturou podle klienta (#277) — předmět a název přiloženého PDF -->
        <details v-if="form.is_customer" class="pt-3 border-t border-neutral-100" :open="emailFormatOpen"
          @toggle="emailFormatOpen = ($event.target as HTMLDetailsElement).open">
          <summary class="cursor-pointer text-sm font-medium text-neutral-700">
            {{ t('client.email_format_section') }}
          </summary>
          <p class="text-xs text-neutral-500 mt-1 mb-3">{{ t('client.email_format_hint') }}</p>
          <div class="space-y-3">
            <div>
              <label for="client-email-attach-isdoc" class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.email_attach_isdoc') }}</label>
              <select id="client-email-attach-isdoc" v-model="form.email_attach_isdoc"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
                <option :value="null">{{ t('client.email_attach_isdoc_inherit') }}</option>
                <option :value="true">{{ t('client.email_attach_isdoc_yes') }}</option>
                <option :value="false">{{ t('client.email_attach_isdoc_no') }}</option>
              </select>
              <p class="text-xs text-neutral-500 mt-1">{{ t('client.email_attach_isdoc_hint') }}</p>
              <p data-field-error v-if="errors.email_attach_isdoc" class="text-xs text-danger-500 mt-1">{{ errors.email_attach_isdoc[0] }}</p>
            </div>
            <div>
              <label for="client-email-subject-format" class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.email_subject_format') }}</label>
              <input id="client-email-subject-format" v-model="form.email_subject_format" type="text" maxlength="200"
                :placeholder="CLIENT_EMAIL_DEFAULT_SUBJECT[emailFormatLocale]"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
              <p v-if="emailSubjectPreview" class="text-xs text-neutral-500 mt-1 break-all">{{ t('client.email_format_preview', { value: emailSubjectPreview }) }}</p>
              <p data-field-error v-if="errors.email_subject_format" class="text-xs text-danger-500 mt-1">{{ errors.email_subject_format[0] }}</p>
            </div>
            <div>
              <label for="client-email-attachment-name-format" class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.email_attachment_name_format') }}</label>
              <div class="flex items-center gap-2">
                <input id="client-email-attachment-name-format" v-model="form.email_attachment_name_format" type="text" maxlength="120"
                  :placeholder="CLIENT_EMAIL_DEFAULT_ATTACHMENT_NAME"
                  class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
                <span class="text-sm text-neutral-500 font-mono">.pdf</span>
              </div>
              <p v-if="emailAttachmentPreview" class="text-xs text-neutral-500 mt-1 break-all">{{ t('client.email_format_preview', { value: emailAttachmentPreview }) }}</p>
              <p data-field-error v-if="errors.email_attachment_name_format" class="text-xs text-danger-500 mt-1">{{ errors.email_attachment_name_format[0] }}</p>
            </div>
          </div>
          <p v-if="emailSubjectPreview || emailAttachmentPreview" class="text-xs text-neutral-500 mt-2">
            {{ t('client.email_format_sample', {
              vs: emailFormatSample.varsymbol,
              issued: formatDate(emailFormatSample.issueDate),
              taxed: formatDate(emailFormatSample.taxDate),
            }) }}
          </p>
          <p class="text-xs text-neutral-500 mt-2">{{ t('client.email_format_tokens_hint') }}</p>
        </details>

        <!-- Per-client číselná řada (volitelná) -->
        <details class="pt-3 border-t border-neutral-100" :open="!!(form.invoice_number_format || form.proforma_number_format || form.credit_note_number_format)">
          <summary class="cursor-pointer text-sm font-medium text-neutral-700">
            {{ t('client.numbering_section') }}
          </summary>
          <p class="text-xs text-neutral-500 mt-1 mb-3">{{ t('client.numbering_hint') }}</p>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.invoice_number_format') }}</label>
              <NumberTemplateInput v-model="form.invoice_number_format" :options="numberingOptions" placeholder="{YY}{CCCC}" input-class="h-10 px-3 rounded-md text-sm" />
              <!--
                Počítadlo vlastní řady klienta (issue #74) — jen u už uloženého klienta:
                endpoint míří na jeho id a na šablonu, kterou zná server.
              -->
              <InvoiceCounterField v-if="clientId" type="invoice" :template="form.invoice_number_format"
                :period="form.invoice_number_period" :client-id="clientId" />
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.proforma_number_format') }}</label>
              <NumberTemplateInput v-model="form.proforma_number_format" :options="numberingOptions" placeholder="9{YY}{CCCC}" input-class="h-10 px-3 rounded-md text-sm" />
              <InvoiceCounterField v-if="clientId" type="proforma" :template="form.proforma_number_format"
                :period="form.invoice_number_period" :client-id="clientId" />
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.credit_note_number_format') }}</label>
              <NumberTemplateInput v-model="form.credit_note_number_format" :options="numberingOptions" placeholder="" input-class="h-10 px-3 rounded-md text-sm" />
              <InvoiceCounterField v-if="clientId" type="credit_note" :template="form.credit_note_number_format"
                :period="form.invoice_number_period" :client-id="clientId" />
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('client.invoice_number_period') }}</label>
              <select v-model="form.invoice_number_period"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none">
                <option :value="null">{{ t('client.numbering_period_inherit') }}</option>
                <option value="year">{{ t('client.numbering_period_year') }}</option>
                <option value="month">{{ t('client.numbering_period_month') }}</option>
                <option value="none">{{ t('client.numbering_period_none') }}</option>
              </select>
            </div>
          </div>
          <p class="text-xs text-neutral-500 mt-2">{{ t('client.numbering_placeholders_hint') }}</p>
        </details>

        <div v-if="error" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
          {{ error }}
          <!-- Pojistka: chyba pole, které nemá vlastní místo ve formuláři, by
               jinak zmizela a zůstalo by jen „Validace selhala". -->
          <ul v-if="unplacedErrors.length" class="mt-1 list-disc pl-5">
            <li v-for="message in unplacedErrors" :key="message">{{ message }}</li>
          </ul>
        </div>
      </div>

      <div class="px-5 py-3 border-t border-neutral-200 bg-neutral-50 flex justify-end gap-3 rounded-b-lg">
        <button v-if="embedded" type="button" @click="emit('cancel')"
          class="px-4 h-10 border border-neutral-300 rounded-md text-neutral-700 hover:bg-surface text-sm font-medium">{{ t('common.cancel') }}</button>
        <RouterLink v-else to="/clients" class="px-4 h-10 leading-10 border border-neutral-300 rounded-md text-neutral-700 hover:bg-surface text-sm font-medium">{{ t('common.cancel') }}</RouterLink>
        <button type="submit" :disabled="submitting || numberingInvalid"
          class="px-5 h-10 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white text-sm font-medium rounded-md">
          {{ submitting ? t('common.saving') : (isEdit ? t('common.save') : t('common.create')) }}
        </button>
      </div>
    </form>
    <ClientDocumentDicDialog v-if="documentDic && clientId" :client-id="clientId" :preview="documentDic" @close="closeDocumentDic" />
  </div>
</template>
