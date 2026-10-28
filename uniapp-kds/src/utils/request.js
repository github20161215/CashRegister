/**
 * API 请求封装（KDS 端）
 *
 * 基址解析（与老板端同思路的运行时探测）：
 *  1. 手动配置（connect 页填的主收银 IP，存 kds_manual_base）
 *  2. 本地 app_config.api_base
 *  3. H5 运行时探测：与后端同域（80/8081）直接用当前来源，否则「当前主机名 + 8081」
 *  4. 兜底 http://127.0.0.1:8081
 *
 * 鉴权：X-Kds-Token + X-Machine-Code（设备令牌，登录时签发）
 */
import storage from './storage.js'
import nr from './netResolver.js'
import { translate } from '@/i18n/runtime.js'

const TIMEOUT = 8000

function isLoopback(s) {
  return /^(https?:\/\/)?(localhost|127\.0\.0\.1)(:|\/|$)/i.test(String(s))
}

export function apiBase() {
  const manual = storage.getManualBase()
  if (manual) return String(manual).replace(/\/+$/, '')
  const config = storage.getConfig()
  let base = (config && config.api_base) ? String(config.api_base).replace(/\/+$/, '') : ''
  // #ifdef H5
  if (base && typeof location !== 'undefined' && isLoopback(base) && !isLoopback(location.hostname)) {
    base = ''
  }
  // #endif
  if (base) return base
  // #ifdef H5
  if (typeof location !== 'undefined') {
    const { protocol, hostname, port } = location
    // 同域部署：http(80)/https(443)/默认端口，或由后端 8081 直接托管时，用当前来源
    if (port === '' || port === '80' || port === '443' || port === '8081') {
      return protocol + '//' + location.host
    }
    // 其它端口（vite dev 等预览端口）：后端是独立服务，回落主机名:8081
    return protocol + '//' + (hostname || '127.0.0.1') + ':8081'
  }
  // #endif
  return 'http://127.0.0.1:8081'
}

export function buildUrl(route) {
  return apiBase() + '/index.php?r=' + String(route).replace(/^\/+/, '')
}

/** 设备码：优先本地缓存设备，否则生成一次并持久化 */
export function deviceCode() {
  const d = storage.device
  if (d && d.get() && d.get().deviceCode) return d.get().deviceCode
  let code = uni.getStorageSync('kds_device_code')
  if (!code) {
    code = 'KDS-' + Math.random().toString(36).slice(2, 8).toUpperCase() + '-' + Date.now().toString(36).slice(-4).toUpperCase()
    uni.setStorageSync('kds_device_code', code)
  }
  return code
}

/** C41-02：给 reject 对象补 statusCode / networkError（不修改原 body / err，浅拷贝） */
function withStatus(src, statusCode, networkError) {
  const out = (src && typeof src === 'object') ? Object.assign({}, src) : {}
  out.statusCode = statusCode
  if (networkError) out.networkError = true
  return out
}

function request(route, data = {}, { silent = false, auth = true } = {}) {
  return new Promise((resolve, reject) => {
    const header = { 'Content-Type': 'application/json' }
    const locale = uni.getStorageSync('lsf_locale')
    if (locale) header['X-Locale'] = String(locale)
    if (auth) {
      const token = storage.token.get()
      if (token) header['X-Kds-Token'] = token
      header['X-Machine-Code'] = deviceCode()
    }
    uni.request({
      url: buildUrl(route),
      method: 'POST',
      data,
      header,
      timeout: TIMEOUT,
      success: (res) => {
        const body = res.data
        if (!body || typeof body !== 'object') {
          if (!silent) uni.showToast({ title: translate('network.responseInvalid'), icon: 'none' })
          // C41-02：非 JSON 响应也透传 HTTP 状态码，调用方才能区分「5xx 服务端故障（保留
          // 幂等键重试）」与「4xx 业务错误（终结动作）」，统一走 shouldKeepClientActionId
          const e = new Error('bad response')
          e.statusCode = res.statusCode
          reject(e)
          return
        }
        if (body.code === 200 || body.code === 0) {
          resolve(body.data !== undefined ? body.data : body)
          return
        }
        // 兼容收银中继接口的 {success:true,...}
        if (body.code === undefined && body.success === true) {
          resolve(body)
          return
        }
        if (body.code === 401) {
          if (!silent) {
            uni.showToast({ title: translate('network.deviceExpired'), icon: 'none' })
            setTimeout(() => uni.reLaunch({ url: '/pages/login/login' }), 1200)
          }
          reject(withStatus(body, res.statusCode))
          return
        }
        if (!silent) uni.showToast({ title: body.message || translate('network.requestFailed'), icon: 'none' })
        // C41-02：HTTP 失败分支 reject 必须附加 statusCode——否则 5xx 带 E_* body 时
        // 调用方（api.js 幂等判定）拿不到状态码，会把「服务端临时故障该保留重试」
        // 误判成「4xx 业务错误清键」，导致催菜动作在 5xx 后丢键换新 ID 重复执行
        reject(withStatus(body, res.statusCode))
      },
      fail: (err) => {
        const msg = err && err.errMsg && err.errMsg.indexOf('timeout') > -1
          ? translate('network.timeout')
          : translate('network.connectionFailed')
        if (!silent) uni.showToast({ title: msg, icon: 'none' })
        maybeSelfHeal()          // 连不上后端 → 试一次候选地址自愈
        // C41-02：网络异常打上 networkError 标记（无 HTTP 响应 = 结果未确认），
        // api.js 据此无条件保留幂等键原样重试
        reject(withStatus(err, 0, true))
      }
    })
  })
}

// ===================== 后端地址自愈（应急改址） =====================
// 连不上后端时，并发探测历史成功过的地址；命中同一门店就自动切过去。
// 店铺对不上（可能连到隔壁门店）时不自动切，只提示用户去「服务器地址」确认。
let _healing = false
let _lastHealAt = 0

async function maybeSelfHeal() {
  const now = Date.now()
  if (_healing || now - _lastHealAt < 60000) return   // 60 秒内只尝试一次
  _healing = true
  _lastHealAt = now
  try {
    const r = await nr.selfHeal()
    if (!r) return
    if (r.needConfirm) {
      uni.showToast({ title: translate('network.foundAddress', { url: r.url }), icon: 'none', duration: 4000 })
      return
    }
    nr.applyBase(r.url)
    uni.showToast({ title: translate('network.autoSwitched', { url: r.url }), icon: 'none', duration: 3000 })
  } catch (e) {
    /* 自愈失败不影响原错误处理 */
  } finally {
    _healing = false
  }
}

export default {
  request,
  apiBase,
  buildUrl,
  deviceCode,
  /** 免鉴权 GET 探测（连接主收银用） */
  ping(host) {
    return new Promise((resolve, reject) => {
      const url = host
        ? String(host).replace(/\/+$/, '') + '/index.php?r=tblgoods/kds-ping'
        : buildUrl('tblgoods/kds-ping')
      uni.request({
        url, method: 'GET', timeout: 5000,
        success: (res) => {
          const body = res.data
          if (body && body.ok) resolve(body)
          else reject(new Error((body && body.message) || translate('network.responseAbnormal')))
        },
        fail: (err) => reject(err)
      })
    })
  }
}
