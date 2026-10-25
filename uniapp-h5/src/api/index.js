/**
 * H5 扫码点餐 API 统一出口（对接真实后端 tblgoods/*、product/* 接口）
 * 后端路由格式：r=tblgoods/xxx（kebab-case）
 */
import { post, get, baseUrl, buildUrl, imgUrl } from './request'

// 店铺信息（二维码里带 shopCode，顾客手机无机器码）
export const shop = {
  // {shopCode?} → {success, shopName, shopCode, businessHours, address, phone...}
  info(data = {}) {
    return post('r=tblgoods/shop-info', data)
  }
}

// 桌台（复用收银端桌台接口）
export const table = {
  // → {success, data:{areas, list, summary}}
  list() {
    return post('r=tblgoods/table-list', {})
  },
  // 开台 {tableId, people} → {success, data:{orderId}}
  open(data) {
    return post('r=tblgoods/table-open', data)
  },
  // 桌台订单明细 {orderId} → {success, data:{order, items...}}
  orderDetail(data) {
    return post('r=tblgoods/table-order-detail', data)
  }
}

// 菜品与优惠
export const goods = {
  // 点餐菜单 → {success, data:[{id,name,category,price,soldout,memberPrice...}]}
  posMenu() {
    return post('r=tblgoods/pos-menu', {})
  },
  // 优惠匹配 {items:[{productId,name,category,price,qty}], memberId?}
  // → {success, data:{matched, subtotal, discount, gifts, hints...}}
  promoMatch(data) {
    return post('r=product/pos-promo-match', data)
  },
  // 领券中心：可领的优惠券活动 {phone?} → {success, data:{list:[{promoId,name,amount,minConsume,perLimit,claimed,canClaim,expireText}]}}
  promoCoupons(data) {
    return post('r=tblgoods/h5-promo-coupons', data)
  },
  // 领取优惠券 {phone, promoId}
  claimCoupon(data) {
    return post('r=tblgoods/h5-claim-coupon', data)
  }
}

// 会员（H5 专用的验证码登录 + 通用查询）
export const member = {
  // 发验证码 {phone} → {success, data:{devMode, devCode}}
  sendCode(data) {
    return post('r=tblgoods/h5-member-sendcode', data)
  },
  // 验证码登录 {phone, code} → {success, data:{id,cardNo,name,level,balance,points}}
  login(data) {
    return post('r=tblgoods/h5-member-login', data)
  },
  // 手机号查询会员（含后4位模糊） {phone} → {success, data:{members:[...]}}
  lookup(phone) {
    return post('r=tblgoods/pos-member-lookup', { phone })
  }
}

// 支付
export const pay = {
  // 会员余额/到店收银统一收款 {orderId, method, amount, memberId?, memberName?, balanceUsed?}
  orderPay(data) {
    return post('r=tblgoods/pos-order-pay', data)
  },
  // 收款进度 {orderId}
  orderPayInfo(data) {
    return post('r=tblgoods/pos-order-pay-info', data)
  }
}

// 订单（H5 专用状态汇总）
export const order = {
  // 下单/加菜
  // {orderId, remark, items:[{productId, qty, spec, specItemIds[], addonItemIds[], skuId, isGift}]}
  // 规格 / 加料 / SKU 只上送 ID，金额一律由服务端重算（前端传的价不采信）
  submit(data) {
    return post('r=tblgoods/table-order-submit', data)
  },
  // 订单状态汇总 {orderId} → {success, data:{orderNo,status,amount,items,pickupNo,tableStatus,payments...}}
  status(data) {
    return post('r=tblgoods/h5-order-status', data)
  }
}

export { post, get, baseUrl, buildUrl, imgUrl }
export default { shop, table, goods, member, pay, order }
