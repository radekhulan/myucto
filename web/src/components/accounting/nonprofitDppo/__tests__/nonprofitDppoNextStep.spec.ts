import { describe, expect, it } from 'vitest'
import { NOT_ACCEPTED_CODE, SOURCES_INCOMPLETE_CODE, nonprofitDppoNextStep, type NextStepState } from '../nonprofitDppoNextStep'

const all = { manage: true, writeAccounting: true, createPeriod: true, accept: true }
const none = { manage: false, writeAccounting: false, createPeriod: false, accept: false }
/** Období s profilem a ověřeným výpočtem, akceptované a připravené k podání. */
const ready: NextStepState = { loading: false, uncertain: false, loadFailed: false, outdated: false, hasPeriods: true, periodSelected: true, reviewOpen: false, form: null, supported: true, hasProfile: true, periodLocked: false, stepTodo: null, readinessWaits: false, readinessChecked: true, calculationReady: true, failedStep: null, native: 'ok', finalizeBlock: null, accepted: true, filingReady: true, can: all }
const step = (over: Partial<NextStepState>) => nonprofitDppoNextStep({ ...ready, ...over })
const failed = (name: NonNullable<NextStepState['failedStep']>['step'], code: string | null, over: Partial<NextStepState> = {}) => step({ calculationReady: false, native: 'none', failedStep: { step: name, code }, ...over })
const waiting = { accepted: false, filingReady: false, finalizeBlock: NOT_ACCEPTED_CODE } as const

describe('další krok DPPO', () => {
  it.each<[string, Partial<NextStepState>, string, string]>([
    // stav, úprava, akce s plnými právy, akce bez práv
    ['načítání', { loading: true }, 'none', 'none'],
    ['neznámý výsledek zápisu', { uncertain: true }, 'retry', 'retry'],
    ['období se nenačetla', { loadFailed: true }, 'refresh', 'refresh'],
    ['změna odjinud nad rozepsaným formulářem', { outdated: true, form: 'profile' }, 'refresh', 'refresh'],
    ['firma bez období', { hasPeriods: false, periodSelected: false }, 'createPeriod', 'none'],
    ['nevybrané období', { periodSelected: false }, 'none', 'none'],
    ['otevřená rekapitulace', { reviewOpen: true }, 'confirmForm', 'confirmForm'],
    ['otevřený formulář profilu', { form: 'profile' }, 'profileForm', 'profileForm'],
    ['otevřená akceptace', { form: 'accept' }, 'acceptForm', 'acceptForm'],
    ['otevřené odvolání', { form: 'revoke' }, 'revokeForm', 'revokeForm'],
    ['nepodporované období', { supported: false, hasProfile: false }, 'none', 'none'],
    ['chybí profil', { hasProfile: false }, 'profileForm', 'none'],
    ['chybí profil v uzavřeném období', { hasProfile: false, periodLocked: true }, 'none', 'none'],
    ['neověřeno', { readinessChecked: false, calculationReady: false }, 'check', 'check'],
    ['neověřeno a na řadě je posouzení', { readinessChecked: false, calculationReady: false, stepTodo: 'assessment' }, 'assessment', 'check'],
    ['neověřeno a na řadě je odmítnutý profil', { readinessChecked: false, calculationReady: false, stepTodo: 'profile' }, 'editProfile', 'check'],
    ['výpočet se nenačetl kvůli síti', { native: 'network' }, 'check', 'check'],
    ['důkaz výpočtu nesouhlasí', { native: 'mismatch', filingReady: false }, 'check', 'check'],
    ['výpočet server odmítl', { native: 'rejected', filingReady: false }, 'none', 'none'],
    ['předběžný výpočet', { native: 'preliminary', filingReady: false }, 'none', 'none'],
    ['dokončení blokuje formulář', { ...waiting, finalizeBlock: 'nonprofit_dppo_form_schema_unverified' }, 'none', 'none'],
    ['čeká na akceptaci', waiting, 'accept', 'none'],
    ['připraveno k podání', {}, 'openFiling', 'openFiling'],
  ])('%s', (_name, over, allowed, denied) => {
    expect(step(over)).toBe(allowed)
    expect(step({ ...over, can: none })).toBe(denied)
  })

  it.each<[string, string | null, string, string, string]>([
    // krok, kód, s právy, bez práv, uzavřené období
    ['sources', SOURCES_INCOMPLETE_CODE, 'findings', 'none', 'none'],
    ['sources', 'nonprofit_dppo_assessment_required', 'assessment', 'none', 'none'],
    ['sources', 'nonprofit_dppo_j6_receipt_invalid', 'assessment', 'none', 'none'],
    ['sources', 'neznamy_kod', 'assessment', 'none', 'none'],
    ['profile_match', 'nonprofit_dppo_profile_conflict', 'assessment', 'none', 'none'],
    ['legal_profile', 'nonprofit_legal_profile_invalid', 'editProfile', 'none', 'none'],
    ['return_data', 'statement_result_pending_approval_unresolved', 'resultDecision', 'none', 'resultDecision'],
    ['return_data', 'nonprofit_dppo_statement_reconciliation_failed', 'check', 'check', 'check'],
  ])('krok %s s kódem %s', (name, code, allowed, denied, closed) => {
    const key = name as Parameters<typeof failed>[0]
    expect(failed(key, code)).toBe(allowed)
    expect(failed(key, code, { can: none })).toBe(denied)
    expect(failed(key, code, { periodLocked: true })).toBe(closed)
  })

  it('účetní bez práva uzavírat období doplní členění, posouzení ale nepotvrdí', () => {
    const can = { ...none, writeAccounting: true }
    expect(failed('sources', SOURCES_INCOMPLETE_CODE, { can })).toBe('findings')
    expect(failed('sources', 'nonprofit_dppo_assessment_required', { can })).toBe('none')
  })

  it('obecná chyba bez kroku nabídne nové ověření', () => {
    expect(step({ calculationReady: false, native: 'none', failedStep: null })).toBe('check')
  })

  it('bez práva na výkazy zůstává správci akceptace', () => {
    expect(step({ ...waiting, native: 'forbidden' })).toBe('accept')
  })

  it('smíšená práva: každý krok drží jen své právo', () => {
    const accountant = { ...none, writeAccounting: true, createPeriod: true }, manager = { ...none, manage: true }
    expect(step({ hasPeriods: false, periodSelected: false, can: accountant })).toBe('createPeriod')
    expect(step({ hasProfile: false, can: accountant })).toBe('none')
    expect(step({ hasProfile: false, can: manager })).toBe('profileForm')
    expect(failed('sources', SOURCES_INCOMPLETE_CODE, { can: manager })).toBe('none')
    expect(failed('return_data', 'statement_result_pending_approval_unresolved', { can: accountant })).toBe('none')
    expect(step({ ...waiting, can: manager })).toBe('none')
  })

  it('nejistý výsledek má přednost před chybou načtení, rekapitulací i formulářem', () => {
    expect(step({ uncertain: true, loadFailed: true, reviewOpen: true, form: 'accept' })).toBe('retry')
    expect(step({ reviewOpen: true, form: 'profile' })).toBe('confirmForm')
  })
})
