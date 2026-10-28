#!/usr/bin/env node
'use strict'

const fs = require('fs')
const path = require('path')
const vm = require('vm')

const root = path.resolve(__dirname, '..')
const source = fs.readFileSync(path.join(root, 'CashRegister', 'wwwroot', 'i18n.js'), 'utf8')
const storage = new Map()
const events = []
const titleElement = {
  textContent: '',
  getAttribute(name) {
    if (name === 'data-i18n') return 'cashier.login.title'
    return null
  }
}
const revenueElement = {
  textContent: '',
  getAttribute(name) {
    if (name === 'data-i18n') return 'cashier.main.revenueToday'
    if (name === 'data-i18n-params') return '{"range":"08:00"}'
    return null
  }
}
const placeholderElement = {
  placeholder: '',
  getAttribute(name) {
    if (name === 'data-i18n-placeholder') return 'cashier.login.employeePlaceholder'
    return null
  },
  setAttribute(name, value) {
    if (name === 'placeholder') this.placeholder = value
  }
}

const windowObject = {
  localStorage: {
    getItem: key => storage.has(key) ? storage.get(key) : null,
    setItem: (key, value) => storage.set(key, String(value))
  },
  navigator: { language: 'zh-CN' },
  location: { reload() {} },
  dispatchEvent(event) { events.push(event); return true }
}
windowObject.window = windowObject

const documentObject = {
  documentElement: { lang: 'zh-CN', dir: 'ltr' },
  querySelectorAll(selector) {
    if (selector === '[data-i18n]') return [titleElement, revenueElement]
    if (selector === '[data-i18n-placeholder]') return [placeholderElement]
    return []
  },
  addEventListener() {}
}

const context = vm.createContext({
  window: windowObject,
  document: documentObject,
  navigator: windowObject.navigator,
  localStorage: windowObject.localStorage,
  CustomEvent: class CustomEvent {
    constructor(type, init) { this.type = type; this.detail = init && init.detail }
  },
  Intl,
  console
})

vm.runInContext(source, context, { filename: 'CashRegister/wwwroot/i18n.js' })
const i18n = windowObject.I18n
let pass = 0
let fail = 0

function check(name, condition, detail = '') {
  if (condition) {
    pass++
    console.log(`PASS ${name}${detail ? ' — ' + detail : ''}`)
  } else {
    fail++
    console.log(`FAIL ${name}${detail ? ' — ' + detail : ''}`)
  }
}

check('23 locale 元数据', i18n.options().length === 23, String(i18n.options().length))
check('默认简体中文', i18n.current() === 'zh-CN', i18n.current())
check('简体中文登录标题', i18n.t('cashier.login.title') === '收银员登录', i18n.t('cashier.login.title'))
check('data-i18n 自动套用', titleElement.textContent === '收银员登录', titleElement.textContent)
check('data-i18n-params 自动插值', revenueElement.textContent.includes('08:00'), revenueElement.textContent)
check('data-i18n-placeholder 自动套用', placeholderElement.placeholder === '请输入工号或手机号',
  placeholderElement.placeholder)
check('占位符插值', i18n.t('cashier.binding.success', { shop: 'A店' }).includes('A店'),
  i18n.t('cashier.binding.success', { shop: 'A店' }))

check('切换英文', i18n.setLocale('en-US', { notifyHost: false }) && i18n.current() === 'en-US')
check('英文登录标题', i18n.t('cashier.login.title') === 'Cashier Sign In', i18n.t('cashier.login.title'))
check('英文 RTL 关闭', i18n.applyDocumentLocale() === 'ltr')

check('切换繁体中文', i18n.setLocale('zh-TW', { notifyHost: false }) && i18n.current() === 'zh-TW')
check('繁体登录标题', i18n.t('cashier.login.title') === '收銀員登入', i18n.t('cashier.login.title'))

check('日语草案回退英文', i18n.setLocale('ja-JP', { notifyHost: false }) &&
  i18n.current() === 'ja-JP' && i18n.t('cashier.login.title') === 'Cashier Sign In')
check('阿拉伯语 RTL', i18n.setLocale('ar-SA', { notifyHost: false }) &&
  i18n.applyDocumentLocale() === 'rtl')
check('非法 locale 被拒绝且保持当前值', !i18n.setLocale('xx-YY', { notifyHost: false }) &&
  i18n.current() === 'ar-SA', i18n.current())
check('未知键回退调用方文案', i18n.t('cashier.not.exist', null, 'fallback') === 'fallback')
check('locale 已持久化', storage.get('lsf_locale') === 'ar-SA', storage.get('lsf_locale'))

console.log(`\nRESULT pass=${pass} fail=${fail}`)
process.exit(fail === 0 ? 0 : 1)
