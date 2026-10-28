#!/usr/bin/env node
'use strict'

const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')
const www = path.join(root, 'CashRegister', 'wwwroot')
const checkOnly = process.argv.includes('--check')
let stale = 0

for (const name of fs.readdirSync(www).filter(file => file.endsWith('.html'))) {
  const file = path.join(www, name)
  let source = fs.readFileSync(file, 'utf8')
  const i18nTag = '<script src="i18n.js"></script>'
  const marker = '<script src="common.js">'
  const i18nIndex = source.indexOf(i18nTag)
  const commonIndex = source.indexOf(marker)
  if (commonIndex < 0) {
    console.error(`MISSING_COMMON_SCRIPT ${name}`)
    process.exitCode = 1
    continue
  }
  if (i18nIndex >= 0 && i18nIndex < commonIndex) continue
  stale++
  if (checkOnly) {
    console.error(`STALE ${name}`)
    continue
  }
  if (i18nIndex >= 0) {
    source = source.replace(new RegExp(`\\s*${i18nTag.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`), '')
  }
  fs.writeFileSync(
    file,
    source.replace(marker, '<script src="i18n.js"></script>\n    ' + marker)
  )
}

if (checkOnly && stale > 0) process.exitCode = 1
console.log(checkOnly
  ? (stale ? 'CASHIER_I18N_HTML_STALE' : 'CASHIER_I18N_HTML_PASS')
  : `CASHIER_I18N_HTML_WRITTEN pages=${stale}`)
