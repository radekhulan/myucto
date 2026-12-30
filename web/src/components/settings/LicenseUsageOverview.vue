<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { adminApi, type LicenseUsage } from '@/api/admin'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = withDefaults(defineProps<{ payrollModuleAvailable?: boolean }>(), { payrollModuleAvailable: true })
const { t } = useI18n()
const usage = ref<LicenseUsage | null>(null)
const loading = ref(false)
const error = ref(false)

const tiles = computed(() => usage.value === null ? [] : [
  { key: 'seats', value: usage.value.seats_licensed ? t('users.licence.seats_of', { active: usage.value.seats, licensed: usage.value.seats_licensed }) : usage.value.seats, label: 'users.licence.seats', hint: 'users.licence.seats_hint' },
  { key: 'read_only', value: usage.value.read_only, label: 'users.licence.read_only', hint: 'users.licence.read_only_hint' },
  ...(props.payrollModuleAvailable ? [
    { key: 'payroll_users', value: usage.value.payroll.users, label: 'users.licence.payroll_users', hint: 'users.licence.payroll_users_hint' },
    { key: 'payroll_employees', value: usage.value.payroll.employees, label: 'users.licence.payroll_employees', hint: 'users.licence.payroll_employees_hint' },
  ] : []),
  { key: 'write_tokens', value: usage.value.write_tokens.counted ? usage.value.write_tokens.seats : 0, label: 'users.licence.write_tokens_seats', hint: usage.value.write_tokens.counted ? 'users.licence.write_tokens_hint' : 'users.licence.write_tokens_not_counted' },
])

const overLimit = computed(() => !!usage.value?.seats_licensed && usage.value.seats > usage.value.seats_licensed)

const buckets = computed(() => {
  const split = usage.value?.seat_split
  if (!split) return []
  return [
    { key: 'single_company', label: 'users.licence.single_company', hint: 'users.licence.single_company_hint', bucket: split.single_company },
    { key: 'office', label: 'users.licence.office', hint: 'users.licence.office_hint', bucket: split.office },
  ]
})

