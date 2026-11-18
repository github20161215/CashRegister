#!/usr/bin/env node
'use strict'

/**
 * B5 M5 点餐宝预约桌 i18n key（幂等）。
 * 运行：node tools/add-b5-m5-i18n.mjs
 * 中文/繁体/英文提供完整翻译；其余 locale 先用英文兜底，保证 23 locale 键集合一致。
 */
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const dir = path.join(root, 'shared', 'i18n')
const metadata = JSON.parse(fs.readFileSync(path.join(dir, 'locales.json'), 'utf8'))

const keys = {
  waiter: {
    tables: {
      reservationDetailTitle: 'reservationDetailTitle',
      reservationNo: 'reservationNo',
      reservationCustomer: 'reservationCustomer',
      reservationPhone: 'reservationPhone',
      reservationGuests: 'reservationGuests',
      reservationTime: 'reservationTime',
      reservationTable: 'reservationTable',
      reservationDeposit: 'reservationDeposit',
      reservationStatus: 'reservationStatus',
      statusPending: 'statusPending',
      statusVerified: 'statusVerified',
      statusCancelled: 'statusCancelled',
      statusExpired: 'statusExpired',
      reservationOpen: 'reservationOpen',
      reservationCancel: 'reservationCancel',
      reservationReturn: 'reservationReturn',
      reservationCancelTitle: 'reservationCancelTitle',
      reservationCancelHint: 'reservationCancelHint',
      reservationDepositDest: 'reservationDepositDest',
      reservationDepositRequired: 'reservationDepositRequired',
      depositDestOriginal: 'depositDestOriginal',
      depositDestStore: 'depositDestStore',
      depositDestForfeit: 'depositDestForfeit',
      reservationOpenSuccess: 'reservationOpenSuccess',
      reservationCancelSuccess: 'reservationCancelSuccess',
      reservationCancelConfirm: 'reservationCancelConfirm',
      reservationCancelFailed: 'reservationCancelFailed',
      reservationLoadFailed: 'reservationLoadFailed',
      reservationNoLongerValid: 'reservationNoLongerValid',
      reservationGuestInherited: 'reservationGuestInherited',
      peopleRange: 'peopleRange'
    }
  }
}

const en = {
  waiter: {
    tables: {
      reservationDetailTitle: 'Reservation details',
      reservationNo: 'Reservation no.',
      reservationCustomer: 'Guest',
      reservationPhone: 'Phone',
      reservationGuests: 'Guests',
      reservationTime: 'Reservation time',
      reservationTable: 'Table',
      reservationDeposit: 'Deposit',
      reservationStatus: 'Status',
      statusPending: 'Pending',
      statusVerified: 'Verified',
      statusCancelled: 'Cancelled',
      statusExpired: 'Expired',
      reservationOpen: 'Seat reservation',
      reservationCancel: 'Cancel reservation',
      reservationReturn: 'Back',
      reservationCancelTitle: 'Cancel reservation',
      reservationCancelHint: 'This reservation has a deposit. Choose where the deposit goes before cancelling.',
      reservationDepositDest: 'Deposit destination',
      reservationDepositRequired: 'Choose a deposit destination',
      depositDestOriginal: 'Refund original payment',
      depositDestStore: 'Transfer to store balance',
      depositDestForfeit: 'Forfeit as cancellation fee',
      reservationOpenSuccess: 'Reservation table opened',
      reservationCancelSuccess: 'Reservation cancelled',
      reservationCancelConfirm: 'Cancel this reservation?',
      reservationCancelFailed: 'Unable to cancel the reservation',
      reservationLoadFailed: 'Unable to load reservation details',
      reservationNoLongerValid: 'This reservation is no longer valid',
      reservationGuestInherited: 'Guest name, party size, deposit and table will be inherited',
      peopleRange: 'Enter a whole number from 1 to 99'
    }
  }
}

