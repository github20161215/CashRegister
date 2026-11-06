/**
 * API请求封装（老板助手 H5）
 * 统一处理：基址解析、Yii2 路由拼接、Token、错误码、超时
 *
 * 说明：后端是 Yii2，未开启 prettyUrl，接口形如
 *   http://<host>:8081/index.php?r=tblgoods/<kebab-case>
 * 因此这里把业务路径统一写成 'tblgoods/boss-login' 这种形式再拼接。
 */

import storage from '@/utils/storage.js'
import nr from '@/utils/netResolver.js'
import { translate } from '@/i18n/runtime.js'

const TIMEOUT = 15000

/** 是否指向本机回环地址 */
function isLoopback(s) {
  return /^(https?:\/\/)?(localhost|127\.0\.0\.1)(:|\/|$)/i.test(String(s))
}

/**
 * 解析后端基址
 * 优先级：本地配置 app_config.api_base > 运行时自动探测
 * 自动探测（H5）：与后端同域时直接用当前来源，否则取「当前主机名 + 8081」
 * —— 这样用 localhost、局域网 IP 还是域名打开，都会连到同一台后端，
 *    不会再出现真实设备上连自己 8081（打不通）的问题。
 */
export function apiBase() {
  const config = uni.getStorageSync('app_config')
  let base = (config && config.api_base) ? String(config.api_base).replace(/\/+$/, '') : ''
  // #ifdef H5
  // 防御：老版本把 localhost:8081 写死进了本地缓存，而真机上的 localhost 是设备自己。
  // 只要当前页面不是从本机打开的，就忽略这份配置，改走下面的运行时探测。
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
    // 其它端口（vite dev 等预览端口）：后端独立服务，回落主机名:8081
    return protocol + '//' + (hostname || '127.0.0.1') + ':8081'
  }
  // #endif
  return 'http://127.0.0.1:8081'
}

/** 拼接完整请求地址 */
export function buildUrl(url) {
  if (/^https?:\/\//i.test(url)) return url
  const path = String(url).replace(/^\/+/, '')
  return apiBase() + '/index.php?r=' + path
}

/**
 * 图片相对路径 → 可直接用于 <image> 的绝对地址。
 *
 * 后端统一只存「相对路径」（uploads/products/SH-1027/202610/xxx.jpg、
 * uploads/goods/SH-1027/202610/xxx.jpg），由各端拼自己的后端基址；
 * 否则收银台/老板 H5 在别的机器上传的图，到了顾客手机或点餐宝上会 404（图裂）。
 *
 * @param {string} p 相对路径；已是绝对地址或 base64 时原样返回
 * @returns {string}
 */
export function imgUrl(p) {
  p = String(p == null ? '' : p).trim()
  if (!p) return ''
  if (/^https?:\/\//i.test(p) || p.indexOf('data:image/') === 0) return p
  return apiBase() + '/' + p.replace(/^\/+/, '')
}

/** 登录态失效：清本地并回登录页 */
let redirecting = false
function toLogin() {
  storage.token.remove()
  storage.user.remove()
  storage.remove('shop_info')
  if (redirecting) return
  redirecting = true
  uni.showToast({ title: translate('network.sessionExpiredRelogin'), icon: 'none' })
  setTimeout(() => {
    redirecting = false
    uni.reLaunch({ url: '/pages/common/login/login' })
  }, 1200)
}

/**
 * @param {object} options
 *   url    业务路径，如 'tblgoods/boss-login'
 *   method GET/POST/PUT/DELETE
 *   data   请求体
 *   silent 为 true 时不由本层弹错误提示（由调用方自己控制）
 *   auth   是否携带 Authorization（默认携带）
 */
function request(options) {
  return new Promise((resolve, reject) => {
    const token = storage.token.get()
    const header = {
      'Content-Type': 'application/json',
      ...(options.header || {})
    }
    const locale = uni.getStorageSync('lsf_locale')
    if (locale) header['X-Locale'] = String(locale)
    if (token && options.auth !== false) {
      header['Authorization'] = 'Bearer ' + token
    }

    uni.request({
      url: buildUrl(options.url),
      method: options.method || 'GET',
      data: options.data || {},
      header,
      timeout: options.timeout || TIMEOUT,
      success: (res) => {
        const data = res.data
        if (!data || typeof data !== 'object') {
          if (!options.silent) uni.showToast({ title: translate('network.responseInvalid'), icon: 'none' })
          reject(new Error('bad response'))
          return
        }

        // 统一响应格式 {code:200, message:'', data:{}}
        if (data.code === 200 || data.code === 0) {
          resolve(data.data !== undefined ? data.data : data)
          return
        }
        if (data.code === 401) {
          toLogin()
          reject(data)
          return
        }
        // 兼容老接口的 {success:true}
        if (data.code === undefined && data.success === true) {
          resolve(data)
          return
        }

        const msg = data.message || data.msg || translate('network.requestFailed')
        if (!options.silent) {
          uni.showToast({ title: msg, icon: 'none' })
        }
        reject(data)
      },
      fail: (err) => {
        const msg = err && err.errMsg && err.errMsg.indexOf('timeout') > -1
          ? translate('network.requestTimeoutNetwork')
          : translate('network.connectionFailed')
        if (!options.silent) uni.showToast({ title: msg, icon: 'none' })
        maybeSelfHeal()          // 连不上后端 → 试一次候选地址自愈
        reject(err)
      }
    })
  })
}

// GET
export function get(url, data = {}, options = {}) {
  return request({ url, method: 'GET', data, ...options })
}

// POST
export function post(url, data = {}, options = {}) {
  return request({ url, method: 'POST', data, ...options })
}

// PUT
export function put(url, data = {}, options = {}) {
  return request({ url, method: 'PUT', data, ...options })
}

// DELETE
export function del(url, data = {}, options = {}) {
  return request({ url, method: 'DELETE', data, ...options })
}

// 上传文件
export function upload(url, filePath, formData = {}) {
  return new Promise((resolve, reject) => {
    const token = storage.token.get()
    uni.uploadFile({
      url: buildUrl(url),
      filePath,
      name: 'file',
      formData,
      header: token ? { 'Authorization': 'Bearer ' + token } : {},
      success: (res) => {
        try {
          const data = JSON.parse(res.data)
          if (data.code === 200 || data.code === 0) {
            resolve(data.data)
          } else {
            reject(data)
          }
        } catch (e) {
          reject(e)
        }
      },
      fail: reject
    })
  })
}

// ===================== 后端地址自愈（应急改址） =====================
// 连不上后端时并发探测历史成功过的地址；命中同一门店自动切换，
// 店铺对不上则不自动切、只提示到「服务器地址」页确认。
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

export default { get, post, put, del, upload, apiBase, buildUrl, imgUrl }
