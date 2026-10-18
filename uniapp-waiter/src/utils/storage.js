/**
 * 本地存储封装
 * 统一处理：JSON序列化、过期时间、命名空间
 */

const PREFIX = 'lsf_' // 立收富命名空间

// 设置存储（支持过期时间，单位秒）
export function set(key, value, expire = 0) {
  const data = {
    value,
    expire: expire > 0 ? Date.now() + expire * 1000 : 0,
    timestamp: Date.now()
  }
  try {
    uni.setStorageSync(PREFIX + key, JSON.stringify(data))
    return true
  } catch (e) {
    console.error('存储失败:', e)
    return false
  }
}

// 获取存储
export function get(key, defaultValue = null) {
  try {
    const raw = uni.getStorageSync(PREFIX + key)
    if (!raw) return defaultValue

    const data = JSON.parse(raw)
    // 检查过期
    if (data.expire && data.expire < Date.now()) {
      uni.removeStorageSync(PREFIX + key)
      return defaultValue
    }
    return data.value
  } catch (e) {
    return defaultValue
  }
}

// 删除存储
export function remove(key) {
  try {
    uni.removeStorageSync(PREFIX + key)
    return true
  } catch (e) {
    return false
  }
}

// 清空所有立收富存储
export function clear() {
  try {
    const info = uni.getStorageInfoSync()
    info.keys.forEach(key => {
      if (key.startsWith(PREFIX)) {
        uni.removeStorageSync(key)
      }
    })
    return true
  } catch (e) {
    return false
  }
}

// 检查是否存在
export function has(key) {
  try {
    const raw = uni.getStorageSync(PREFIX + key)
    if (!raw) return false
    const data = JSON.parse(raw)
    if (data.expire && data.expire < Date.now()) {
      uni.removeStorageSync(PREFIX + key)
      return false
    }
    return true
  } catch (e) {
    return false
  }
}

// 用户信息快捷方法
export const user = {
  set(info) {
    return set('user_info', info, 7 * 24 * 3600) // 7天过期
  },
  get() {
    return get('user_info')
  },
  remove() {
    return remove('user_info')
  }
}

// Token快捷方法
export const token = {
  set(t) {
    return set('token', t, 7 * 24 * 3600)
  },
  get() {
    return get('token')
  },
  remove() {
    return remove('token')
  }
}

// 购物车快捷方法
export const cart = {
  set(items) {
    return set('cart_items', items)
  },
  get() {
    return get('cart_items', [])
  },
  clear() {
    return remove('cart_items')
  }
}

export default {
  set,
  get,
  remove,
  clear,
  has,
  user,
  token,
  cart
}
