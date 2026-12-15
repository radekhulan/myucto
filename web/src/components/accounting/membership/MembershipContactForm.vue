<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import { formInput as field, formLabel } from '@/components/ui/formStyles'
import { membershipApi, type MemberContact } from '@/api/nonprofitMembership'
import { errorBox, membershipError } from './membershipFormat'

/** E-mail a telefon člena se zapisují přímo na jeho kontakt (adresa u člena spolku není povinná). */
const props = defineProps<{ supplier: number; memberId: number; email: string | null; phone: string | null }>()
const emit = defineEmits<{ done: [contact: MemberContact]; close: []; lock: [locked: boolean] }>()
const { t, te } = useI18n()

const form = reactive({ email: props.email ?? '', phone: props.phone ?? '' })
const busy = ref(false), error = ref('')
const fieldErrors = ref<Record<string, string>>({})
watch(busy, value => emit('lock', value))

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const emailInvalid = computed(() => form.email.trim() !== '' && !EMAIL.test(form.email.trim()))
const unchanged = computed(() => form.email.trim() === (props.email ?? '') && form.phone.trim() === (props.phone ?? ''))

async function save() {
  if (busy.value || emailInvalid.value) return
  const supplier = props.supplier
  busy.value = true; error.value = ''; fieldErrors.value = {}
  try {
    const contact = await membershipApi.updateMemberContact(supplier, props.memberId, {
      main_email: form.email.trim() || null, phone: form.phone.trim() || null,
    })
    if (supplier === props.supplier) emit('done', contact)
  } catch (e) {
    const fields = (e as { response?: { data?: { error?: { details?: { fields?: Record<string, string[] | string> } } } } })?.response?.data?.error?.details?.fields
    if (fields) fieldErrors.value = Object.fromEntries(Object.entries(fields).map(([key, value]) => [key, Array.isArray(value) ? value.join(' ') : String(value)]))
    error.value = membershipError({ t, te }, e)
  } finally {
    busy.value = false
  }
}

const actions = computed<DialogAction[]>(() => [
  { key: 'contact-close', label: t('nonprofitMembership.close'), icon: 'x', disabled: busy.value, run: () => emit('close') },
  { key: 'contact-save', label: t('nonprofitMembership.contact.save'), icon: 'check', tier: 'primary', variant: 'primary',
    disabled: busy.value || emailInvalid.value || unchanged.value,
    disabledReason: emailInvalid.value ? t('nonprofitMembership.contact.emailInvalid') : t('nonprofitMembership.contact.unchanged'), run: () => { void save() } },
])
</script>

<template>
  <form class="space-y-3" data-section="member-contact-form" @submit.prevent="save">
    <p class="text-sm text-neutral-500">{{ t('nonprofitMembership.contact.help') }}</p>
    <label :class="formLabel">{{ t('nonprofitMembership.contact.email') }}
      <input v-model="form.email" type="email" :class="field" maxlength="190" autocomplete="off" data-field="contact-email" />
    </label>
    <p v-if="emailInvalid || fieldErrors.main_email" class="text-sm text-danger-600" data-field="contact-email-error">{{ fieldErrors.main_email || t('nonprofitMembership.contact.emailInvalid') }}</p>
    <label :class="formLabel">{{ t('nonprofitMembership.contact.phone') }}
      <input v-model="form.phone" type="tel" :class="field" maxlength="40" autocomplete="off" data-field="contact-phone" />
    </label>
    <p v-if="fieldErrors.phone" class="text-sm text-danger-600" data-field="contact-phone-error">{{ fieldErrors.phone }}</p>
    <p v-if="error" role="alert" :class="errorBox" data-section="contact-error">{{ error }}</p>
    <DialogActions :actions="actions" />
  </form>
</template>
