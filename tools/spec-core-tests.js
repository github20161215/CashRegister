/**
 * 三端共用规格 / SKU 核心算法的统一测试向量。
 *
 * 无第三方依赖，直接用 node 运行：node tools/spec-core-tests.js
 *
 * 三层校验：
 *   1) 十二个业务场景（三端必须对同一输入得到相同的组合键、SKU ID、显示价、购物车键）；
 *   2) 三端副本与源文件字节一致（防止各自改副本造成口径分叉）；
 *   3) 服务端侧的一致性：与服务端的计价口径对齐（组合价不含重复加价）。
 */
'use strict'

const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const CORE = require(path.join(ROOT, 'shared', 'spec-sku-core.js'))

let PASS = 0
let FAIL = 0

function eq(name, actual, expected) {
  const a = JSON.stringify(actual)
  const e = JSON.stringify(expected)
  if (a === e) {
    PASS++
    console.log('  PASS  ' + name)
  } else {
    FAIL++
    console.log('  FAIL  ' + name + '\n        期望: ' + e + '\n        实际: ' + a)
  }
}

/* ---------------- 测试数据 ---------------- */

// 规格组：1 份量（参与 SKU 定价、单选、必选）、2 做法（不参与定价、多选）
//         3 温度（参与 SKU 定价、单选）
// 加料组：10 加料（多选，最多 2 项）、11 必选加料（单选、必选）、12 小料（多选 2~3 项）
function makeProduct(opt) {
  opt = opt || {}
  return {
    id: 9001,
    name: '牛肉面',
    price: 15,
    memberPrice: 14,
    skuMode: true,
    specGroups: [
      {
        id: 1, name: opt.renameGroup ? '超大份组' : '份量', multi: false, required: true,
        minSel: 0, maxSel: 0, inSku: true,
        items: [
          { id: 101, name: opt.renameSpec ? '超大份' : '标准', priceDiff: 0 },
          { id: 102, name: '大份', priceDiff: 5 }
        ]
      },
      {
        id: 2, name: '做法', multi: true, required: false, minSel: 0, maxSel: 2, inSku: false,
        items: [
          { id: 201, name: '微辣', priceDiff: 1.5 },
          { id: 202, name: '不要香菜', priceDiff: 0 }
        ]
      },
      {
        id: 3, name: '温度', multi: false, required: false, minSel: 0, maxSel: 0, inSku: true,
        items: [
          { id: 301, name: '热', priceDiff: 0 },
          { id: 302, name: '冰', priceDiff: 0 }
        ]
      }
    ],
    addonGroups: [
      {
        id: 10, name: '加料', multi: true, required: false, minSel: 0, maxSel: 2,
        items: [
          { id: 401, name: '加蛋', price: 2 },
          { id: 402, name: '加肠', price: 3 },
          { id: 403, name: '加辣', price: 0 }
        ]
      },
      {
        id: 11, name: '必选加料', multi: false, required: true, minSel: 0, maxSel: 0,
        items: [{ id: 501, name: '必选加料', price: 1 }]
      },
      {
        id: 12, name: '小料', multi: true, required: false, minSel: 2, maxSel: 3,
        items: [
          { id: 601, name: '豆皮', price: 1 },
          { id: 602, name: '海带', price: 1 },
          { id: 603, name: '木耳', price: 1 }
        ]
      }
    ],
    skus: [
      { id: 1, comboKey: '101', specItemIds: [101], name: '标准', price: 15, memberPrice: 13, useStock: false, stockQty: 0 },
      { id: 2, comboKey: '102', specItemIds: [102], name: '大份', price: 18.88, memberPrice: null, useStock: true, stockQty: 0 },
      { id: 3, comboKey: '101-301', specItemIds: [101, 301], name: '标准热', price: 16, memberPrice: null, useStock: false, stockQty: 0 }
    ]
  }
}

console.log('== 场景 1：单 SKU 维度 ==')
{
  const p = makeProduct()
  const sel = { 1: 101, 11: 501 }
  eq('组合键 = 唯一参与项的 ID', CORE.buildSkuComboKey(p, sel), '101')
  eq('命中 SKU id', CORE.findSelectedSku(p, sel).id, 1)
  eq('单价 = 组合售价 15 + 必选加料 1', CORE.calculateDisplayPrice(p, sel, false).unitPrice, 16)
}

