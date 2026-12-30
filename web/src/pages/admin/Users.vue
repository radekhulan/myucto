<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { adminApi, type AdminSupplierSearchItem, type AdminUser, type UserSupplierAssignment } from '@/api/admin'
import { rolesApi, type RoleListItem } from '@/api/roles'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import UserExternalIdentitiesAdmin from '@/components/settings/UserExternalIdentitiesAdmin.vue'
import UserMfaResetAdmin from '@/components/settings/UserMfaResetAdmin.vue'
import ActiveSessions from '@/components/security/ActiveSessions.vue'
import LicenseUsageOverview from '@/components/settings/LicenseUsageOverview.vue'
import { useSsoEnforcement } from '@/composables/useSsoEnforcement'
import { formatDateTime } from '@/composables/useFormat'
import { userInitials } from '@/utils/navigationLayout'

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
// Identity cizích účtů spravuje jen superadmin (canManageExternalIdentities).
const ssoEnabled = computed(() => auth.isSuperadmin && (auth.setupStatus?.sso_providers ?? []).length > 0)
const { passwordAllowed, enforced: ssoEnforced, localFactorsAllowed } = useSsoEnforcement()

/**
 * Limit aktivních účtů je varování: správce může stále založit účet
 * s předdefinovanou rolí Pouze pro čtení, která licenční místo nečerpá.
 */
const seatWarning = computed(() => {
  if (auth.newUserBlocked === 'no_license') return t('users.seat_blocked_no_license')
  if (auth.newUserBlocked === 'seat_limit') return t('users.seat_blocked_limit')
  return ''
})
const route = useRoute() as ReturnType<typeof useRoute> | undefined
const tab = ref<'users' | 'sessions' | 'licence'>('users')
const USER_TABS = [
  { key: 'users', label: 'users.title', icon: ICONS.user },
  { key: 'sessions', label: 'user_sessions.title', icon: ICONS.lock },
  { key: 'licence', label: 'users.licence.title', icon: ICONS.key },
] as const

// Upozornění na překročenou licenci odkazuje rovnou na přehled míst (?tab=licence).
watch(() => route?.query?.tab, (value) => {
  const wanted = USER_TABS.find(item => item.key === value)
  if (wanted) tab.value = wanted.key
}, { immediate: true })

/** Šipky vlevo a vpravo přepínají záložky (WAI-ARIA tabs). */
function onTabKey(event: KeyboardEvent) {
  if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return
  event.preventDefault()
  const index = USER_TABS.findIndex(item => item.key === tab.value)
  const next = USER_TABS[(index + (event.key === 'ArrowRight' ? 1 : USER_TABS.length - 1)) % USER_TABS.length]
  tab.value = next.key
  const list = (event.currentTarget as HTMLElement | null)?.parentElement
  void nextTick(() => list?.querySelector<HTMLElement>(`[data-tab="${next.key}"]`)?.focus())
}
const users = ref<AdminUser[]>([])
const roles = ref<RoleListItem[]>([])
const loading = ref(false)
const showForm = ref(false)
const saving = ref(false)
const deletingUserId = ref<number | null>(null)
const error = ref('')
const supplierQuery = ref('')
const supplierResults = ref<AdminSupplierSearchItem[]>([])
const supplierSearching = ref(false)
const supplierSearchOpen = ref(false)
const supplierCursor = ref<string | null>(null)
const assignments = ref<Array<UserSupplierAssignment & { role_id: number | null }>>([])
let searchTimer: ReturnType<typeof setTimeout> | undefined
let supplierSearchGeneration = 0

const sendingLink = ref(false)
const linkSent = ref(false)
/** Účet vznikl, ale pozvánka neodešla — bez odkazu se do něj nikdo nedostane. */
const inviteFailed = ref(false)

