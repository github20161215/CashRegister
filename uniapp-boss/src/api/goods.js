/**
 * 商品相关API
 */
import { get, post } from './request'

// 商品列表
export function getGoodsList(params = {}) {
  return get('/tblgoods/index', params)
}

// 保存商品
export function saveGoods(data) {
  return post('/tblgoods/save', data)
}

// 分类列表
export function getCategoryList(params = {}) {
  return get('/category/list', params)
}

// 保存分类
export function saveCategory(data) {
  return post('/category/save', data)
}

// 删除分类
export function deleteCategory(id) {
  return post('/category/delete', { id })
}

// 分类排序
export function sortCategory(ids) {
  return post('/category/sort', { ids })
}

// 规格组列表（含规格项）
export function getSpecGroups(params = {}) {
  return get('/spec/groups', params)
}

// 保存规格组
export function saveSpecGroup(data) {
  return post('/spec/group-save', data)
}

// 删除规格组
export function deleteSpecGroup(id) {
  return post('/spec/group-delete', { id })
}

// 加料列表
export function getAddons(params = {}) {
  return get('/spec/addons', params)
}

// 保存加料
export function saveAddon(data) {
  return post('/spec/addon-save', data)
}

// 删除加料
export function deleteAddon(id) {
  return post('/spec/addon-delete', { id })
}

// 套餐列表
export function getComboList(params = {}) {
  return get('/tblgoods/index', { type: 'combo', ...params })
}

// 沽清列表
export function getSoldoutList() {
  return get('/tblgoods/productsoldoutlist')
}

// 切换沽清
export function toggleSoldout(id, soldout) {
  return post('/tblgoods/productstogglesoldout', { id, soldout })
}

export default {
  getGoodsList,
  saveGoods,
  getCategoryList,
  saveCategory,
  deleteCategory,
  sortCategory,
  getSpecGroups,
  saveSpecGroup,
  deleteSpecGroup,
  getAddons,
  saveAddon,
  deleteAddon,
  getComboList,
  getSoldoutList,
  toggleSoldout
}
