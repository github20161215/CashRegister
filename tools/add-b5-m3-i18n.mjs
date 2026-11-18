#!/usr/bin/env node
'use strict'

/**
 * B5 M3 新增 i18n key（幂等）。
 * 运行：node tools/add-b5-m3-i18n.mjs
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
  boss: {
    memberDetail: {
      recharge: 'recharge',
      rechargeTitle: 'rechargeTitle',
      principal: 'principal',
      gift: 'gift',
      credit: 'credit',
      availablePlans: 'availablePlans',
      planRule: 'planRule',
      amountPlaceholder: 'amountPlaceholder',
      payMethod: 'payMethod',
      confirmRecharge: 'confirmRecharge',
      rechargeSuccess: 'rechargeSuccess',
      enterAmount: 'enterAmount',
      totalRecharge: 'totalRecharge',
      totalGift: 'totalGift',
      thisPrincipal: 'thisPrincipal',
      thisGift: 'thisGift',
      balanceAfter: 'balanceAfter',
      close: 'close',
      cannotRecharge: 'cannotRecharge'
    }
  }
}

const en = {
  boss: {
    memberDetail: {
      recharge: 'Recharge',
      rechargeTitle: 'Member recharge',
      principal: 'Principal',
      gift: 'Gift',
      credit: 'Credit',
      availablePlans: 'Available offers',
      planRule: 'Min ¥{threshold} → gift ¥{gift} → credit ¥{credit}',
      amountPlaceholder: 'Recharge amount',
      payMethod: 'Payment method',
      confirmRecharge: 'Confirm recharge',
      rechargeSuccess: 'Recharge successful',
      enterAmount: 'Enter a recharge amount',
      totalRecharge: 'Total recharged',
      totalGift: 'Total gifted',
      thisPrincipal: 'Principal this time',
      thisGift: 'Gift this time',
      balanceAfter: 'Balance after recharge',
      close: 'Close',
      cannotRecharge: 'This member has been refunded and cannot recharge'
    }
  }
}

const zh = {
  boss: {
    memberDetail: {
      recharge: '储值充值',
      rechargeTitle: '会员储值',
      principal: '本金',
      gift: '赠送',
      credit: '到账',
      availablePlans: '可用规则',
      planRule: '满 ¥{threshold} 赠 ¥{gift} · 到账 ¥{credit}',
      amountPlaceholder: '输入充值金额',
      payMethod: '收款方式',
      confirmRecharge: '确认充值',
      rechargeSuccess: '充值成功',
      enterAmount: '请输入充值金额',
      totalRecharge: '累计充值',
      totalGift: '累计赠送',
      thisPrincipal: '本次本金',
      thisGift: '本次赠送',
      balanceAfter: '充值后余额',
      close: '关闭',
      cannotRecharge: '该会员已退卡，不能储值'
    }
  }
}

const zhTw = {
  boss: {
    memberDetail: {
      recharge: '儲值充值',
      rechargeTitle: '會員儲值',
      principal: '本金',
      gift: '贈送',
      credit: '到賬',
      availablePlans: '可用規則',
      planRule: '滿 ¥{threshold} 贈 ¥{gift} · 到賬 ¥{credit}',
      amountPlaceholder: '輸入充值金額',
      payMethod: '收款方式',
      confirmRecharge: '確認充值',
      rechargeSuccess: '充值成功',
      enterAmount: '請輸入充值金額',
      totalRecharge: '累計充值',
      totalGift: '累計贈送',
      thisPrincipal: '本次本金',
      thisGift: '本次贈送',
      balanceAfter: '充值後餘額',
      close: '關閉',
      cannotRecharge: '該會員已退卡，不能儲值'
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
console.log(`B5_M3_I18N_WRITTEN locales=${locales.length} keys=${Object.values(keys).reduce((n, g) => n + Object.values(g).reduce((m, s) => m + Object.keys(s).length, 0), 0)}`)
