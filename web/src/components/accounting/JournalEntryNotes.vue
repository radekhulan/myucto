<script setup lang="ts">
import { ref, computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatDate } from '@/composables/useFormat'
import { accountingApi, type JournalNote } from '@/api/accounting'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import CollapsibleSection from '@/components/ui/CollapsibleSection.vue'

/**
 * Poznámky k účetnímu zápisu (1:N).
 *
 * Načte se hned po rozbalení řádku, ale NEBLOKUJÍCÍ a bez spinneru — sekce se
 * sama otevře, jen když nějaká poznámka existuje. Původní čistě líné načítání
 * (vzor JournalEntryHistory) šetřilo čtvrtý request, ale schovávalo existující
 * poznámky za klik: uživatel je nemohl objevit, aniž by na sekci zkusil sáhnout,
 * a u zápisu bez poznámek to bylo zbytečné klikání naprázdno.
 *
 * Na rozdíl od `description` (§35) jdou poznámky psát u KAŽDÉHO zápisu včetně
 * těch generovaných ze zdrojového dokladu, kde je popis read-only — v tom je
 * celý smysl téhle featury.
 */
const props = withDefaults(defineProps<{
  entryId: number
  /** Otevřít i bez poznámek — dialog „Poznámka" z bankovního pohybu je tu kvůli psaní. */
  defaultOpen?: boolean
}>(), { defaultOpen: false })
const emit = defineEmits<{
  /** Počet poznámek ven — nadřazená sekce podle něj pozná, že něco obsahuje. */
  (e: 'count', n: number): void
  /** Aktuální seznam po každé změně — řádek bankovního pohybu ho ukazuje bez přenačtení stránky. */
  (e: 'changed', notes: JournalNote[]): void
}>()

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()

const open = ref(props.defaultOpen)
const loading = ref(false)
const loaded = ref(false)
const notes = ref<JournalNote[]>([])
watch(notes, list => emit('changed', list), { deep: true })

const draft = ref('')
const draftPinned = ref(false)
const saving = ref(false)
const editingId = ref<number | null>(null)
const editDraft = ref('')

const canWrite = computed(() => auth.canWrite('accounting'))
const MAX_LENGTH = 5000

async function toggle(isOpen: boolean) {
  open.value = isOpen
  if (open.value && !loaded.value) await reload(true)
}

/**
 * Tiché prohlédnutí při mountu. Bez spinneru a bez otevření — sekce se rozbalí
 * jen tehdy, když je co ukázat; jinak zůstane sbalená a uživatele nic neruší.
 */
onMounted(async () => {
  await reload()
})

async function reload(withSpinner = false) {
  if (withSpinner) loading.value = true
  try {
    notes.value = await accountingApi.listJournalNotes(props.entryId)
    loaded.value = true
    emit('count', notes.value.length)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    loading.value = false
  }
}

function apiError(e: any) {
  const code = e?.response?.data?.error?.code
  const key = `accounting.journal.notes.error.${code}`
  const translated = code ? t(key) : null
  toast.error(translated && translated !== key ? translated : (e?.response?.data?.error?.message || t('common.error')))
}

async function addNote() {
  const body = draft.value.trim()
  if (!body || saving.value) return
  saving.value = true
  try {
    const created = await accountingApi.createJournalNote(props.entryId, body, draftPinned.value)
    // Připnuté patří nahoru — pořadí drží backend, tak po zápisu prostě přenačti.
    if (created.pinned) await reload()
    else notes.value = [...notes.value.filter(n => n.pinned), created, ...notes.value.filter(n => !n.pinned)]
    draft.value = ''
    draftPinned.value = false
    toast.success(t('common.saved'))
  } catch (e: any) {
    apiError(e)
  } finally {
    saving.value = false
  }
}

function startEdit(n: JournalNote) {
  editingId.value = n.id
  editDraft.value = n.body
}

function cancelEdit() {
  editingId.value = null
  editDraft.value = ''
}

async function saveEdit(n: JournalNote) {
  const body = editDraft.value.trim()
  if (!body || saving.value) return
  saving.value = true
  try {
    const updated = await accountingApi.updateJournalNote(props.entryId, n.id, { body })
    const i = notes.value.findIndex(x => x.id === n.id)
    if (i >= 0) notes.value[i] = updated
    cancelEdit()
    toast.success(t('common.saved'))
  } catch (e: any) {
    apiError(e)
  } finally {
    saving.value = false
  }
}

async function togglePin(n: JournalNote) {
  try {
    await accountingApi.updateJournalNote(props.entryId, n.id, { pinned: !n.pinned })
    await reload()
  } catch (e: any) {
    apiError(e)
  }
}

async function removeNote(n: JournalNote) {
  if (!confirm(t('accounting.journal.notes.delete_confirm'))) return
  try {
    await accountingApi.deleteJournalNote(props.entryId, n.id)
    notes.value = notes.value.filter(x => x.id !== n.id)
  } catch (e: any) {
    apiError(e)
  }
}

/**
 * Rozepsaná (neuložená) poznámka — nová nebo upravovaná. Dialog, který poznámky vkládá
 * (Přeúčtovat), ji uloží svým hlavním tlačítkem, ať se napsaný text neztratí jen proto,
 * že uživatel neklikl na „Přidat poznámku".
 */