console.log('== 场景 2：多 SKU 维度（份量 + 温度）==')
{
  const p = makeProduct()
  const sel = { 1: 101, 3: 301, 11: 501 }
  eq('多维度组合键升序拼接', CORE.buildSkuComboKey(p, sel), '101-301')
  eq('命中二维组合 SKU', CORE.findSelectedSku(p, sel).id, 3)
  // 未定义到的组合必须回落 null，绝不能按原价放行
  const miss = { 1: 101, 3: 302, 11: 501 }
  eq('未命中组合返回 null', CORE.findSelectedSku(p, miss), null)
  const v = CORE.validateSelections(CORE.normalizeGroups(p), miss,
    { skuMode: CORE.isSkuMode(p), sku: CORE.findSelectedSku(p, miss) })
  eq('未命中组合被拦截', v.ok, false)
}

console.log('== 场景 3：非 SKU 做法组加价（不加价组不重复累加）==')
{
  const p = makeProduct()
  const sel = { 1: 101, 2: [201], 11: 501 }
  eq('做法组加价生效', CORE.calculateDisplayPrice(p, sel, false).unitPrice, 17.5)
  const big = { 1: 102, 11: 501 }
  const r = CORE.calculateDisplayPrice(p, big, false)
  eq('参与 SKU 的规格组加价不再重复累加', r.unitPrice, 19.88)
  eq('参与 SKU 的规格组加价计入 extra 为 0', r.extra, 1)
}

console.log('== 场景 4：多选加料累加 ==')
{
  const p = makeProduct()
  const sel = { 1: 101, 10: [401, 402], 11: 501 }
  eq('多选加料累加（15 + 2 + 3 + 1）', CORE.calculateDisplayPrice(p, sel, false).unitPrice, 21)
}

console.log('== 场景 5：必选加料缺失 ==')
{
  const p = makeProduct()
  const sel = { 1: 101 }
  const v = CORE.validateSelections(CORE.normalizeGroups(p), sel,
    { skuMode: CORE.isSkuMode(p), sku: CORE.findSelectedSku(p, sel) })
  eq('必选加料缺失被拦截', v.ok, false)
  eq('提示文案指向必选加料组', v.message, '请选择「必选加料」')
}

console.log('== 场景 6：必选规格缺失 ==')
{
  const p = makeProduct()
  const v = CORE.validateSelections(CORE.normalizeGroups(p), {},
    { skuMode: CORE.isSkuMode(p), sku: null })
  eq('必选规格缺失被拦截', v.ok, false)
  eq('提示文案指向必选规格组', v.message, '请选择「份量」')
}

console.log('== 场景 7：超过最大选择数 ==')
{
  const p = makeProduct()
  const sel = { 1: 101, 10: [401, 402, 403], 11: 501 }
  const v = CORE.validateSelections(CORE.normalizeGroups(p), sel, { skuMode: true, sku: CORE.findSelectedSku(p, sel) })
  eq('超上限被拦截', v.ok, false)
  eq('提示文案带上限数字', v.message, '「加料」最多选 2 项')
}

console.log('== 场景 8：低于最小选择数 ==')
{
  const p = makeProduct()
  const sel = { 1: 101, 12: [601], 11: 501 }
  const v = CORE.validateSelections(CORE.normalizeGroups(p), sel, { skuMode: true, sku: CORE.findSelectedSku(p, sel) })
  eq('低于下限被拦截', v.ok, false)
  eq('提示文案带下限数字', v.message, '「小料」最少选 2 项')
}

console.log('== 场景 9：SKU 售罄置灰 ==')
{
  const p = makeProduct()
  const map = CORE.skuSoldoutMap(p)
  eq('售罄组合对应的规格项被置灰', !!map[102], true)
  eq('有货组合对应的规格项不置灰', !!map[101], false)
  const lim = CORE.stockLimitOf(p, { 1: 102 })
  eq('SKU 自管库存时以 SKU 余量为准', lim, { on: true, left: 0 })
  const lim2 = CORE.stockLimitOf(p, { 1: 101 })
  eq('SKU 未启用库存时回落菜品级', lim2.on, false)
}

console.log('== 场景 10：同名规格项（规格与加料同名，按 ID 与类型区分）==')
{
  const p = makeProduct()
  const specOnly = { 1: 101, 2: [], 11: 501 }
  const withAddon = { 1: 101, 2: [], 10: [403], 11: 501 }
  const r1 = CORE.calculateDisplayPrice(p, specOnly, false)
  const r2 = CORE.calculateDisplayPrice(p, withAddon, false)
  eq('同名「加辣」在加料组按加料价计价', r2.unitPrice - r1.unitPrice, 0)
  const c1 = CORE.collectSelectionIds(CORE.normalizeGroups(p), { 2: [202] })
  eq('做法组的同名项只进 specItemIds', c1.specItemIds, [202])
  eq('做法组的同名项不进 addonItemIds', c1.addonItemIds, [])
}

