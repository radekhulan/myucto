<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/** Hláška ze serveru; adresu karty osoby v ní ukáže jako odkaz. */
const props = defineProps<{ message: string }>()
const { t } = useI18n()

const PERSON_PATH = /(\/payroll\/people\?person=\d+)/

const parts = computed(() => props.message.split(PERSON_PATH).filter(part => part !== '')
  .map(part => ({ text: part, link: PERSON_PATH.test(part) })))
</script>

<template>
  <span>
    <template v-for="(part, index) in parts" :key="index">
      <RouterLink v-if="part.link" :to="part.text" class="font-medium underline">{{ t('payroll.health_notifications.open_person_card') }}</RouterLink>
      <template v-else>{{ part.text }}</template>
    </template>
  </span>
</template>