const hasPending = computed(() => draft.value.trim() !== ''
  || (editingId.value !== null && editDraft.value.trim() !== ''
    && editDraft.value.trim() !== (notes.value.find(n => n.id === editingId.value)?.body ?? '').trim()))

async function savePending(): Promise<void> {
  if (editingId.value !== null) {
    const edited = notes.value.find(n => n.id === editingId.value)
    if (edited) await saveEdit(edited)
  }
  if (draft.value.trim() !== '') await addNote()
}

defineExpose({ hasPending, savePending, isSaving: saving })

function metaLine(n: JournalNote): string {
  const who = n.created_by_name || t('accounting.journal.notes.unknown_user')
  const base = `${who} · ${formatDate(n.created_at)}`
  if (!n.updated_at) return base
  const editor = n.updated_by_name || t('accounting.journal.notes.unknown_user')
  return `${base} · ${t('accounting.journal.notes.edited', { user: editor, date: formatDate(n.updated_at) })}`
}
</script>

<template>
  <CollapsibleSection :title="t('accounting.journal.notes.title')" :icon="ICONS.doc"
    :count="loaded ? notes.length : null" :default-open="defaultOpen" @toggle="toggle">
    <div>
      <div v-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>

      <template v-else>
        <!-- Bez prázdného stavu: pole pro novou poznámku je hned pod seznamem,
             takže „zatím žádné poznámky" jen odsouvalo to jediné, co tu jde
             udělat. Poznámka je u zápisu výjimka, ne pravidlo. -->
        <ul v-if="notes.length" class="space-y-2">
          <li v-for="n in notes" :key="n.id"
            class="group rounded-md border border-neutral-200 px-3 py-2"
            :class="n.pinned ? 'bg-warning-50 border-warning-200' : 'bg-surface'">
            <div v-if="editingId === n.id">
              <textarea v-model="editDraft" rows="3" :maxlength="MAX_LENGTH"
                class="w-full rounded-md border border-neutral-300 px-2 py-1 text-sm"></textarea>
              <div class="mt-2 flex gap-2">
                <button type="button" :class="btnFilled('primary')" :disabled="saving || !editDraft.trim()" @click="saveEdit(n)">
                  {{ t('common.save') }}
                </button>
                <button type="button" :class="btnOutline('neutral')" @click="cancelEdit">{{ t('common.cancel') }}</button>
              </div>
            </div>
            <div v-else>
              <div class="flex items-start justify-between gap-2">
                <p class="whitespace-pre-wrap text-sm text-neutral-800">{{ n.body }}</p>
                <div v-if="canWrite" class="flex shrink-0 items-center gap-1 opacity-0 transition-opacity group-hover:opacity-100">
                  <button type="button" class="cursor-pointer text-neutral-400 hover:text-warning-600"
                    :title="n.pinned ? t('accounting.journal.notes.unpin') : t('accounting.journal.notes.pin')"
                    @click="togglePin(n)">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                      <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" />
                    </svg>
                  </button>
                  <button type="button" class="cursor-pointer text-neutral-400 hover:text-primary-600"
                    :title="t('common.edit')" @click="startEdit(n)">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                      <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" />
                    </svg>
                  </button>
                  <button type="button" class="cursor-pointer text-neutral-400 hover:text-danger-600"
                    :title="t('common.delete')" @click="removeNote(n)">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                      <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" />
                    </svg>
                  </button>
                </div>
              </div>
              <p class="mt-1 text-[11px] text-neutral-400">{{ metaLine(n) }}</p>
            </div>
          </li>
        </ul>

        <!-- Pole, tlačítko i přepínač na jednom řádku: poznámka bývá jedna věta,
             takže dvouřádkový textarea přes celou šířku a akce až pod ním zabraly
             tři pásy výšky na jeden krátký vstup. `items-start` drží tlačítko
             zarovnané s prvním řádkem, když textarea povyroste. -->
        <div v-if="canWrite" class="mt-3 flex items-start gap-2">
          <textarea v-model="draft" rows="1" :maxlength="MAX_LENGTH"
            :placeholder="t('accounting.journal.notes.placeholder')"
            class="min-w-0 flex-1 rounded-md border border-neutral-300 px-2 py-1.5 text-sm"></textarea>
          <!-- Přepínač před tlačítkem: rozhoduje o TOM, co tlačítko udělá, takže
               patří do cesty k němu, ne za něj. Tlačítko končí úplně vpravo. -->
          <label class="inline-flex h-9 shrink-0 cursor-pointer items-center gap-1.5 text-xs text-neutral-500 whitespace-nowrap">
            <input v-model="draftPinned" type="checkbox" class="rounded border-neutral-300" />
            {{ t('accounting.journal.notes.pin') }}
          </label>
          <button type="button" :class="btnFilled('primary')" :disabled="saving || !draft.trim()" @click="addNote">
            {{ saving ? '…' : t('accounting.journal.notes.add') }}
          </button>
        </div>
      </template>
    </div>
  </CollapsibleSection>
</template>
