/**
 * 本地存储封装（KDS 端）
 * token: {value, expire, timestamp} JSON 串，与老板端同结构
 */
const TOKEN_KEY = 'kds_token'
const DEVICE_KEY = 'kds_device'
const SHOP_KEY = 'kds_shop'
const USER_KEY = 'kds_user'
const CFG_KEY = 'app_config'

function wrapSet(key, value) {
  uni.setStorageSync(key, JSON.stringify({ value, expire: Date.now() + 7 * 86400000, timestamp: Date.now() }))
}
function wrapGet(key) {
  try {
    const raw = uni.getStorageSync(key)
    if (!raw) return ''
    const obj = JSON.parse(raw)
    if (!obj || !obj.expire || Date.now() > obj.expire) return ''
    return obj.value
  } catch (e) {
    return ''
  }
}
function wrapRemove(key) { uni.removeStorageSync(key) }

export default {
  token: {
    get: () => wrapGet(TOKEN_KEY),
    set: (v) => wrapSet(TOKEN_KEY, v),
    remove: () => wrapRemove(TOKEN_KEY)
  },
  device: {
    get: () => {
      try {
        const raw = wrapGet(DEVICE_KEY)
        return raw ? JSON.parse(raw) : null
      } catch (e) { return null }
    },
    set: (v) => wrapSet(DEVICE_KEY, JSON.stringify(v)),
    remove: () => wrapRemove(DEVICE_KEY)
  },
  shop: {
    get: () => {
      try {
        const raw = wrapGet(SHOP_KEY)
        return raw ? JSON.parse(raw) : null
      } catch (e) { return null }
    },
    set: (v) => wrapSet(SHOP_KEY, JSON.stringify(v)),
    remove: () => wrapRemove(SHOP_KEY)
  },
  user: {
    get: () => {
      try {
        const raw = wrapGet(USER_KEY)
        return raw ? JSON.parse(raw) : null
      } catch (e) { return null }
    },
    set: (v) => wrapSet(USER_KEY, JSON.stringify(v)),
    remove: () => wrapRemove(USER_KEY)
  },
  remove(key) { uni.removeStorageSync(key) },
  getConfig() { return uni.getStorageSync(CFG_KEY) || {} },
  setConfig(c) { uni.setStorageSync(CFG_KEY, c) },
  /** 手动输入的主收银 IP（含 http://） */
  getManualBase() { return uni.getStorageSync('kds_manual_base') || '' },
  setManualBase(b) { uni.setStorageSync('kds_manual_base', b) },
  removeManualBase() { uni.removeStorageSync('kds_manual_base') }
}