const zh = {
  waiter: {
    tables: {
      reservationDetailTitle: '预约详情',
      reservationNo: '预约单号',
      reservationCustomer: '预约人',
      reservationPhone: '手机号',
      reservationGuests: '就餐人数',
      reservationTime: '预约时间',
      reservationTable: '桌台',
      reservationDeposit: '订金',
      reservationStatus: '状态',
      statusPending: '待核销',
      statusVerified: '已核销',
      statusCancelled: '已取消',
      statusExpired: '已过期',
      reservationOpen: '预约开台',
      reservationCancel: '取消预约',
      reservationReturn: '返回',
      reservationCancelTitle: '取消预约',
      reservationCancelHint: '该预约有订金，请选择订金去向后再取消。',
      reservationDepositDest: '订金去向',
      reservationDepositRequired: '请选择订金去向',
      depositDestOriginal: '原路退回',
      depositDestStore: '转门店储值',
      depositDestForfeit: '违约金没收',
      reservationOpenSuccess: '预约开台成功',
      reservationCancelSuccess: '预约已取消',
      reservationCancelConfirm: '确定取消该预约？',
      reservationCancelFailed: '预约取消失败',
      reservationLoadFailed: '预约详情加载失败',
      reservationNoLongerValid: '预约已失效，无法开台',
      reservationGuestInherited: '已继承预约人、人数、订金和桌台',
      peopleRange: '用餐人数必须为 1-99 的整数'
    }
  }
}

const zhTw = {
  waiter: {
    tables: {
      reservationDetailTitle: '預約詳情',
      reservationNo: '預約單號',
      reservationCustomer: '預約人',
      reservationPhone: '手機號',
      reservationGuests: '用餐人數',
      reservationTime: '預約時間',
      reservationTable: '桌台',
      reservationDeposit: '訂金',
      reservationStatus: '狀態',
      statusPending: '待核銷',
      statusVerified: '已核銷',
      statusCancelled: '已取消',
      statusExpired: '已過期',
      reservationOpen: '預約開台',
      reservationCancel: '取消預約',
      reservationReturn: '返回',
      reservationCancelTitle: '取消預約',
      reservationCancelHint: '該預約有訂金，請選擇訂金去向後再取消。',
      reservationDepositDest: '訂金去向',
      reservationDepositRequired: '請選擇訂金去向',
      depositDestOriginal: '原路退回',
      depositDestStore: '轉門店儲值',
      depositDestForfeit: '違約金沒收',
      reservationOpenSuccess: '預約開台成功',
      reservationCancelSuccess: '預約已取消',
      reservationCancelConfirm: '確定取消該預約？',
      reservationCancelFailed: '預約取消失敗',
      reservationLoadFailed: '預約詳情載入失敗',
      reservationNoLongerValid: '預約已失效，無法開台',
      reservationGuestInherited: '已繼承預約人、人數、訂金和桌台',
      peopleRange: '用餐人數必須為 1-99 的整數'
    }
  }
}

function setPath(obj, parts, value) {
  let cur = obj
  for (let i = 0; i < parts.length - 1; i++) {
    const p = parts[i]
    if (!cur[p] || typeof cur[p] !== 'object') cur[p] = {}
    cur = cur[p]
  }
  cur[parts[parts.length - 1]] = value
}

function lookup(obj, parts) {
  let cur = obj
  for (const p of parts) {
    if (!cur || typeof cur !== 'object') return undefined
    cur = cur[p]
  }
  return cur
}

const locales = metadata.locales.map(l => l.code)
let count = 0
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
        if (code === 'zh-CN') count++
      }
    }
  }
  const indentMatch = raw.match(/^\{\r?\n([ \t]+)"/)
  const indent = indentMatch ? indentMatch[1] : 2
  const trailing = raw.endsWith('\n') ? '\n' : ''
  fs.writeFileSync(file, JSON.stringify(data, null, indent) + trailing)
}
console.log(`B5_M5_I18N_WRITTEN locales=${locales.length} keys=${count}`)