const form = reactive({ id: null as number | null, email: '', name: '', role_id: 0, locale: 'cs' as 'cs' | 'en', is_active: true, password: '' })
const selectedRole = computed(() => roles.value.find(r => r.id === form.role_id) ?? null)
const compatibleRoles = computed(() => roles.value.filter(r => r.is_active && r.role_type === selectedRole.value?.role_type && r.role_type !== 'superadmin'))
const selectedIsInstanceAdmin = computed(() => selectedRole.value?.role_type === 'instance_admin')
const technicalAllSuppliers = ref(false)
const selectedIsSuperadmin = computed(() => selectedRole.value?.system_key === 'superadmin')
/**
 * Ne-superadmin BEZ přiřazené firmy je na backendu fail-closed (SupplierAccessResolver
 * vrátí denied → /me pošle prázdná práva), takže se do aplikace vůbec nedostane.
 * Dřív to bylo jen měkké varování a uložit šlo — vznikl tak uživatel, který se přihlásí
 * a nic neuvidí. Proto tvrdá podmínka: bez firmy nejde uložit.
 */
const supplierRequired = computed(() => !selectedIsSuperadmin.value && !selectedIsInstanceAdmin.value && assignments.value.length === 0)
const activeSuperadminCount = computed(() => users.value.filter(u => u.is_active && (u.is_superadmin || u.role.system_key === 'superadmin')).length)
const isLastActiveSuperadmin = (user: AdminUser | undefined): boolean => !!user?.is_active
  && (user.is_superadmin || user.role.system_key === 'superadmin')
  && activeSuperadminCount.value <= 1
const editingLastActiveSuperadmin = computed(() => isLastActiveSuperadmin(users.value.find(u => u.id === form.id)))

async function load() {
  loading.value = true
  try { ;[users.value, roles.value] = await Promise.all([adminApi.listUsers(), rolesApi.list()]) }
  finally { loading.value = false }
}

function resetSupplierSearch() {
  clearTimeout(searchTimer)
  supplierSearchGeneration++
  supplierQuery.value = ''
  supplierResults.value = []
  supplierSearching.value = false
  supplierCursor.value = null
  supplierSearchOpen.value = false
}

function openCreate() {
  linkSent.value = false
  inviteFailed.value = false
  resetSupplierSearch()
  const initial = roles.value.find(r => r.is_active && r.role_type === 'staff' && r.system_key !== 'superadmin') ?? roles.value.find(r => r.is_active)
  Object.assign(form, { id: null, email: '', name: '', role_id: initial?.id ?? 0, locale: 'cs', is_active: true, password: '' })
  assignments.value = []
  technicalAllSuppliers.value = false
  showForm.value = true
}

async function openEdit(user: AdminUser) {
  linkSent.value = false
  inviteFailed.value = false
  resetSupplierSearch()
  Object.assign(form, { id: user.id, email: user.email, name: user.name, role_id: user.role_id || user.role.id, locale: user.locale, is_active: user.is_active, password: '' })
  technicalAllSuppliers.value = false
  if (user.role.type === 'instance_admin') {
    const scope = await adminApi.getTechnicalSuppliers(user.id)
    technicalAllSuppliers.value = scope.all_suppliers
    assignments.value = scope.suppliers.map(supplier => ({ ...supplier, ic: null, role_id: null, effective_role: user.role }))
  } else {
    assignments.value = user.is_superadmin ? [] : (await adminApi.listUserSuppliers(user.id)).map(a => ({ ...a, role_id: a.role_id }))
  }
  showForm.value = true
}

async function searchSuppliers(query: string, append: boolean) {
  const normalizedQuery = query.trim()
  if (normalizedQuery.length === 1 && !/^\d$/.test(normalizedQuery)) {
    supplierResults.value = []
    supplierCursor.value = null
    supplierSearching.value = false
    return
  }
  const generation = ++supplierSearchGeneration
  const cursor = append ? supplierCursor.value : null
  supplierSearching.value = true
  try {
    const response = await adminApi.searchSuppliers({ q: normalizedQuery || undefined, limit: 20, ...(cursor ? { cursor } : {}) })
    if (generation !== supplierSearchGeneration || !supplierSearchOpen.value || normalizedQuery !== supplierQuery.value.trim()) return
    const available = response.data.filter(s => !assignments.value.some(a => a.supplier_id === s.id))
    supplierResults.value = append ? [...supplierResults.value, ...available] : available
    supplierCursor.value = response.next_cursor
  } finally {
    if (generation === supplierSearchGeneration) supplierSearching.value = false
  }
}

