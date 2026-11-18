#!/usr/bin/env node
'use strict'

/**
 * B5 M4 新增 i18n key（幂等）。
 * 运行：node tools/add-b5-m4-i18n.mjs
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
  kds: {
    settings: {
      stageOrderName: 'stageOrderName',
      stageReturnName: 'stageReturnName',
      stageOrderPrintDescription: 'stageOrderPrintDescription',
      stageReturnPrintDescription: 'stageReturnPrintDescription',
      multiSelectHint: 'multiSelectHint',
      bindStalls: 'bindStalls',
      stageRouteTitle: 'stageRouteTitle',
      stageRouteHelp: 'stageRouteHelp',
      stageRouteEmpty: 'stageRouteEmpty',
      addRoute: 'addRoute',
      routeStage: 'routeStage',
      routeStall: 'routeStall',
      routePrinter: 'routePrinter',
      routeTemplate: 'routeTemplate',
      allStages: 'allStages',
      noPrinter: 'noPrinter',
      defaultTemplate: 'defaultTemplate',
      templateTitle: 'templateTitle',
      templateHelp: 'templateHelp',
      templateEmpty: 'templateEmpty',
      addTemplate: 'addTemplate',
      editTemplate: 'editTemplate',
      templateName: 'templateName',
      templateNamePlaceholder: 'templateNamePlaceholder',
      templateStage: 'templateStage',
      templateTitleField: 'templateTitleField',
      templateSubtitle: 'templateSubtitle',
      templateFooter: 'templateFooter',
      templateNameRequired: 'templateNameRequired',
      close: 'close'
    }
  }
}

const en = {
  kds: {
    settings: {
      stageOrderName: 'Order placed',
      stageReturnName: 'Return',
      stageOrderPrintDescription: 'Print an order ticket when the order enters the kitchen.',
      stageReturnPrintDescription: 'Print a return ticket when a dish is returned.',
      multiSelectHint: 'Multiple selection',
      bindStalls: 'Linked stations',
      stageRouteTitle: 'Stage print routing',
      stageRouteHelp: 'KDS stage/station routing takes priority; unmatched lines fall back to station/printer rules.',
      stageRouteEmpty: 'No stage routes yet',
      addRoute: 'Add stage route',
      routeStage: 'Stage',
      routeStall: 'Station',
      routePrinter: 'Printer',
      routeTemplate: 'Print template',
      allStages: 'All stages',
      noPrinter: 'No printer',
      defaultTemplate: 'Default layout',
      templateTitle: 'Print templates',
      templateHelp: 'Templates only affect new tasks; historical tasks keep the layout captured at creation.',
      templateEmpty: 'No print templates yet',
      addTemplate: 'Add template',
      editTemplate: 'Edit template',
      templateName: 'Template name',
      templateNamePlaceholder: 'e.g. Hot dishes',
      templateStage: 'Applies to stage',
      templateTitleField: 'Ticket title',
      templateSubtitle: 'Ticket subtitle',
      templateFooter: 'Ticket footer',
      templateNameRequired: 'Enter a template name',
      close: 'Close'
    }
  }
}

const zh = {
  kds: {
    settings: {
      stageOrderName: '下单',
      stageReturnName: '退菜',
      stageOrderPrintDescription: '订单进入后厨时打印下单单。',
      stageReturnPrintDescription: '退菜时打印退菜单。',
      multiSelectHint: '可多选',
      bindStalls: '关联档口',
      stageRouteTitle: '阶段打印路由',
      stageRouteHelp: 'KDS 阶段/档口配置优先；无匹配时回退到档口/打印机规则。',
      stageRouteEmpty: '暂无阶段路由',
      addRoute: '新增阶段路由',
      routeStage: '阶段',
      routeStall: '档口',
      routePrinter: '打印机',
      routeTemplate: '打印模板',
      allStages: '全部阶段',
      noPrinter: '无可用打印机',
      defaultTemplate: '默认票面',
      templateTitle: '打印模板',
      templateHelp: '模板只影响之后创建的新任务；历史任务保留创建时的票面。',
      templateEmpty: '暂无打印模板',
      addTemplate: '新增模板',
      editTemplate: '编辑模板',
      templateName: '模板名称',
      templateNamePlaceholder: '例如 热菜模板',
      templateStage: '适用阶段',
      templateTitleField: '票面标题',
      templateSubtitle: '票面副标题',
      templateFooter: '票面页脚',
      templateNameRequired: '请填写模板名称',
      close: '关闭'
    }
  }
}

const zhTw = {
  kds: {
    settings: {
      stageOrderName: '下單',
      stageReturnName: '退菜',
      stageOrderPrintDescription: '訂單進入後廚時列印下單單。',
      stageReturnPrintDescription: '退菜時列印退菜單。',
      multiSelectHint: '可多選',
      bindStalls: '關聯檔口',
      stageRouteTitle: '階段列印路由',
      stageRouteHelp: 'KDS 階段/檔口配置優先；無匹配時回退到檔口/印表機規則。',
      stageRouteEmpty: '暫無階段路由',
      addRoute: '新增階段路由',
      routeStage: '階段',
      routeStall: '檔口',
      routePrinter: '印表機',
      routeTemplate: '列印模板',
      allStages: '全部階段',
      noPrinter: '無可用印表機',
      defaultTemplate: '預設票面',
      templateTitle: '列印模板',
      templateHelp: '模板只影響之後建立的新任務；歷史任務保留建立時的票面。',
      templateEmpty: '暫無列印模板',
      addTemplate: '新增模板',
      editTemplate: '編輯模板',
      templateName: '模板名稱',
      templateNamePlaceholder: '例如 熱菜模板',
      templateStage: '適用階段',
      templateTitleField: '票面標題',
      templateSubtitle: '票面副標題',
      templateFooter: '票面頁腳',
      templateNameRequired: '請填寫模板名稱',
      close: '關閉'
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
console.log(`B5_M4_I18N_WRITTEN locales=${locales.length} keys=${Object.values(keys).reduce((n, g) => n + Object.values(g).reduce((m, s) => m + Object.keys(s).length, 0), 0)}`)
