/**
 * 点餐宝 API 统一出口（全部对接真实后端 tblgoods/* 接口）
 * 后端路由格式：r=tblgoods/xxx（kebab-case）
 */
import { post, get, baseUrl, buildUrl } from './request'

// 认证与员工
export const auth = {
  // 登录：{employeeNo, password} → {success, name, role, employeeNo, shopCode}
  login(data) {
    return post('r=tblgoods/login', data)
  },
  // 本店在职员工名册（登录页工号卡片）→ {code:200, data:[{employeeNo,name,role}]}
  // 走公开的 staff-roster：登录前无 token 也无机器码，staff-list(L1) 会 401
  staffList() {
    return post('r=tblgoods/staff-roster', {})
  }
}

// 桌台
export const table = {
  // 桌台列表（区域/状态/汇总/本店员工）→ {success, data:{areas,list,summary,staff}}
  list() {
    return post('r=tblgoods/table-list', {})
  },
  // 开台 → {success, data:{tableId, orderId, tableNo...}}
  open(data) {
    return post('r=tblgoods/table-open', data)
  },
  // 预约详情（手机号已脱敏）→ {success, data:{depositNo,customerName,phoneMasked,...}}
  reservationDetail(data) {
    return post('r=tblgoods/waiter-reservation-detail', data)
  },
  // 清台（待清台 → 空闲）
  clean(data) {
    return post('r=tblgoods/table-clean', data)
  },
  // 换台 {fromId, toId}
  move(data) {
    return post('r=tblgoods/table-move', data)
  },
  // 并台 {fromId, toId}
  merge(data) {
    return post('r=tblgoods/table-merge', data)
  },
  // 桌台订单明细（点餐页右侧/退菜页/结账单）→ {success, data:{order,table,shopName,items}}
  orderDetail(data) {
    return post('r=tblgoods/table-order-detail', data)
  },
  // 点菜 / 加菜
  // {orderId, remark, items:[{productId, qty, spec, specItemIds[], addonItemIds[], skuId, isGift}]}
  // 规格 / 加料 / SKU 只上送 ID，金额一律由服务端重算（前端传的价不采信）
  orderSubmit(data) {
    return post('r=tblgoods/table-order-submit', data)
  },
  // 退菜 {orderId, itemId, qty, reason}（店长/管理员）
  itemReturn(data) {
    return post('r=tblgoods/order-item-return', data)
  }
}

// 菜品与优惠
export const goods = {
  // 点餐菜单（分类聚合在页面内做）→ {success, data:[{id,name,category,price,soldout,...}]}
  posMenu() {
    return post('r=tblgoods/pos-menu', {})
  },
  // 优惠活动匹配 {items, memberId} → {success, data:{matched,best,subtotal,gifts,hints}}
  promoMatch(data) {
    return post('r=product/pos-promo-match', data)
  }
}

// 会员
export const member = {
  // 会员查询 {phone} → {success, data:{members:[...]}}
  lookup(phone) {
    return post('r=tblgoods/pos-member-lookup', { phone })
  }
}

// 收款结账
export const pay = {
  // 收款（可分笔，收齐自动结账）→ {success, data:{settled, received, remain...}}
  orderPay(data) {
    return post('r=tblgoods/pos-order-pay', data)
  },
  // 收款进度 {orderId} → {success, data:{total, received, remain, payments}}
  orderPayInfo(data) {
    return post('r=tblgoods/pos-order-pay-info', data)
  },
  // 整单结账（一次收清）
  tableCheckout(data) {
    return post('r=tblgoods/table-checkout', data)
  },
  // 结账单真实打印状态 {orderId, printEventId}
  settlePrintStatus(data) {
    return post('r=tblgoods/settle-print-status', data)
  },
  // 重打结账单 {orderId, clientActionId}
  settleReprint(data) {
    return post('r=tblgoods/settle-reprint', data)
  }
}

// 门店信息（PAD 绑定机器码后返回本店店名/编号/收银台号）
export const shop = {
  // → {success, bound, shopName, shopCode, terminalNo}
  info() {
    return post('r=tblgoods/shop-info', {})
  }
}

// 打印机（来自主收银统一管理）
export const printer = {
  list() {
    return post('r=tblgoods/printerslist', {})
  }
}

export { post, get, baseUrl, buildUrl }
export default { auth, table, goods, member, pay, printer, shop }
