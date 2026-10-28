#!/usr/bin/env node
'use strict'

const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')
const dir = path.join(root, 'shared', 'i18n')
const metadata = JSON.parse(fs.readFileSync(path.join(dir, 'locales.json'), 'utf8'))
const english = JSON.parse(fs.readFileSync(path.join(dir, 'en-US.json'), 'utf8'))

function fill(target, source) {
  for (const [key, value] of Object.entries(source)) {
    if (value && typeof value === 'object' && !Array.isArray(value)) {
      if (!target[key] || typeof target[key] !== 'object' || Array.isArray(target[key])) {
        target[key] = {}
      }
      fill(target[key], value)
    } else if (!(key in target) || target[key] === '') {
      target[key] = value
    }
  }
}

let updated = 0
for (const locale of metadata.locales) {
  if (locale.status !== 'draft') continue
  const file = path.join(dir, `${locale.code}.json`)
  const data = JSON.parse(fs.readFileSync(file, 'utf8'))
  const before = JSON.stringify(data)
  fill(data, english)
  const after = JSON.stringify(data)
  if (before !== after) {
    fs.writeFileSync(file, JSON.stringify(data, null, 2) + '\n')
    updated++
  }
}
console.log(`I18N_DRAFTS_FILLED updated=${updated}`)
