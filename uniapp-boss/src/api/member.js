/**
 * 会员相关API
 */
import { get, post } from './request'

// 会员列表
export function getMemberList(params = {}) {
  return get('/member/list', params)
}

// 会员详情
export function getMemberDetail(id) {
  return get('/member/detail', { id })
}

// 按手机号查会员
export function getMemberByPhone(phone) {
  return get('/member/detail', { phone })
}

// 保存会员
export function saveMember(data) {
  return post('/member/save', data)
}

// 会员储值
export function recharge(data) {
  return post('/member/recharge', data)
}

// 会员等级列表
export function getMemberLevels(params = {}) {
  return get('/member/levels', params)
}

// 挂账列表
export function getCredits() {
  return get('/member/credits')
}

export default {
  getMemberList,
  getMemberDetail,
  getMemberByPhone,
  saveMember,
  recharge,
  getMemberLevels,
  getCredits
}