async function load() {
  loading.value = true
  error.value = false
  try {
    usage.value = await adminApi.licenseUsage()
  } catch {
    error.value = true
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <section>
    <header class="mb-4 flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-xl font-semibold">{{ t('users.licence.title') }}</h2>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('users.licence.description') }}</p>
      </div>
      <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" :disabled="loading" data-licence-refresh @click="load()">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>{{ t('users.licence.refresh') }}
      </button>
    </header>
    <p v-if="error" role="alert" class="mb-4 rounded-lg border border-danger-200 bg-danger-50 p-3 text-danger-700">{{ t('users.licence.load_failed') }}</p>
    <p v-if="loading && usage === null" role="status" class="py-8 text-center text-neutral-500">{{ t('common.loading') }}</p>
    <div v-else-if="usage" class="space-y-4" :aria-busy="loading">
      <dl class="grid gap-3 sm:grid-cols-2" :class="payrollModuleAvailable ? 'xl:grid-cols-5' : 'xl:grid-cols-3'">
        <div v-for="tile in tiles" :key="tile.key" class="rounded-lg border border-neutral-200 bg-surface p-4" :data-licence-tile="tile.key">
          <dt class="text-sm text-neutral-500">{{ t(tile.label) }}</dt>
          <dd class="mt-1 text-2xl font-semibold tabular-nums" :class="{ 'text-danger-700': tile.key === 'seats' && overLimit }">{{ tile.value }}</dd>
          <dd class="mt-1 text-xs text-neutral-500">{{ t(tile.hint) }}</dd>
        </div>
      </dl>
      <p class="text-sm text-neutral-500">{{ t('users.licence.active_users', { n: usage.active_users }) }}</p>
      <section v-for="item in buckets" :key="item.key" class="rounded-lg border border-neutral-200 bg-surface" :data-licence-bucket="item.key">
        <header class="flex flex-wrap items-baseline justify-between gap-2 border-b border-neutral-100 p-3">
          <div>
            <h3 class="font-medium">{{ t(item.label) }}</h3>
            <p class="text-xs text-neutral-500">{{ t(item.hint) }}</p>
          </div>
          <span class="flex items-baseline gap-2">
            <span v-if="item.bucket.tokens" class="text-xs text-neutral-500" data-licence-bucket-tokens>{{ t('users.licence.write_tokens_bucket', { n: item.bucket.tokens }) }}</span>
            <span class="rounded bg-primary-100 px-2 py-1 text-sm font-semibold text-primary-700 tabular-nums" data-licence-bucket-count>{{ item.bucket.count }}</span>
          </span>
        </header>
        <p v-if="!item.bucket.users.length" class="p-3 text-sm text-neutral-500">{{ t('users.licence.empty') }}</p>
        <div v-for="user in item.bucket.users" :key="user.id" class="flex flex-wrap items-center gap-3 border-b border-neutral-100 p-3 last:border-b-0" :data-licence-user="user.id">
          <div class="min-w-0 flex-1"><div class="truncate font-medium">{{ user.name }}</div><div class="truncate font-mono text-xs text-neutral-500">{{ user.email }}</div></div>
          <span v-if="user.role.name" class="rounded bg-neutral-100 px-2 py-1 text-xs text-neutral-700">{{ user.role.name }}</span>
          <span class="whitespace-nowrap text-xs text-neutral-500">{{ t('users.licence.companies', { n: user.companies }) }}</span>
        </div>
      </section>
      <section class="rounded-lg border border-neutral-200 bg-surface" data-licence-write-tokens>
        <header class="flex flex-wrap items-baseline justify-between gap-2 border-b border-neutral-100 p-3">
          <div>
            <h3 class="font-medium">{{ t('users.licence.write_tokens') }}</h3>
            <p class="text-xs text-neutral-500">{{ t(usage.write_tokens.counted ? 'users.licence.write_tokens_counted' : 'users.licence.write_tokens_not_counted') }}</p>
          </div>
          <span class="text-xs text-neutral-500">{{ t('users.licence.write_tokens_total', { n: usage.write_tokens.tokens }) }}</span>
        </header>
        <p v-if="!usage.write_tokens.companies.length && !usage.write_tokens.multi.length" class="p-3 text-sm text-neutral-500">{{ t('users.licence.write_tokens_empty') }}</p>
        <div v-for="company in usage.write_tokens.companies" :key="`c${company.supplier_id}`" class="flex flex-wrap items-center gap-3 border-b border-neutral-100 p-3 last:border-b-0" :data-licence-token-company="company.supplier_id">
          <div class="min-w-0 flex-1"><div class="truncate font-medium">{{ company.supplier_name ?? `#${company.supplier_id}` }}</div><div class="text-xs text-neutral-500">{{ t('users.licence.write_tokens_company') }}</div></div>
          <span v-if="payrollModuleAvailable && company.payroll" class="rounded bg-neutral-100 px-2 py-1 text-xs text-neutral-700">{{ t('users.licence.write_tokens_payroll') }}</span>
          <span class="whitespace-nowrap text-xs text-neutral-500">{{ t('users.licence.write_tokens_total', { n: company.tokens }) }}</span>
        </div>
        <h4 v-if="usage.write_tokens.multi.length" class="bg-neutral-50 px-3 py-2 text-sm font-medium">
          {{ t('users.licence.write_tokens_multi') }}
        </h4>
        <div v-for="token in usage.write_tokens.multi" :key="`${token.kind}${token.id}`" class="flex flex-wrap items-center gap-3 border-b border-neutral-100 p-3 last:border-b-0" :data-licence-token-multi="token.id">
          <div class="min-w-0 flex-1"><div class="truncate font-medium">{{ token.name }}</div><div class="truncate font-mono text-xs text-neutral-500">{{ token.user_name }} · {{ token.user_email }}</div></div>
          <span class="rounded bg-neutral-100 px-2 py-1 text-xs uppercase text-neutral-700">{{ token.kind }}</span>
          <span v-if="payrollModuleAvailable && token.payroll" class="rounded bg-neutral-100 px-2 py-1 text-xs text-neutral-700">{{ t('users.licence.write_tokens_payroll') }}</span>
          <span class="whitespace-nowrap text-xs text-neutral-500">{{ token.companies > 0 ? t('users.licence.companies', { n: token.companies }) : t('users.licence.write_tokens_all_companies') }}</span>
        </div>
      </section>
    </div>
  </section>
</template>
