/**
 * Legacy i18n facade. The source of truth is shared/i18n and src/i18n/runtime.js.
 */
import {
  i18nBundle,
  localeMetadata,
  getSavedLocale,
  translate
} from '@/i18n/runtime.js'

export const LANGUAGES = i18nBundle.locales

export function getLanguages() {
  return LANGUAGES
}

export function getLanguage() {
  return getSavedLocale()
}

export function getLocaleMetadata(code = getLanguage()) {
  return localeMetadata(code)
}

export function isRTL(code = getLanguage()) {
  const meta = localeMetadata(code)
  return !!meta && meta.direction === 'rtl'
}

export function t(key, params = {}) {
  return translate(key, params)
}

export default { LANGUAGES, getLanguages, getLanguage, getLocaleMetadata, isRTL, t }
