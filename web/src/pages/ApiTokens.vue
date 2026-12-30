<script setup lang="ts">
import WriteTokensLicenseNotice from '@/components/settings/WriteTokensLicenseNotice.vue'
import { ref, onMounted, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { tokensApi, type ApiToken, type CreateTokenPayload, type CreateTokenResult, type TokenIpRule, type TokenRole } from '@/api/tokens'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useToast } from '@/composables/useToast'
import { authApi } from '@/api/auth'
import { getCredential, isWebAuthnAvailable, webAuthnErrorKey } from '@/security/webauthn'
import { takeSsoStepUpProof } from '@/security/oidc'
import SsoStepUpOption from '@/components/security/SsoStepUpOption.vue'
import { useSsoEnforcement } from '@/composables/useSsoEnforcement'
import EmptyState from '@/components/ui/EmptyState.vue'
import DateInput from '@/components/ui/DateInput.vue'

const { t } = useI18n()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const toast = useToast()

const list = ref<ApiToken[]>([])
const tokenRoles = ref<TokenRole[]>([])
const writeTokensCounted = ref(false)
const writeTokensReadOnlyFrom = ref<number | null>(null)
const loading = ref(false)
const error = ref('')

// Create modal state
const showCreate = ref(false)
const createBusy = ref(false)
const passkeyBusy = ref(false)
const createError = ref('')
const passkeyStepUpToken = ref('')
const passkeySupported = isWebAuthnAvailable()
// Proof z ověření účtem organizace jde stejným polem jako passkey proof.
const ssoProof = ref('')
const ssoVerified = computed(() => passkeyStepUpToken.value !== '' && passkeyStepUpToken.value === ssoProof.value)
const ssoEnforcement = useSsoEnforcement()
const { passwordAllowed, localFactorsAllowed } = ssoEnforcement
const form = ref({
  name: '',
  // Re-auth současným heslem — backend ho vyžaduje vždy (SEC-09 step-up).
  password: '',
  supplier_id: null as number | null,
  role_id: null as number | null,
  // Default least-privilege — sladěno s backendem (CreateTokenAction).
  scope: 'read' as 'read' | 'read_write',
  expires_at: '' as string,
  never_expires: false,
  // Least-privilege i tady: mzdovou evidenci podání token nedostane, dokud
  // ji člověk vědomě nezaškrtne.
  allow_payroll_submission_docs: false,
  allow_issued_invoice_edit: false,
  allow_system_write: false,
  totp_code: '',
})

// IP allowlist modal — prázdný seznam pravidel znamená „bez omezení",
// proto se počet drží i v řádku tabulky (jinak by nebylo poznat, které
// tokeny jsou zamčené na síť a které ne).
const ipToken = ref<ApiToken | null>(null)
const ipRules = ref<TokenIpRule[]>([])
const clientIp = ref('')
const clientIpPrivate = ref(false)
const ipBusy = ref(false)
const ipError = ref('')
const ipForm = ref({ cidr: '', note: '' })

// Created token reveal modal
const revealed = ref<CreateTokenResult | null>(null)
const copied = ref(false)
const confirmCopied = ref(false)

const issuedEditAvailable = computed(() => form.value.supplier_id !== null && form.value.scope === 'read_write')
// Plný zápis (#371): jen když ho instance povoluje, jen se zápisem; token bez vazby
// na firmu ho dostane jen od superadmina (CreateTokenAction).
const systemWriteInstance = ref(false)
const systemWriteAvailable = computed(() => systemWriteInstance.value && form.value.scope === 'read_write'
  && (form.value.supplier_id !== null || auth.user?.is_superadmin === true))

const needsTotp = computed(() => auth.user?.totp_enabled === true)
const canManageTokens = computed(() => auth.canWrite('profile.tokens'))
// Token bez expirace smí razit jen superadmin (CreateTokenAction) — ostatním
// volbu vůbec nenabízíme, ať nedostanou 403 až po step-up ověření.
const canNeverExpire = computed(() => auth.user?.is_superadmin === true)
const hasPasskey = computed(() =>
  auth.user?.mfa_methods?.includes('passkey') === true
  || (auth.user?.passkey_count ?? 0) > 0,
)
const needsStepUp = computed(() => needsTotp.value || hasPasskey.value)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const overview = await tokensApi.overview()
    list.value = overview.tokens
    tokenRoles.value = overview.roles ?? []
    writeTokensCounted.value = overview.writeTokensCounted
    writeTokensReadOnlyFrom.value = overview.writeTokensReadOnlyFrom ?? null
    systemWriteInstance.value = overview.systemWriteAvailable
  } catch (e: any) {
    error.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    loading.value = false
  }
}

