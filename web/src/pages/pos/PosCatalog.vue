<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { VatRate } from '@/api/codebooks'
import { apiErrorMessage } from '@/api/errors'
import { posApi, type PosCatalogCategory } from '@/api/pos'
import { preferencesApi } from '@/api/preferences'
import { formInput } from '@/components/ui/formStyles'
import { priceProduct, stockProduct } from './posCatalogProducts'
import type { PosProduct } from './posModel'

const props = defineProps<{
  active: boolean
  disabled: boolean
  supplierId: number
  source: 'stock' | 'priceList' | null
  isVatPayer: boolean
  vatRates: readonly VatRate[]
}>()
const emit = defineEmits<{ add: [product: PosProduct] }>()
const { t, locale } = useI18n()
const favoriteLimit = 48
const favoriteKey = /^(?:stock|price):[1-9][0-9]{0,14}$/
const starPath = 'm12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.9L12 3Z'

const search = ref('')
const category = ref('')
const favoritesOnly = ref(false)
const favoriteKeys = ref<string[]>([])
const categories = ref<PosCatalogCategory[]>([])
const products = ref<PosProduct[]>([])
let favoritesRevision = 0
const searchLoading = ref(false)
const favoritesLoading = ref(false)
const favoritesLoaded = ref(false)
const favoritesSaving = ref(false)
const searchError = ref('')
const hasVirtualSet = ref(false)
const categoriesError = ref('')
const favoritesError = ref('')
const prefKey = computed(() => `pos.favorites.${props.supplierId}`)
const query = computed(() => search.value.trim())
const favoritesSet = computed(() => new Set(favoriteKeys.value))
const favoriteIds = computed(() => {
  if (!favoritesOnly.value) return ''
  const prefix = props.source === 'stock' ? 'stock:' : 'price:'
  return favoriteKeys.value.filter(key => key.startsWith(prefix)).map(key => key.slice(prefix.length)).join(',')
})
const currencyFormatter = computed(() => new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }))

watch([() => props.active, () => props.supplierId, () => props.source], async ([active, id, source], _, onCleanup) => {
  if (!active || !source) return
  const key = prefKey.value
  const revision = favoritesRevision
  let current = true
  onCleanup(() => { current = false })
  favoritesLoading.value = true
  favoritesError.value = ''
  categoriesError.value = ''
  try {
    const [availableCategories, favorites] = await Promise.allSettled([
      source === 'stock' ? posApi.stockCategories(id) : posApi.priceListCategories(id),
      preferencesApi.getPreferenceKey<{ items?: string[] }>(key),
    ])
    if (!current) return
    if (availableCategories.status === 'fulfilled') {
      categories.value = availableCategories.value
      if (category.value && !categories.value.some(option => option.id === category.value)) category.value = ''
    } else {
      categoriesError.value = t('pos.catalog_categories_error')
    }
    if (revision !== favoritesRevision) return
    if (favorites.status === 'fulfilled') {
      favoritesLoaded.value = true
      const items = favorites.value?.items
      favoriteKeys.value = Array.isArray(items)
        ? [...new Set(items.filter(entry => typeof entry === 'string' && favoriteKey.test(entry)))].slice(0, favoriteLimit)
        : []
    } else {
      favoritesError.value = t('pos.catalog_favorites_error')
    }
  } finally {
    if (current) favoritesLoading.value = false
  }
}, { immediate: true })

watch([() => props.supplierId, () => props.source], () => {
  search.value = ''
  category.value = ''
  favoritesOnly.value = false
  categories.value = []
  favoriteKeys.value = []
  favoritesLoaded.value = false
  products.value = []
  favoritesSaving.value = false
}, { flush: 'sync' })

watch([() => props.active, () => props.supplierId, () => props.source, query, category, favoritesOnly, favoriteIds],
  ([active, id, source, q, selectedCategory, selectedFavorites, ids], _, onCleanup) => {
    searchLoading.value = false
    searchError.value = ''
    hasVirtualSet.value = false
    if (!active || !source) return
    products.value = []
    if (selectedFavorites && !ids) return
    searchLoading.value = true
    const request = new AbortController()
    const timeout = setTimeout(async () => {
      const filters = { q: q || undefined, category: selectedCategory || undefined, ids: ids || undefined }
      try {
        const stockItems = source === 'stock' ? await posApi.stock(id, filters, request.signal) : null
        const pricedItems = stockItems
          ? stockItems.map(item => stockProduct(item, props.isVatPayer, props.vatRates))
          : (await posApi.priceList(id, filters, request.signal)).map(item => priceProduct(item, props.isVatPayer))
        if (request.signal.aborted) return
        hasVirtualSet.value = Boolean(stockItems?.some(item => item.is_set))
        const priced = pricedItems.filter(item => item !== null)
          .filter(item => Number.isSafeInteger(item.unitCents) && item.unitCents > 0)
        if (!selectedFavorites && !q) {
          priced.sort((a, b) => Number(favoritesSet.value.has(b.key)) - Number(favoritesSet.value.has(a.key)))
        }
        products.value = priced
      } catch (issue) {
        if (!request.signal.aborted) searchError.value = apiErrorMessage(issue, t('pos.catalog_error'))
      } finally {
        if (!request.signal.aborted) searchLoading.value = false
      }
    }, q ? 180 : 0)
    onCleanup(() => {
      clearTimeout(timeout)
      request.abort()
    })
  }, { immediate: true })

