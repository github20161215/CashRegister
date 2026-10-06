/**
 * 批量修复 boss 端所有页面的返回按钮：
 * uni-h5 的 navigateBack 不触发 fail（内部 history.go(-1)，无历史时无反应），
 * 统一改为 goBackOr(fallback)：页面栈>1 才 navigateBack，否则 reLaunch 兜底页。
 * 用法：node scripts/fix_back.js [--dry]
 */
const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '../src/pages/boss')
const DRY = process.argv.includes('--dry')

// 每个页面的兜底目标（栈为空时的 reLaunch 去向，tab 页只能 reLaunch）
const FALLBACK = {
  'accounts/accounts.vue':       '/pages/boss/settings/settings',
  'category-manage/category-manage.vue': '/pages/boss/goods/goods',
  'combo-edit/combo-edit.vue':   '/pages/boss/combo-manage/combo-manage',
  'combo-manage/combo-manage.vue': '/pages/boss/goods/goods',
  'dine-setting/dine-setting.vue': '/pages/boss/settings/settings',
  'goods-edit/goods-edit.vue':   '/pages/boss/goods/goods',
  'goods/goods.vue':             '/pages/boss/dashboard/dashboard',
  'logs/logs.vue':               '/pages/boss/settings/settings',
  'member-detail/member-detail.vue': '/pages/boss/members/members',
  'members/members.vue':         '/pages/boss/dashboard/dashboard',
  'order-detail/order-detail.vue': '/pages/boss/orders/orders',
  'orders/orders.vue':           '/pages/boss/dashboard/dashboard',
  'recon/recon.vue':             '/pages/boss/dashboard/dashboard',
  'sales/sales.vue':             '/pages/boss/dashboard/dashboard',
  'shift-records/shift-records.vue': '/pages/boss/dashboard/dashboard',
  'shops/shops.vue':             '/pages/boss/settings/settings',
  'spec-manage/spec-manage.vue': '/pages/boss/goods/goods',
  'staff-perm/staff-perm.vue':   '/pages/boss/staff/staff',
  'staff/staff.vue':             '/pages/boss/settings/settings',
  'store/store.vue':             '/pages/boss/settings/settings',
  'table-manage/table-manage.vue': '/pages/boss/settings/settings',
  'table-qr/table-qr.vue':       '/pages/boss/dine-setting/dine-setting',
  'tables/tables.vue':           '/pages/boss/store/store'
}

/** 替换 goBack 方法体（大括号平衡），返回 [新源码, 是否改动] */
function replaceGoBack(src, fb) {
  const m = src.match(/goBack\(\)\s*\{/)
  if (!m) return [src, false]
  const start = m.index + m[0].length
  let depth = 1, i = start
  while (depth > 0 && i < src.length) {
    if (src[i] === '{') depth++
    else if (src[i] === '}') depth--
    i++
  }
  // src[start-1..i] 覆盖原方法体；保留结尾逗号/换行（i 之后原样）
  const body = `goBack() { goBackOr('${fb}') }`
  return [src.slice(0, m.index) + body + src.slice(i), true]
}

/** 在 script 的最后一个 import 之后插入 goBackOr 导入 */
function insertImport(src) {
  if (src.includes("from '@/utils/nav.js'")) return src
  const re = /^import .*$/gm
  let last = -1, m
  while ((m = re.exec(src))) last = m.index + m[0].length
  if (last < 0) return src
  const line = "\nimport { goBackOr } from '@/utils/nav.js'"
  return src.slice(0, last) + line + src.slice(last)
}

let changed = 0
for (const [rel, fb] of Object.entries(FALLBACK)) {
  const file = path.join(ROOT, rel)
  if (!fs.existsSync(file)) { console.log('缺文件:', rel); continue }
  let src = fs.readFileSync(file, 'utf8')
  const before = src
  ;[src] = replaceGoBack(src, fb)
  src = insertImport(src)
  if (src !== before) {
    changed++
    console.log('修改:', rel, '→ fallback', fb)
    if (!DRY) fs.writeFileSync(file, src)
  } else {
    console.log('未变 :', rel)
  }
}

// table-manage 的 backToMap 也走稳健 goBack
const tm = path.join(ROOT, 'table-manage/table-manage.vue')
let tmSrc = fs.readFileSync(tm, 'utf8')
const tmNew = tmSrc.replace(
  /backToMap\(\)\s*\{\s*uni\.navigateBack\(\{\s*fail:\s*\(\)\s*=>\s*this\.goBack\(\)\s*\}\)\s*\}/,
  'backToMap() { this.goBack() }'
)
if (tmNew !== tmSrc) {
  console.log('修改: table-manage backToMap → this.goBack()')
  if (!DRY) fs.writeFileSync(tm, tmNew)
}

console.log(DRY ? '[dry] ' : '' + '共修改', changed, '个文件')
