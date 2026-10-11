// netResolver 真实网络行为测试（Node 环境，打真实后端 8083）
// 覆盖：基址规范化 / 后端识别探测 / 候选簿与自愈 / 店长校验（角色门禁）
//      + 「扫网段」已删除的守卫断言（防后人按旧思路加回来）
//
// 用法（先起后端）：
//   C:\php83\php.exe -S 127.0.0.1:8083 -t web
//   node backend-interface-yii2.0.55\scripts\net_resolver_test.mjs
//
// 说明：三端的 netResolver.js 是同一份文件（复制），故只测 KDS 那份即可代表三端。

import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = path.dirname(fileURLToPath(import.meta.url))
const SRC = path.resolve(HERE, '../../uniapp-kds/src/utils/netResolver.js')
const TMP = path.join(os.tmpdir(), 'nr_under_test.mjs')

const BACKEND = 'http://127.0.0.1:8083'
const CASH_PWD = String.fromCharCode(49, 50, 51, 52, 53, 54)   // 收银员 GX1027 的顺序六位

// ---- 伪造 uniapp 运行时：只需 uni.request / uni storage ----
const store = {}
globalThis.uni = {
  getStorageSync(k) { return store[k] },
  setStorageSync(k, v) { store[k] = v },
  removeStorageSync(k) { delete store[k] },
  request(o) {
    const ctl = new AbortController()
    const timer = setTimeout(() => ctl.abort(), o.timeout || 3000)
    const init = { method: o.method || 'GET', headers: o.header || {}, signal: ctl.signal }
    if (init.method === 'POST') init.body = JSON.stringify(o.data || {})
    fetch(o.url, init)
      .then(async r => {
        clearTimeout(timer)
        const txt = await r.text()
        let d
        try { d = JSON.parse(txt) } catch (e) { d = txt }
        if (o.success) o.success({ statusCode: r.status, data: d })
      })
      .catch(e => {
        clearTimeout(timer)
        const to = e && (e.name === 'AbortError' || e.name === 'TimeoutError')
        if (o.fail) o.fail({ errMsg: to ? 'request:fail timeout' : 'request:fail ' + (e && e.message) })
      })
  }
}

// 被测模块是 ESM（export），复制成 .mjs 才能被 Node import
fs.copyFileSync(SRC, TMP)
const nr = await import('file://' + TMP.replace(/\\/g, '/'))

let pass = 0, fail = 0
function chk(name, cond, extra) {
  if (cond) { pass++; console.log('  PASS  ' + name) }
  else { fail++; console.log('  FAIL  ' + name + '  ' + (extra === undefined ? '' : JSON.stringify(extra))) }
}

console.log('== 1. 基址规范化 ==')
chk('补协议', nr.normalizeBase('192.168.1.10') === 'http://192.168.1.10')
chk('去尾斜杠', nr.normalizeBase('http://a.b:8081///') === 'http://a.b:8081')
chk('比较键不区分大小写', nr.baseKey('HTTP://A.B:8081/') === 'http://a.b:8081')
chk('空串安全', nr.normalizeBase('') === '')

console.log('== 2. probe 后端识别（真实请求） ==')
let r = await nr.probe(BACKEND)
if (!r.ok) {
  console.log('  ! 后端 ' + BACKEND + ' 不可达：' + r.message)
  console.log('  ! 请与测试在同一条命令内启动后端，例如：')
  console.log('    (cd backend-interface-yii2.0.55 && php -S 127.0.0.1:8083 -t web &) ; sleep 2 ; node scripts/net_resolver_test.mjs')
  process.exit(2)
}
chk('识别出后端 ok', r.ok === true, r)
chk('返回门店名', /望京小腰/.test(r.shop || ''), r.shop)
chk('返回店铺码', r.shopCode === 'SH-1027', r.shopCode)
r = await nr.probe('http://127.0.0.1:9')
chk('死端口判定失败', r.ok === false, r)
r = await nr.probe('')
chk('空地址判定失败', r.ok === false, r)