function openCreate() {
  if (!canManageTokens.value) return
  form.value = {
    name: '',
    password: '',
    supplier_id: suppliers.currentSupplierId || null,
    role_id: null,
    scope: 'read',
    expires_at: '',
    never_expires: false,
    allow_payroll_submission_docs: false,
    allow_issued_invoice_edit: false,
    allow_system_write: false,
    totp_code: '',
  }
  createError.value = ''
  passkeyStepUpToken.value = ''
  showCreate.value = true
}

async function verifyWithPasskey() {
  if (!passkeySupported) return
  passkeyBusy.value = true
  createError.value = ''
  passkeyStepUpToken.value = ''
  try {
    const flow = await authApi.passkeyStepUpOptions('api_token.create')
    const credential = await getCredential(flow.public_key)
    passkeyStepUpToken.value = await authApi.passkeyStepUpVerify(
      flow.flow_token,
      'api_token.create',
      credential,
    )
    form.value.totp_code = ''
  } catch (e: any) {
    const ceremonyError = webAuthnErrorKey(e)
    createError.value = ceremonyError !== null
      ? t(ceremonyError)
      : e?.response?.data?.error?.message || t('api_tokens.passkey_failed')
  } finally {
    passkeyBusy.value = false
  }
}

function closeCreate() {
  if (createBusy.value || passkeyBusy.value) return
  passkeyStepUpToken.value = ''
  form.value.totp_code = ''
  showCreate.value = false
}

async function submitCreate() {
  if (!canManageTokens.value) return
  if (form.value.name.trim() === '') {
    createError.value = t('api_tokens.name_required')
    return
  }
  const hasValidTotp = needsTotp.value && /^\d{6}$/.test(form.value.totp_code)
  const enforcedMissing = ssoEnforcement.enforcedStepUpMissing(
    passkeyStepUpToken.value, ssoVerified.value, form.value.totp_code, needsTotp.value)
  if (enforcedMissing !== null) {
    if (enforcedMissing !== '') {
      createError.value = t(enforcedMissing)
      return
    }
  } else if (needsStepUp.value && !passkeyStepUpToken.value && !hasValidTotp) {
    createError.value = t('api_tokens.step_up_required')
    return
  }
  // Účet bez passkey i TOTP nemá čím udělat step-up — backend v takovém případě
  // vyžaduje re-auth heslem, ať na vydání tokenu nestačí samotná session.
  if (passwordAllowed.value && !needsStepUp.value && !passkeyStepUpToken.value && form.value.password === '') {
    createError.value = t('api_tokens.password_required')
    return
  }
  createBusy.value = true
  createError.value = ''
  const proof = passkeyStepUpToken.value
  try {
    const payload: CreateTokenPayload = {
      name: form.value.name.trim(),
      password: form.value.password,
      supplier_id: form.value.supplier_id,
      ...(form.value.role_id !== null
        ? { role_id: form.value.role_id }
        : {
            scope: form.value.scope,
            ...(auth.payrollModuleDisabled ? {} : { allow_payroll_submission_docs: form.value.allow_payroll_submission_docs }),
            allow_issued_invoice_edit: issuedEditAvailable.value && form.value.allow_issued_invoice_edit,
            allow_system_write: systemWriteAvailable.value && form.value.allow_system_write,
          }),
      // never_expires posíláme jen bez konkrétního data — backend jinak vrátí 400.
      expires_at: form.value.expires_at || null,
      never_expires: canNeverExpire.value && !form.value.expires_at && form.value.never_expires,
      totp_code: !proof && hasValidTotp ? form.value.totp_code : undefined,
      step_up_token: proof || undefined,
    }
    if (!passwordAllowed.value) {
      // Vynucené přihlášení přes organizaci: odejde jen proof, nikdy heslo ani holý TOTP kód.
      const reauth = await ssoEnforcement.reauthProof('api_token.create', {
        totp_code: payload.totp_code,
        step_up_token: payload.step_up_token,
      })
      delete payload.password
      payload.totp_code = undefined
      payload.step_up_token = reauth.step_up_token
    }
    const res = await tokensApi.create(payload)
    // Heslo nedržíme v paměti déle, než je nutné.
    form.value.password = ''
    passkeyStepUpToken.value = ''
    showCreate.value = false
    revealed.value = res
    confirmCopied.value = false
    copied.value = false
    await load()
  } catch (e: any) {
    // Server validuje supplier_id i expires_at ještě před spotřebou jednorázového
    // proofu, takže po jiné než step-up chybě zůstává passkey ověření platné —
    // nenutíme uživatele znovu sahat na klíč. TOTP kód je spotřebovaný vždy.
    if (e?.response?.data?.error?.code === 'step_up_proof_invalid') {
      passkeyStepUpToken.value = ''
    }
    form.value.totp_code = ''
    createError.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    createBusy.value = false
  }
}