function openSupplierSearch() {
  supplierSearchOpen.value = true
  void searchSuppliers(supplierQuery.value, false)
}

function closeSupplierSearch() {
  supplierSearchOpen.value = false
  clearTimeout(searchTimer)
  supplierSearchGeneration++
  supplierSearching.value = false
}

watch(supplierQuery, query => {
  clearTimeout(searchTimer)
  supplierSearchGeneration++
  supplierSearching.value = false
  if (!supplierSearchOpen.value) return
  const normalizedQuery = query.trim()
  if (normalizedQuery.length === 1 && !/^\d$/.test(normalizedQuery)) {
    supplierResults.value = []
    supplierCursor.value = null
    return
  }
  searchTimer = setTimeout(() => { void searchSuppliers(query, false) }, 275)
})

function addSupplier(item: AdminSupplierSearchItem) {
  assignments.value.push({ supplier_id: item.id, name: item.name, ic: item.ic, role_id: null, effective_role: { id: form.role_id, name: selectedRole.value?.name ?? '', type: selectedRole.value?.role_type ?? 'staff' } })
  supplierResults.value = supplierResults.value.filter(s => s.id !== item.id)
  supplierQuery.value = ''
}

async function sendPasswordLink() {
  if (form.id === null || sendingLink.value) return
  sendingLink.value = true
  linkSent.value = false
  error.value = ''
  try {
    await adminApi.sendUserPasswordLink(form.id)
    linkSent.value = true
  } catch (e: any) { error.value = e?.response?.data?.error?.message || t('common.error') }
  finally { sendingLink.value = false }
}

watch(() => form.role_id, (next, previous) => {
  const nextType = roles.value.find(role => role.id === next)?.role_type
  const previousType = roles.value.find(role => role.id === previous)?.role_type
  if (nextType !== previousType) {
    assignments.value = []
    technicalAllSuppliers.value = false
    resetSupplierSearch()
  }
})

async function saveAssignments(userId: number) {
  if (selectedIsInstanceAdmin.value) {
    await adminApi.setTechnicalSuppliers(userId, {
      all_suppliers: technicalAllSuppliers.value,
      supplier_ids: technicalAllSuppliers.value ? [] : assignments.value.map(item => item.supplier_id),
    })
  } else if (!selectedIsSuperadmin.value) {
    await adminApi.setUserSuppliers(userId, assignments.value.map(item => ({ supplier_id: item.supplier_id, role_id: item.role_id })))
  }
}

async function save() {
  error.value = ''
  if (!form.role_id) { error.value = t('users.role_required'); return }
  const original = users.value.find(u => u.id === form.id)
  if (isLastActiveSuperadmin(original) && (!selectedIsSuperadmin.value || !form.is_active)) {
    error.value = t('users.last_admin_form'); return
  }
  // Pojistka i tady, ne jen přes :disabled — formulář jde odeslat Enterem.
  if (supplierRequired.value) { error.value = t('users.supplier_required'); return }
  saving.value = true
  const creating = form.id === null
  try {
    if (form.id === null) {
      // Prázdné heslo se NEPOSÍLÁ jako prázdný řetězec — server podle jeho
      // nepřítomnosti pozná, že má vydat pozvánku.
      const user = await adminApi.createUser({ email: form.email, name: form.name, role_id: form.role_id, locale: form.locale, ...(form.password ? { password: form.password } : {}) })
      inviteFailed.value = form.password === '' && user.invite_sent === false
      // Účet už existuje i při neúspěchu dalšího zápisu; opakování pokračuje úpravou.
      form.id = user.id
      users.value.push(user)
      await saveAssignments(user.id)
    } else {
      await adminApi.updateUser(form.id, { name: form.name, role_id: form.role_id, locale: form.locale, is_active: form.is_active, ...(form.password ? { password: form.password } : {}) })
      await saveAssignments(form.id)
    }
    // ⚠️ Neodeslaná pozvánka nesmí zmizet se zavřeným formulářem. Účet už
    // existuje a jeho heslo je náhodné — dokud odkaz nedorazí, je nepoužitelný.
    // Při vynuceném přihlášení přes organizaci server místo odkazu na heslo
    // posílá pozvánku k propojení účtu (UserAdminAction::create).
    if (inviteFailed.value) {
      toast.error(t(ssoEnforced.value ? 'users.sso_invite_failed' : 'users.invite_failed'))
    } else if (creating && form.password === '') {
      toast.success(t(ssoEnforced.value ? 'users.sso_invite_sent' : 'users.invite_sent'))
    }
    showForm.value = false
    await load()
  } catch (e: any) { error.value = e?.response?.data?.error?.message || t('common.error') }
  finally { saving.value = false }
}

