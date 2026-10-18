/**
 * 金额计算工具
 * 解决JavaScript浮点精度问题
 */

// 加法
export function add(a, b) {
  const c = Math.pow(10, Math.max(getDecimalLen(a), getDecimalLen(b)))
  return (Math.round(a * c) + Math.round(b * c)) / c
}

// 减法
export function subtract(a, b) {
  const c = Math.pow(10, Math.max(getDecimalLen(a), getDecimalLen(b)))
  return (Math.round(a * c) - Math.round(b * c)) / c
}

// 乘法
export function multiply(a, b) {
  const c = getDecimalLen(a) + getDecimalLen(b)
  return (Number(a.toString().replace('.', '')) * Number(b.toString().replace('.', ''))) / Math.pow(10, c)
}

// 除法
export function divide(a, b) {
  const c = Math.pow(10, Math.max(getDecimalLen(a), getDecimalLen(b)))
  return (Math.round(a * c) / Math.round(b * c))
}

// 获取小数位数
function getDecimalLen(num) {
  const str = Number(num).toString()
  if (str.indexOf('.') > -1) {
    return str.split('.')[1].length
  }
  return 0
}

// 四舍五入保留2位小数
export function round2(num) {
  return Math.round(num * 100) / 100
}

// 格式化金额（分转元）
export function fenToYuan(fen) {
  return round2(fen / 100)
}

// 格式化金额（元转分）
export function yuanToFen(yuan) {
  return Math.round(yuan * 100)
}

// 金额格式化显示（带千分位）
export function formatMoney(num, decimals = 2) {
  const fixed = Number(num).toFixed(decimals)
  const parts = fixed.split('.')
  parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  return parts.join('.')
}

// 金额大写（中文）
export function toChineseMoney(num) {
  const digits = ['零', '壹', '贰', '叁', '肆', '伍', '陆', '柒', '捌', '玖']
  const units = ['', '拾', '佰', '仟', '万', '拾', '佰', '仟', '亿']
  const decimalUnits = ['角', '分']

  if (num === 0) return '零元整'

  const [intPart, decPart] = num.toFixed(2).split('.')
  let result = ''

  // 整数部分
  const intStr = intPart.toString()
  for (let i = 0; i < intStr.length; i++) {
    const digit = parseInt(intStr[i])
    const unitIndex = intStr.length - 1 - i
    if (digit === 0) {
      if (unitIndex === 4 || unitIndex === 8) {
        result += units[unitIndex]
      } else if (result && !result.endsWith('零')) {
        result += '零'
      }
    } else {
      result += digits[digit] + units[unitIndex]
    }
  }
  result = result.replace(/零+$/, '') + '元'

  // 小数部分
  if (decPart === '00') {
    result += '整'
  } else {
    const jiao = parseInt(decPart[0])
    const fen = parseInt(decPart[1])
    if (jiao > 0) result += digits[jiao] + '角'
    if (fen > 0) result += digits[fen] + '分'
  }

  return result
}

export default {
  add,
  subtract,
  multiply,
  divide,
  round2,
  fenToYuan,
  yuanToFen,
  formatMoney,
  toChineseMoney
}
