#!/usr/bin/env node
/**
 * 小票模板 V2 编辑器静态文案 i18n（2026-11-18）。
 *
 * 更新 shared/i18n/<locale>.json 的 cashier.tpl：
 *   · 修正旧版 sections 文案为 V2 字段编辑器文案；
 *   · 新增图片/损坏模板/隐私/字号等键，保证 23 语言键集合一致（i18n-tests 要求）。
 * 之后运行 `node tools/sync-i18n.js` 生成 CashRegister/wwwroot/i18n.js 与各端副本。
 */

import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const dir = path.join(root, 'shared', 'i18n')
const codes = JSON.parse(fs.readFileSync(path.join(dir, 'locales.json'), 'utf8')).locales.map((x) => x.code)
const labels = JSON.parse(fs.readFileSync(path.join(dir, 'ticket-field-labels.json'), 'utf8'))
// 英文基线（用于补齐草稿语言的历史缺口；新键已在下面显式写入）
const enFull = JSON.parse(fs.readFileSync(path.join(dir, 'en-US.json'), 'utf8'))

const zh = {
  sectionsTitle: '模板字段',
  sectionsHint: '开关 = 是否打印；可调字号/对齐/隐私/顺序',
  customHint: '副标题/脚注留空时按默认规则隐藏；敏感字段的隐私开关只影响本模板。',
  previewEmpty: '所有字段都关闭了，这张票会是空白',
  globalOnlyHint: '（该类型只保存全店模板）',
  dirtyConfirm: '当前模板有未保存修改，切换后丢失。继续？',
  invalidTitle: '模板已损坏',
  invalidDesc: '错误码 {code}：已禁止预览、保存和真实打印。请恢复内置版式后重新保存。',
  invalidTip: '该模板已损坏（{code}），已停止预览与打印；请恢复内置版式后重新保存。',
  invalidPreview: '模板已损坏，已停止预览；请先恢复内置版式。',
  invalidSaveBlocked: '模板已损坏，禁止直接保存；请先恢复内置版式。',
  restoredTip: '已恢复内置版式：确认无误后点「保存模板」写回，损坏模板才会真正解除。',
  restoreBuiltin: '恢复内置版式',
  imageTitle: '顶部图片',
  imageUpload: '上传/替换',
  imageDelete: '删除',
  imageTip: '仅支持 PNG/JPG/WEBP，最大 2MB；预览/GDI/ESC-POS 使用同一图片。',
  imageTypeError: '只允许 PNG/JPG/WEBP 图片',
  imageSizeError: '图片不能超过 2MB',
  imageUploadFailed: '图片上传失败',
  imageUploaded: '图片已上传，保存模板后生效',
  imageDeleteFailed: '图片删除失败',
  imageDeleted: '图片已删除',
  imageRequired: '请先上传图片再启用打印',
  imageDeleteConfirm: '删除该图片？已保存的其他模板如引用同一图片也会失效。',
  privacy: '隐私保护',
  sizeSmall: '小',
  sizeNormal: '标准',
  sizeLarge: '大',
  customPlaceholder: '留空不显示/用默认',
}
const tw = {
  ...zh,
  sectionsTitle: '範本欄位',
  sectionsHint: '開關 = 是否列印；可調字號/對齊/隱私/順序',
  customHint: '副標題/腳註留空時按預設規則隱藏；敏感欄位的隱私開關只影響本範本。',
  previewEmpty: '所有欄位都關閉了，這張票會是空白',
  globalOnlyHint: '（該類型只儲存全店範本）',
  dirtyConfirm: '目前範本有未儲存修改，切換後遺失。繼續？',
  invalidTitle: '範本已損壞',
  invalidDesc: '錯誤碼 {code}：已禁止預覽、儲存和實際列印。請恢復內建版式後重新儲存。',
  invalidTip: '該範本已損壞（{code}），已停止預覽與列印；請恢復內建版式後重新儲存。',
  invalidPreview: '範本已損壞，已停止預覽；請先恢復內建版式。',
  invalidSaveBlocked: '範本已損壞，禁止直接儲存；請先恢復內建版式。',
  restoredTip: '已恢復內建版式：確認無誤後點「儲存範本」寫回，損壞範本才會真正解除。',
  restoreBuiltin: '恢復內建版式',
  imageTitle: '頂部圖片',
  imageUpload: '上傳/替換',
  imageDelete: '刪除',
  imageTip: '僅支援 PNG/JPG/WEBP，最大 2MB；預覽/GDI/ESC-POS 使用同一圖片。',
  imageTypeError: '只允許 PNG/JPG/WEBP 圖片',
  imageSizeError: '圖片不能超過 2MB',
  imageUploadFailed: '圖片上傳失敗',
  imageUploaded: '圖片已上傳，儲存範本後生效',
  imageDeleteFailed: '圖片刪除失敗',
  imageDeleted: '圖片已刪除',
  imageRequired: '請先上傳圖片再啟用列印',
  imageDeleteConfirm: '刪除該圖片？已儲存的其他範本如引用同一圖片也會失效。',
  privacy: '隱私保護',
  sizeSmall: '小',
  sizeNormal: '標準',
  sizeLarge: '大',
  customPlaceholder: '留空不顯示/用預設',
}
const en = {
  sectionsTitle: 'Template Fields',
  sectionsHint: 'Toggle to print; adjust size, alignment, privacy and order',
  customHint: 'Subtitle and footer are hidden when blank; the privacy toggle only applies to sensitive fields in this template.',
  previewEmpty: 'All fields are disabled, so this receipt will be blank',
  globalOnlyHint: ' (store-wide template only)',
  dirtyConfirm: 'The current template has unsaved changes; switching will discard them. Continue?',
  invalidTitle: 'Template Damaged',
  invalidDesc: 'Error {code}: preview, save and real printing are blocked. Restore the built-in layout and save again.',
  invalidTip: 'This template is damaged ({code}); preview and printing are stopped. Restore the built-in layout and save again.',
  invalidPreview: 'The template is damaged and preview is stopped. Restore the built-in layout first.',
  invalidSaveBlocked: 'The template is damaged and cannot be saved directly. Restore the built-in layout first.',
  restoredTip: 'Built-in layout restored. Review it and click Save Template; the damaged template is cleared only after saving.',
  restoreBuiltin: 'Restore Built-in Layout',
  imageTitle: 'Top Image',
  imageUpload: 'Upload / Replace',
  imageDelete: 'Delete',
  imageTip: 'PNG/JPG/WEBP only, up to 2MB. Preview, GDI and ESC/POS use the same image.',
  imageTypeError: 'Only PNG/JPG/WEBP images are allowed',
  imageSizeError: 'Image must not exceed 2MB',
  imageUploadFailed: 'Image upload failed',
  imageUploaded: 'Image uploaded. Save the template to apply.',
  imageDeleteFailed: 'Image delete failed',
  imageDeleted: 'Image deleted',
  imageRequired: 'Upload an image before enabling printing',
  imageDeleteConfirm: 'Delete this image? Other saved templates referencing it will also lose it.',
  privacy: 'Privacy',
  sizeSmall: 'Small',
  sizeNormal: 'Normal',
  sizeLarge: 'Large',
  customPlaceholder: 'Leave blank to hide/use default',
}
const preferred = { 'zh-CN': zh, 'zh-TW': tw, 'en-US': en }

