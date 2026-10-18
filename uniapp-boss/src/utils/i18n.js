/**
 * 多语言i18n工具
 * 支持20种语言，单语/双语切换
 */

// 语言列表
export const LANGUAGES = [
  { code: 'zh-CN', name: '简体中文', en: 'Simplified Chinese' },
  { code: 'zh-TW', name: '繁體中文', en: 'Traditional Chinese' },
  { code: 'en', name: 'English', en: 'English' },
  { code: 'es', name: 'Español', en: 'Spanish' },
  { code: 'ja', name: '日本語', en: 'Japanese' },
  { code: 'ko', name: '한국어', en: 'Korean' },
  { code: 'th', name: 'ไทย', en: 'Thai' },
  { code: 'vi', name: 'Tiếng Việt', en: 'Vietnamese' },
  { code: 'ms', name: 'Bahasa Melayu', en: 'Malay' },
  { code: 'id', name: 'Bahasa Indonesia', en: 'Indonesian' },
  { code: 'ar', name: 'العربية', en: 'Arabic' },
  { code: 'de', name: 'Deutsch', en: 'German' },
  { code: 'fr', name: 'Français', en: 'French' },
  { code: 'pt', name: 'Português', en: 'Portuguese' },
  { code: 'it', name: 'Italiano', en: 'Italian' },
  { code: 'tr', name: 'Türkçe', en: 'Turkish' },
  { code: 'ru', name: 'Русский', en: 'Russian' },
  { code: 'ug', name: 'ئۇيغۇرچە', en: 'Uyghur' },
  { code: 'km', name: 'ខ្មែរ', en: 'Khmer' },
  { code: 'lo', name: 'ລາວ', en: 'Lao' }
]

// 基础翻译字典（可扩展）
const messages = {
  'zh-CN': {
    common: {
      confirm: '确认',
      cancel: '取消',
      save: '保存',
      delete: '删除',
      edit: '编辑',
      add: '添加',
      search: '搜索',
      loading: '加载中...',
      success: '操作成功',
      failed: '操作失败',
      noData: '暂无数据',
      networkError: '网络连接失败',
      back: '返回',
      home: '首页',
      more: '更多'
    },
    order: {
      title: '订单',
      create: '创建订单',
      detail: '订单详情',
      total: '合计',
      pay: '支付',
      refund: '退款',
      status: {
        pending: '待支付',
        paid: '已支付',
        completed: '已完成',
        cancelled: '已取消'
      }
    },
    table: {
      title: '桌台',
      free: '空闲',
      occupied: '就餐中',
      cleaning: '待清台',
      reserved: '已预订',
      open: '开台',
      close: '清台',
      transfer: '换台',
      merge: '并台'
    },
    member: {
      title: '会员',
      balance: '余额',
      points: '积分',
      level: '等级',
      recharge: '储值',
      consume: '消费'
    },
    goods: {
      title: '菜品',
      category: '分类',
      price: '价格',
      spec: '规格',
      addon: '加料',
      soldout: '沽清',
      onSale: '在售'
    }
  },
  'en': {
    common: {
      confirm: 'Confirm',
      cancel: 'Cancel',
      save: 'Save',
      delete: 'Delete',
      edit: 'Edit',
      add: 'Add',
      search: 'Search',
      loading: 'Loading...',
      success: 'Success',
      failed: 'Failed',
      noData: 'No Data',
      networkError: 'Network Error',
      back: 'Back',
      home: 'Home',
      more: 'More'
    },
    order: {
      title: 'Order',
      create: 'Create Order',
      detail: 'Order Detail',
      total: 'Total',
      pay: 'Pay',
      refund: 'Refund',
      status: {
        pending: 'Pending',
        paid: 'Paid',
        completed: 'Completed',
        cancelled: 'Cancelled'
      }
    },
    table: {
      title: 'Table',
      free: 'Free',
      occupied: 'Occupied',
      cleaning: 'Cleaning',
      reserved: 'Reserved',
      open: 'Open',
      close: 'Close',
      transfer: 'Transfer',
      merge: 'Merge'
    },
    member: {
      title: 'Member',
      balance: 'Balance',
      points: 'Points',
      level: 'Level',
      recharge: 'Recharge',
      consume: 'Consume'
    },
    goods: {
      title: 'Goods',
      category: 'Category',
      price: 'Price',
      spec: 'Spec',
      addon: 'Addon',
      soldout: 'Sold Out',
      onSale: 'On Sale'
    }
  }
}

// 当前语言
let currentLang = 'zh-CN'
let secondaryLang = null // 双语模式的副语言

// 初始化
export function initI18n(lang = 'zh-CN') {
  currentLang = lang
  uni.setStorageSync('language', lang)
}

// 设置主语言
export function setLanguage(lang) {
  currentLang = lang
  uni.setStorageSync('language', lang)
}

// 设置副语言（双语模式）
export function setSecondaryLanguage(lang) {
  secondaryLang = lang || null
  uni.setStorageSync('secondary_language', lang || '')
}

// 获取当前语言
export function getLanguage() {
  return currentLang
}

// 获取副语言
export function getSecondaryLanguage() {
  return secondaryLang
}

// 翻译
export function t(key, params = {}) {
  const lang = messages[currentLang] || messages['zh-CN']
  const value = getNestedValue(lang, key)

  if (value === undefined) {
    //  fallback到中文
    const zhValue = getNestedValue(messages['zh-CN'], key)
    return zhValue !== undefined ? zhValue : key
  }

  // 参数替换
  if (typeof value === 'string') {
    return value.replace(/\{(\w+)\}/g, (match, k) => params[k] || match)
  }

  return value
}

// 双语翻译（返回主副语言对象）
export function tBilingual(key, params = {}) {
  const primary = t(key, params)
  const secondary = secondaryLang ? (() => {
    const saved = currentLang
    currentLang = secondaryLang
    const val = t(key, params)
    currentLang = saved
    return val
  })() : null

  return { primary, secondary }
}

// 嵌套取值
function getNestedValue(obj, path) {
  return path.split('.').reduce((acc, key) => {
    if (acc && typeof acc === 'object') {
      return acc[key]
    }
    return undefined
  }, obj)
}

// 获取语言列表
export function getLanguages() {
  return LANGUAGES
}

// 检查是否RTL语言（阿拉伯语等）
export function isRTL(lang = currentLang) {
  return ['ar', 'ug'].includes(lang)
}

export default {
  LANGUAGES,
  initI18n,
  setLanguage,
  setSecondaryLanguage,
  getLanguage,
  getSecondaryLanguage,
  t,
  tBilingual,
  getLanguages,
  isRTL
}
