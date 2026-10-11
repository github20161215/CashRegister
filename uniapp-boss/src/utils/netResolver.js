/**
 * 服务器地址解析与自愈（应急改址）—— 老板 / 服务员点餐 / KDS 三端同一套逻辑
 *
 * 背景：后端地址（IP / 端口）一变，各端就连不上后端，连登录都做不到，
 *       所以「改地址」必须是不依赖后端、免登录也能完成的操作。
 *
 * 三层策略：
 *   ① 候选地址并发探测：历史成功过的地址，启动时并发 ping，取第一个通的
 *   ② 扫网段发现：并发探测 192.168.x.1-254 的 kds-ping，找出后端（附门店名供核对）
 *   ③ 手动填写：测试连接 + 店长校验
 *
 * 鉴权如何绕开死结：不校验「旧后端」（它此刻连不上），
 *   而是拿店长账号去【新地址】登录校验 —— tblgoods/login 本身是公开接口，
 *   新地址已 ping 通，所以校验一定能走通。这样就不存在
 *   「要先连上才能鉴权、要鉴权才能改地址」的循环。
 *
 * 后端识别：免鉴权 GET index.php?r=tblgoods/kds-ping → { ok:true, shop, shopCode }
 *   （后端已全站放行 CORS，H5 跨源也能读）
 */

const PING_ROUTE = 'index.php?r=tblgoods/kds-ping'
const LOGIN_ROUTE = 'index.php?r=tblgoods/login'
const KEY_CANDS = 'srv_candidates'      // 候选地址簿
const KEY_SHOP = 'srv_last_shop'        // 上次成功连接的店铺 { code, name }
const MANAGER_ROLES = ['店长', '老板', '管理员']
const DEFAULT_PORT = 8081