async function copyToken() {
  if (!revealed.value) return
  try {
    await navigator.clipboard.writeText(revealed.value.token)
    copied.value = true
    toast.success(t('api_tokens.copied'))
  } catch {
    /* ignore — user can copy manually */
  }
}

function closeReveal() {
  if (!confirmCopied.value) return
  revealed.value = null
  confirmCopied.value = false
  copied.value = false
}

async function revoke(id: number, name: string) {
  if (!canManageTokens.value) return
  if (!confirm(t('api_tokens.confirm_revoke', { name }))) return
  try {
    await tokensApi.revoke(id)
    toast.success(t('api_tokens.revoked'))
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  }
}

/**
 * Trvalé smazání. Zrušený token zůstává v přehledu jako náhrobek a v api-logu
 * drží historii volání — mazání uklidí obojí, proto se ptáme jinak podle toho,
 * jestli token ještě žije.
 */
async function purge(tk: ApiToken) {
  if (!canManageTokens.value) return
  const stillLive = !tk.is_revoked && !tk.is_expired
  const question = stillLive
    ? t('api_tokens.confirm_delete_active', { name: tk.name })
    : t('api_tokens.confirm_delete', { name: tk.name })
  if (!confirm(question)) return
  try {
    await tokensApi.purge(tk.id)
    toast.success(t('api_tokens.deleted'))
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  }
}

/**
 * Volba „úhrady z tohoto klíče eviduje EET externí systém (e-shop)". Úhrada faktury
 * z tokenu bez okolností platby se pak jen zaznamená, MyÚčto ji do EET neodešle.
 */
async function toggleEetExternal(tk: ApiToken) {
  if (!canManageTokens.value) return
  const enabled = !tk.eet_external_by_default
  if (enabled && !confirm(t('api_tokens.eet_external_confirm', { name: tk.name }))) return
  try {
    await tokensApi.setEetExternal(tk.id, enabled)
    toast.success(t(enabled ? 'api_tokens.eet_external_enabled' : 'api_tokens.eet_external_disabled'))
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  }
}

async function openIps(tk: ApiToken) {
  ipToken.value = tk
  ipRules.value = []
  clientIp.value = ''
  clientIpPrivate.value = false
  ipError.value = ''
  ipForm.value = { cidr: '', note: '' }
  ipBusy.value = true
  try {
    const result = await tokensApi.listIps(tk.id)
    ipRules.value = result.rules
    clientIp.value = result.client_ip
    clientIpPrivate.value = result.client_ip_private
  } catch (e: any) {
    ipError.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    ipBusy.value = false
  }
}

function closeIps() {
  if (ipBusy.value) return
  ipToken.value = null
}

async function addIp() {
  const tk = ipToken.value
  if (!tk || ipForm.value.cidr.trim() === '') return
  ipBusy.value = true
  ipError.value = ''
  try {
    ipRules.value = await tokensApi.addIp(tk.id, ipForm.value.cidr.trim(), ipForm.value.note.trim())
    ipForm.value = { cidr: '', note: '' }
    // Počet v tabulce musí odpovídat hned — bez reloadu by řádek tvrdil,
    // že token pořád nemá žádné omezení.
    await load()
    syncIpToken()
  } catch (e: any) {
    ipError.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    ipBusy.value = false
  }
}

async function removeIp(ruleId: number) {
  const tk = ipToken.value
  if (!tk) return
  ipBusy.value = true
  ipError.value = ''
  try {
    ipRules.value = await tokensApi.deleteIp(tk.id, ruleId)
    await load()
    syncIpToken()
  } catch (e: any) {
    ipError.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    ipBusy.value = false
  }
}

/** Po reloadu seznamu drží modal ukazatel na čerstvý objekt tokenu. */
function syncIpToken() {
  if (!ipToken.value) return
  const fresh = list.value.find((x) => x.id === ipToken.value!.id)
  if (fresh) ipToken.value = fresh
}

const countedTokens = computed(() => list.value.filter(tk => tk.license_countable && !tk.is_revoked && !tk.is_expired))

function licenseReadOnly(tk: ApiToken): boolean {
  return writeTokensReadOnlyFrom.value !== null && writeTokensReadOnlyFrom.value * 1000 <= Date.now()
    && countedTokens.value.includes(tk)
}

function badgeClass(tk: ApiToken): string {
  if (tk.is_revoked) return 'bg-neutral-100 text-neutral-500'
  if (tk.is_expired || tk.supplier_blocked) return 'bg-warning-50 text-warning-600'
  return 'bg-success-50 text-success-600'
}