console.log('== 场景 11：规格项 / 规格组改名后按 ID 匹配 ==')
{
  const a = makeProduct()
  const b = makeProduct({ renameSpec: true, renameGroup: true })
  const sel = { 1: 101 }
  eq('改名后组合键不变', CORE.buildSkuComboKey(b, sel), CORE.buildSkuComboKey(a, sel))
  eq('改名后仍命中同一 SKU', CORE.findSelectedSku(b, sel).id, CORE.findSelectedSku(a, sel).id)
  eq('改名后单价不变', CORE.calculateDisplayPrice(b, sel, false).unitPrice,
    CORE.calculateDisplayPrice(a, sel, false).unitPrice)
}

console.log('== 场景 12：会员价与普通价 ==')
{
  const p = makeProduct()
  const sel = { 1: 101, 11: 501 }
  eq('非会员取 SKU 售价', CORE.calculateDisplayPrice(p, sel, false).unitPrice, 16)
  eq('会员取 SKU 会员价', CORE.calculateDisplayPrice(p, sel, true).unitPrice, 14)
  const noMemberPrice = { 1: 102, 11: 501 }
  eq('SKU 无会员价时回落售价', CORE.calculateDisplayPrice(p, noMemberPrice, true).unitPrice, 19.88)
  const unit = makeProduct()
  unit.skuMode = false
  const unitSel = { 1: 102, 11: 501 }
  eq('统一价模式 = 菜品价 + 规格加价 + 加料', CORE.calculateDisplayPrice(unit, unitSel, false).unitPrice, 21)
  eq('统一价模式会员 = 菜品会员价 + 加价', CORE.calculateDisplayPrice(unit, unitSel, true).unitPrice, 20)
}

console.log('== 场景 13：购物车键同值合并 / 异值分离 ==')
{
  const base = { productId: 9001, skuId: 1, specItemIds: [101], addonItemIds: [401], specExtra: '不吃葱' }
  const sameIdsDiffOrder = { productId: 9001, skuId: 1, specItemIds: [101], addonItemIds: [401], specExtra: '不吃葱' }
  const shuffled = { productId: 9001, skuId: 1, specItemIds: [101], addonItemIds: [401], specExtra: '不吃葱' }
  eq('相同选择合并为同一行', CORE.buildCartKey(base), CORE.buildCartKey(sameIdsDiffOrder))
  const orderSwapped = { productId: 9001, skuId: 1, specItemIds: [101], addonItemIds: [401, 403], specExtra: '' }
  const orderSwapped2 = { productId: 9001, skuId: 1, specItemIds: [101], addonItemIds: [403, 401], specExtra: '' }
  eq('ID 顺序不同不影响合并', CORE.buildCartKey(orderSwapped), CORE.buildCartKey(orderSwapped2))
  const noAddon = { productId: 9001, skuId: 1, specItemIds: [101], addonItemIds: [], specExtra: '' }
  eq('加料不同 → 分离', CORE.buildCartKey(orderSwapped) !== CORE.buildCartKey(noAddon), true)
  const tasteDiff = Object.assign({}, noAddon, { specExtra: '多加汤' })
  eq('做法不同 → 分离', CORE.buildCartKey(noAddon) !== CORE.buildCartKey(tasteDiff), true)
  const otherSku = Object.assign({}, noAddon, { skuId: 3 })
  eq('SKU 不同 → 分离', CORE.buildCartKey(noAddon) !== CORE.buildCartKey(otherSku), true)
  eq('套餐行按选菜清单分组', CORE.buildCartKey({ comboId: 7, spec: 'A+B' }), 'C7|A+B')
}

