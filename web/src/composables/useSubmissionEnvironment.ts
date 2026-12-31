import { computed, ref, watch, type Ref } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { apiErrorCode } from '@/api/errors'

export type SubmissionEnvironment = 'production' | 'test'

/** Kód odmítnutí testu mimo vývoj (`SubmissionEnvironmentPolicy::ERROR_CODE`). */
export const TEST_ENVIRONMENT_DISABLED_CODE = 'submission_test_environment_disabled'

export function isTestEnvironmentRejection(error: unknown): boolean {
  return apiErrorCode(error) === TEST_ENVIRONMENT_DISABLED_CODE
}

function authStoreOrNull(): { submissionTestEnvironmentAllowed?: boolean } | null {
  try {
    return useAuthStore()
  } catch {
    return null
  }
}

/**
 * Politika prostředí podání úřadům (ČSSZ, ZP, ISDS). Výběr testovacího prostředí
 * se nabízí jen ve vývojové instalaci (`app.env = development`); jinak se podává
 * vždy do produkce a backend test odmítne. Zkušební podání na EPO sem nepatří.
 *
 * Předaný model prostředí composable hlídá: když by mimo vývoj zůstal na `test`
 * (výchozí hodnota, uložený stav panelu), přepne ho na produkci.
 */
export function useSubmissionEnvironment(model?: Ref<string | null | undefined>) {
  // Bez aktivní pinie (izolovaný mount komponenty) platí totéž co před načtením
  // /api/auth/me: fail-closed, jen produkce.
  const auth = authStoreOrNull()
  const testAllowed = computed(() => auth?.submissionTestEnvironmentAllowed === true)

  if (model) {
    watch([model, testAllowed], ([value, allowed]) => {
      if (value === 'test' && !allowed) model.value = 'production'
    }, { immediate: true })
  }

  return { testAllowed, defaultEnvironment: 'production' as SubmissionEnvironment }
}

const STORAGE_KEY = 'myinvoice.payroll.submissionEnvironment'

function storedEnvironment(testAllowed: boolean): SubmissionEnvironment {
  try {
    if (!testAllowed) {
      sessionStorage.removeItem(STORAGE_KEY)
      return 'production'
    }
    return sessionStorage.getItem(STORAGE_KEY) === 'test' ? 'test' : 'production'
  } catch {
    return 'production'
  }
}

/**
 * Prostředí mzdových podání společné pro celou záložku prohlížeče. Kdo na stránce podání
 * přepne na test, najde ho i na kartě zaměstnance a v importech; jinak by odtud omylem
 * podal na ostrý úřad. Mimo vývojovou instalaci platí vždy produkce a uložená volba se smaže.
 */
export function useRememberedSubmissionEnvironment(requested?: string | null) {
  const allowed = authStoreOrNull()?.submissionTestEnvironmentAllowed === true
  const stored = storedEnvironment(allowed)
  const environment = ref<SubmissionEnvironment>(
    allowed && (requested === 'test' || requested === 'production') ? requested : stored,
  )
  const { testAllowed } = useSubmissionEnvironment(environment)
  watch(environment, value => {
    try {
      if (testAllowed.value) sessionStorage.setItem(STORAGE_KEY, value)
      else sessionStorage.removeItem(STORAGE_KEY)
    } catch {
      // Bez úložiště (soukromé okno) platí volba jen do obnovení stránky.
    }
  })

  return { environment, testAllowed }
}