function statusLabel(tk: ApiToken): string {
  if (tk.is_revoked) return t('api_tokens.status_revoked')
  if (tk.is_expired) return t('api_tokens.status_expired')
  if (tk.supplier_blocked) return t('api_tokens.status_supplier_blocked')
  return t('api_tokens.status_active')
}

/** Token zablokované firmy MyEET jde zrušit i bez práva v jiné firmě (server to povolí). */
function canRevoke(tk: ApiToken): boolean {
  return !tk.is_revoked && (canManageTokens.value || tk.supplier_blocked === true)
}

function fmtTime(iso: string | null): string {
  if (!iso) return '—'
  return iso.replace('T', ' ').slice(0, 16)
}

onMounted(() => {
  void load()
  // Návrat z ověření přes účet organizace: formulář se otevře znovu s proofem,
  // vyplněné údaje se ale přesměrováním ztratily a uživatel je zadá znovu.
  const proof = takeSsoStepUpProof('api_token.create')
  if (proof && canManageTokens.value) {
    openCreate()
    passkeyStepUpToken.value = proof
    ssoProof.value = proof
    toast.info(t('sso.step_up_done'))
  }
})
</script>

<template>
  <div class="w-full">
    <div class="flex items-start justify-between mb-4">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('api_tokens.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('api_tokens.subtitle') }}</p>
      </div>
      <button
        v-if="canManageTokens"
        @click="openCreate" data-token-new
        class="cursor-pointer h-10 px-4 bg-primary-600 hover:bg-primary-700 text-white font-medium rounded-md"
      >
        + {{ t('api_tokens.new') }}
      </button>
    </div>

    <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-4 mb-4 text-sm text-neutral-700">
      <p>
        {{ t('api_tokens.intro') }}
        <a href="/api/docs" target="_blank" class="text-primary-600 hover:underline">{{ t('api_tokens.docs_link') }}</a>
      </p>
    </div>

    <div v-if="error" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 mb-3 text-sm text-danger-500">
      {{ error }}
    </div>

    <!-- Správce licence má stejné oznámení v liště nad každou stránkou. -->
    <WriteTokensLicenseNotice
      v-if="writeTokensReadOnlyFrom !== null && countedTokens.length && !auth.isSuperadmin" class="mb-4"
      :read-only-from="writeTokensReadOnlyFrom"
      :active="auth.license?.users_active ?? 0" :licensed="auth.license?.users_licensed ?? 0" :can-manage="false"
    />

    <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-neutral-600 text-xs uppercase">
          <tr>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_name') }}</th>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_prefix') }}</th>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_supplier') }}</th>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_scope') }}</th>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_ip') }}</th>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_last_used') }}</th>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_expires') }}</th>
            <th class="text-left px-3 py-2">{{ t('api_tokens.col_status') }}</th>
            <th class="text-right px-3 py-2">{{ t('common.actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <EmptyState v-if="!loading && list.length === 0" :colspan="9" icon="link" :title="t('api_tokens.empty')"/>
          <tr v-for="tk in list" :key="tk.id" class="border-t border-neutral-200">
            <td class="px-3 py-2 font-medium">{{ tk.name }}</td>
            <td class="px-3 py-2 font-mono text-xs text-neutral-600">{{ tk.prefix }}…</td>
            <td class="px-3 py-2 text-neutral-600">
              {{ tk.supplier_id === null ? t('api_tokens.supplier_all') : (tk.supplier_name || tk.supplier_company) }}
            </td>
            <td class="px-3 py-2">
              <div class="flex flex-wrap items-center gap-1">
                <span v-if="tk.role_id != null" class="px-2 py-0.5 rounded text-xs font-medium"
                  :class="tk.role_name ? 'bg-primary-100 text-primary-700' : 'bg-neutral-100 text-neutral-600'">
                  {{ tk.role_name ? t('api_tokens.role_badge', { name: tk.role_name }) : t('api_tokens.role_unavailable') }}
                </span>
                <span v-else class="px-2 py-0.5 rounded text-xs font-medium"
                  :class="tk.scope === 'read' ? 'bg-neutral-100 text-neutral-600' : 'bg-primary-100 text-primary-700'">
                  {{ tk.scope === 'read' ? t('api_tokens.scope_read') : t('api_tokens.scope_read_write') }}
                </span>
                <span v-if="licenseReadOnly(tk)" class="px-2 py-0.5 rounded text-xs font-medium bg-danger-50 text-danger-700"
                  :title="t('license.write_tokens_badge_hint')" data-token-license-read-only>
                  {{ t('license.write_tokens_badge') }}
                </span>
                <!-- Bez tohohle štítku nešlo z ničeho poznat, jestli token schopnost
                     opravdu dostal — a step-up větev ji přitom tiše zahazovala. -->
                <span v-if="!auth.payrollModuleDisabled && tk.allow_payroll_submission_docs"
                  class="px-2 py-0.5 rounded text-xs font-medium bg-warning-50 text-warning-600"
                  :title="t('api_tokens.payroll_docs_desc')">
                  {{ t('api_tokens.payroll_docs_badge') }}
                </span>
                <span v-if="systemWriteInstance && tk.allow_system_write" data-token-system-write-badge
                  class="px-2 py-0.5 rounded text-xs font-semibold bg-danger-50 text-danger-700 border border-danger-500/40 whitespace-nowrap"
                  :title="t('api_tokens.system_write_desc')">
                  {{ t('api_tokens.system_write_badge') }}
                </span>
                <span v-if="tk.allow_issued_invoice_edit" data-token-issued-edit-badge
                  class="px-2 py-0.5 rounded text-xs font-medium bg-warning-50 text-warning-600"
                  :title="t('api_tokens.issued_edit_desc')">
                  {{ t('api_tokens.issued_edit_badge') }}
                </span>
                <button v-if="canManageTokens && !tk.is_revoked && tk.scope === 'read_write'" type="button"
                  @click="toggleEetExternal(tk)" data-token-eet-external
                  class="cursor-pointer inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs font-medium border whitespace-nowrap"
                  :class="tk.eet_external_by_default
                    ? 'border-primary-500/40 bg-primary-50 text-primary-700'
                    : 'border-neutral-300 text-neutral-500 hover:bg-neutral-50'"
                  :title="t('api_tokens.eet_external_desc')">
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 14l2 2 4-4M7 3h10a2 2 0 0 1 2 2v16l-3-2-2 2-2-2-2 2-2-2-3 2V5a2 2 0 0 1 2-2z" />
                  </svg>
                  {{ tk.eet_external_by_default ? t('api_tokens.eet_external_on') : t('api_tokens.eet_external_off') }}
                </button>
              </div>
            </td>
            <td class="px-3 py-2">
              <button
                @click="openIps(tk)"
                class="cursor-pointer inline-flex items-center gap-1 px-2 py-0.5 rounded text-xs font-medium border whitespace-nowrap"
                :class="tk.ip_rule_count > 0
                  ? 'border-success-500/40 bg-success-50 text-success-600'
                  : 'border-neutral-300 text-neutral-500 hover:bg-neutral-50'"
                :title="t('api_tokens.ip_manage')"
              >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round"
                    d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2zm10-10V7a4 4 0 0 0-8 0v4h8z" />
                </svg>
                {{ tk.ip_rule_count > 0 ? tk.ip_rule_count : t('api_tokens.ip_none') }}
              </button>
            </td>
            <td class="px-3 py-2 text-neutral-500">{{ fmtTime(tk.last_used_at) }}</td>
            <td class="px-3 py-2 text-neutral-500">{{ tk.expires_at ? fmtTime(tk.expires_at) : t('api_tokens.expires_never') }}</td>
            <td class="px-3 py-2">
              <span class="px-2 py-0.5 rounded text-xs font-medium" :class="badgeClass(tk)" data-token-status
                :title="tk.supplier_blocked && !tk.is_revoked ? t('api_tokens.supplier_blocked_hint') : undefined">{{ statusLabel(tk) }}</span>
            </td>
            <td class="px-3 py-2 text-right whitespace-nowrap">
              <button
                v-if="canRevoke(tk)"
                data-token-revoke
                @click="revoke(tk.id, tk.name)"
                class="cursor-pointer text-danger-500 hover:text-danger-600 text-sm"
              >
                {{ t('api_tokens.revoke') }}
              </button>
              <!-- Zrušení odřízne přístup, mazání navíc zahodí i záznam o tom,
                   že token existoval. Dvě různé věci, dvě tlačítka. -->
              <button
                v-if="canManageTokens"
                @click="purge(tk)"
                data-token-delete
                class="cursor-pointer text-neutral-500 hover:text-danger-600 text-sm ml-3"
                :title="t('api_tokens.delete_hint')"
              >
                {{ t('api_tokens.delete') }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- IP allowlist modal -->
    <div v-if="ipToken" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div class="bg-surface rounded-lg shadow-xl max-w-lg w-full p-6">
        <h2 class="text-xl font-semibold mb-1">{{ t('api_tokens.ip_title') }}</h2>
        <p class="text-sm text-neutral-500 mb-3">{{ ipToken.name }}</p>

        <div class="rounded-md border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm text-neutral-700 mb-3">
          {{ t('api_tokens.ip_intro') }}
        </div>

        <div v-if="clientIp" class="rounded-md border px-3 py-2 text-sm mb-3"
          :class="clientIpPrivate ? 'border-warning-500/40 bg-warning-50 text-warning-700' : 'border-neutral-200 bg-neutral-50 text-neutral-700'">
          <p>{{ t('api_tokens.ip_current') }} <code class="font-mono break-all">{{ clientIp }}</code></p>
          <p class="mt-1 text-xs">{{ t('api_tokens.ip_current_hint') }}</p>
          <template v-if="clientIpPrivate">
            <p class="mt-2">{{ t('api_tokens.ip_private_warning') }}</p>
            <a href="/manual?ch=101_Bezpecnost#dodavany-docker-image" target="_blank" rel="noopener" class="mt-1 inline-block underline">
              {{ t('api_tokens.ip_proxy_docs') }}
            </a>
          </template>
        </div>

        <EmptyState v-if="ipRules.length === 0" dense icon="lock" accent="neutral" :title="t('api_tokens.ip_empty')"/>
        <ul v-else class="divide-y divide-neutral-200 border border-neutral-200 rounded-md mb-3">
          <li v-for="r in ipRules" :key="r.id" class="flex items-center justify-between gap-3 px-3 py-2">
            <div class="min-w-0">
              <code class="text-sm font-mono">{{ r.cidr }}</code>
              <span v-if="r.note" class="block text-xs text-neutral-500 truncate">{{ r.note }}</span>
            </div>
            <button @click="removeIp(r.id)" :disabled="ipBusy"
              class="cursor-pointer text-danger-500 hover:text-danger-600 text-sm whitespace-nowrap disabled:text-neutral-400">
              {{ t('api_tokens.ip_remove') }}
            </button>
          </li>
        </ul>

        <div class="flex flex-wrap items-end gap-2">
          <label class="block text-sm flex-1 min-w-[12rem]">
            <span class="text-neutral-700 font-medium">{{ t('api_tokens.ip_address') }}</span>
            <input v-model="ipForm.cidr" type="text" maxlength="64"
              :placeholder="t('api_tokens.ip_placeholder')"
              @keyup.enter="addIp"
              class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md font-mono text-sm" />
          </label>
          <label class="block text-sm flex-1 min-w-[10rem]">
            <span class="text-neutral-700 font-medium">{{ t('api_tokens.ip_note') }}</span>
            <input v-model="ipForm.note" type="text" maxlength="255"
              class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md" />
          </label>
          <button @click="addIp" :disabled="ipBusy || ipForm.cidr.trim() === ''"
            class="cursor-pointer h-10 px-4 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md whitespace-nowrap">
            {{ t('api_tokens.ip_add') }}
          </button>
        </div>
        <p class="text-xs text-neutral-500 mt-1">{{ t('api_tokens.ip_hint') }}</p>

        <div v-if="ipError"
          class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
          {{ ipError }}
        </div>

        <div class="mt-5 flex justify-end">
          <button @click="closeIps" :disabled="ipBusy"
            class="cursor-pointer h-10 px-4 border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">
            {{ t('common.close') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Create modal -->
    <div v-if="showCreate" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div class="bg-surface rounded-lg shadow-xl max-w-md w-full p-6">
        <h2 class="text-xl font-semibold mb-4">{{ t('api_tokens.new') }}</h2>

        <div class="space-y-3">
          <label class="block text-sm">
            <span class="text-neutral-700 font-medium">{{ t('api_tokens.col_name') }}</span>
            <input v-model="form.name" type="text" maxlength="100"
              :placeholder="t('api_tokens.name_placeholder')"
              class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md" />
          </label>

          <label class="block text-sm">
            <span class="text-neutral-700 font-medium">{{ t('api_tokens.col_supplier') }}</span>
            <select v-model="form.supplier_id"
              class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
              <option :value="null">{{ t('api_tokens.supplier_all') }}</option>
              <option v-for="s in suppliers.availableSuppliers" :key="s.id" :value="s.id">{{ s.company_name }}</option>
            </select>
            <p class="text-xs text-neutral-500 mt-1">{{ t('api_tokens.supplier_hint') }}</p>
          </label>

          <label v-if="tokenRoles.length > 0" class="block text-sm">
            <span class="text-neutral-700 font-medium">{{ t('api_tokens.role_label') }}</span>
            <select v-model="form.role_id" class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface"
              data-token-role>
              <option :value="null">{{ t('api_tokens.role_default') }}</option>
              <option v-for="role in tokenRoles" :key="role.id" :value="role.id">{{ role.name }}</option>
            </select>
            <p v-if="form.role_id !== null" class="text-xs text-neutral-500 mt-1">{{ t('api_tokens.role_hint') }}</p>
          </label>

          <fieldset v-if="form.role_id === null" class="block text-sm">
            <legend class="text-neutral-700 font-medium mb-1">{{ t('api_tokens.col_scope') }}</legend>
            <div class="space-y-1">
              <label class="flex items-start gap-2">
                <input type="radio" name="token-scope" v-model="form.scope" value="read" class="mt-0.5" />
                <span>
                  <strong>{{ t('api_tokens.scope_read') }}</strong>
                  <span class="text-neutral-500"> - {{ t('api_tokens.scope_read_desc') }}</span>
                </span>
              </label>
              <label class="flex items-start gap-2">
                <input type="radio" name="token-scope" v-model="form.scope" value="read_write" class="mt-0.5" />
                <span>
                  <strong>{{ t('api_tokens.scope_read_write') }}</strong>
                  <span class="text-neutral-500"> - {{ t('api_tokens.scope_read_write_desc') }}</span>
                </span>
              </label>
            </div>
          </fieldset>

          <p v-if="writeTokensCounted && (form.scope === 'read_write' || form.role_id !== null)"
            class="text-xs text-neutral-600" data-token-seat-hint>
            {{ t(form.supplier_id === null ? 'api_tokens.seat_all' : 'api_tokens.seat_company') }}
          </p>

          <!-- ⚠️ Jediná mzdová evidence, kterou jde tokenu odemknout. Zdravotní
               údaje, exekuce, insolvence a výplatní pásky zůstávají jen pro
               přihlášenou relaci a tímhle se odemknout nedají. -->
          <label v-if="form.role_id === null && !auth.payrollModuleDisabled" class="flex items-start gap-2 text-sm">
            <input type="checkbox" v-model="form.allow_payroll_submission_docs" class="mt-0.5" data-token-payroll-docs />
            <span>
              <strong>{{ t('api_tokens.payroll_docs') }}</strong>
              <span class="text-neutral-500"> - {{ t('api_tokens.payroll_docs_desc') }}</span>
            </span>
          </label>

          <div v-if="form.role_id === null" class="text-sm">
            <label class="flex items-start gap-2" :class="issuedEditAvailable ? '' : 'opacity-60'">
              <input type="checkbox" v-model="form.allow_issued_invoice_edit" :disabled="!issuedEditAvailable"
                class="mt-0.5" data-token-issued-edit />
              <span>
                <strong>{{ t('api_tokens.issued_edit') }}</strong>
                <span class="text-neutral-500"> - {{ t('api_tokens.issued_edit_desc') }}</span>
                <span v-if="!issuedEditAvailable" class="block text-xs text-neutral-500">{{ t('api_tokens.issued_edit_unavailable') }}</span>
              </span>
            </label>
            <p v-if="issuedEditAvailable && form.allow_issued_invoice_edit" data-token-issued-edit-warning
              class="mt-2 rounded-md border border-warning-500/40 bg-warning-50 p-2 text-xs text-warning-700">
              {{ t('api_tokens.issued_edit_warning') }}
            </p>
          </div>

          <div v-if="form.role_id === null && systemWriteInstance" class="text-sm">
            <label class="flex items-start gap-2" :class="systemWriteAvailable ? '' : 'opacity-60'">
              <input type="checkbox" v-model="form.allow_system_write" :disabled="!systemWriteAvailable"
                class="mt-0.5" data-token-system-write />
              <span>
                <strong>{{ t('api_tokens.system_write') }}</strong>
                <span class="text-neutral-500"> - {{ t('api_tokens.system_write_desc') }}</span>
                <span v-if="!systemWriteAvailable" class="block text-xs text-neutral-500">{{ t('api_tokens.system_write_unavailable') }}</span>
              </span>
            </label>
            <p v-if="systemWriteAvailable && form.allow_system_write" data-token-system-write-warning
              class="mt-2 rounded-md border border-danger-500/40 bg-danger-50 p-2 text-xs text-danger-700">
              {{ t('api_tokens.system_write_warning') }}
            </p>
          </div>

          <label class="block text-sm">
            <span class="text-neutral-700 font-medium">{{ t('api_tokens.col_expires') }} <span class="text-neutral-400">{{ t('common.optional') }}</span></span>
            <DateInput v-model="form.expires_at" :disabled="form.never_expires"
              class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md disabled:bg-neutral-100" />
            <p class="text-xs text-neutral-500 mt-1">{{ t('api_tokens.expires_hint') }}</p>
          </label>

          <label v-if="canNeverExpire" class="flex items-start gap-2 text-sm">
            <input type="checkbox" v-model="form.never_expires" :disabled="form.expires_at !== ''" class="mt-0.5" />
            <span>
              {{ t('api_tokens.never_expires') }}
              <span class="block text-xs text-neutral-500">{{ t('api_tokens.never_expires_hint') }}</span>
            </span>
          </label>

          <!-- Účet s passkey nebo TOTP se prokáže step-upem; heslo se ptá jen tam,
               kde uživatel žádný silný faktor nemá (jinak by session stačila sama). -->
          <label v-if="passwordAllowed && !needsStepUp && !passkeyStepUpToken" class="block text-sm">
            <span class="text-neutral-700 font-medium">{{ t('api_tokens.password') }}</span>
            <input v-model="form.password" type="password" autocomplete="current-password"
              class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md" />
            <p class="text-xs text-neutral-500 mt-1">{{ t('api_tokens.password_hint') }}</p>
          </label>

          <div v-if="localFactorsAllowed && hasPasskey" class="rounded-md border border-neutral-200 bg-neutral-50 p-3">
            <p class="text-sm text-neutral-700 mb-2">{{ t('api_tokens.step_up_hint') }}</p>
            <div v-if="passkeyStepUpToken"
              class="text-sm font-medium text-success-600">
              ✓ {{ t('api_tokens.passkey_verified') }}
            </div>
            <button v-else-if="passkeySupported" type="button" @click="verifyWithPasskey" :disabled="passkeyBusy || createBusy"
              class="cursor-pointer h-10 px-4 border border-primary-600 text-primary-700 hover:bg-primary-50 disabled:border-neutral-300 disabled:text-neutral-400 rounded-md font-medium">
              {{ passkeyBusy ? t('auth.passkey_verifying') : t('api_tokens.verify_passkey') }}
            </button>
            <p v-else class="text-sm text-warning-700">{{ t('api_tokens.passkey_unsupported') }}</p>
          </div>

          <label v-if="localFactorsAllowed && needsTotp && !passkeyStepUpToken" class="block text-sm">
            <span class="text-neutral-700 font-medium">{{ t('auth.totp_code') }}</span>
            <input v-model="form.totp_code" type="text" inputmode="numeric" maxlength="6" pattern="\d{6}"
              placeholder="000000"
              class="mt-1 w-full h-10 px-3 border border-neutral-300 rounded-md font-mono text-lg tracking-widest text-center" />
            <p class="text-xs text-neutral-500 mt-1">{{ t('api_tokens.totp_hint') }}</p>
          </label>

          <div v-if="passkeyStepUpToken && (!hasPasskey || !localFactorsAllowed)" class="text-sm font-medium text-success-600">
            ✓ {{ t('sso.step_up_verified') }}
          </div>
          <SsoStepUpOption v-else-if="!passkeyStepUpToken" operation="api_token.create" :disabled="createBusy || passkeyBusy"
            @verified="(proof: string) => { passkeyStepUpToken = proof; ssoProof = proof }" />
        </div>

        <div v-if="createError"
          class="mt-3 rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
          {{ createError }}
        </div>

        <div class="mt-5 flex justify-end gap-2">
          <button @click="closeCreate" :disabled="createBusy || passkeyBusy"
            class="cursor-pointer h-10 px-4 border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">
            {{ t('common.cancel') }}
          </button>
          <button @click="submitCreate" data-token-submit :disabled="createBusy || passkeyBusy || (ssoEnforcement.strong.value && !ssoVerified)"
            class="cursor-pointer h-10 px-4 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md">
            {{ createBusy ? '…' : t('api_tokens.create') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Reveal modal — plaintext shown ONCE -->
    <div v-if="revealed" class="fixed inset-0 bg-black/60 flex items-center justify-center z-50 p-4">
      <div class="bg-surface rounded-lg shadow-xl max-w-lg w-full p-6">
        <h2 class="text-xl font-semibold mb-2 text-success-600">{{ t('api_tokens.created_title') }}</h2>
        <p class="text-sm text-warning-600 font-medium mb-3">⚠ {{ t('api_tokens.created_warning') }}</p>

        <div class="bg-neutral-900 text-neutral-100 rounded-md p-3 font-mono text-sm break-all select-all">
          {{ revealed.token }}
        </div>

        <button @click="copyToken"
          class="mt-3 cursor-pointer h-9 px-3 bg-primary-600 hover:bg-primary-700 text-white text-sm rounded-md">
          {{ copied ? '✓ ' + t('api_tokens.copied') : t('api_tokens.copy') }}
        </button>

        <label class="mt-4 flex items-start gap-2 text-sm">
          <input type="checkbox" v-model="confirmCopied" class="mt-0.5" />
          <span>{{ t('api_tokens.created_confirm') }}</span>
        </label>

        <div class="mt-4 flex justify-end">
          <button @click="closeReveal" :disabled="!confirmCopied"
            class="cursor-pointer h-10 px-4 bg-neutral-700 hover:bg-neutral-800 disabled:bg-neutral-300 text-neutral-50 font-medium rounded-md">
            {{ t('common.close') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
