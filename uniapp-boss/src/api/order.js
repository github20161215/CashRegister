/**
 * 订单相关API
 */
import { get, post } from './request'

// 创建订单
export function createOrder(data) {
  return post('/tblgoods/ordersave', data)
}

// 订单列表
export function getOrderList(params = {}) {
  return get('/tblgoods/orderlist', params)
}

// 订单详情
export function getOrderDetail(id) {
  return get('/tblgoods/orderlist', { id })
}

// 结账
export function checkout(data) {
  return post('/tblgoods/checkout', data)
}

// 支付
export function pay(data) {
  return post('/payment/pay', data)
}

// 订单支付记录
export function getOrderPayments(orderId) {
  return get('/payment/order-payments', { order_id: orderId })
}

// 退款
export function refund(data) {
  return post('/payment/refund', data)
}

// 交接班收款汇总
export function getShiftSummary(startTime, endTime) {
  return get('/payment/shift-summary', { start_time: startTime, end_time: endTime })
}

export default {
  createOrder,
  getOrderList,
  getOrderDetail,
  checkout,
  pay,
  getOrderPayments,
  refund,
  getShiftSummary
}