async function deactivate(user: AdminUser) {
  if (isLastActiveSuperadmin(user)) return toast.warning(t('users.last_admin_alert'))
  if (!confirm(t('users.deactivate_confirm', { email: user.email }))) return
  try { await adminApi.deleteUser(user.id); await load() }
  catch (e: any) { toast.error(e?.response?.data?.error?.message || t('common.error')) }
}

async function deleteInactive(user: AdminUser) {
  if (user.is_active || deletingUserId.value !== null) return
  if (!confirm(t('users.delete_confirm', { email: user.email }))) return
  deletingUserId.value = user.id
  try {
    await adminApi.purgeUser(user.id)
    toast.success(t('users.deleted'))
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    deletingUserId.value = null
  }
}

function roleBadge(role: AdminUser['role']): string {
  if (role.type === 'superadmin') return 'bg-primary-100 text-primary-700'
  if (role.type === 'instance_admin') return 'bg-neutral-100 text-neutral-700'
  if (role.type === 'client') return 'bg-success-50 text-success-600'
  return 'bg-warning-50 text-warning-600'
}

/**
 * Skupiny podle role, nahoře role s nejvyššími právy: nejdřív typ role, pak
 * součet úrovní práv (vlastní role tak zapadnou mezi systémové) a při shodě
 * pořadí systémových rolí. Ve skupině aktivní účty před neaktivními.
 */
const ROLE_TYPE_RANK: Record<AdminUser['role']['type'], number> = { superadmin: 0, instance_admin: 1, staff: 2, client: 3 }
const SYSTEM_ROLE_RANK = ['superadmin', 'instance_admin', 'admin_plus', 'admin', 'accountant', 'readonly', 'client']
const userGroups = computed(() => {
  const groups = new Map<number, { role: AdminUser['role']; users: AdminUser[] }>()
  for (const user of users.value) {
    const group = groups.get(user.role.id) ?? { role: user.role, users: [] }
    group.users.push(user)
    groups.set(user.role.id, group)
  }
  const systemRank = (key: string | null | undefined) => {
    const index = SYSTEM_ROLE_RANK.indexOf(key ?? '')
    return index < 0 ? SYSTEM_ROLE_RANK.length : index
  }
  return [...groups.values()]
    .map(group => ({ ...group, users: [...group.users].sort((a, b) => Number(b.is_active) - Number(a.is_active) || a.name.localeCompare(b.name, 'cs')) }))
    .sort((a, b) => ROLE_TYPE_RANK[a.role.type] - ROLE_TYPE_RANK[b.role.type]
      || (b.role.permission_score ?? 0) - (a.role.permission_score ?? 0)
      || systemRank(a.role.system_key) - systemRank(b.role.system_key)
      || a.role.name.localeCompare(b.role.name, 'cs'))
})

const ACCESS_PREVIEW = 4
const expandedAccess = ref(new Set<number>())
function toggleAccess(userId: number) {
  const next = new Set(expandedAccess.value)
  if (!next.delete(userId)) next.add(userId)
  expandedAccess.value = next
}
function visibleSuppliers(user: AdminUser) {
  const suppliers = user.access?.suppliers ?? []
  return expandedAccess.value.has(user.id) ? suppliers : suppliers.slice(0, ACCESS_PREVIEW)
}
function avatarClass(role: AdminUser['role']): string {
  if (role.type === 'superadmin') return 'bg-primary-600 text-white'
  if (role.type === 'instance_admin') return 'bg-neutral-600 text-white'
  if (role.type === 'client') return 'bg-success-100 text-success-700'
  return 'bg-warning-100 text-warning-700'
}
onMounted(load)
</script>

