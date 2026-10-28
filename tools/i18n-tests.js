#!/usr/bin/env node
'use strict'

const fs = require('fs')
const path = require('path')
const { execFileSync } = require('child_process')

const root = path.resolve(__dirname, '..')
const dir = path.join(root, 'shared', 'i18n')
const metadata = JSON.parse(fs.readFileSync(path.join(dir, 'locales.json'), 'utf8'))
const expectedCodes = [
  'zh-CN', 'zh-TW', 'en-US', 'es-ES', 'ja-JP', 'ko-KR', 'th-TH', 'vi-VN',
  'ms-MY', 'id-ID', 'ar-SA', 'de-DE', 'fr-FR', 'pt-BR', 'it-IT', 'tr-TR',
  'ug-CN', 'ru-RU', 'lo-LA', 'km-KH', 'my-MM', 'fil-PH', 'bo-CN'
]
const failures = []

function fail(message) {
  failures.push(message)
}

function flatten(value, prefix = '') {
  const out = {}
  for (const [key, child] of Object.entries(value)) {
    const full = prefix ? `${prefix}.${key}` : key
    if (child && typeof child === 'object' && !Array.isArray(child)) {
      Object.assign(out, flatten(child, full))
    } else {
      out[full] = child
    }
  }
  return out
}

function placeholders(value) {
  return [...String(value).matchAll(/\{([A-Za-z0-9_]+)\}/g)].map(match => match[1]).sort()
}

const actualCodes = metadata.locales.map(locale => locale.code)
if (JSON.stringify(actualCodes) !== JSON.stringify(expectedCodes)) {
  fail('locales.json does not contain the required 23 locales in canonical order')
}
if (new Set(actualCodes).size !== actualCodes.length) fail('duplicate locale code')

for (const locale of metadata.locales) {
  const expectedDirection = ['ar-SA', 'ug-CN'].includes(locale.code) ? 'rtl' : 'ltr'
  if (locale.direction !== expectedDirection) fail(`${locale.code} direction must be ${expectedDirection}`)
  if (!['draft', 'beta', 'released'].includes(locale.status)) {
    fail(`${locale.code} has invalid release status`)
  }
}

const baseline = flatten(JSON.parse(fs.readFileSync(path.join(dir, 'zh-CN.json'), 'utf8')))
const baselineKeys = Object.keys(baseline).sort()
for (const code of expectedCodes) {
  const file = path.join(dir, `${code}.json`)
  if (!fs.existsSync(file)) {
    fail(`missing locale ${code}`)
    continue
  }
  const flat = flatten(JSON.parse(fs.readFileSync(file, 'utf8')))
  const keys = Object.keys(flat).sort()
  if (JSON.stringify(keys) !== JSON.stringify(baselineKeys)) {
    fail(`${code} key set differs from zh-CN`)
  }
  for (const key of keys) {
    if (typeof flat[key] !== 'string' || flat[key].trim() === '') {
      fail(`${code}.${key} is empty or non-string`)
      continue
    }
    if (JSON.stringify(placeholders(flat[key])) !== JSON.stringify(placeholders(baseline[key]))) {
      fail(`${code}.${key} placeholder set differs`)
    }
  }
}

function sourceFiles(directory) {
  const out = []
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    if (entry.name === 'node_modules' || entry.name === 'dist' || entry.name === 'unpackage') continue
    const full = path.join(directory, entry.name)
    if (entry.isDirectory()) out.push(...sourceFiles(full))
    else if (/\.(vue|js)$/.test(entry.name)) out.push(full)
  }
  return out
}

for (const app of ['uniapp-boss', 'uniapp-waiter', 'uniapp-kds', 'uniapp-h5']) {
  for (const file of sourceFiles(path.join(root, app, 'src'))) {
    if (file.includes(`${path.sep}i18n${path.sep}`)) continue
    const text = fs.readFileSync(file, 'utf8')
    for (const match of text.matchAll(/(?:this\.)?\$t\(\s*['"]([A-Za-z0-9_.-]+)['"]/g)) {
      if (match[1].endsWith('.')) continue // dynamic prefix such as $t('kds.' + key)
      if (!(match[1] in baseline)) {
        fail(`${path.relative(root, file)} references missing i18n key ${match[1]}`)
      }
    }
  }
}

try {
  execFileSync(process.execPath, [path.join(__dirname, 'sync-i18n.js'), '--check'], {
    cwd: root,
    stdio: 'pipe'
  })
} catch (error) {
  fail(`generated app copies are stale: ${String(error.stdout || error.message).trim()}`)
}

try {
  execFileSync(process.execPath, [path.join(__dirname, 'sync-cashier-i18n-html.js'), '--check'], {
    cwd: root,
    stdio: 'pipe'
  })
} catch (error) {
  fail(`cashier HTML i18n bootstrap is stale: ${String(error.stdout || error.message).trim()}`)
}

try {
  execFileSync(process.execPath, [path.join(__dirname, 'cashier-i18n-runtime-tests.js')], {
    cwd: root,
    stdio: 'pipe'
  })
} catch (error) {
  fail(`cashier runtime tests failed: ${String(error.stdout || error.message).trim()}`)
}

const cashierRoot = path.join(root, 'CashRegister', 'wwwroot')
for (const file of sourceFiles(cashierRoot)) {
  if (path.basename(file) === 'i18n.js') continue
  const text = fs.readFileSync(file, 'utf8')
  for (const match of text.matchAll(/(?:(?:I18n|App)\.t|\bT)\(\s*['"]([A-Za-z0-9_.-]+)['"]/g)) {
    if (match[1].endsWith('.')) continue
    if (!(match[1] in baseline)) {
      fail(`${path.relative(root, file)} references missing cashier i18n key ${match[1]}`)
    }
  }
}
for (const name of fs.readdirSync(cashierRoot).filter(file => file.endsWith('.html'))) {
  const text = fs.readFileSync(path.join(cashierRoot, name), 'utf8')
  for (const match of text.matchAll(/data-i18n(?:-placeholder|-title|-aria-label|-alt)?="([A-Za-z0-9_.-]+)"/g)) {
    if (!(match[1] in baseline)) {
      fail(`${path.relative(root, path.join(cashierRoot, name))} references missing cashier i18n key ${match[1]}`)
    }
  }
}

if (failures.length) {
  for (const failure of failures) console.error(`FAIL ${failure}`)
  process.exit(1)
}
const released = metadata.locales.filter(locale => locale.status === 'released').length
const draft = metadata.locales.filter(locale => locale.status === 'draft').length
console.log(`I18N PASS locales=${expectedCodes.length} released=${released} draft=${draft} keys=${baselineKeys.length}`)