console.log('== 3. 候选簿与自愈 ==')
const DEAD = 'http://127.0.0.1:9999'          // 模拟「后端换址后连不上」
nr.applyBase(DEAD)
nr.addCandidate(BACKEND, '望京小腰 · 中关村店', 'SH-1027')
chk('候选已写入', nr.getCandidates().length === 1, nr.getCandidates())
chk('上次门店已记录', nr.getLastShop().code === 'SH-1027', nr.getLastShop())
chk('applyBase 写入 app_config', (uni.getStorageSync('app_config') || {}).api_base === DEAD)
chk('applyBase 同步 KDS 手动基址', uni.getStorageSync('kds_manual_base') === DEAD)
chk('currentBase 取到手动基址', nr.currentBase() === DEAD, nr.currentBase())
const heal = await nr.selfHeal()
chk('自愈找到可用地址', !!(heal && heal.ok && heal.url === BACKEND), heal)
chk('同门店不需人工确认', !!(heal && heal.needConfirm === false), heal)

console.log('== 3b. 自愈兜底：候选簿为空时回退运行时推导地址 ==')
// 让 detectBase() 在 Node 里指向 127.0.0.1:8081（H5 条件编译块在纯 Node 下照常执行，只看 location 是否存在；
// detectBase 的口径是「页面主机名 + 8081」，与页面自身端口无关）
globalThis.location = { protocol: 'http:', host: '127.0.0.1:8083', hostname: '127.0.0.1', port: '8083' }
const DETECTED = nr.detectBase()
chk('detectBase = hostname+8081', DETECTED === 'http://127.0.0.1:8081', DETECTED)
// 在 8081 起一个假后端，让「运行时推导地址」真实可连通（若本机 8081 已有真后端则直接复用）
const httpMod = await import('node:http')
const fakeSrv = httpMod.createServer((req, res) => {
  res.setHeader('Content-Type', 'application/json')
  res.end(JSON.stringify({ ok: true, shop: '兜底测试店', shopCode: 'SH-1027' }))
})
let fakeUp = true
fakeSrv.on('error', () => { fakeUp = false })   // 端口被占（如本机真后端）就复用它
await new Promise(r => fakeSrv.listen(8081, '127.0.0.1', r))
uni.removeStorageSync('srv_candidates')   // KEY_CANDS（未导出，写死需与 netResolver.js 同步）
const heal2 = await nr.selfHeal()
chk('无候选时自愈找到运行时地址', !!(heal2 && heal2.ok && heal2.url === DETECTED), heal2)
fakeSrv.close()

console.log('== 4. 店长校验（针对新地址，绕开旧后端） ==')
const okMgr = await nr.managerCheck(BACKEND, process.env.MGR_NO, process.env.MGR_PWD)
chk('店长校验通过', okMgr.ok === true, okMgr)
chk('识别角色为店长', okMgr.role === '店长', okMgr.role)
const badRole = await nr.managerCheck(BACKEND, 'GX1027', CASH_PWD)
chk('收银员被角色门禁拦下', badRole.ok === false && /店长|老板/.test(badRole.message || ''), badRole)
const noUser = await nr.managerCheck(BACKEND, 'NOPE9999', 'x')
chk('不存在工号被拒', noUser.ok === false, noUser)
const noPwd = await nr.managerCheck(BACKEND, 'GX0001', '')
chk('空密码被拒', noPwd.ok === false, noPwd)
const deadCheck = await nr.managerCheck('http://127.0.0.1:9', 'GX0001', 'x')
chk('地址不通时校验失败（不误通过）', deadCheck.ok === false, deadCheck)

console.log('== 5. 扫网段已删除（2026-10-11 守卫） ==')
// 生产后端只在云端、与页面同域，店里网段里扫不出后端 —— 该层已整体删除。
// 这个断言是防回退哨兵：谁再把 scanLan / localPrefixes 加回来，这里立刻红。
chk('scanLan 已移除', typeof nr.scanLan === 'undefined')
chk('localPrefixes 已移除', typeof nr.localPrefixes === 'undefined')
chk('默认导出里也不含 scanLan', typeof (nr.default || {}).scanLan === 'undefined')

console.log('\nPASS=' + pass + ' FAIL=' + fail)
process.exit(fail === 0 ? 0 : 1)
