<script setup lang="ts">
import { computed, ref, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { useI18n } from 'vue-i18n'
import WorkspaceTeleport from '@/components/workspace/WorkspaceTeleport.vue'
import { usePaneActivity } from '@/workspace/paneActivity'
import { useIsPhone } from '@/composables/useIsPhone'

/**
 * Sdílená lišta akcí pro detailní stránky (faktura / přijatá faktura / klient …).
 *
 * 3 úrovně (tier) řeší „action overload":
 *  - primary    → plné tlačítko (1 akce dle stavu = další logický krok)
 *  - secondary  → outline tlačítko (podpůrné akce, na mobilu spadnou do „…")
 *  - overflow   → vždy jen v „…" dropdownu (utility), volitelně ve skupině s nadpisem
 *  - advanced   → v „…" pod sbaleným „Pokročilé"
 *  - destructive→ v „…" úplně dole, pod „Pokročilé" (storno, mazání)
 *
 * Dropdown je teleportovaný do <body> (neořezává overflow), zavírá se na Esc / resize /
 * klik mimo; při scrollu se posouvá spolu s tlačítkem „…“. Položky jsou data-driven (pole `actions`), takže přidání akce =
 * jeden řádek v poli, ne další tlačítko do tří různých toolbarů.
 *
 * Mobil: inline zůstanou jen primary; secondary + overflow jsou v „…" menu.
 */

import { BTN_BASE, FILLED, OUTLINE, MENU_ICON, ICONS, type ActionVariant } from './buttonStyles'

export type { ActionVariant }
// 'advanced' = méně časté / admin / destruktivní akce — v dropdownu schované pod rozbalovacím „Pokročilé"
// 'destructive' = storno a mazání; v dropdownu vždy úplně dole, až pod „Pokročilé", oddělené čarou
export type ActionTier = 'primary' | 'secondary' | 'overflow' | 'advanced' | 'destructive'

export interface ActionItem {
  /** unikátní klíč pro v-for */
  key: string
  /** popisek (už přeložený přes t()) */
  label: string
  /** název ikony z ICONS mapy níže (volitelné) */
  icon?: keyof typeof ICONS
  tier?: ActionTier          // default 'secondary'
  /**
   * Nadpis skupiny v nabídce „…" (tier `overflow`). Akce se stejnou skupinou stojí pod jedním
   * nadpisem a od ostatních je dělí čára, takže související akce zůstanou pohromadě bez ohledu
   * na šířku okna. Skupina stojí tam, kde se v poli objevila poprvé.
   * Sekundární akce se skupinou, která se nevejde do hlavičky, spadne do nabídky pod nadpis
   * své skupiny (bez skupiny stojí jako dosud nahoře nad skupinami).
   */
  group?: string
  variant?: ActionVariant    // default 'neutral'
  show?: unknown             // default true; truthy = zobrazit, falsy (false/null/0/'') = skrýt
  disabled?: boolean
  /**
   * Věta, PROČ je akce zašedlá — např. „Závazky vzniknou až ze zaúčtované
   * revize. Nejdřív zaúčtujte mzdovou revizi za toto období."
   *
   * Zobrazuje se dvakrát a to schválně: jako `title` (tooltip pro myš) a jako
   * viditelný řádek pod lištou. Samotný tooltip nestačí — na dotykovém displeji
   * se nedá vyvolat vůbec a čtečka obrazovky ho u `disabled` prvku přeskočí,
   * takže by uživatel mačkal mrtvé tlačítko bez jediné nápovědy.
   *
   * Uplatní se jen když `disabled === true`. Formulovat jako větu, podle které
   * se dá jednat („Nejdřív …"), ne jako „Akce není dostupná".
   */
  disabledReason?: string
  /** Akce rozbaluje formulář na stránce; hodnota jde do `aria-expanded`. */
  expanded?: boolean
  loading?: boolean          // nahradí popisek „…"
  title?: string             // tooltip
  to?: RouteLocationRaw      // RouterLink cíl
  href?: string              // externí odkaz (target=_blank)
  download?: boolean
  run?: () => void           // click handler
}

const props = defineProps<{
  actions: ActionItem[]
  // Počet akcí vedle nabídky na desktopu, pokud stránka potřebuje vlastní limit.
  desktopInline?: number
  // Popisek místo samotných teček, když jde o samostatný seznam funkcí stránky.
  moreLabel?: string
  // Tlačítka uvnitř panelu vlevo jako v kroku uzávěrky; v hlavičce stránky zůstávají vpravo.
  alignStart?: boolean
}>()

const { t } = useI18n()
const paneActive = usePaneActivity()
// Telefon (okno prohlížeče pod 768 px): inline jen hlavní krok, zbytek v nabídce zespodu.
// Úzký panel na desktopu se řídí dál šířkou panelu (sm:) jako dosud.
const isPhone = useIsPhone()

// Ikony a barevné varianty (FILLED/OUTLINE/MENU_ICON) žijí v buttonStyles.ts —
// sdílené s tlačítky mimo ActionBar (jednotný koncept UI, AGENTS.md §Frontend).
const DOTS = 'M6.75 12a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0zM12.75 12a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0zM18.75 12a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0z'

const visible = computed(() => props.actions.filter(a => a.show === undefined || !!a.show))
const allPrimary = computed(() => visible.value.filter(a => (a.tier ?? 'secondary') === 'primary'))
const primaryLimit = computed(() => isPhone.value ? PHONE_INLINE : (props.desktopInline ?? allPrimary.value.length))
const primary = computed(() => allPrimary.value.slice(0, primaryLimit.value))
const primaryOverflow = computed(() => allPrimary.value.slice(primaryLimit.value))
const secondary = computed(() => visible.value.filter(a => (a.tier ?? 'secondary') === 'secondary'))
const overflow = computed(() => visible.value.filter(a => a.tier === 'overflow'))
const advanced = computed(() => visible.value.filter(a => a.tier === 'advanced'))
const destructive = computed(() => visible.value.filter(a => a.tier === 'destructive'))

// Kolik akcí (primary + secondary) zůstane inline v hlavičce; zbytek spadne do „…".
// Desktop = max 3 (AGENTS.md: max 3 tlačítka v hlavičce), mobil = 2.
const MOBILE_INLINE = 2
const PHONE_INLINE = 1
const DESKTOP_INLINE = 3
const inlineOrder = computed(() => [...primary.value, ...secondary.value])
const mobileInlineKeys = computed(() => new Set(
  inlineOrder.value.slice(0, isPhone.value ? PHONE_INLINE : Math.min(MOBILE_INLINE, props.desktopInline ?? DESKTOP_INLINE)).map(a => a.key),
))
const desktopInlineKeys = computed(() => new Set(
  inlineOrder.value.slice(0, props.desktopInline ?? DESKTOP_INLINE).map(a => a.key),
))
// sekundární, které zůstávají inline i na mobilu (jsou mezi prvními 2)
const secondaryMobile = computed(() => secondary.value.filter(a => mobileInlineKeys.value.has(a.key)))
// sekundární inline jen na desktopu (v prvních 3, ale ne v prvních 2) → na mobilu jdou do menu
const secondaryDesktop = computed(() => secondary.value.filter(a => desktopInlineKeys.value.has(a.key) && !mobileInlineKeys.value.has(a.key)))
// sekundární nad rámec desktop capu → vždy v „…" (i na desktopu)
const secondaryOverflow = computed(() => secondary.value.filter(a => !desktopInlineKeys.value.has(a.key)))

// Sekundární akce bez skupiny stojí v nabídce nahoře; se skupinou až u své skupiny (overflowSegments).
const secondaryOverflowTop = computed(() => secondaryOverflow.value.filter(a => !a.group))
const secondaryDesktopTop = computed(() => secondaryDesktop.value.filter(a => !a.group))
// V nabídce jen pod sm (na širší ploše jsou inline v hlavičce).
const mobileOnlyKeys = computed(() => new Set(secondaryDesktop.value.map(a => a.key)))

const hasSecondaryDesktop = computed(() => secondaryDesktop.value.length > 0)
const hasSecondaryOverflow = computed(() => secondaryOverflow.value.length > 0)
const hasSecondaryDesktopTop = computed(() => secondaryDesktopTop.value.length > 0)
const hasSecondaryOverflowTop = computed(() => secondaryOverflowTop.value.length > 0)
const hasOverflow = computed(() => overflow.value.length > 0)
const hasAdvanced = computed(() => advanced.value.length > 0)
const advancedCollapsible = computed(() => advanced.value.length > 1)
const hasDestructive = computed(() => destructive.value.length > 0)
// „…" trigger: vždy když je overflow/advanced/secondaryOverflow; jinak (jen collapsnuté secondary) jen na mobilu
const showTrigger = computed(() => hasOverflow.value || hasAdvanced.value || hasDestructive.value || hasSecondaryOverflow.value
  || hasSecondaryDesktop.value || primaryOverflow.value.length > 0)
// na desktopu má „…" smysl pro overflow/advanced/secondaryOverflow (secondaryDesktop jsou inline)
const triggerDesktop = computed(() => hasOverflow.value || hasAdvanced.value || hasDestructive.value || hasSecondaryOverflow.value
  || (!isPhone.value && primaryOverflow.value.length > 0))
const advancedOpen = ref(false)

/** Důvod se uplatní jen u skutečně zašedlé akce — u aktivní by mátl. */
function reasonOf(a: ActionItem): string | undefined {
  return a.disabled && a.disabledReason ? a.disabledReason : undefined
}
/** Explicitní `title` má přednost; jinak tooltip nese důvod blokace. */
function titleOf(a: ActionItem): string | undefined {
  return a.title || reasonOf(a) || undefined
}

/*
 * Viditelné vysvětlení pod lištou. Jen za akce, které jsou na obrazovce vidět
 * jako tlačítko (primary + secondary) — u položek schovaných v „…" by uživatel
 * četl důvod k něčemu, co nevidí. Duplicitní texty se slučují, protože dvě
 * akce blokované touž podmínkou by jinak napsaly totéž dvakrát.
 */
const blockedNotes = computed(() => [...new Set(
  [...primary.value, ...secondary.value].map(reasonOf).filter((r): r is string => !!r),
)])

// Zamčená akce je vždy tlačítko: odkaz (to/href) by klávesou Enter navigoval i zašedlý.
function tagOf(a: ActionItem) {
  if (a.disabled) return 'button'
  if (a.to) return RouterLink
  if (a.href) return 'a'
  return 'button'
}
function attrsOf(a: ActionItem): Record<string, unknown> {
  const expanded = a.expanded === undefined ? {} : { 'aria-expanded': a.expanded }
  if (a.disabled) return { type: 'button', ...expanded }
  if (a.to) return { to: a.to }
  if (a.href) return { href: a.href, target: '_blank', rel: 'noopener', ...(a.download ? { download: '' } : {}) }
  return { type: 'button', ...expanded }
}

const inlineBase = BTN_BASE
// Sekundární akce inline až od sm: `inline-flex` ze základu tlačítka by v Tailwindu
// přebilo `hidden` a na telefonu by akce byly v řádku i v nabídce (#395).
const inlineBaseFromSm = BTN_BASE.split(' ').filter(c => c !== 'inline-flex').join(' ')

// ─── dropdown ───
const open = ref(false)
const triggerRef = ref<HTMLElement | null>(null)
const menuRef = ref<HTMLElement | null>(null)
const pos = ref({ top: 0, left: 0 })
// Svislý odstup nabídky od tlačítka „…“ zvolený při umístění. Při posouvání se drží,
// takže nabídka jede se stránkou a dolní položky odkryje další scroll.
let anchorOffset = 0

function reposition(follow = false) {
  const tr = triggerRef.value?.getBoundingClientRect()
  const { innerHeight, innerWidth } = window
  if (!tr || (follow && (tr.bottom <= 0 || tr.top >= innerHeight || tr.right <= 0 || tr.left >= innerWidth))) {
    close()
    return
  }
  const mw = menuRef.value?.offsetWidth ?? 224
  const mh = menuRef.value?.offsetHeight ?? 320
  const maxTop = innerHeight - mh - 8
  let top = tr.bottom + 4
  if (follow) top = tr.top + anchorOffset
  else if (top > maxTop) top = tr.top - mh - 4
  top = Math.max(8, Math.min(top, maxTop))
  if (!follow) anchorOffset = top - tr.top
  pos.value = { top, left: Math.max(8, Math.min(tr.right - mw, innerWidth - mw - 8)) }
}
async function toggle() {
  if (open.value) { open.value = false; return }
  if (isPhone.value) { open.value = true; return }
  reposition(); open.value = true; await nextTick(); reposition()
}
// Rozbalené „Pokročilé“ nabídku prodlouží: znovu ji umístit podle nové výšky.
async function toggleAdvanced() {
  advancedOpen.value = !advancedOpen.value
  if (isPhone.value) return
  await nextTick()
  reposition()
}
function close() { open.value = false; advancedOpen.value = false }
function runItem(a: ActionItem) {
  // Zamčená položka nabídky (pointer-events-none) jde vybrat klávesou: nesmí nic spustit.
  if (a.disabled) return
  close()
  if (a.run) a.run()
}

/**
 * Akce nabídky „…“ po skupinách: skupina má nadpis a role=group, ostatní stojí samy.
 * Patří sem overflow a sekundární akce se skupinou, které se nevešly do hlavičky.
 * Skupina stojí tam, kde se v poli `actions` objevila poprvé (bez ohledu na viditelnost),
 * takže pořadí skupin v nabídce nezávisí na tom, které sekundární akce zrovna zůstaly inline.
 * Segment jen z akcí, které jsou na širší ploše inline, se tam skryje i s nadpisem (mobileOnly).
 */
const overflowSegments = computed(() => {
  const spilled = new Set([...secondaryOverflow.value, ...secondaryDesktop.value].filter(a => a.group).map(a => a.key))
  const index = new Map(props.actions.map((a, i) => [a.key, i]))
  const groupRank = new Map<string, number>()
  props.actions.forEach((a, i) => { if (a.group && !groupRank.has(a.group)) groupRank.set(a.group, i) })
  const rankOf = (a: ActionItem) => (a.group ? groupRank.get(a.group) : undefined) ?? index.get(a.key) ?? 0
  const items = visible.value
    .filter(a => a.tier === 'overflow' || spilled.has(a.key))
    .sort((x, y) => rankOf(x) - rankOf(y) || (index.get(x.key) ?? 0) - (index.get(y.key) ?? 0))
  const segments: { group: string | undefined; items: ActionItem[]; mobileOnly: boolean }[] = []
  for (const a of items) {
    const last = segments[segments.length - 1]
    if (last && last.group === a.group) last.items.push(a)
    else segments.push({ group: a.group, items: [a], mobileOnly: false })
  }
  for (const segment of segments) segment.mobileOnly = segment.items.every(a => mobileOnlyKeys.value.has(a.key))
  return segments
})
const hasSegments = computed(() => overflowSegments.value.length > 0)
const hasSegmentsDesktop = computed(() => overflowSegments.value.some(s => !s.mobileOnly))
// Destruktivní akce dole oddělí čára, je-li nad nimi cokoli; na desktopu jen když je tam něco vidět i na desktopu.
const destructiveRule = computed(() => primaryOverflow.value.length > 0 || hasSecondaryOverflow.value || hasSecondaryDesktop.value
  || hasSegments.value || hasAdvanced.value)
const destructiveRuleDesktop = computed(() => primaryOverflow.value.length > 0 || hasSecondaryOverflow.value
  || hasSegmentsDesktop.value || hasAdvanced.value)

// Na desktopu nabídka scroll přečká a jede s tlačítkem „…“; jinak by se na nízkém displeji
// nedalo dostat k položkám pod dolní hranou okna. Nabídka zespodu na telefonu se při
// posouvání svého obsahu nezavírá, posun stránky pod ní ji zavře.
function onScroll(e: Event) {
  if (!open.value) return
  if (menuRef.value && e.target instanceof Node && menuRef.value.contains(e.target)) return
  if (isPhone.value) close()
  else reposition(true)
}
// Capture na dokumentu: rozbalenou nabídku zavře dřív, než Escape dojde k oknu (Modal), a okno tak zůstane.
function onKey(e: KeyboardEvent) {
  if (!paneActive.value || e.key !== 'Escape') return
  if (open.value) e.preventDefault()
  close()
}
onMounted(() => {
  document.addEventListener('keydown', onKey, true)
  window.addEventListener('scroll', onScroll, true)
  window.addEventListener('resize', close)
})
onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKey, true)
  window.removeEventListener('scroll', onScroll, true)
  window.removeEventListener('resize', close)
})
</script>

