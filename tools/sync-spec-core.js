/**
 * 把 `shared/spec-sku-core.js` 同步到三端的固定位置。
 *
 * 为什么用「复制」而不是各自 npm 引用：收银端是 WebView 直载的传统脚本，
 * H5 / 点餐宝是 uni-app 构建项目，三者无法共享同一个包路径。
 * 为保证不产生分叉，唯一允许编辑的是源文件，副本一律由本脚本生成；
 * `tools/spec-core-tests.js` 会校验四份文件字节一致，改动副本会让测试失败。
 *
 * 用法：node tools/sync-spec-core.js [--check]
 *       --check 只校验不写入（CI / 冒烟用）
 */
'use strict';

const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const SRC = path.join(ROOT, 'shared', 'spec-sku-core.js')

// 打包型项目（uni-app）需要 ESM export；收银端用 <script> 直挂全局，不能带 export，
// 否则 Node 的 require 会失败。所以这两个目标 = 源文件内容 + 一行 export。
const ESM_WRAPPER = '\n// ---- ESM wrapper（由 tools/sync-spec-core.js 生成，请勿手改）----\nexport default SpecSkuCore\n'

const TARGETS = [
  // 收银端：WebView 传统脚本，用 <script src="js/spec-sku-core.js"> 挂到 window.SpecSkuCore
  { file: path.join(ROOT, 'CashRegister', 'wwwroot', 'js', 'spec-sku-core.js'), esm: false },
  // 顾客 H5：uni-app 构建，页面里 import 相对路径
  { file: path.join(ROOT, 'uniapp-h5', 'src', 'common', 'spec-sku-core.js'), esm: true },
  // 点餐宝：uni-app 构建，同上
  { file: path.join(ROOT, 'uniapp-waiter', 'src', 'common', 'spec-sku-core.js'), esm: true }
]

const onlyCheck = process.argv.indexOf('--check') >= 0

function main() {
  if (!fs.existsSync(SRC)) {
    console.error('源文件不存在: ' + SRC)
    process.exit(1)
  }
  const srcBody = fs.readFileSync(SRC)
  let bad = 0

  TARGETS.forEach((item) => {
    const dst = item.file
    const want = item.esm
      ? Buffer.concat([srcBody, Buffer.from(ESM_WRAPPER, 'utf8')])
      : srcBody
    const rel = path.relative(ROOT, dst).replace(/\\/g, '/')
    if (!fs.existsSync(dst)) {
      console.log((onlyCheck ? '[缺失] ' : '[新建] ') + rel)
      bad++
      if (!onlyCheck) {
        fs.mkdirSync(path.dirname(dst), { recursive: true })
        fs.writeFileSync(dst, want)
      }
      return
    }
    const cur = fs.readFileSync(dst)
    if (!cur.equals(want)) {
      console.log((onlyCheck ? '[不一致] ' : '[已更新] ') + rel)
      bad++
      if (!onlyCheck) fs.writeFileSync(dst, want)
    } else {
      console.log('[一致] ' + rel)
    }
  })

  if (bad > 0 && onlyCheck) {
    console.error('\n副本与源文件不一致，请运行: node tools/sync-spec-core.js')
    process.exit(1)
  }
  console.log(onlyCheck ? '\nCHECK OK: 三端副本均与源文件一致' : '\nSYNC OK')
}

main()
