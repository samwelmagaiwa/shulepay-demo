import { createI18n } from 'vue-i18n'
import en from './en.js'
import sw from './sw.js'
import purchasingEn from './purchasing.en.js'
import purchasingSw from './purchasing.sw.js'
import accessEn from './access.en.js'
import accessSw from './access.sw.js'
import examxEn from './examx.en.js'
import attendxEn from './attendx.en.js'
import attendxSw from './attendx.sw.js'
import printEn from './printing.en.js'
import printSw from './printing.sw.js'
import examxSw from './examx.sw.js'
import expensexEn from './expensex.en.js'
import budgetxEn from './budgetx.en.js'
import budgetxSw from './budgetx.sw.js'
import expensexSw from './expensex.sw.js'

const saved = localStorage.getItem('shulepay_lang') || 'en'

export const i18n = createI18n({
  legacy: false,
  locale: saved,
  fallbackLocale: 'en',
  messages: {
    en: { ...en, purchasing: purchasingEn, access: accessEn, examx: examxEn, printing: printEn, attendx: attendxEn, expensex: expensexEn, budgetx: budgetxEn },
    sw: { ...sw, purchasing: purchasingSw, access: accessSw, examx: examxSw, printing: printSw, attendx: attendxSw, expensex: expensexSw, budgetx: budgetxSw },
  },
})

export function setLocale(lang) {
  i18n.global.locale.value = lang
  localStorage.setItem('shulepay_lang', lang)
  document.documentElement.setAttribute('lang', lang)
}

const appLocale = () => (i18n.global.locale.value === 'sw' ? 'sw-TZ' : 'en-GB')

/**
 * A date written the way the app's language writes it (30 Ago 2026 / 30 Aug 2026), not the
 * browser's. A plain "2026-08-30" is read as that calendar day, so no time zone can shift it.
 */
export function formatDate(value) {
  if (!value) return ''
  const plain = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value))
  const date = plain ? new Date(Number(plain[1]), Number(plain[2]) - 1, Number(plain[3])) : new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return date.toLocaleDateString(appLocale(), { day: 'numeric', month: 'short', year: 'numeric' })
}

/** Date and time in the app's language. */
export function formatDateTime(value) {
  if (!value) return ''
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return date.toLocaleString(appLocale(), { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

/** Month name in the language the app is showing ('long' = January / Januari, 'short' = Jan). */
export function formatMonth(month, style = 'long') {
  const lang = i18n.global.locale.value === 'sw' ? 'sw-TZ' : 'en-GB'
  return new Date(2000, Number(month) - 1, 1).toLocaleString(lang, { month: style })
}