async function toggleFavorite(product: PosProduct) {
  if (!favoritesLoaded.value || favoritesLoading.value || favoritesSaving.value) return
  const original = favoriteKeys.value
  const isFavorite = favoritesSet.value.has(product.key)
  if (!isFavorite && original.length >= favoriteLimit) {
    favoritesError.value = t('pos.catalog_favorite_limit')
    return
  }
  const key = prefKey.value
  const next = isFavorite ? original.filter(entry => entry !== product.key) : [...original, product.key]
  favoritesError.value = ''
  favoritesSaving.value = true
  try {
    await preferencesApi.putPreferenceKey(key, { items: next })
    ++favoritesRevision
    if (key === prefKey.value) favoriteKeys.value = next
  } catch {
    if (key === prefKey.value) favoritesError.value = t('pos.catalog_favorites_error')
  } finally {
    if (key === prefKey.value) favoritesSaving.value = false
  }
}
</script>

<template>
  <div class="flex min-h-0 min-w-0 flex-1 flex-col gap-2">
    <p v-if="!source" class="rounded-md bg-warning-50 p-2 text-sm text-warning-800">{{ t('pos.catalog_stock_permission') }}</p>
    <template v-else>
      <div class="flex min-w-0 shrink-0 items-center gap-1.5">
        <input v-model="search" type="search" maxlength="120" :aria-label="t('pos.catalog_search')" :placeholder="t('pos.catalog_search_short')"
          autocomplete="off" :class="[formInput, 'min-h-11 flex-1 text-base']" />
        <select v-if="categories.length" v-model="category" :class="[formInput, 'pos-catalog-category min-h-11 text-sm']"
          :aria-label="t('pos.catalog_category')" :title="categories.find(option => option.id === category)?.name">
          <option value="">{{ t('pos.catalog_categories_all') }}</option>
          <option v-for="option in categories" :key="option.id" :value="option.id">{{ option.name }}</option>
        </select>
        <button type="button" class="pos-favorite-button" :class="{ 'text-warning-800': favoritesOnly }"
          :aria-pressed="favoritesOnly" :aria-label="t('pos.catalog_favorites')" :title="t('pos.catalog_favorites')"
          @click="favoritesOnly = !favoritesOnly">
          <svg class="size-5" viewBox="0 0 24 24" :fill="favoritesOnly ? 'currentColor' : 'none'" stroke="currentColor"
            stroke-width="1.7" stroke-linejoin="round" aria-hidden="true"><path :d="starPath" /></svg>
        </button>
      </div>
      <p v-if="favoritesError || categoriesError" role="status" class="text-sm text-warning-800">{{ favoritesError || categoriesError }}</p>
      <p v-if="searchError" role="alert" class="text-sm text-danger-700">{{ searchError }}</p>
      <p v-else-if="searchLoading || (favoritesOnly && favoritesLoading)" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <p v-else-if="!products.length" class="p-3 text-sm text-neutral-600">
        {{ t(favoritesOnly && !favoriteIds ? 'pos.catalog_favorite_empty' : hasVirtualSet ? 'pos.recipe_assembly_required' : 'pos.no_products') }}
      </p>
      <div v-else class="grid min-h-0 auto-rows-max grid-cols-2 gap-2 overflow-y-auto overscroll-contain xl:grid-cols-3">
        <div v-for="product in products" :key="product.key"
          class="flex min-w-0 items-stretch overflow-hidden rounded-xl border border-neutral-200 bg-neutral-50">
          <button type="button" :disabled="disabled"
            class="flex min-h-20 min-w-0 flex-1 touch-manipulation flex-col justify-between gap-1.5 px-2 py-2 text-left hover:bg-primary-50"
            @click="emit('add', product)">
            <span class="line-clamp-3 w-full break-words text-sm font-semibold leading-snug" :title="product.description">{{ product.description }}</span>
            <strong class="tabular-nums text-primary-700">{{ currencyFormatter.format(product.unitCents / 100) }}</strong>
            <span v-if="product.code" class="max-w-full truncate text-xs text-neutral-600" :title="product.code">{{ product.code }}</span>
          </button>
          <button type="button" class="pos-favorite-button mt-0.5 self-start" :class="{ 'text-warning-800': favoritesSet.has(product.key) }"
            :disabled="disabled || !favoritesLoaded || favoritesLoading || favoritesSaving"
            :aria-label="t(favoritesSet.has(product.key) ? 'pos.catalog_favorite_remove' : 'pos.catalog_favorite_add', { name: product.description })"
            :aria-pressed="favoritesSet.has(product.key)" @click="toggleFavorite(product)">
            <svg class="size-4" viewBox="0 0 24 24" :fill="favoritesSet.has(product.key) ? 'currentColor' : 'none'" stroke="currentColor"
              stroke-width="1.7" stroke-linejoin="round" aria-hidden="true"><path :d="starPath" /></svg>
          </button>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.pos-catalog-category {
  width: 38%;
  min-width: 0;
  max-width: 12rem;
  flex: none;
  text-overflow: ellipsis;
}
.pos-favorite-button {
  display: inline-flex;
  width: 2.75rem;
  height: 2.75rem;
  flex: none;
  align-items: center;
  justify-content: center;
  touch-action: manipulation;
  border-radius: .55rem;
}
.pos-favorite-button:hover:not(:disabled),
.pos-favorite-button[aria-pressed="true"] { background: var(--color-warning-50); }
</style>
