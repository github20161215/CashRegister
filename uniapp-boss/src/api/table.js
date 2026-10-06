/**
 * 桌台相关API
 */
import { get, post } from './request'

// 桌台列表（按区域分组）
export function getTableList(params = {}) {
  return get('/table/list', params)
}

// 桌台总览（状态统计）
export function getTableOverview() {
  return get('/table/overview')
}

// 开台
export function openTable(data) {
  return post('/table/open', data)
}

// 清台
export function closeTable(tableId) {
  return post('/table/close', { table_id: tableId })
}

// 换台
export function transferTable(fromTableId, toTableId) {
  return post('/table/transfer', { from_table_id: fromTableId, to_table_id: toTableId })
}

// 并台
export function mergeTable(tableIds, mainTableId) {
  return post('/table/merge', { table_ids: tableIds, main_table_id: mainTableId })
}

// 保存桌台
export function saveTable(data) {
  return post('/table/save', data)
}

// 删除桌台
export function deleteTable(id) {
  return post('/table/delete', { id })
}

// 区域列表
export function getAreas() {
  return get('/table/areas')
}

export default {
  getTableList,
  getTableOverview,
  openTable,
  closeTable,
  transferTable,
  mergeTable,
  saveTable,
  deleteTable,
  getAreas
}