// i18n-tests 已报缺的既有引用（orders/printer/tpl），顺带补齐，保证 23 语言键集合一致
const miscZh = {
  reservedHint: '该票据类型尚未开放配置（等待正式字段设计）',
  cancelSuccess: '已撤单', cancelFailed: '撤单失败', returnFailed: '退菜失败', goAddStall: '去添加档口',
  loadFailed: '加载失败', cancelOrder: '撤单', returnDish: '退菜', returnPick: '请选择要退的菜品',
  returnQtyTooLarge: '退菜数量超过可退数量', returnSuccess: '退菜成功，金额与后厨票已同步',
  noReturnable: '没有可退的菜品（已上桌 / 已退 / 已退款）',
}
const miscTw = {
  reservedHint: '該票據類型尚未開放設定（等待正式欄位設計）',
  cancelSuccess: '已撤單', cancelFailed: '撤單失敗', returnFailed: '退菜失敗', goAddStall: '去新增檔口',
  loadFailed: '載入失敗', cancelOrder: '撤單', returnDish: '退菜', returnPick: '請選擇要退的菜品',
  returnQtyTooLarge: '退菜數量超過可退數量', returnSuccess: '退菜成功，金額與後廚票已同步',
  noReturnable: '沒有可退的菜品（已上桌 / 已退 / 已退款）',
}
const miscEn = {
  reservedHint: 'This ticket type is not configurable yet (awaiting field design)',
  cancelSuccess: 'Cancelled', cancelFailed: 'Cancellation failed', returnFailed: 'Return failed',
  goAddStall: 'Add a station', loadFailed: 'Unable to load', cancelOrder: 'Cancel order',
  returnDish: 'Return dish', returnPick: 'Select items to return',
  returnQtyTooLarge: 'Return quantity exceeds available quantity',
  returnSuccess: 'Return completed; amount and kitchen ticket synced',
  noReturnable: 'No returnable items (served / returned / refunded)',
}