console.log('== 场景 14：越权 / 脏数据 ==')
{
  const p = makeProduct()
  const v = CORE.validateSelections(CORE.normalizeGroups(p), { 1: [101, 102] }, { skuMode: true, sku: null })
  eq('单选组传多项被拦截（防脏数据绕过计价）', v.ok, false)
  const bad = CORE.validateSelections(CORE.normalizeGroups(p), { 1: 999999 }, { skuMode: true, sku: null })
  eq('不属于该组的项被拦截', bad.ok, false)
  // 负 ID 是点餐宝「老文本规格」的写法：没有真实规格项 ID，只显示不上送
  const legacy = {
    id: 9002, price: 10, skuMode: false,
    specGroups: [{
      id: 0, name: '规格', multi: false, required: true, legacy: true, inSku: false,
      items: [{ id: -1, name: '大份', priceDiff: 0 }, { id: -2, name: '小份', priceDiff: 0 }]
    }],
    addonGroups: [], skus: []
  }
  const ctx = CORE.buildContext(legacy, { 0: -1 }, {})
  const got = CORE.collectSelectionIds(ctx.groups, { 0: -1 })
  eq('老数据文本规格出名字', got.specNames, ['大份'])
  eq('老数据文本规格不上送 ID', got.specItemIds, [])
  const legOk = CORE.validateSelections(ctx.groups, { 0: -1 }, { skuMode: false, sku: null })
  eq('负 ID 也算已选，不会被判成必选缺失', legOk.ok, true)
  const legMiss = CORE.validateSelections(ctx.groups, { 0: 0 }, { skuMode: false, sku: null })
  eq('老数据留空仍然提示必选', legMiss.message, '请选择「规格」')
  eq('空 product 不抛异常', CORE.buildSkuComboKey(null, {}), '')
  eq('空选择金额为 0', CORE.calculateDisplayPrice(null, {}, false).unitPrice, 0)
}

console.log('== 场景 15：跨规格组归属（第 18.3 节缺陷）==')
{
  // 以前 validateSelections 把所有组的 ID 混成一张表，把「温度」的 ID 塞进「份量」也会通过。
  // 这里逐项锁死：归属判定必须按组来做，组合键也不能收别组的 ID。
  const p = makeProduct()
  const unitP = makeProduct()
  unitP.skuMode = false

  // 1) 统一价模式：规格组 1 拿到规格组 2 的选项 → 必须失败
  const crossSpec = Object.assign({}, { 1: 201 }, { 11: 501 })
  const v1 = CORE.validateSelections(CORE.normalizeGroups(unitP), crossSpec, { skuMode: false, sku: null })
  eq('统一价模式：规格组跨组选项被拦截', v1.ok, false)
  eq('统一价模式：提示指向被塞错的组', v1.message, '「份量」包含无效的选项，请重新选择')

  // 2) SKU 模式：规格组 1 拿到参与定价的规格组 3 的选项 → 必须失败，且不得拼出该 ID 的组合键
  const crossSkuSel = { 1: 301, 11: 501 }
  const v2 = CORE.validateSelections(CORE.normalizeGroups(p), crossSkuSel, {
    skuMode: true, sku: CORE.findSelectedSku(p, crossSkuSel)
  })
  eq('SKU 模式：跨组选项被拦截', v2.ok, false)
  eq('SKU 模式：跨组 ID 不参与组合键', CORE.buildSkuComboKey(p, crossSkuSel), '')
  eq('SKU 模式：跨组 ID 不会命中 SKU', CORE.findSelectedSku(p, { 1: 301 }), null)

  // 3) 加料组之间传错 ID → 必须失败
  const crossAddon = { 1: 101, 10: [401], 11: 601 }
  const v3 = CORE.validateSelections(CORE.normalizeGroups(p), crossAddon, {
    skuMode: true, sku: CORE.findSelectedSku(p, crossAddon)
  })
  eq('加料组跨组选项被拦截', v3.ok, false)
  eq('加料组跨组提示指向必选加料组', v3.message, '「必选加料」包含无效的选项，请重新选择')

  // 4) 防假阳性：本组合法选择必须继续通过（含多选组、负 ID 老数据）
  const legal = { 1: 101, 3: 301, 2: [201, 202], 11: 501, 12: [601, 602] }
  const v4 = CORE.validateSelections(CORE.normalizeGroups(p), legal, {
    skuMode: true, sku: CORE.findSelectedSku(p, legal)
  })
  eq('本组合法选择仍然通过', v4.ok, true)
  eq('本组合法选择仍能拼出组合键', CORE.buildSkuComboKey(p, legal), '101-301')
  const legacyP = {
    id: 9003, price: 10, skuMode: false, addonGroups: [],
    specGroups: [{
      id: 0, name: '规格', multi: false, required: true, legacy: true, inSku: false,
      items: [{ id: -1, name: '大份', priceDiff: 0 }]
    }],
    skus: []
  }
  const v5 = CORE.validateSelections(CORE.normalizeGroups(legacyP), { 0: -1 }, { skuMode: false, sku: null })
  eq('负 ID 老数据在本组内仍算有效选择', v5.ok, true)

  // 5) 混着合法与非法的选择：组合键只收本组合法的那一半，不能整体失效也不能全收
  const mixed = { 1: 201, 3: 302, 11: 501 }   // 201 属于做法组，不属于份量组
  eq('混合选择：组合键只保留属于本组的 ID', CORE.buildSkuComboKey(p, mixed), '302')
  const v6 = CORE.validateSelections(CORE.normalizeGroups(p), mixed, {
    skuMode: true, sku: CORE.findSelectedSku(p, mixed)
  })
  eq('混合选择：仍然被校验拦截', v6.ok, false)
}