<template>
  <div class="flex flex-col gap-1.5 md:shrink-0" :class="alignStart ? '' : 'md:items-end'">
  <div class="flex flex-wrap gap-2 items-center" :class="alignStart ? '' : 'md:flex-nowrap md:shrink-0 md:justify-end'">
    <!-- PRIMARY: vždy inline, plné -->
    <component :is="tagOf(a)" v-for="a in primary" :key="a.key" v-bind="attrsOf(a)"
      :class="[inlineBase, FILLED[a.variant ?? 'primary']]"
      :disabled="a.disabled" :title="titleOf(a)"
      @click="a.run && a.run()">
      <svg v-if="a.icon" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
      </svg>
      {{ a.loading ? '…' : a.label }}
    </component>

    <!-- SECONDARY (mezi prvními 2): inline i na mobilu -->
    <component :is="tagOf(a)" v-for="a in secondaryMobile" :key="a.key" v-bind="attrsOf(a)"
      :class="[inlineBase, OUTLINE[a.variant ?? 'neutral']]"
      :disabled="a.disabled" :title="titleOf(a)"
      @click="a.run && a.run()">
      <svg v-if="a.icon" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
      </svg>
      {{ a.loading ? '…' : a.label }}
    </component>

    <!-- SECONDARY (zbytek): inline jen na sm+; na mobilu jsou v menu -->
    <component :is="tagOf(a)" v-for="a in secondaryDesktop" :key="a.key" v-bind="attrsOf(a)"
      :class="['hidden sm:inline-flex', inlineBaseFromSm, OUTLINE[a.variant ?? 'neutral']]"
      :disabled="a.disabled" :title="titleOf(a)"
      @click="a.run && a.run()">
      <svg v-if="a.icon" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
      </svg>
      {{ a.loading ? '…' : a.label }}
    </component>

    <!-- „…" trigger — light: decentní neutral ghost; dark: vyplněný accent „pill" (drží kontrast na tmavém pozadí) -->
    <button v-if="showTrigger" ref="triggerRef" type="button" @click.stop="toggle"
      :class="['cursor-pointer h-9 shrink-0 inline-flex items-center justify-center rounded-md ring-1 ring-inset transition-colors',
               moreLabel ? 'gap-1.5 whitespace-nowrap px-3 text-sm font-medium' : 'w-9',
               open ? 'bg-neutral-100 text-neutral-700 ring-neutral-400 dark:bg-primary-600/40 dark:text-primary-900 dark:ring-primary-500/60'
                    : 'text-neutral-500 ring-neutral-300 hover:bg-neutral-100 hover:text-neutral-700 dark:text-primary-700 dark:bg-primary-100 dark:ring-primary-500/30 dark:hover:bg-primary-600/30 dark:hover:text-primary-900 dark:hover:ring-primary-500/50',
               triggerDesktop ? '' : 'sm:hidden']"
      :aria-expanded="open" :title="moreLabel ?? t('common.more_actions')">
      <svg class="w-5 h-5" viewBox="0 0 24 24" fill="currentColor"><path :d="DOTS" /></svg>
      <template v-if="moreLabel">{{ moreLabel }}</template>
    </button>

    <WorkspaceTeleport>
      <template v-if="open">
        <div class="fixed inset-0 z-[60]" :class="isPhone ? 'bg-black/40' : ''" @click="close" @contextmenu.prevent="close" aria-hidden="true"></div>
        <div ref="menuRef"
          :class="isPhone
            ? 'phone-action-sheet fixed inset-x-0 bottom-0 z-[61] max-h-[85dvh] overflow-y-auto overscroll-contain rounded-t-2xl border-t border-neutral-200 bg-surface pb-[max(0.5rem,env(safe-area-inset-bottom))] text-[15px] shadow-2xl'
            : 'fixed z-[61] w-60 max-w-[calc(100vw-16px)] max-h-[calc(100dvh-16px)] overflow-y-auto overscroll-contain bg-surface border border-neutral-200 rounded-lg shadow-xl py-1 text-sm'"
          :style="isPhone ? undefined : { top: pos.top + 'px', left: pos.left + 'px' }"
          data-test="action-bar-menu">
          <div class="px-3 py-2 text-xs font-semibold text-neutral-500 text-center border-b border-neutral-100 truncate">
            {{ moreLabel ?? t('common.more_actions') }}
          </div>

          <template v-if="primaryOverflow.length">
            <component :is="tagOf(a)" v-for="a in primaryOverflow" :key="a.key" v-bind="attrsOf(a)"
              :class="['w-full flex items-center gap-2.5 px-3 py-2 cursor-pointer text-left',
                       a.variant === 'danger' ? 'text-danger-600 hover:bg-danger-50' : 'text-neutral-700 hover:bg-neutral-50',
                       a.disabled ? 'opacity-50 pointer-events-none' : '']"
              :aria-disabled="a.disabled ? 'true' : undefined" :title="titleOf(a)" @click="runItem(a)">
              <svg v-if="a.icon" :class="['w-4 h-4 shrink-0', a.variant === 'danger' ? 'text-danger-600' : MENU_ICON[a.variant ?? 'neutral']]"
                fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
              </svg>
              <span class="min-w-0"><span class="block">{{ a.loading ? '…' : a.label }}</span><span v-if="reasonOf(a)" class="mt-0.5 block text-xs leading-snug text-warning-700">{{ reasonOf(a) }}</span></span>
            </component>
          </template>

          <!-- sekundární, které se nevešly inline: secondaryOverflow vždy, secondaryDesktop jen na mobilu -->
          <template v-if="hasSecondaryOverflowTop || hasSecondaryDesktopTop">
            <component :is="tagOf(a)" v-for="a in secondaryOverflowTop" :key="a.key" v-bind="attrsOf(a)"
              :class="['w-full flex items-center gap-2.5 px-3 py-2 cursor-pointer text-left',
                       a.variant === 'danger' ? 'text-danger-600 hover:bg-danger-50' : 'text-neutral-700 hover:bg-neutral-50',
                       a.disabled ? 'opacity-50 pointer-events-none' : '']"
              :aria-disabled="a.disabled ? 'true' : undefined" :title="titleOf(a)" @click="runItem(a)">
              <svg v-if="a.icon" :class="['w-4 h-4 shrink-0', a.variant === 'danger' ? 'text-danger-600' : MENU_ICON[a.variant ?? 'neutral']]"
                fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
              </svg>
              <span class="min-w-0"><span class="block">{{ a.loading ? '…' : a.label }}</span><span v-if="reasonOf(a)" class="mt-0.5 block text-xs leading-snug text-warning-700">{{ reasonOf(a) }}</span></span>
            </component>
            <div v-if="hasSecondaryDesktopTop" class="sm:hidden">
              <component :is="tagOf(a)" v-for="a in secondaryDesktopTop" :key="a.key" v-bind="attrsOf(a)"
                :class="['w-full flex items-center gap-2.5 px-3 py-2 cursor-pointer text-left',
                         a.variant === 'danger' ? 'text-danger-600 hover:bg-danger-50' : 'text-neutral-700 hover:bg-neutral-50',
                         a.disabled ? 'opacity-50 pointer-events-none' : '']"
                :aria-disabled="a.disabled ? 'true' : undefined" :title="titleOf(a)" @click="runItem(a)">
                <svg v-if="a.icon" :class="['w-4 h-4 shrink-0', a.variant === 'danger' ? 'text-danger-600' : MENU_ICON[a.variant ?? 'neutral']]"
                  fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                  <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
                </svg>
                <span class="min-w-0"><span class="block">{{ a.loading ? '…' : a.label }}</span><span v-if="reasonOf(a)" class="mt-0.5 block text-xs leading-snug text-warning-700">{{ reasonOf(a) }}</span></span>
              </component>
            </div>
            <div v-if="hasSegments" :class="['my-1 border-t border-neutral-100', hasSecondaryOverflowTop && hasSegmentsDesktop ? '' : 'sm:hidden']"></div>
          </template>

          <!-- overflow vždy; skupina (group) má nadpis, role=group a od ostatních akcí ji dělí čára -->
          <template v-for="(segment, index) in overflowSegments" :key="segment.items[0].key">
            <div v-if="index > 0 && (segment.group || overflowSegments[index - 1].group)"
              :class="['my-1 border-t border-neutral-100', segment.mobileOnly ? 'sm:hidden' : '']" data-test="action-bar-group-rule"></div>
            <div :role="segment.group ? 'group' : undefined" :aria-label="segment.group || undefined"
              :class="segment.mobileOnly ? 'sm:hidden' : undefined"
              :data-test="segment.group ? 'action-bar-group-items' : undefined">
              <div v-if="segment.group" data-test="action-bar-group" aria-hidden="true"
                class="px-3 pb-1 pt-1.5 text-[11px] font-semibold uppercase tracking-wide text-neutral-400">{{ segment.group }}</div>
              <component :is="tagOf(a)" v-for="a in segment.items" :key="a.key" v-bind="attrsOf(a)"
                :class="['w-full flex items-center gap-2.5 px-3 py-2 cursor-pointer text-left',
                         !segment.mobileOnly && mobileOnlyKeys.has(a.key) ? 'sm:hidden' : '',
                         a.variant === 'danger' ? 'text-danger-600 hover:bg-danger-50' : 'text-neutral-700 hover:bg-neutral-50',
                         a.disabled ? 'opacity-50 pointer-events-none' : '']"
                :aria-disabled="a.disabled ? 'true' : undefined" :title="titleOf(a)" @click="runItem(a)">
                <svg v-if="a.icon" :class="['w-4 h-4 shrink-0', a.variant === 'danger' ? 'text-danger-600' : MENU_ICON[a.variant ?? 'neutral']]"
                  fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                  <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
                </svg>
                <span class="min-w-0"><span class="block">{{ a.loading ? '…' : a.label }}</span><span v-if="reasonOf(a)" class="mt-0.5 block text-xs leading-snug text-warning-700">{{ reasonOf(a) }}</span></span>
              </component>
            </div>
          </template>

          <!-- advanced → rozbalovací „Pokročilé" (méně časté / admin / destruktivní akce);
               jediná pokročilá akce se ukáže rovnou, rozbalovat kvůli ní nemá smysl -->
          <template v-if="hasAdvanced">
            <div v-if="hasSegments || hasSecondaryOverflow || hasSecondaryDesktop"
              :class="['my-1 border-t border-neutral-100', (hasSegmentsDesktop || hasSecondaryOverflow) ? '' : 'sm:hidden']"></div>
            <button v-if="advancedCollapsible" type="button" @click.stop="toggleAdvanced" data-test="action-bar-advanced-toggle"
              class="w-full flex items-center justify-between gap-2 px-3 py-2 text-neutral-500 hover:bg-neutral-50 cursor-pointer text-left">
              <span class="inline-flex items-center gap-2.5">
                <svg class="w-4 h-4 shrink-0 text-neutral-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M10.343 3.94c.09-.542.56-.94 1.11-.94h1.093c.55 0 1.02.398 1.11.94l.149.894c.07.424.384.764.78.93.398.164.855.142 1.205-.108l.737-.527a1.125 1.125 0 0 1 1.45.12l.773.774c.39.389.44 1.002.12 1.45l-.527.737c-.25.35-.272.806-.107 1.204.165.397.505.71.929.78l.893.15c.543.09.94.56.94 1.109v1.094c0 .55-.397 1.02-.94 1.11l-.893.149c-.424.07-.764.383-.929.78-.165.398-.143.854.107 1.204l.527.738c.32.447.269 1.06-.12 1.45l-.774.773a1.125 1.125 0 0 1-1.449.12l-.738-.527c-.35-.25-.806-.272-1.203-.107-.397.165-.71.505-.781.929l-.149.894c-.09.542-.56.94-1.11.94h-1.094c-.55 0-1.019-.398-1.11-.94l-.148-.894c-.071-.424-.384-.764-.781-.93-.398-.164-.854-.142-1.204.108l-.738.527c-.447.32-1.06.269-1.45-.12l-.773-.774a1.125 1.125 0 0 1-.12-1.45l.527-.737c.25-.35.273-.806.108-1.204-.165-.397-.505-.71-.93-.78l-.893-.15c-.543-.09-.94-.56-.94-1.109v-1.094c0-.55.397-1.02.94-1.11l.893-.149c.425-.07.765-.383.93-.78.165-.398.143-.854-.108-1.204l-.526-.738a1.125 1.125 0 0 1 .12-1.45l.773-.773a1.125 1.125 0 0 1 1.45-.12l.737.527c.35.25.807.272 1.204.107.397-.165.71-.505.78-.929l.15-.894z" />
                  <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z" />
                </svg>
                {{ t('common.advanced') }}
              </span>
              <svg class="w-3.5 h-3.5 text-neutral-400 transition-transform" :class="{ 'rotate-180': advancedOpen }"
                fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
              </svg>
            </button>
            <template v-if="advancedOpen || !advancedCollapsible">
              <component :is="tagOf(a)" v-for="a in advanced" :key="a.key" v-bind="attrsOf(a)"
                :class="['w-full flex items-center gap-2.5 pr-3 py-2 cursor-pointer text-left', advancedCollapsible ? 'pl-6' : 'pl-3',
                         a.variant === 'danger' ? 'text-danger-600 hover:bg-danger-50' : 'text-neutral-700 hover:bg-neutral-50',
                         a.disabled ? 'opacity-50 pointer-events-none' : '']"
                :aria-disabled="a.disabled ? 'true' : undefined" :title="titleOf(a)" @click="runItem(a)">
                <svg v-if="a.icon" :class="['w-4 h-4 shrink-0', a.variant === 'danger' ? 'text-danger-600' : MENU_ICON[a.variant ?? 'neutral']]"
                  fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                  <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
                </svg>
                <span class="min-w-0"><span class="block">{{ a.loading ? '…' : a.label }}</span><span v-if="reasonOf(a)" class="mt-0.5 block text-xs leading-snug text-warning-700">{{ reasonOf(a) }}</span></span>
              </component>
            </template>
          </template>

          <!-- destructive → storno a mazání vždy úplně dole, pod „Pokročilé" -->
          <template v-if="hasDestructive">
            <div v-if="destructiveRule" :class="['my-1 border-t border-neutral-100', destructiveRuleDesktop ? '' : 'sm:hidden']"
              data-test="action-bar-destructive-rule"></div>
            <component :is="tagOf(a)" v-for="a in destructive" :key="a.key" v-bind="attrsOf(a)"
              :class="['w-full flex items-center gap-2.5 px-3 py-2 cursor-pointer text-left',
                       a.variant === 'danger' ? 'text-danger-600 hover:bg-danger-50' : 'text-neutral-700 hover:bg-neutral-50',
                       a.disabled ? 'opacity-50 pointer-events-none' : '']"
              :aria-disabled="a.disabled ? 'true' : undefined" :title="titleOf(a)" @click="runItem(a)">
              <svg v-if="a.icon" :class="['w-4 h-4 shrink-0', a.variant === 'danger' ? 'text-danger-600' : MENU_ICON[a.variant ?? 'neutral']]"
                fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[a.icon]" />
              </svg>
              <span class="min-w-0"><span class="block">{{ a.loading ? '…' : a.label }}</span><span v-if="reasonOf(a)" class="mt-0.5 block text-xs leading-snug text-warning-700">{{ reasonOf(a) }}</span></span>
            </component>
          </template>
        </div>
      </template>
    </WorkspaceTeleport>
  </div>

    <!--
      Proč je hlavní akce zašedlá. Bez téhle věty uživatel jen mačká mrtvé
      tlačítko — tooltip na dotyku neexistuje a u `disabled` prvku ho přeskočí
      i čtečka obrazovky.
    -->
    <p v-for="note in blockedNotes" :key="note" data-test="action-disabled-reason"
      class="max-w-prose text-xs leading-snug text-warning-700" :class="alignStart ? '' : 'md:text-right'">
      {{ note }}
    </p>
  </div>
</template>
