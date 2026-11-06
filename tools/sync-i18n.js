#!/usr/bin/env node
'use strict'

const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')
const sourceDir = path.join(root, 'shared', 'i18n')
const apps = ['uniapp-boss', 'uniapp-waiter', 'uniapp-kds', 'uniapp-h5']
const checkOnly = process.argv.includes('--check')

const metadata = JSON.parse(fs.readFileSync(path.join(sourceDir, 'locales.json'), 'utf8'))
const codes = metadata.locales.map(locale => locale.code)
const expected = new Map()

for (const code of codes) {
  expected.set(`${code}.json`, fs.readFileSync(path.join(sourceDir, `${code}.json`), 'utf8'))
}
expected.set('locales.json', fs.readFileSync(path.join(sourceDir, 'locales.json'), 'utf8'))

const imports = metadata.locales.map((locale, index) =>
  `import locale${index} from './locales/${locale.code}.json'`
).join('\n')
const entries = metadata.locales.map((locale, index) =>
  `  '${locale.code}': locale${index}`
).join(',\n')
expected.set('index.js', `${imports}
import metadata from './locales.json'

export const locales = metadata.locales
export const defaultLocale = metadata.defaultLocale
export const fallbackLocale = metadata.fallbackLocale
export const messages = {
${entries}
}

export default { locales, defaultLocale, fallbackLocale, messages }
`)

const runtimeTemplate = fs.readFileSync(path.join(sourceDir, 'runtime.template.js'), 'utf8')
const pickerTemplate = fs.readFileSync(path.join(sourceDir, 'locale-picker.template.vue'), 'utf8')
const cashierRuntimeTemplate = fs.readFileSync(
  path.join(sourceDir, 'cashier-runtime.template.js'),
  'utf8'
)

let stale = 0
for (const app of apps) {
  const targetDir = path.join(root, app, 'src', 'i18n')
  const localeDir = path.join(targetDir, 'locales')
  if (!checkOnly) {
    fs.mkdirSync(localeDir, { recursive: true })
  }
  for (const [name, content] of expected) {
    const target = name === 'index.js'
      ? path.join(targetDir, name)
      : name === 'locales.json'
        ? path.join(targetDir, name)
        : path.join(localeDir, name)
    const current = fs.existsSync(target) ? fs.readFileSync(target, 'utf8') : null
    if (current !== content) {
      stale++
      if (checkOnly) {
        console.error(`STALE ${path.relative(root, target)}`)
      } else {
        fs.writeFileSync(target, content)
      }
    }
  }
  for (const [relative, content] of [
    [path.join('src', 'i18n', 'runtime.js'), runtimeTemplate],
    [path.join('src', 'components', 'locale-picker.vue'), pickerTemplate]
  ]) {
    const target = path.join(root, app, relative)
    const current = fs.existsSync(target) ? fs.readFileSync(target, 'utf8') : null
    if (current === content) continue
    stale++
    if (checkOnly) {
      console.error(`STALE ${path.relative(root, target)}`)
    } else {
      fs.mkdirSync(path.dirname(target), { recursive: true })
      fs.writeFileSync(target, content)
    }
  }
}

// 收银端离线资源必须覆盖全部 23 个 locale（released / beta / draft 都要打包），
// 否则日语、阿拉伯语等会回退英文。locale 元数据保留 status 原值，界面仍显示 Draft。
const cashierMessages = {}
for (const locale of metadata.locales) {
  cashierMessages[locale.code] = JSON.parse(
    fs.readFileSync(path.join(sourceDir, `${locale.code}.json`), 'utf8')
  )
}
const cashierRuntime = cashierRuntimeTemplate
  .replace('__LOCALES__', JSON.stringify(metadata.locales))
  .replace('__MESSAGES__', JSON.stringify(cashierMessages))
const cashierTarget = path.join(root, 'CashRegister', 'wwwroot', 'i18n.js')
const cashierCurrent = fs.existsSync(cashierTarget)
  ? fs.readFileSync(cashierTarget, 'utf8')
  : null
if (cashierCurrent !== cashierRuntime) {
  stale++
  if (checkOnly) {
    console.error(`STALE ${path.relative(root, cashierTarget)}`)
  } else {
    fs.mkdirSync(path.dirname(cashierTarget), { recursive: true })
    fs.writeFileSync(cashierTarget, cashierRuntime)
  }
}

if (checkOnly && stale > 0) {
  process.exit(1)
}
console.log(checkOnly ? 'I18N_SYNC_PASS' : `I18N_SYNC_WRITTEN apps=${apps.length} cashier=1 locales=${codes.length}`)
