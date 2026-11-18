#!/usr/bin/env node
'use strict'

/**
 * B5 M5 点餐宝 UI / 接线静态测试。
 * 后端行为由 tools/b5-m5-tests.php 真实库验证；本文件只检查页面接线与关键分支，
 * 避免“只改文案/只隐藏按钮”。
 */
const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')
let pass = 0
let fail = 0
function check(name, ok, detail = '') {
  if (ok) { pass++; console.log(`PASS ${name}`) }
  else { fail++; console.log(`FAIL ${name}${detail ? ' — ' + detail : ''}`) }
}
function read(rel) { return fs.readFileSync(path.join(root, rel), 'utf8') }

const vue = read('uniapp-waiter/src/pages/waiter/table-overview/table-overview.vue')
const api = read('uniapp-waiter/src/api/index.js')
const waiterTrait = read('backend-interface-yii2.0.55/controllers/TblgoodsWaiterTrait.php')
const common = read('backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php')
const controller = read('backend-interface-yii2.0.55/controllers/TblgoodsController.php')
const en = JSON.parse(read('uniapp-waiter/src/i18n/locales/en-US.json'))
const zh = JSON.parse(read('uniapp-waiter/src/i18n/locales/zh-CN.json'))

check('点餐宝 API 封装预约详情', /reservationDetail\s*\(/.test(api) && api.includes('waiter-reservation-detail'))
check('预约桌点击读取详情而非只弹提示', vue.includes('loadReservation') && vue.includes('table.reservationDetail'))
check('预约详情弹层包含单号/预约人/手机号/人数/时间/桌台/订金/状态',
  ['reservationNo', 'reservationCustomer', 'reservationPhone', 'reservationGuests',
    'reservationTime', 'reservationTable', 'reservationDeposit', 'reservationStatus']
    .every((k) => vue.includes(`waiter.tables.${k}`)))
check('预约详情弹层提供预约开台/取消预约/返回三动作',
  vue.includes("waiter.tables.reservationOpen") && vue.includes("waiter.tables.reservationCancel")
  && vue.includes("waiter.tables.reservationReturn") && vue.includes('openReservation')
  && vue.includes('startCancelReservation') && vue.includes('closeReservation'))
const closeBody = (vue.match(/closeReservation\(\)\s*\{([\s\S]*?)\n\s*\},/) || [])[1] || ''
check('返回只关闭弹层，不调用写接口',
  closeBody.includes('resvModal = null') && !closeBody.includes('table.open'))
check('预约开台使用 mode=reservation',
  /mode:\s*'reservation'/.test(vue) && /openReservation\(\)/.test(vue))
check('取消预约使用 mode=cancel 并携带 depositDest',
  /mode:\s*'cancel'/.test(vue) && /depositDest/.test(vue))
check('有订金时必须选择合法去向后才可取消',
  vue.includes('reservationDepositRequired') && vue.includes('depositDestOptions')
  && vue.includes("depositDest === d.key") && vue.includes("depositDest: depositDest || ''"))
check('散客开台提交 clientActionId', /openIdleTable[\s\S]*?clientActionId:\s*this\.keyFor/.test(vue))
check('预约开台提交 clientActionId', /openReservation[\s\S]*?clientActionId:\s*this\.keyFor/.test(vue))
check('取消预约提交 clientActionId', /cancelReservation[\s\S]*?clientActionId:\s*this\.keyFor/.test(vue))
check('点餐宝人数校验 1-99 整数', vue.includes('Number.isInteger(people)') && vue.includes('peopleRange'))
check('开台成功导航携带 tableId/tableNo/area/people/orderId',
  /navigateToOrdering\([\s\S]*?tableId=\$\{tId\}[\s\S]*?tableNo=\$\{encodeURIComponent\(tNo\)\}[\s\S]*?orderId=\$\{orderId\}[\s\S]*?area=\$\{encodeURIComponent\(area\)\}[\s\S]*?people=\$\{people\}/.test(vue))

check('预约人数为 0 时由后端沿用桌台人数', vue.includes('Number(m.guestCount) > 0'))

check('预约详情按状态禁用不可用开台', vue.includes('resvModal.canOpen') && vue.includes('resvModal.canCancel'))

check('后端新增预约详情 action', waiterTrait.includes('function actionWaiterReservationDetail'))
check('预约详情返回脱敏手机号且不返回原始 phone 字段',
  waiterTrait.includes('phoneMasked') && waiterTrait.includes('waiterMaskPhone')
  && !/['"]phone['"]\s*=>/.test(waiterTrait.slice(waiterTrait.indexOf('actionWaiterReservationDetail'))))
const tokenBlock = (controller.match(/protected function tokenRoutes\(\)[\s\S]*?\n\t\}/) || [''])[0]
check('预约详情加入 tokenRoutes', tokenBlock.includes('waiter-reservation-detail'))
check('table-open 仍映射 open_order 权限', /'table-open'\s*=>\s*'open_order'/.test(controller))
check('开台响应返回 tableId/tableNo/area/people/orderId',
  ["'tableId'", "'tableNo'", "'area'", "'people'", "'orderId'"].every((k) => common.includes(k)))
check('开台使用 clientActionId 幂等记录',
  common.includes("'table-open'") && common.includes('clientActionRecord') && common.includes('E_ACTION_IN_FLIGHT'))
check('人数显式值只允许 1-99 整数',
  common.includes('$people < 1 || $people > 99'))
check('预约开台/取消沿用 tableOpenCore',
  common.includes("mode === 'reservation'") && common.includes("mode === 'cancel'"))

const enT = en.waiter && en.waiter.tables
const zhT = zh.waiter && zh.waiter.tables
check('英文 i18n 预约键完整', enT && enT.reservationDetailTitle && enT.reservationOpen && enT.peopleRange)
check('中文 i18n 预约键完整', zhT && zhT.reservationDetailTitle === '预约详情' && zhT.peopleRange)

console.log(`\nB5_M5_UI PASS=${pass} FAIL=${fail}`)
process.exit(fail === 0 ? 0 : 1)
