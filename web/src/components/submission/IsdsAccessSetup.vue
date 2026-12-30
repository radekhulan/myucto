<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { dataBoxApi, type IsdsMobileCredentialProfile } from '@/api/dataBox'
import { isdsAccessApi, type IsdsSavedAccess } from '@/api/isdsAccess'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import { ICONS, btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { useSupplierStore } from '@/stores/supplier'

type Method = 'mobile_key' | 'password'

const props = defineProps<{ environment: 'production' | 'test' }>()
const emit = defineEmits<{ mobileProfile: [profile: IsdsMobileCredentialProfile] }>()
const { t } = useI18n()
const toast = useToast()
const supplier = useSupplierStore()

const method = ref<Method>('mobile_key')
const mobile = ref<IsdsMobileCredentialProfile | null>(null)
const accesses = ref<IsdsSavedAccess[]>([])
const username = ref('')
const secret = ref('')
const busy = ref(false)
const error = ref('')
let version = 0

function resetForm() {
  username.value = method.value === 'mobile_key' ? mobile.value?.username ?? '' : ''
  secret.value = ''
  error.value = ''
}

async function load() {
  const current = ++version
  mobile.value = null
  accesses.value = []
  busy.value = false
  resetForm()
  const [profile, choices] = await Promise.all([
    dataBoxApi.mobileKeyProfile(props.environment).catch(() => null),
    isdsAccessApi.choices(props.environment, 'send').catch(() => []),
  ])
  if (current !== version) return
  mobile.value = profile
  accesses.value = choices
  resetForm()
}

watch([() => supplier.currentSupplierId, () => props.environment], load, { immediate: true })
watch(method, resetForm)

async function run(action: () => Promise<void>, fallback: string) {
  if (busy.value) return
  const current = version
  busy.value = true
  error.value = ''
  try {
    await action()
  } catch (reason) {
    if (current === version) error.value = apiErrorMessage(reason, t(fallback))
  } finally {
    if (current === version) busy.value = false
  }
}

function applyMobile(current: number, profile: IsdsMobileCredentialProfile) {
  if (current !== version) return
  mobile.value = profile
  emit('mobileProfile', profile)
  resetForm()
}

function save() {
  const login = username.value.trim()
  if (login === '' || secret.value === '') {
    error.value = t('databox.accessSetup.required')
    return
  }
  const current = version
  void run(async () => {
    if (method.value === 'mobile_key') {
      applyMobile(current, await dataBoxApi.saveMobileKeyProfile(props.environment, login, secret.value))
    } else {
      const saved = await isdsAccessApi.remember(props.environment, 'send', login, secret.value)
      if (current !== version) return
      accesses.value = [...accesses.value.filter(item => item.id !== saved.id), saved]
      resetForm()
    }
    toast.success(t('databox.accessSetup.saved'))
  }, 'databox.accessSetup.saveFailed')
}

function forgetMobile() {
  if (!window.confirm(t('databox.accessSetup.forgetMobileConfirm'))) return
  const current = version
  void run(async () => {
    await dataBoxApi.deleteMobileKeyProfile(props.environment)
    applyMobile(current, { saved: false, username: null, environment: props.environment })
  }, 'databox.savedAccess.forgetFailed')
}

function forgetAccess(item: IsdsSavedAccess) {
  if (!window.confirm(t('databox.savedAccess.forgetConfirm', { box: item.box_id }))) return
  const current = version
  void run(async () => {
    await isdsAccessApi.forget(item.id)
    if (current === version) accesses.value = accesses.value.filter(other => other.id !== item.id)
  }, 'databox.savedAccess.forgetFailed')
}
</script>

<template>
  <div class="mt-4 rounded-md border border-neutral-200 bg-surface p-3" data-test="isds-access-setup">
    <h3 class="text-sm font-medium text-neutral-900">
      {{ t(environment === 'test' ? 'databox.accessSetup.titleTest' : 'databox.accessSetup.title') }}
    </h3>
    <ul v-if="mobile?.saved || accesses.length" class="mt-2 space-y-2 text-sm" data-test="isds-access-setup-saved">
      <li v-if="mobile?.saved" class="flex flex-wrap items-center justify-between gap-2">
        <span>{{ t('databox.accessSetup.savedMobile', { username: mobile.username }) }}</span>
        <button type="button" :class="btnOutlineSm('danger')" :disabled="busy" data-test="isds-access-setup-forget-mobile" @click="forgetMobile">
          <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
          {{ t('databox.savedAccess.forget') }}
        </button>
      </li>
      <li v-for="item in accesses" :key="item.id" class="flex flex-wrap items-center justify-between gap-2">
        <span>{{ t('databox.savedAccess.option', { label: item.label, box: item.box_id, scope: t(`databox.savedAccess.${item.scope}`) }) }}</span>
        <button v-if="item.scope === 'personal'" type="button" :class="btnOutlineSm('danger')" :disabled="busy" data-test="isds-access-setup-forget" @click="forgetAccess(item)">
          <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
          {{ t('databox.savedAccess.forget') }}
        </button>
      </li>
    </ul>
    <p v-else class="mt-1 text-sm text-neutral-500">{{ t('databox.accessSetup.none') }}</p>

    <div class="mt-3">
      <LocalTabs
        v-model="method"
        :label="t('databox.accessSetup.method')"
        :items="[
          { key: 'mobile_key', label: t('databox.accessSetup.mobileKey'), icon: 'key' },
          { key: 'password', label: t('databox.access.loginPasswordTerm'), icon: 'lock' },
        ]"
      >
        <form class="mt-3 space-y-3" @submit.prevent="save">
          <div class="grid gap-3 sm:grid-cols-2">
            <label class="block text-sm">
              <span class="font-medium">{{ t('isdsAccess.admin.username') }}</span>
              <input v-model="username" type="text" maxlength="128" autocomplete="off" class="form-input mt-1 w-full" :disabled="busy" data-test="isds-access-setup-username">
            </label>
            <label class="block text-sm">
              <span class="font-medium">{{ method === 'mobile_key' ? t('databox.outbox.mobileKey.code') : t('isdsAccess.admin.password') }}</span>
              <input v-model="secret" type="password" maxlength="512" autocomplete="new-password" class="form-input mt-1 w-full" :disabled="busy" data-test="isds-access-setup-secret">
            </label>
          </div>
          <p class="text-xs text-neutral-500">{{ t(method === 'mobile_key' ? 'databox.outbox.mobileKey.codeHint' : 'databox.accessSetup.passwordHint') }}</p>
          <p v-if="error" class="text-sm text-danger-700" role="alert" data-test="isds-access-setup-error">{{ error }}</p>
          <button type="submit" :class="btnFilledSm('primary')" :disabled="busy" data-test="isds-access-setup-save">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t(busy ? 'databox.accessSetup.saving' : method === 'password' ? 'databox.accessSetup.verifyAndSave' : 'databox.accessSetup.save') }}
          </button>
        </form>
      </LocalTabs>
    </div>
  </div>
</template>