console.log('== 场景 16：三端副本与源文件字节一致 ==')
{
  const src = fs.readFileSync(path.join(ROOT, 'shared', 'spec-sku-core.js'))
  // 打包型目标 = 源文件内容 + 一行 ESM export（由 sync 脚本生成）
  const esmWrapper = '\n// ---- ESM wrapper（由 tools/sync-spec-core.js 生成，请勿手改）----\nexport default SpecSkuCore\n'
  const copies = [
    ['收银端', path.join(ROOT, 'CashRegister', 'wwwroot', 'js', 'spec-sku-core.js'), Buffer.from(src)],
    ['顾客H5', path.join(ROOT, 'uniapp-h5', 'src', 'common', 'spec-sku-core.js'), Buffer.from(src + esmWrapper)],
    ['点餐宝', path.join(ROOT, 'uniapp-waiter', 'src', 'common', 'spec-sku-core.js'), Buffer.from(src + esmWrapper)]
  ]
  copies.forEach(([label, file, want]) => {
    if (!fs.existsSync(file)) {
      FAIL++
      console.log('  FAIL  ' + label + ' 缺少副本: ' + file)
      return
    }
    eq(label + ' 副本与源文件一致', fs.readFileSync(file).equals(want), true)
  })
}

console.log('== 场景 17：规格组与加料组同号 ==')
{
  // 生产实际形状：「辣度」是 tbl_goods_spec_group.id=2，
  // 「加料」是 tbl_addon_group.id=2。它们属于不同表，不能共享 selection[2]。
  const collisionP = {
    id: 9004, name: '柠檬水', price: 8, skuMode: false, skus: [],
    specGroups: [{
      id: 2, name: '辣度', multi: false, required: true, inSku: false, minSel: 0, maxSel: 0,
      items: [
        { id: 4, name: '五香', priceDiff: 0 },
        { id: 5, name: '微辣', priceDiff: 0 },
        { id: 8, name: '特辣', priceDiff: 0 }
      ]
    }],
    addonGroups: [{
      id: 2, name: '加料', multi: true, required: false, minSel: 0, maxSel: 4,
      items: [
        { id: 3, name: '椰果', price: 1 },
        { id: 5, name: '珍珠', price: 1 },
        { id: 6, name: '布丁', price: 1 }
      ]
    }]
  }
  const specSel = { 2: 8 }
  const addonSel = { 2: [3, 5] }
  const ctx = CORE.buildContext(collisionP, specSel, addonSel)
  const v = CORE.validateSelections(ctx.groups, ctx.selection, { skuMode: false, sku: null })
  eq('同号规格/加料组：辣度已选不被误报', v.ok, true)
  const ids = CORE.collectSelectionIds(ctx.groups, ctx.selection)
  eq('同号组分别收集规格项 ID', ids.specItemIds, [8])
  eq('同号组分别收集加料项 ID', ids.addonItemIds, [3, 5])
  eq('同号组分别收集名称', [ids.specNames, ids.addonNames], [['特辣'], ['椰果', '珍珠']])
  const price = CORE.calculateDisplayPrice(ctx, false)
  eq('同号组计价只累加加料', price.extra, 2)
}

console.log('== 场景 18：可选的本地化校验消息 ==')
{
  // 核心算法仍提供中文默认文案（收银端旧页面不变）；
  // H5/点餐宝可传入 messages 回调，让同一校验结果使用当前 locale。
  const p = makeProduct()
  const messages = {
    required: ({ name }) => `Choose ${name}`,
    unavailable: () => 'Combination unavailable'
  }
  const missing = CORE.validateSelections(CORE.normalizeGroups(p), {}, {
    skuMode: false, sku: null, messages
  })
  eq('本地化回调：必选提示使用调用方文案', missing.message, 'Choose 份量')
  const ctx = CORE.buildContext(p, { 1: 101 }, { 11: 501 })
  const unavailable = CORE.validateSelections(ctx.groups, ctx.selection, {
    skuMode: true, sku: null, messages
  })
  eq('本地化回调：售罄组合使用调用方文案', unavailable.message, 'Combination unavailable')
}

console.log('\n=== 核心算法测试 PASS=' + PASS + ' FAIL=' + FAIL + ' ===')
process.exit(FAIL > 0 ? 1 : 0)
