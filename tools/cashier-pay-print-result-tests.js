#!/usr/bin/env node
'use strict'

/**
 * 收银端结账页打印回执逻辑回归（Node，无需浏览器）。
 *
 * 覆盖 2026-11-20 客户问题 2 的「其他自动打印页面」：
 *   - 结账后自动结账单遇到 E_FRONT_DOC_DISABLED 不弹错误；
 *   - 自动打印遇到真实失败仍弹 error；
 *   - 自动打印成功不额外弹成功提示；
 *   - 手动打印禁用单据给 warn，不伪装成功；
 *   - 回执处理结束释放 state.printing。
 *
 * 运行：node tools/cashier-pay-print-result-tests.js
 */

const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const PAY = path.join(ROOT, 'CashRegister', 'wwwroot', 'pay.js')

let pass = 0
let fail = 0
function check(name, ok, detail = '') {
  if (ok) { pass++; console.log(`PASS ${name}${detail ? ' — ' + detail : ''}`) }
  else { fail++; console.log(`FAIL ${name}${detail ? ' — ' + detail : ''}`) }
}

function extractFunction(src, name) {
  const start = src.indexOf('function ' + name + '(')
  if (start < 0) throw new Error('function not found: ' + name)
  const brace = src.indexOf('{', start)
  let depth = 0
  for (let i = brace; i < src.length; i++) {
    if (src[i] === '{') depth++
    else if (src[i] === '}') {
      depth--
      if (depth === 0) return src.slice(start, i + 1)
    }
  }
  throw new Error('unbalanced function: ' + name)
}

function loadHandler() {
  const src = fs.readFileSync(PAY, 'utf8')
  const fn = extractFunction(src, 'onPrintReceiptResult')
  return new Function('state', 'App', 'T', 'console', fn + '\nreturn onPrintReceiptResult;')
}

function runCase(input) {
  const toasts = []
  const infos = []
  const state = { printing: true, printSilent: !!input.silent, printDocType: input.docType || 'settle' }
  const App = { toast: (msg, type) => toasts.push({ msg, type }) }
  const T = (key, params, fallback) => fallback
  const consoleStub = { info: (...args) => infos.push(args.join(' ')) }
  const handler = loadHandler()(state, App, T, consoleStub)
  handler(input.result)
  return { toasts, infos, state }
}

// 1. 自动结账单 + 门店关闭单据：静默跳过，只记日志
let r = runCase({ silent: true, result: { success: false, code: 'E_FRONT_DOC_DISABLED', message: '该单据未开启前台打印' } })
check('自动结账单禁用单据不弹 toast', r.toasts.length === 0, JSON.stringify(r.toasts))
check('自动跳过记录 code/docType',
  r.infos.join('\n').indexOf('E_FRONT_DOC_DISABLED') >= 0 && r.infos.join('\n').indexOf('docType=settle') >= 0,
  r.infos.join('\n'))
check('自动回执释放 printing', r.state.printing === false)

// 2. 自动结账单 + 真实失败：仍弹 error
r = runCase({ silent: true, result: { success: false, code: 'E_PRINTER_OFFLINE', message: '打印机离线' } })
check('自动结账单真实失败弹 error',
  r.toasts.length === 1 && r.toasts[0].type === 'error' && r.toasts[0].msg.indexOf('打印机离线') >= 0,
  JSON.stringify(r.toasts))

// 3. 自动结账单 + 成功：不额外弹提示
r = runCase({ silent: true, result: { success: true, printer: '前台小票机' } })
check('自动结账单成功不额外弹提示', r.toasts.length === 0, JSON.stringify(r.toasts))

// 4. 手动打印 + 禁用单据：warn，不伪装成功
r = runCase({ silent: false, result: { success: false, code: 'E_FRONT_DOC_DISABLED', message: '该单据未开启前台打印' } })
check('手动打印禁用单据给 warn',
  r.toasts.length === 1 && r.toasts[0].type === 'warn' && r.toasts[0].msg.indexOf('未开启结账单') >= 0,
  JSON.stringify(r.toasts))

// 5. 手动打印成功：success
r = runCase({ silent: false, result: { success: true, printer: '前台小票机' } })
check('手动打印成功显示 success 和打印机名',
  r.toasts.length === 1 && r.toasts[0].type === 'success' && r.toasts[0].msg.indexOf('前台小票机') >= 0,
  JSON.stringify(r.toasts))

console.log(`\n===== CASHIER PAY PRINT RESULT PASS=${pass} FAIL=${fail} =====`)
process.exit(fail === 0 ? 0 : 1)