for (const code of codes) {
  const file = path.join(dir, code + '.json')
  const raw = fs.readFileSync(file, 'utf8')
  const bom = raw.startsWith('﻿') ? '﻿' : ''
  const eol = raw.includes('\r\n') ? '\r\n' : '\n'
  const data = JSON.parse(bom ? raw.slice(1) : raw)
  data.cashier = data.cashier || {}
  const tpl = data.cashier.tpl || (data.cashier.tpl = {})
  const base = preferred[code] || en

  // 修正旧版文案（仅三种主语言；其它语言保留既有本地化）
  if (preferred[code]) {
    for (const k of ['sectionsTitle', 'sectionsHint', 'customHint', 'previewEmpty']) {
      tpl[k] = base[k]
    }
  }
  // 新增键：主语言用翻译，其余语言用英文（draft）并复用已有本地化键
  for (const [k, v] of Object.entries(base)) {
    if (k === 'imageTitle') {
      tpl.imageTitle = labels[code]?.image || v
    } else if (k === 'sizeSmall' || k === 'sizeLarge') {
      const existing = data.cashier?.settings?.[k]
      tpl[k] = existing || v
    } else if (k === 'imageUpload') {
      const up = data.cashier?.settings?.upload
      const rep = data.cashier?.settings?.replace
      tpl[k] = up && rep ? up + ' / ' + rep : v
    } else if (k === 'imageDelete') {
      tpl[k] = data.cashier?.printer?.delete || data.cashier?.products?.delete || v
    } else if (!(k in tpl) || k === 'privacy' || k.startsWith('invalid') || k === 'restoredTip'
      || k === 'dirtyConfirm' || k === 'globalOnlyHint' || k === 'imageTip'
      || k.startsWith('imageType') || k.startsWith('imageSize') || k.startsWith('imageUpload')
      || k.startsWith('imageDelete') || k === 'imageRequired' || k === 'customPlaceholder'
      || k === 'restoreBuiltin' || k === 'sizeNormal') {
      tpl[k] = v
    }
  }
  // 既有缺失键（保持已有翻译，不覆盖）
  const misc = code === 'zh-CN' ? miscZh : (code === 'zh-TW' ? miscTw : miscEn)
  data.cashier.orders = data.cashier.orders || {}
  data.cashier.printer = data.cashier.printer || {}
  const setIfMissing = (obj, key) => { if (!obj[key]) obj[key] = misc[key] }
  data.cashier.member = data.cashier.member || {}
  setIfMissing(tpl, 'reservedHint')
  setIfMissing(data.cashier.orders, 'cancelSuccess')
  setIfMissing(data.cashier.orders, 'cancelFailed')
  setIfMissing(data.cashier.orders, 'returnFailed')
  setIfMissing(data.cashier.orders, 'cancelOrder')
  setIfMissing(data.cashier.orders, 'returnDish')
  setIfMissing(data.cashier.orders, 'returnPick')
  setIfMissing(data.cashier.orders, 'returnQtyTooLarge')
  setIfMissing(data.cashier.orders, 'returnSuccess')
  setIfMissing(data.cashier.orders, 'noReturnable')
  setIfMissing(data.cashier.member, 'loadFailed')
  setIfMissing(data.cashier.printer, 'goAddStall')

  // 其余历史缺口：从英文补齐，保证 23 语言键集合一致（草稿语言允许英文回退）
  const fill = (target, source) => {
    for (const [k, v] of Object.entries(source)) {
      if (v && typeof v === 'object' && !Array.isArray(v)) {
        if (!target[k] || typeof target[k] !== 'object') target[k] = {}
        fill(target[k], v)
      } else if (target[k] === undefined) {
        target[k] = v
      }
    }
  }
  fill(data, enFull)

  const body = JSON.stringify(data, null, 2).replace(/\n/g, eol)
  fs.writeFileSync(file, bom + body + eol)
}
console.log('updated cashier.tpl for', codes.length, 'locales')
