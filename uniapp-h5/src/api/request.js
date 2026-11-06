/**
 * API请求封装（对接 Yii2 后端，与收银机/点餐宝同一套接口）
 * 后端响应格式：{ success: true|false, message: '', data: ... }
 * 统一约定：resolve 整个响应体；网络/HTTP 错误 reject + toast
 * H5 特殊点：顾客手机无机器码。二维码只携带不可枚举的 qrToken，
 * 后端签发短期 Session 后，店铺/桌台/订单归属全部由 X-H5-Session 决定。
 */

import { translate } from '@/i18n/runtime.js'

export function baseUrl() {
  const config = uni.getStorageSync('app_config')
  if (config && config.api_base) return config.api_base
  // 生产部署：H5 与后端同域时直接用当前来源；开发态回落本机 8081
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

function buildUrl(path) {
  let url = path
  if (url.indexOf('http') !== 0) {
    url = baseUrl() + '/index.php?' + path.replace(/^\//, '')
  }
  return url
}
export { buildUrl }

/**
 * 图片相对路径 → 可直接用于 <image> / background-image 的绝对地址。
 *
 * 后端统一只存「相对路径」（uploads/products/SH-1027/202610/xxx.jpg），
 * 由各端拼自己的后端基址：否则收银台/老板 H5 在别的机器上传的图，
 * 到了顾客手机上会被解析成 H5 自己的域，直接 404（图裂）。
 *
 * @param {string} p 相对路径；已是绝对地址或 base64 时原样返回
 * @returns {string} 可直接使用的图片地址（'' = 无图）
 */
export function imgUrl(p) {
  p = String(p == null ? '' : p).trim()
  if (!p) return ''
  if (/^https?:\/\//i.test(p) || p.indexOf('data:image/') === 0) return p
  return baseUrl() + '/' + p.replace(/^\/+/, '')
}

const TIMEOUT = 15000

function request(options) {
  return new Promise((resolve, reject) => {
    const config = uni.getStorageSync('app_config')
    const header = { 'Content-Type': 'application/json' }
    const locale = uni.getStorageSync('lsf_locale')
    if (locale) header['X-Locale'] = String(locale)
    // 收银机/点餐宝的机器码头（H5 顾客端没有，保留配置能力）
    if (config && config.machineCode) header['X-Machine-Code'] = config.machineCode
    const h5SessionToken = uni.getStorageSync('lsf_h5_session')
    if (h5SessionToken) header['X-H5-Session'] = String(h5SessionToken)

    uni.request({
      url: buildUrl(options.url),
      method: options.method || 'POST',
      data: options.data || {},
      header,
      timeout: TIMEOUT,
      success: (res) => {
        const body = res.data
        if (res.statusCode >= 200 && res.statusCode < 300) {
          resolve(body)
          return
        }
        // 401/403 是业务拒绝（登录失效、强制改密、许可证门禁、导出角色），
        // 必须展示后端 errorCode/message，不能当作网络故障。
        if (res.statusCode === 401 || res.statusCode === 403) {
          const msg = (body && (body.message || body.errorCode))
            ? String(body.message || body.errorCode)
            : translate('network.sessionExpiredRelogin')
          uni.showToast({ title: msg, icon: 'none' })
          reject({ statusCode: res.statusCode, body })
          return
        }
        uni.showToast({ title: translate('network.requestFailedStatus', { status: res.statusCode }), icon: 'none' })
        reject(res)
      },
      fail: (err) => {
        const msg = (err.errMsg || '').indexOf('timeout') > -1
          ? translate('network.requestTimeoutNetwork')
          : translate('network.cannotConnectOrdering')
        uni.showToast({ title: msg, icon: 'none' })
        reject(err)
      }
    })
  })
}

// POST JSON（后端接口绝大多数是 POST + JSON body）
export function post(path, data = {}) {
  const payload = Object.assign({
    device: translate('nav.customer')
  }, data)
  return request({ url: path, method: 'POST', data: payload })
}

export function get(path, data = {}) {
  return request({ url: path, method: 'POST', data })
}

export default { post, get, baseUrl, buildUrl, imgUrl }
