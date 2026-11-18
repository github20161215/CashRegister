#!/usr/bin/env node
'use strict'

import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const dir = path.join(root, 'shared', 'i18n')
const metadata = JSON.parse(fs.readFileSync(path.join(dir, 'locales.json'), 'utf8'))

const values = {
  'zh-CN': {
    mustChangeTitle: '首次登录必须修改密码',
    mustChangeOldPlaceholder: '请输入当前密码',
    mustChangeNewPlaceholder: '请输入 6-20 位新密码',
    mustChangeNewRange: '新密码长度必须为 6-20 位',
    mustChangeSame: '新密码不能与当前密码相同',
    mustChangeCancelled: '必须修改密码后才能继续使用',
    mustChangeFailed: '密码修改失败，请重试'
  },
  'zh-TW': {
    mustChangeTitle: '首次登入必須修改密碼',
    mustChangeOldPlaceholder: '請輸入目前密碼',
    mustChangeNewPlaceholder: '請輸入 6-20 位新密碼',
    mustChangeNewRange: '新密碼長度必須為 6-20 位',
    mustChangeSame: '新密碼不能與目前密碼相同',
    mustChangeCancelled: '必須修改密碼後才能繼續使用',
    mustChangeFailed: '密碼修改失敗，請重試'
  },
  en: {
    mustChangeTitle: 'Change password required',
    mustChangeOldPlaceholder: 'Enter current password',
    mustChangeNewPlaceholder: 'Enter a new 6-20 character password',
    mustChangeNewRange: 'New password must be 6-20 characters',
    mustChangeSame: 'New password must differ from current password',
    mustChangeCancelled: 'Change the password before continuing',
    mustChangeFailed: 'Unable to change password. Please retry'
  }
}

let written = 0
for (const locale of metadata.locales.map((item) => item.code)) {
  const file = path.join(dir, `${locale}.json`)
  const raw = fs.readFileSync(file, 'utf8')
  const data = JSON.parse(raw)
  if (!data.boss) data.boss = {}
  if (!data.boss.login) data.boss.login = {}
  Object.assign(data.boss.login, values[locale] || values.en)
  const indentMatch = raw.match(/^\{\r?\n([ \t]+)"/)
  const indent = indentMatch ? indentMatch[1] : 2
  fs.writeFileSync(file, JSON.stringify(data, null, indent) + (raw.endsWith('\n') ? '\n' : ''))
  written++
}

console.log(`BOSS_FORCE_CHANGE_I18N locales=${written} keys=7`)