/** 规范化基址：补协议 + 去尾斜杠 */
export function normalizeBase(u) {
  let s = String(u == null ? '' : u).trim()
  if (!s) return ''
  if (!/^https?:\/\//i.test(s)) s = 'http://' + s
  return s.replace(/\/+$/, '')
}

/** 去重比较用键 */
export function baseKey(u) { return normalizeBase(u).toLowerCase() }

/** 从当前页面地址推导的默认后端基址（同域优先，否则「当前主机名 + 8081」） */
export function detectBase() {
  // #ifdef H5
  if (typeof location !== 'undefined') {
    const protocol = location.protocol
    const hostname = location.hostname || '127.0.0.1'
    const port = location.port
    // 同域部署：http(80)/https(443)/默认端口，或由后端 8081 直接托管时，用当前来源
    if (port === '' || port === '80' || port === '443' || port === String(DEFAULT_PORT)) {
      return protocol + '//' + location.host
    }
    // 其它端口（vite dev 等预览端口）：后端独立服务，回落主机名:8081
    return protocol + '//' + hostname + ':' + DEFAULT_PORT
  }
  // #endif
  return 'http://127.0.0.1:' + DEFAULT_PORT
}

/** 当前生效的后端基址（与各端 request.js 同一口径；KDS 的手动地址优先） */
export function currentBase() {
  const manual = uni.getStorageSync('kds_manual_base')
  if (manual) return normalizeBase(manual)
  const cfg = uni.getStorageSync('app_config') || {}
  if (cfg.api_base) return normalizeBase(cfg.api_base)
  return detectBase()
}

/** 写入基址（app_config.api_base，各端 request.js 都会读它）
 *  同时同步 KDS 的手动基址：它的优先级最高，不同步会导致改了地址却不生效。
 *  （老板 / 服务员端没有这个键，写入无副作用） */
export function applyBase(base) {
  const b = normalizeBase(base)
  if (!b) return ''
  const cfg = uni.getStorageSync('app_config') || {}
  cfg.api_base = b
  uni.setStorageSync('app_config', cfg)
  uni.setStorageSync('kds_manual_base', b)
  return b
}

/** 清掉手动指定的基址，恢复运行时自动探测 */
export function clearBase() {
  const cfg = uni.getStorageSync('app_config') || {}
  delete cfg.api_base
  uni.setStorageSync('app_config', cfg)
  uni.removeStorageSync('kds_manual_base')
}

// ===================== 候选地址簿 =====================

export function getCandidates() {
  const v = uni.getStorageSync(KEY_CANDS)
  return Array.isArray(v) ? v : []
}

export function addCandidate(base, shop, shopCode) {
  const b = normalizeBase(base)
  if (!b) return
  const k = baseKey(b)
  const list = getCandidates().filter(c => c && baseKey(c.url) !== k)
  list.unshift({ url: b, shop: shop || '', shopCode: shopCode || '' })
  uni.setStorageSync(KEY_CANDS, list.slice(0, 8))
  if (shopCode) uni.setStorageSync(KEY_SHOP, { code: shopCode, name: shop || '' })
}

export function getLastShop() {
  const v = uni.getStorageSync(KEY_SHOP)
  return (v && v.code) ? v : { code: '', name: '' }
}

// ===================== 连通探测 =====================

function httpGet(url, timeout) {
  return new Promise((resolve, reject) => {
    uni.request({
      url: url,
      method: 'GET',
      timeout: timeout,
      success: res => resolve(res),
      fail: err => reject(err)
    })
  })
}

/** 探测某基址是不是本项目后端；返回 { ok, url, shop, shopCode, ms, message } */
export async function probe(base, timeout = 2500) {
  const b = normalizeBase(base)
  if (!b) return { ok: false, url: '', message: '地址为空' }
  const t0 = Date.now()
  try {
    const res = await httpGet(b + '/' + PING_ROUTE, timeout)
    const ms = Date.now() - t0
    const d = res && res.data
    if (d && d.ok === true) {
      return { ok: true, url: b, shop: d.shop || '', shopCode: d.shopCode || '', ms: ms }
    }
    return { ok: false, url: b, ms: ms, message: '该地址不是收银后端' }
  } catch (e) {
    const to = !!(e && e.errMsg && e.errMsg.indexOf('timeout') > -1)
    return { ok: false, url: b, ms: Date.now() - t0, message: to ? '连接超时' : '无法连接' }
  }
}

/** 并发探测一批地址，返回第一个可用的（全不通返回 null） */
export function probeFirst(list, timeout = 2000) {
  const uniq = []
  ;(list || []).forEach(u => {
    const b = normalizeBase(u)
    if (b && !uniq.some(x => baseKey(x) === baseKey(b))) uniq.push(b)
  })
  if (!uniq.length) return Promise.resolve(null)
  return new Promise(resolve => {
    let left = uniq.length
    let done = false
    uniq.forEach(async u => {
      const r = await probe(u, timeout)
      left--
      if (done) return
      if (r.ok) { done = true; resolve(r) }
      else if (left === 0) resolve(null)
    })
  })
}

/** 候选地址自愈：并发探测历史地址，取第一个通的 */
export async function selfHeal() {
  const cur = currentBase()
  let list = getCandidates()
    .map(c => c && c.url)
    .filter(u => u && baseKey(u) !== baseKey(cur))
  if (!list.length) {
    // 候选簿为空（新设备 / 尚未记账）→ 至少试一次运行时推导的地址
    list = [detectBase()].filter(u => u && baseKey(u) !== baseKey(cur))
  }
  if (!list.length) return null
  const r = await probeFirst(list, 2000)
  if (!r) return null
  const last = getLastShop()
  // 店铺对不上（可能连到隔壁门店）→ 需要人工确认，不自动切
  const needConfirm = !!(last.code && r.shopCode && last.code !== r.shopCode)
  return { ok: true, needConfirm: needConfirm, url: r.url, shop: r.shop, shopCode: r.shopCode }
}

// ===================== 扫网段发现 =====================

/** 推导要扫描的网段：当前基址的 /24 优先，再补常见网段 */
export function localPrefixes(extra) {
  const out = []
  const push = p => { if (p && out.indexOf(p) < 0) out.push(p) }
  const m = String(currentBase()).match(/^\w+:\/\/(\d{1,3})\.(\d{1,3})\.(\d{1,3})/)
  if (m) push(m[1] + '.' + m[2] + '.' + m[3])
  ;(extra || []).forEach(push)
  ;['192.168.1', '192.168.0', '192.168.2'].forEach(push)
  return out
}

function scanPrefix(prefix, opts) {
  const timeout = opts.timeout
  const concurrency = opts.concurrency
  const port = opts.port
  const onProgress = opts.onProgress
  const hosts = []
  for (let i = 1; i <= 254; i++) hosts.push(prefix + '.' + i)
  hosts.push('127.0.0.1')

  const found = []
  let idx = 0
  let doneN = 0
  async function worker() {
    while (idx < hosts.length) {
      const h = hosts[idx++]
      const r = await probe('http://' + h + ':' + port, timeout)
      doneN++
      if (r.ok) found.push({ url: r.url, shop: r.shop, shopCode: r.shopCode })
      if (onProgress) onProgress(doneN, hosts.length, found)
    }
  }
  const n = Math.min(concurrency, hosts.length)
  return Promise.all(Array.from({ length: n }, worker)).then(() => found)
}

/**
 * 扫局域网找后端。H5 拿不到本机 IP，故优先用当前基址推导的网段，逐个扫、命中即停。
 * @returns {Promise<Array<{url,shop,shopCode}>>}
 */
export async function scanLan(opts) {
  const o = opts || {}
  const timeout = o.timeout || 700
  const concurrency = o.concurrency || 48
  const port = o.port || DEFAULT_PORT
  const prefixes = (o.prefixes && o.prefixes.length) ? o.prefixes : localPrefixes()
  const stopOnFirst = o.stopOnFirst !== false
  const all = []
  for (let i = 0; i < prefixes.length; i++) {
    const found = await scanPrefix(prefixes[i], {
      timeout: timeout, concurrency: concurrency, port: port, onProgress: o.onProgress
    })
    if (found.length) {
      found.forEach(f => all.push(f))
      if (stopOnFirst) break
    }
  }
  return all
}

// ===================== 店长校验（针对新地址） =====================

/**
 * 用店长账号在【新地址】上登录校验。
 * 关键：校验对象是新地址而不是连不上的旧后端，所以不受断连影响。
 */
export function managerCheck(base, employeeNo, password) {
  const b = normalizeBase(base)
  if (!b) return Promise.resolve({ ok: false, message: '地址为空' })
  if (!employeeNo || !password) return Promise.resolve({ ok: false, message: '请输入店长工号与密码' })
  return new Promise(resolve => {
    uni.request({
      url: b + '/' + LOGIN_ROUTE,
      method: 'POST',
      timeout: 6000,
      header: { 'Content-Type': 'application/json' },
      data: { employeeNo: String(employeeNo).trim(), password: String(password) },
      success: res => {
        const d = res && res.data
        if (!d) { resolve({ ok: false, message: '返回数据异常' }); return }
        if (d.success !== true) { resolve({ ok: false, message: d.message || '账号或密码错误' }); return }
        const role = d.role || ''
        if (MANAGER_ROLES.indexOf(role) < 0) {
          resolve({ ok: false, message: '当前账号角色为「' + role + '」，仅店长 / 老板可修改服务器地址' })
          return
        }
        resolve({ ok: true, role: role, name: d.name || '', employeeNo: d.employeeNo || '' })
      },
      fail: () => resolve({ ok: false, message: '无法连接该地址进行校验' })
    })
  })
}

/** 恢复默认：按候选簿顺序回退到第一个可连通的地址 */
export async function restoreDefault() {
  const list = getCandidates().map(c => c && c.url)
  list.push('http://localhost:' + DEFAULT_PORT)
  list.push('http://127.0.0.1:' + DEFAULT_PORT)
  const r = await probeFirst(list, 2000)
  return r
}

export default {
  normalizeBase, baseKey, detectBase, currentBase, applyBase, clearBase,
  getCandidates, addCandidate, getLastShop,
  probe, probeFirst, selfHeal,
  localPrefixes, scanLan,
  managerCheck, restoreDefault
}
