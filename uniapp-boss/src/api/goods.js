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

// 【已移除 2026-10-25】旧规格/加料接口 getSpecGroups / saveSpecGroup / deleteSpecGroup /
// getAddons / saveAddon / deleteAddon（/spec/*）已随 SpecController 停用删除。
// 规格与加料统一使用 api/boss.js 的 specList / specSave / addonList / addonSave，
// 它们按 shop_code + ID 关系表工作，并支持 SKU 组合、库存和上下限；
// 旧接口会物理删除未提交的规格项，会打断 SKU 组合与历史订单引用，禁止再调用。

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
  getComboList,
  getSoldoutList,
  toggleSoldout
}
