#!/usr/bin/env node
'use strict'

/**
 * B5 M2 新增 i18n key（幂等）。
 * 运行：node tools/add-b5-m2-i18n.mjs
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
    tables: {
      customerPhone: 'customerPhone',
      customerPhonePlaceholder: 'customerPhonePlaceholder',
      bookDate: 'bookDate',
      endTime: 'endTime',
      bookDateInvalid: 'bookDateInvalid',
      endTimeInvalid: 'endTimeInvalid',
      reservationGuest: 'reservationGuest',
      walkIn: 'walkIn',
      cancelReservation: 'cancelReservation',
      reservationGuestHint: 'reservationGuestHint',
      walkInHint: 'walkInHint',
      reservationOpened: 'reservationOpened'
    },
    tableManage: {
      areaNameRequired: 'areaNameRequired',
      areaSaved: 'areaSaved',
      renameAreaTitle: 'renameAreaTitle',
      areaRenamed: 'areaRenamed'
    }
  },
  cashier: {
    tables: {
      reservationChoice: 'reservationChoice',
      reservationChoiceHint: 'reservationChoiceHint',
      reservationGuest: 'reservationGuest',
      walkIn: 'walkIn',
      cancelReservation: 'cancelReservation',
      reservationGuestHint: 'reservationGuestHint',
      walkInHint: 'walkInHint',
      depositDestPrompt: 'depositDestPrompt',
      depositDestInvalid: 'depositDestInvalid',
      reservePhone: 'reservePhone',
      reserveDate: 'reserveDate',
      reserveEnd: 'reserveEnd',
      dateRequired: 'dateRequired',
      endTimeInvalid: 'endTimeInvalid'
    }
  }
}

const en = {
  boss: {
    tables: {
      customerPhone: 'Phone',
      customerPhonePlaceholder: 'Contact number',
      bookDate: 'Reservation date',
      endTime: 'End time',
      bookDateInvalid: 'Use date format YYYY-MM-DD',
      endTimeInvalid: 'Use time format HH:MM',
      reservationGuest: 'Reservation guest arrived',
      walkIn: 'Walk-in takes table',
      cancelReservation: 'Cancel reservation',
      reservationGuestHint: 'Name, phone, deposit and party size will be inherited from the reservation.',
      walkInHint: 'The reservation will be cancelled first, then the table can be opened for walk-in guests.',
      reservationOpened: 'Reservation table opened'
    },
    tableManage: {
      areaNameRequired: 'Area name is required',
      areaSaved: 'Area saved',
      renameAreaTitle: 'Rename area',
      areaRenamed: 'Area renamed and tables synced'
    }
  },
  cashier: {
    tables: {
      reservationChoice: 'Reserved table',
      reservationChoiceHint: 'Choose reservation guest, walk-in, or cancel. A walk-in cancels the reservation first.',
      reservationGuest: 'Reservation guest arrived',
      walkIn: 'Walk-in takes table',
      cancelReservation: 'Cancel reservation',
      reservationGuestHint: 'Name, phone, deposit and party size will be inherited; the order will link to the reservation.',
      walkInHint: 'The reservation will be cancelled first, then the table can be opened.',
      depositDestPrompt: 'Enter deposit destination: refund / store balance / forfeit',
      depositDestInvalid: 'Invalid deposit destination',
      reservePhone: 'Phone',
      reserveDate: 'Reservation date',
      reserveEnd: 'End time',
      dateRequired: 'Select reservation date',
      endTimeInvalid: 'End time must be later than start time'
    }
  }
}

const zh = {
  boss: {
    tables: {
      customerPhone: '联系电话',
      customerPhonePlaceholder: '客人手机号（选填）',
      bookDate: '预约日期',
      endTime: '结束时间',
      bookDateInvalid: '日期格式为 YYYY-MM-DD',
      endTimeInvalid: '时间格式为 HH:MM',
      reservationGuest: '预约客人到店',
      walkIn: '散客占用',
      cancelReservation: '取消预约',
      reservationGuestHint: '将继承预约人姓名、电话、订金和人数，订单关联原预约。',
      walkInHint: '将先取消原预约，再以散客开台；预约历史与订金记录保留。',
      reservationOpened: '预约开台成功'
    },
    tableManage: {
      areaNameRequired: '区域名称不能为空',
      areaSaved: '区域已新增',
      renameAreaTitle: '重命名区域',
      areaRenamed: '区域已重命名，桌台已同步'
    }
  },
  cashier: {
    tables: {
      reservationChoice: '预约桌操作',
      reservationChoiceHint: '请选择预约客人到店、散客占用或取消预约；散客占用会先取消原预约。',
      reservationGuest: '预约客人到店',
      walkIn: '散客占用',
      cancelReservation: '取消预约',
      reservationGuestHint: '将继承预约人姓名、电话、订金和人数，并关联原预约',
      walkInHint: '散客占用会先取消原预约，取消后才能开台',
      depositDestPrompt: '请输入定金去向：原路退回 / 转门店储值 / 违约金没收',
      depositDestInvalid: '定金去向不正确',
      reservePhone: '联系电话',
      reserveDate: '预约日期',
      reserveEnd: '结束时间',
      dateRequired: '请选择预约日期',
      endTimeInvalid: '结束时间必须晚于开始时间'
    }
  }
}

const zhTw = {
  boss: {
    tables: {
      customerPhone: '聯絡電話',
      customerPhonePlaceholder: '客人手機號（選填）',
      bookDate: '預約日期',
      endTime: '結束時間',
      bookDateInvalid: '日期格式為 YYYY-MM-DD',
      endTimeInvalid: '時間格式為 HH:MM',
      reservationGuest: '預約客人到店',
      walkIn: '散客佔用',
      cancelReservation: '取消預約',
      reservationGuestHint: '將繼承預約人姓名、電話、訂金和人數，訂單關聯原預約。',
      walkInHint: '將先取消原預約，再以散客開台；預約歷史與訂金記錄保留。',
      reservationOpened: '預約開台成功'
    },
    tableManage: {
      areaNameRequired: '區域名稱不能為空',
      areaSaved: '區域已新增',
      renameAreaTitle: '重新命名區域',
      areaRenamed: '區域已重新命名，桌台已同步'
    }
  },
  cashier: {
    tables: {
      reservationChoice: '預約桌操作',
      reservationChoiceHint: '請選擇預約客人到店、散客佔用或取消預約；散客佔用會先取消原預約。',
      reservationGuest: '預約客人到店',
      walkIn: '散客佔用',
      cancelReservation: '取消預約',
      reservationGuestHint: '將繼承預約人姓名、電話、訂金和人數，並關聯原預約',
      walkInHint: '散客佔用會先取消原預約，取消後才能開台',
      depositDestPrompt: '請輸入定金去向：原路退回 / 轉門店儲值 / 違約金沒收',
      depositDestInvalid: '定金去向不正確',
      reservePhone: '聯絡電話',
      reserveDate: '預約日期',
      reserveEnd: '結束時間',
      dateRequired: '請選擇預約日期',
      endTimeInvalid: '結束時間必須晚於開始時間'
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
        const value = lookup(source, parts)
        setPath(data, parts, value)
      }
    }
  }
  const indentMatch = raw.match(/^\{\r?\n([ \t]+)"/)
  const indent = indentMatch ? indentMatch[1] : 2
  const trailing = raw.endsWith('\n') ? '\n' : ''
  fs.writeFileSync(file, JSON.stringify(data, null, indent) + trailing)
}
console.log(`B5_M2_I18N_WRITTEN locales=${locales.length} keys=${Object.values(keys).reduce((n, g) => n + Object.values(g).reduce((m, s) => m + Object.keys(s).length, 0), 0)}`)
