<script setup lang="ts">
/**
 * Rozložení stránky s postupem: vlevo úzký sloupec kroků, vpravo obsah. Mřížka je stejná jako v průvodci uzávěrkou
 * (PeriodClosing.vue). Pod `lg` jsou kroky nad obsahem; bez kroků má obsah celou šířku.
 */
defineSlots<{ steps?(): unknown; default(): unknown }>()
</script>

<template>
  <div class="grid grid-cols-1 gap-4 lg:grid-cols-[280px_minmax(0,1fr)] lg:has-[>[data-steps]:empty]:grid-cols-1">
    <div data-steps class="min-w-0 empty:hidden"><slot name="steps" /></div>
    <div class="min-w-0 space-y-6"><slot /></div>
  </div>
</template>
