<script setup lang="ts">
import { ref } from 'vue'
import AutomationPolicyBox from '@/components/settings/AutomationPolicyBox.vue'
import SafeAutoBox from '@/components/automation/SafeAutoBox.vue'
import BankPostingRules from '@/pages/bank/BankPostingRules.vue'
const rulesKey = ref(0)
</script>
<template><div class="space-y-6"><AutomationPolicyBox /><SafeAutoBox @changed="rulesKey++" /><BankPostingRules :key="rulesKey" /></div></template>