<template>
  <div>
    <header class="flex flex-wrap items-center justify-between gap-3 mb-4"><div><h1 class="text-2xl font-semibold">{{ t('users.title') }}</h1><p class="text-sm text-neutral-500">{{ t('users.subtitle') }}</p></div><button v-if="tab === 'users'" :class="btnFilled('primary')" @click="openCreate"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path :d="ICONS.plus" /></svg>{{ t('users.new') }}</button></header>
    <!-- Přepínač pohledů je záložka, ne tlačítko: tlačítka na stránce jsou akce. -->
    <div role="tablist" class="mb-4 flex gap-1 overflow-x-auto overflow-y-hidden border-b border-neutral-200" :aria-label="t('users.title')">
      <button v-for="item in USER_TABS" :key="item.key" type="button" role="tab" :data-tab="item.key" :data-sessions-tab="item.key === 'sessions' ? '' : undefined"
        :aria-selected="tab === item.key" :tabindex="tab === item.key ? 0 : -1"
        class="-mb-px inline-flex cursor-pointer items-center gap-2 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition-colors"
        :class="tab === item.key ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'"
        @click="tab = item.key" @keydown="onTabKey">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="item.icon" /></svg>{{ t(item.label) }}
      </button>
    </div>
    <ActiveSessions v-if="tab === 'sessions'" />
    <LicenseUsageOverview v-else-if="tab === 'licence'" :payroll-module-available="!auth.payrollModuleDisabled" />
    <template v-else>
    <p v-if="seatWarning" class="mb-4 rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-800">{{ seatWarning }}</p>
    <div v-if="loading" class="py-12 text-center text-neutral-500">{{ t('common.loading') }}</div>
    <div v-else class="space-y-4">
      <section v-for="group in userGroups" :key="group.role.id" class="bg-surface border border-neutral-200 rounded-lg overflow-hidden" data-user-group :aria-labelledby="`user-group-${group.role.id}`">
        <header class="flex flex-wrap items-center gap-2 px-3 py-2 bg-neutral-50 border-b border-neutral-200">
          <h2 :id="`user-group-${group.role.id}`" class="text-xs font-semibold px-2 py-1 rounded" :class="roleBadge(group.role)">{{ group.role.name }}</h2>
          <span class="text-xs text-neutral-500">{{ t('users.group_count', group.users.length) }}</span>
        </header>
        <div v-for="user in group.users" :key="user.id" class="p-3 border-b border-neutral-100 last:border-b-0 flex flex-wrap items-start gap-3" :class="{ 'opacity-50': !user.is_active }">
          <span class="inline-flex w-9 h-9 shrink-0 items-center justify-center rounded-full text-xs font-semibold" :class="avatarClass(user.role)" aria-hidden="true">{{ userInitials(user.name, user.email) }}</span>
          <div class="min-w-0 flex-1 basis-72">
            <div class="font-medium truncate">{{ user.name }}</div>
            <div class="text-xs text-neutral-500 font-mono truncate">{{ user.email }}</div>
            <ul v-if="user.access" class="mt-2 flex flex-wrap gap-1.5" :aria-label="t('users.access_label')" data-field="user-access">
              <li v-if="user.access.technical" class="text-xs px-2 py-0.5 rounded-full border border-neutral-300 text-neutral-600" :title="t('instance_admin.technical_scope_hint')">{{ t('users.access_technical') }}</li>
              <li v-if="user.access.all" class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded-full bg-primary-50 text-primary-700 border border-primary-200" :title="user.access.technical ? t('instance_admin.technical_scope_hint') : t('users.access_all_hint')">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path :d="ICONS.building" /></svg>{{ t('users.access_all') }}
              </li>
              <li v-else-if="user.access.suppliers.length === 0" class="text-xs px-2 py-0.5 rounded-full bg-danger-50 text-danger-700 border border-danger-200" :title="t('users.access_none_hint')">{{ t('users.access_none') }}</li>
              <li v-for="supplier in visibleSuppliers(user)" :key="supplier.id" class="inline-flex max-w-[16rem] items-center gap-1 text-xs px-2 py-0.5 rounded-full bg-neutral-50 text-neutral-700 border border-neutral-200"
                  :title="supplier.role ? `${supplier.name} · ${t('users.access_role_override', { role: supplier.role.name })}` : supplier.name">
                <svg class="w-3.5 h-3.5 shrink-0 text-neutral-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path :d="ICONS.building" /></svg>
                <span class="truncate">{{ supplier.name }}</span>
                <span v-if="supplier.role" class="shrink-0 rounded-full bg-warning-50 px-1.5 text-[11px] text-warning-700">{{ supplier.role.name }}</span>
              </li>
              <li v-if="user.access.suppliers.length > ACCESS_PREVIEW">
                <button type="button" class="text-xs px-2 py-0.5 rounded-full text-primary-700 hover:bg-primary-50 cursor-pointer" :aria-expanded="expandedAccess.has(user.id)" @click="toggleAccess(user.id)">
                  {{ expandedAccess.has(user.id) ? t('users.access_less') : t('users.access_more', user.access.suppliers.length - ACCESS_PREVIEW) }}
                </button>
              </li>
            </ul>
          </div>
          <div class="flex flex-wrap items-center justify-end gap-2">
            <span v-if="ssoEnforced" class="flex flex-wrap gap-1" data-field="user-sso">
              <span v-if="user.sso_identity" class="text-xs px-2 py-1 rounded bg-success-50 text-success-700 max-w-[18rem] truncate"
                :title="t('users.sso_linked_hint', { name: user.sso_identity.display_name ?? '-', last: (user.sso_identity.last_used_at ?? '-').replace('T', ' ').slice(0, 16) })">
                {{ t('users.sso_linked', { account: user.sso_identity.email ?? user.sso_identity.display_name ?? '?' }) }}
              </span>
              <span v-else class="text-xs px-2 py-1 rounded bg-warning-50 text-warning-700" :title="t('users.sso_not_linked_hint')">{{ t('users.sso_not_linked') }}</span>
            </span>
            <span v-if="user.mfa && localFactorsAllowed" class="flex flex-wrap gap-1" data-field="user-mfa">
              <span v-if="user.mfa.totp" class="text-xs px-2 py-1 rounded bg-success-50 text-success-700" :title="t('users.mfa_totp_hint')">{{ t('users.mfa_totp') }}</span>
              <span v-if="user.mfa.passkeys > 0" class="text-xs px-2 py-1 rounded bg-success-50 text-success-700" :title="t('users.mfa_passkeys_hint', { count: user.mfa.passkeys })">{{ t('users.mfa_passkeys', { count: user.mfa.passkeys }) }}</span>
              <span v-if="!user.mfa.totp && user.mfa.passkeys === 0" class="text-xs px-2 py-1 rounded bg-warning-50 text-warning-700" :title="t('users.mfa_none_hint')">{{ t('users.mfa_none') }}</span>
              <!-- Komu docházejí záložní kódy nebo kdo se jimi přihlašuje: správce
                   může pomoct s obnovou faktoru dřív, než se uživatel zamkne. -->
              <span v-if="(user.mfa.recovery_logins_recent ?? 0) > 0" data-field="user-recovery-logins"
                    class="text-xs px-2 py-1 rounded bg-danger-50 text-danger-700"
                    :title="t('users.mfa_recovery_logins_hint', { last: formatDateTime(user.mfa.last_recovery_login_at) })">
                {{ t('users.mfa_recovery_logins', user.mfa.recovery_logins_recent ?? 0) }}
              </span>
              <span v-if="user.mfa.recovery_codes_low" data-field="user-recovery-low"
                    class="text-xs px-2 py-1 rounded bg-warning-50 text-warning-700" :title="t('users.mfa_recovery_low_hint')">
                {{ t('users.mfa_recovery_low', user.mfa.recovery_codes_remaining ?? 0) }}
              </span>
            </span>
            <span v-if="user.is_superadmin || user.role.system_key === 'superadmin'">🔒</span>
            <button :class="btnOutline('primary')" @click="openEdit(user)">{{ t('common.edit') }}</button>
            <span v-if="isLastActiveSuperadmin(user)" class="text-xs text-neutral-500 whitespace-nowrap">{{ t('users.is_last_admin_lock') }}</span>
            <button v-else-if="user.is_active" :class="btnOutline('danger')" @click="deactivate(user)">{{ t('users.deactivate') }}</button>
            <button v-else :class="btnOutline('danger')" :disabled="deletingUserId === user.id" @click="deleteInactive(user)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
              {{ t('users.delete') }}
            </button>
          </div>
        </div>
      </section>
    </div>

    </template>
    <div v-if="showForm" class="fixed inset-0 z-50 bg-black/40 p-4 overflow-y-auto" @click.self="showForm=false">
      <form class="bg-surface max-w-2xl mx-auto my-6 rounded-xl shadow-lg p-5 space-y-4" @submit.prevent="save">
        <h2 class="text-lg font-semibold">{{ form.id === null ? t('users.new_title') : t('users.edit_title', { email: form.email }) }}</h2>
        <p v-if="seatWarning && form.id === null" class="rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-800">{{ seatWarning }}</p>
        <div class="grid sm:grid-cols-2 gap-3">
          <label class="text-sm"><span class="block font-medium mb-1">{{ t('settings.email') }}<RequiredMark /></span><input v-model="form.email" :disabled="form.id !== null" type="email" class="w-full h-10 px-3 border border-neutral-300 rounded-md" /></label>
          <label class="text-sm"><span class="block font-medium mb-1">{{ t('users.name') }}<RequiredMark /></span><input v-model="form.name" class="w-full h-10 px-3 border border-neutral-300 rounded-md" /></label>
          <label class="text-sm"><span class="block font-medium mb-1">{{ t('users.role') }}<RequiredMark /></span><select v-model.number="form.role_id" :disabled="editingLastActiveSuperadmin" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface disabled:opacity-60"><option v-for="role in roles.filter(r => r.is_active || r.id === form.role_id)" :key="role.id" :value="role.id">{{ role.name }} ({{ t(`roles.types.${role.role_type}`) }})</option></select></label>
          <label class="text-sm"><span class="block font-medium mb-1">{{ t('common.language') }}</span><select v-model="form.locale" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface"><option value="cs">cs</option><option value="en">en</option></select></label>
        </div>
        <p class="text-sm text-neutral-500">{{ t('users.seat_policy_hint') }}</p>
        <label v-if="form.id !== null" class="flex gap-2 items-center"><input v-model="form.is_active" :disabled="editingLastActiveSuperadmin" type="checkbox" />{{ t('common.active') }}<span v-if="editingLastActiveSuperadmin" class="text-xs text-neutral-500">— {{ t('users.is_last_admin_lock') }}</span></label>
        <!-- Vynucené přihlášení přes organizaci: heslo ani odkaz na jeho nastavení se nenabízí. -->
        <label v-if="passwordAllowed" class="text-sm">
          <span class="block font-medium mb-1">{{ t('auth.password') }} <span class="font-normal text-neutral-500">— {{ t('common.optional') }}</span></span>
          <input v-model="form.password" type="password" autocomplete="new-password" :placeholder="t('users.password_invite_placeholder')" class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
          <span class="mt-1 block text-xs text-neutral-500">{{ t('users.password_invite_hint') }}</span>
        </label>
        <p v-else-if="form.id === null" class="text-sm text-neutral-600" data-user-sso-invite-hint>{{ t('users.sso_invite_hint') }}</p>

        <!-- ⚠️ Jen u existujícího účtu. U nového se odkaz pošle sám při uložení,
             dřív ho není komu poslat — uživatel ještě neexistuje. -->
        <div v-if="passwordAllowed && form.id !== null" class="text-sm">
          <button type="button" :disabled="sendingLink" class="h-9 px-3 border border-neutral-300 rounded-md hover:bg-neutral-50 disabled:opacity-60" data-user-password-link @click="sendPasswordLink">
            {{ sendingLink ? t('users.password_link_sending') : t('users.password_link_cta') }}
          </button>
          <p v-if="linkSent" class="mt-1 text-xs text-success-700">{{ t('users.password_link_sent') }}</p>
        </div>

        <UserExternalIdentitiesAdmin v-if="form.id !== null && ssoEnabled" :user-id="form.id" :email="form.email" />

        <UserMfaResetAdmin v-if="form.id !== null && localFactorsAllowed" :user-id="form.id" @reset="load" />

        <section v-if="!selectedIsSuperadmin" class="border-t border-neutral-200 pt-4 space-y-3">
          <div><h3 class="font-medium">{{ t(selectedIsInstanceAdmin ? 'instance_admin.technical_scope' : 'users.suppliers_title') }}<RequiredMark v-if="!selectedIsInstanceAdmin" /></h3><p class="text-xs text-neutral-500">{{ t(selectedIsInstanceAdmin ? 'instance_admin.technical_scope_hint' : 'users.suppliers_hint') }}</p></div>
          <label v-if="selectedIsInstanceAdmin" class="flex items-center gap-2 text-sm"><input v-model="technicalAllSuppliers" data-technical-all type="checkbox" />{{ t('instance_admin.all_suppliers') }}</label>
          <div v-for="(item,index) in technicalAllSuppliers && selectedIsInstanceAdmin ? [] : assignments" :key="item.supplier_id" class="border border-neutral-200 rounded-md p-3 flex flex-wrap items-center gap-2">
            <div class="flex-1 min-w-40"><div class="font-medium">{{ item.name }}</div><div v-if="item.ic" class="text-xs text-neutral-500">{{ t('common.ic') }} {{ item.ic }}</div></div>
            <select v-if="!selectedIsInstanceAdmin" v-model.number="item.role_id" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm"><option :value="null">{{ t('users.supplier_role_inherit') }}</option><option v-for="role in compatibleRoles" :key="role.id" :value="role.id">{{ role.name }}</option></select>
            <button type="button" :class="btnOutline('danger')" @click="assignments.splice(index,1)">{{ t('common.remove') }}</button>
          </div>
          <div v-if="!selectedIsInstanceAdmin || !technicalAllSuppliers" class="relative">
            <input
              v-model="supplierQuery"
              type="text"
              role="combobox"
              autocomplete="off"
              aria-autocomplete="list"
              :aria-expanded="supplierSearchOpen"
              :aria-controls="supplierSearchOpen ? 'user-supplier-search-results' : undefined"
              :placeholder="t('users.supplier_search')"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md"
              @focus="openSupplierSearch"
              @blur="closeSupplierSearch"
            />
            <div v-if="supplierSearchOpen && supplierSearching" class="text-xs text-neutral-500 mt-1">{{ t('common.loading') }}</div>
            <div
              v-if="supplierSearchOpen && supplierResults.length"
              id="user-supplier-search-results"
              role="listbox"
              class="absolute z-10 top-full inset-x-0 max-h-64 overflow-y-auto bg-surface border border-neutral-200 rounded-md shadow-lg"
              @mousedown.prevent
            >
              <button v-for="item in supplierResults" :key="item.id" type="button" role="option" class="block w-full text-left px-3 py-2 hover:bg-neutral-50" @click="addSupplier(item)">{{ item.name }} <span v-if="item.ic" class="text-xs text-neutral-500">({{ item.ic }})</span></button>
              <button v-if="supplierCursor" type="button" class="block w-full px-3 py-2 text-sm text-primary-600 hover:bg-primary-50" @click="searchSuppliers(supplierQuery, true)">{{ t('users.supplier_more') }}</button>
            </div>
          </div>
          <p v-if="supplierRequired" class="rounded-md bg-danger-50 px-3 py-2 text-sm text-danger-600">
            {{ t('users.supplier_required') }}
          </p>
        </section>
        <div v-if="error" class="text-sm text-danger-500">{{ error }}</div>
        <!-- Oddělovač a vzduch nad tlačítky: bez nich seděla lišta akcí nalepená
             na posledním poli formuláře a vypadala jako jeho součást. -->
        <footer class="flex flex-wrap justify-end gap-2 border-t border-neutral-200 pt-4 mt-2"><button type="button" :class="btnOutline('neutral')" @click="showForm=false">{{ t('common.cancel') }}</button><button type="submit" :disabled="saving || supplierRequired" :class="btnFilled('primary')">{{ t('common.save') }}</button></footer>
      </form>
    </div>
  </div>
</template>
