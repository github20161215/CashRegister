#!/usr/bin/env node
'use strict'

/**
 * B5 M2-R1 新增 i18n key（幂等）。
 * 运行：node tools/add-b5-m2-r1-i18n.mjs
 * 说明：中文/繁体/英文提供完整翻译；其余 locale 先用英文兜底，
 *       保证 23 个 locale 键集合、占位符集合一致。
 */
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const dir = path.join(root, 'shared', 'i18n')
const metadata = JSON.parse(fs.readFileSync(path.join(dir, 'locales.json'), 'utf8'))

const keys = {
  cashier: {
    tables: {
      depositDestLabel: 'depositDestLabel',
      depositDestPlaceholder: 'depositDestPlaceholder',
      walkInDepositHint: 'walkInDepositHint'
    }
  }
}

const en = {
  cashier: {
    tables: {
      depositDestLabel: 'Deposit destination',
      depositDestPlaceholder: 'Select deposit destination',
      walkInDepositHint: 'This reservation has a {amount} deposit. Choose where the deposit goes before a walk-in opens the table.'
    }
  }
}

const zh = {
  cashier: {
    tables: {
      depositDestLabel: '订金去向',
      depositDestPlaceholder: '请选择订金去向',
      walkInDepositHint: '该预约已收订金 {amount}，散客占用前必须选择订金去向。'
    }
  }
}

const zhTw = {
  cashier: {
    tables: {
      depositDestLabel: '訂金去向',
      depositDestPlaceholder: '請選擇訂金去向',
      walkInDepositHint: '該預約已收訂金 {amount}，散客佔用前必須選擇訂金去向。'
    }
  }
}

function setPath(obj, pathParts, value) {
  let cur = obj
  for (let i = 0; i < pathParts.length - 1; i++) {
    const p = pathParts[i]
    if (!cur[p] || typeof cur[p] !== 'object') cur[p] = {}
    cur = cur[p]
  }
  cur[pathParts[pathParts.length - 1]] = value
}

function lookup(obj, pathParts) {
  let cur = obj
  for (const p of pathParts) {
    if (!cur || typeof cur !== 'object') return undefined
    cur = cur[p]
  }
  return cur
}

const locales = metadata.locales.map(l => l.code)
for (const code of locales) {
  const file = path.join(dir, `${code}.json`)
  const raw = fs.readFileSync(file, 'utf8')
  const data = JSON.parse(raw)
  const source = code === 'zh-CN' ? zh : code === 'zh-TW' ? zhTw : en
  for (const ns of Object.keys(keys)) {
    for (const group of Object.keys(keys[ns])) {
      for (const key of Object.keys(keys[ns][group])) {
        const parts = [ns, group, key]
        setPath(data, parts, lookup(source, parts))
      }
    }
  }
  const indentMatch = raw.match(/^\{\r?\n([ \t]+)"/)
  const indent = indentMatch ? indentMatch[1] : 2
  const trailing = raw.endsWith('\n') ? '\n' : ''
  fs.writeFileSync(file, JSON.stringify(data, null, indent) + trailing)
}
console.log(`B5_M2_R1_I18N_WRITTEN locales=${locales.length} keys=${Object.values(keys).reduce((n, g) => n + Object.values(g).reduce((m, s) => m + Object.keys(s).length, 0), 0)}`)
