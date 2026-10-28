import { createI18n } from 'vue-i18n'
import bundle from './index.js'

const STORAGE_KEY = 'lsf_locale'
const localeCodes = new Set(bundle.locales.map(locale => locale.code))
let appI18n = null
const LEGACY_CODES = {
  en: 'en-US', es: 'es-ES', ja: 'ja-JP', ko: 'ko-KR', th: 'th-TH',
  vi: 'vi-VN', ms: 'ms-MY', id: 'id-ID', ar: 'ar-SA', de: 'de-DE',
  fr: 'fr-FR', pt: 'pt-BR', it: 'it-IT', tr: 'tr-TR', ug: 'ug-CN',
  ru: 'ru-RU', lo: 'lo-LA', km: 'km-KH', my: 'my-MM', fil: 'fil-PH',
  bo: 'bo-CN'
}

function normalizeLocale(value) {
  value = String(value || '')
  if (localeCodes.has(value)) return value
  if (LEGACY_CODES[value]) return LEGACY_CODES[value]
  if (/^zh/i.test(value)) {
    return /TW|HK|Hant/i.test(value) ? 'zh-TW' : 'zh-CN'
  }
  return ''
}

export function getSavedLocale() {
  let saved = ''
  let legacy = ''
  try {
    saved = String(uni.getStorageSync(STORAGE_KEY) || '')
    legacy = String(uni.getStorageSync('language') || '')
  } catch (e) { /* storage may be unavailable during bootstrap */ }
  const normalizedSaved = normalizeLocale(saved)
  if (normalizedSaved) return normalizedSaved
  const normalizedLegacy = normalizeLocale(legacy)
  if (normalizedLegacy) return normalizedLegacy
  const system = normalizeLocale(String(uni.getLocale ? uni.getLocale() : ''))
  if (system) return system
  return bundle.defaultLocale
}

export function localeMetadata(code) {
  return bundle.locales.find(locale => locale.code === code) || null
}

export function applyDocumentLocale(code) {
  const meta = localeMetadata(code)
  // #ifdef H5
  if (typeof document !== 'undefined') {
    document.documentElement.lang = code
    document.documentElement.dir = meta && meta.direction === 'rtl' ? 'rtl' : 'ltr'
  }
  // #endif
  return meta && meta.direction === 'rtl' ? 'rtl' : 'ltr'
}

export function createAppI18n() {
  if (appI18n) return appI18n
  const locale = getSavedLocale()
  const i18n = createI18n({
    legacy: false,
    locale,
    fallbackLocale: bundle.fallbackLocale,
    messages: bundle.messages,
    missingWarn: false,
    fallbackWarn: false
  })
  applyDocumentLocale(locale)
  appI18n = i18n
  return i18n
}

export function setLocale(i18n, code) {
  if (!localeCodes.has(code)) return false
  i18n.global.locale.value = code
  try {
    uni.setStorageSync(STORAGE_KEY, code)
  } catch (e) { /* ignore */ }
  applyDocumentLocale(code)
  try {
    uni.$emit('locale-change', code)
  } catch (e) { /* ignore */ }
  return true
}

export function translate(key, params = {}) {
  if (!appI18n) return key
  return appI18n.global.t(key, params)
}

export { bundle as i18nBundle }
export default { createAppI18n, getSavedLocale, setLocale, translate, localeMetadata, applyDocumentLocale }
