/**
 * API请求封装（对接 Yii2 后端，与收银机同一套接口）
 * 后端响应格式：{ success: true|false, message: '', data: ... }
 * 统一约定：resolve 整个响应体；网络/HTTP 错误 reject + toast
 */

import nr from '@/utils/netResolver.js'
import { translate } from '@/i18n/runtime.js'
import storage from '@/utils/storage.js'

// 后端地址：统一走 netResolver（手动指定 > 本地配置 > 运行时探测），
// 勿在此写死 IP —— 写死会让旧地址永远优先于自愈（2026-10-07 修复）。
export function baseUrl() {
  return nr.currentBase()
}

function buildUrl(path) {
  let url = path
  if (url.indexOf('http') !== 0) {
    url = baseUrl() + '/index.php?' + path.replace(/^\//, '')
  }
  return url
}
export { buildUrl }

/**
 * 图片相对路径 → 可直接用于 <image> 的绝对地址。
 *
 * 后端统一只存「相对路径」（uploads/products/SH-1027/202610/xxx.jpg），
 * 各端拼自己的后端基址，否则收银台上传的菜品图在点餐宝上会 404（图裂）。
 *
 * @param {string} p 相对路径；已是绝对地址或 base64 时原样返回
 * @returns {string}
 */
export function imgUrl(p) {
  p = String(p == null ? '' : p).trim()
  if (!p) return ''
  if (/^https?:\/\//i.test(p) || p.indexOf('data:image/') === 0) return p
  return baseUrl() + '/' + p.replace(/^\/+/, '')
}

const TIMEOUT = 15000

// 首连成功后把当前地址记入候选簿（对齐收银端 RememberCurrentAsync），
// 否则断连时自愈没有候选可试（手动应用过「服务器地址」页的除外）。
let _remembered = false
function rememberCandidate() {
  if (_remembered) return
  _remembered = true
  try { nr.addCandidate(nr.currentBase()) } catch (e) { /* 记账失败不影响请求 */ }
}

function request(options) {
  return new Promise((resolve, reject) => {
    const config = uni.getStorageSync('app_config')
    const header = { 'Content-Type': 'application/json' }
    const locale = uni.getStorageSync('lsf_locale')
    if (locale) header['X-Locale'] = String(locale)
    // 机器码头：与收银机一致，用于店铺绑定识别（PAD 绑定后生效，未绑定回落默认店）
    if (config && config.machineCode) header['X-Machine-Code'] = config.machineCode
    // 登录会话令牌：后端高危接口（退款/改价/员工管理等）要求登录后才能操作
    // user_info 由 storage.user 以 lsf_user_info 包装保存；直接读 user_info
    // 永远拿不到 token，会让公开的 table-list 正常、受保护的 table-open 才 401。
    const user = storage.user.get() || {}
    const token = user.token
    if (token) header['Authorization'] = 'Bearer ' + token

    uni.request({
      url: buildUrl(options.url),
      method: options.method || 'POST',
      data: options.data || {},
      header,
      timeout: TIMEOUT,
      success: (res) => {
        const body = res.data
        if (res.statusCode >= 200 && res.statusCode < 300) {
          rememberCandidate()
          resolve(body)
        } else if (res.statusCode === 401) {
          uni.showToast({ title: translate('network.sessionExpiredRelogin'), icon: 'none' })
          storage.user.remove()
          setTimeout(() => uni.reLaunch({ url: '/pages/common/login/login' }), 1200)
          reject(res)
        } else if (res.statusCode === 403) {
          // License/password/role denials are business rejections. Only a 403
          // without an errorCode is treated as an expired session.
          const errorCode = body && body.errorCode ? String(body.errorCode) : ''
          if (errorCode !== '') {
            uni.showToast({ title: String((body && body.message) || errorCode), icon: 'none' })
            reject(res)
          } else {
            uni.showToast({ title: translate('network.sessionExpiredRelogin'), icon: 'none' })
            storage.user.remove()
            setTimeout(() => uni.reLaunch({ url: '/pages/common/login/login' }), 1200)
            reject(res)
          }
        } else {
          uni.showToast({ title: translate('network.requestFailedStatus', { status: res.statusCode }), icon: 'none' })
          reject(res)
        }
      },
      fail: (err) => {
        const msg = (err.errMsg || '').indexOf('timeout') > -1
          ? translate('network.requestTimeoutNetwork')
          : translate('network.cannotConnectCashier')
        uni.showToast({ title: msg, icon: 'none' })
        maybeSelfHeal()          // 连不上后端 → 试一次候选地址自愈
        reject(err)
      }
    })
  })
}

// POST JSON（后端接口绝大多数是 POST + JSON body）
export function post(path, data = {}) {
  // 统一带上操作人，供服务端 writeOpLog / posTableCtx 使用
  const user = storage.user.get() || {}
  const config = uni.getStorageSync('app_config')
  const payload = Object.assign({
    operatorNo: (user && user.employeeNo) || '',
    device: (config && config.deviceName) || '点餐宝'
  }, data)
  return request({ url: path, method: 'POST', data: payload })
}

export function get(path, data = {}) {
  return request({ url: path, method: 'POST', data })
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

export default { post, get, baseUrl, buildUrl, imgUrl }
