/**
 * 老板端（老板助手 H5）接口
 * 与收银端共用同一套 Yii2 后台，接口以 tblgoods/ 前缀暴露。
 */
import { post } from './request'

export const boss = {
  /**
   * 手机号 + 密码登录
   * @returns {Promise<{token, user:{employeeNo,name,role,phone}, shop:{shopCode,shopName,address,...}}>}
   */
  login(phone, password) {
    return post('tblgoods/boss-login', { phone, password }, { auth: false })
  },

  /** 首次登录/管理员重置后强制改密 */
  changePassword(oldPassword, newPassword) {
    return post('tblgoods/change-password', { oldPassword, newPassword })
  },

  /**
   * 发送登录验证码（6 位，5 分钟有效，60 秒内限发一次）
   * 未接短信网关时返回 devCode 便于联调
   */
  sendSmsCode(phone) {
    return post('tblgoods/sms-send', { phone }, { auth: false })
  },

  /** 手机号 + 验证码登录 */
  smsLogin(phone, code) {
    return post('tblgoods/sms-login', { phone, code }, { auth: false })
  },

  /**
   * 经营总览（首页）
   * @returns {Promise<{Shop:{ShopCode,ShopName}, Today:{Revenue,Orders,AvgPrice,Refunds,RevYesterday,Growth}, Week:[{Date,Label,Amount}], Payments:{scan,cash,card,member,group}}>}
   */
  dashboard() {
    return post('tblgoods/boss-dashboard', {})
  },

  /** 门店管理页数据（需登录） */
  shopInfo() {
    return post('tblgoods/boss-shop-info', {})
  },

  /**
   * 保存本店门店资料（名称 / 地址 / 电话 / 营业时间 / 业态）
   * 作用域 = 当前登录账号的 shop_code；收银端/点餐宝/H5 读同一行，自动同步。
   */
  shopSave(data) {
    return post('tblgoods/boss-shop-save', data)
  },

  /**
   * 门店列表（门店管理 → 门店管理，分页）
   * @param {number} page     页码，从 1 开始
   * @param {number} pageSize 每页条数，默认 10
   * @returns {Promise<{list, total, page, pageSize, pages, summary}>}
   */
  shopList(page = 1, pageSize = 10) {
    return post('tblgoods/boss-shop-list', { page, pageSize })
  },

  /**
   * 为指定门店生成 8 位设备绑定码（10 分钟有效、一次性）
   * @returns {Promise<{bindCode, shopCode, shopName, validMinutes, expiresAt}>}
   */
  shopBindCode(shopCode, validMinutes = 10) {
    return post('tblgoods/boss-bind-code', { shopCode, validMinutes })
  },

  /**
   * 操作日志查询（门店管理 → 顶部「日志查询」入口，需登录）
   * 范围：登录账号所在门店的员工操作记录 + 系统日志（仅「全部」视图）
   * @param {object} opts
   * @param {number}  opts.page      页码（仅用于展示）
   * @param {number}  opts.pageSize  每页条数，默认 10
   * @param {string}  opts.role      员工角色筛选，'' / '全部' 表示不筛选
   * @param {string}  opts.keyword   关键词（操作类型 / 目标 / 详情 / 操作人）
   * @param {number}  opts.beforeId  游标：下一页（取比该 id 旧的一批）
   * @param {number}  opts.afterId   游标：上一页（取比该 id 新的一批）
   * @returns {Promise<{list, total, page, pageSize, pages, roles, summary, shop}>}
   */
  opLogList({ page = 1, pageSize = 10, role = '', keyword = '', beforeId = 0, afterId = 0 } = {}) {
    return post('tblgoods/boss-oplog-list', { page, pageSize, role, keyword, beforeId, afterId })
  },

  /**
   * 操作日志远程打印：由服务端直连门店网络小票机出票（H5 无法直接连 9100 端口）
   * @param {object} opts
   *   opts.limit  打印条数（默认 5，服务端上限 50）
   *   opts.role   角色筛选（与列表同口径）
   *   opts.keyword 关键词
   *   opts.ids    指定日志 id 数组（传了则忽略上面筛选）
   *   opts.preview true=只回票面文本不打印（排查用）
   * @returns {Promise<{count, printer:{name,address}, filter}>}
   */
  opLogPrint({ limit = 5, role = '', keyword = '', operatorNo = '', ids = [], preview = false } = {}) {
    return post('tblgoods/boss-oplog-print', { limit, role, keyword, operatorNo, ids, preview })
  },

  /**
   * 老板账号列表（仅 scope=all 可用）
   * @returns {Promise<{list, total, roles, caller}>}
   */
  accountList() {
    return post('tblgoods/boss-account-list', {})
  },

  /**
   * 老板账号保存（新增 / 修改资料与密码，仅 scope=all 可用）
   * @param {object} acc { id, name, phone, password?, status, role? }
   */
  accountSave(acc) {
    return post('tblgoods/boss-account-save', acc)
  },

  /**
   * 老板账号启用/停用（仅 scope=all 可用）
   * @param {number} id
   * @param {string} status '启用' | '停用'
   */
  accountToggle(id, status) {
    return post('tblgoods/boss-account-toggle', { id, status })
  },

  /* ==================== 员工账号与角色权限 ==================== */

  /**
   * 员工账号列表（收银端角色账号，按登录人店铺）
   * @returns {Promise<{list, total, stats:{total,online,disabled}, roles, loginMethods:{password,card}}>}
   */
  staffList() {
    return post('tblgoods/boss-staff-list', {})
  },

  /**
   * 员工账号保存（新增 / 修改）
   * @param {object} acc { id?, name, phone, password?, role, status?, returnPassword?, clearReturnPassword? }
   *   returnPassword：收银退菜/撤单密码（4-8 位数字，同一密码），留空不修改；clearReturnPassword=true 清除
   */
  staffSave(acc) {
    return post('tblgoods/boss-staff-save', acc)
  },

  /**
   * 员工账号启用/停用
   * @param {number} id
   * @param {string} status '启用' | '停用'
   */
  staffToggle(id, status) {
    return post('tblgoods/boss-staff-toggle', { id, status })
  },

  /**
   * 老板专用：给员工分配全局全门店角色（不进入普通角色下拉）
   * 需要老板令牌 + 显式确认；店长调用返回 403。
   */
  staffAssignOwnerRole(id, role) {
    return post('tblgoods/boss-staff-assign-owner-role', {
      id, role, confirm: 'ASSIGN_ALL_SCOPE_ROLE'
    })
  },

  /**
   * 角色权限读取
   * @returns {Promise<{catalog:{[group]:{[key]:label}}, roles:[{name,checked,permissions}]}>}
   */
  rolePerm() {
    return post('tblgoods/boss-role-perm', {})
  },

  /**
   * 角色权限保存
   * @param {string} role 角色名
   * @param {object} permissions { key: 0|1 }
   */
  rolePermSave(role, permissions, roleId = 0) {
    return post('tblgoods/boss-role-perm-save', { role, permissions, roleId })
  },

  /**
   * 角色管理列表（B5-05）
   * @returns {Promise<{roles:[{id,name,isSystem,posVisible,dataScope,permissions,checked,staffCount,remark}], catalog}>}
   */
  roleList() {
    return post('tblgoods/boss-role-list', {})
  },

  /**
   * 角色保存：新增 / 重命名 / 复制 / 修改权限
   * @param {object} p
   *   p.action 'create' | 'update' | 'copy'
   *   p.id      update/copy 时的角色 id
   *   p.name    角色名
   *   p.permissions 权限矩阵（update/create）
   *   p.remark / p.dataScope
   */
  roleSave(p = {}) {
    return post('tblgoods/boss-role-save', p)
  },

  /** 删除自定义角色（内置角色/仍有员工使用时后端拒绝） */
  roleDelete(id) {
    return post('tblgoods/boss-role-delete', { id })
  },

  /**
   * 登录方式开关保存
   * @param {boolean} password 账号密码登录
   * @param {boolean} card 刷员工卡登录
   */
  loginMethodSave(password, card) {
    return post('tblgoods/boss-login-method-save', { password, card })
  },

  /* ==================== 扫码点餐设置与桌台二维码 ==================== */

  /**
   * 扫码点餐设置读取
   * @returns {Promise<{dineModes, payTiming, confirmOrder, requireDiners, selfAdd, mergeOrders, h5Url, shopName}>}
   */
  dineSetting() {
    return post('tblgoods/boss-dine-setting', {})
  },

  /**
   * 扫码点餐设置保存
   * @param {object} d { dineModes, payTiming, confirmOrder, requireDiners, selfAdd, mergeOrders, h5Url }
   */
  dineSettingSave(d) {
    return post('tblgoods/boss-dine-setting-save', d)
  },

  /**
   * 桌台二维码数据（启用桌台按区域分组）
   * @returns {Promise<{shopName, shopCode, h5Base, dineText, payText, tipText, areas:[{area,count,from,to,tables}], total}>}
   */
  tableQr() {
    return post('tblgoods/boss-table-qr', {})
  },

  /**
   * 桌台二维码打印（直发门店网络小票机）
   * @param {number[]} tableIds
   */
  tableQrPrint(tableIds) {
    return post('tblgoods/boss-table-qr-print', { tableIds })
  },

  /** 显式轮换单桌二维码，旧桌贴立即失效 */
  tableQrRotate(tableId) {
    return post('tblgoods/boss-table-qr-rotate', { tableId })
  },

  // ==================== 营销活动 ====================
  // 活动列表 {stats:{ongoing,ended,upcoming}, list:[...]}
  promoList() {
    return post('tblgoods/boss-promo-list', {})
  },
  // 新建/编辑 {id, ptype, name, threshold, offAmount, discountRate, amount, minConsume,
  //            perLimit, validDays, dateStart, dateEnd, timeStart, timeEnd, weekDays,
  //            scopeType, scopeValues, memberOnly, noStack, enabled}
  promoSave(data) {
    return post('tblgoods/boss-promo-save', data)
  },
  // 启用/停用 {id, enabled}
  promoToggle(id, enabled) {
    return post('tblgoods/boss-promo-toggle', { id, enabled })
  },
  // 删除 {id}
  promoDelete(id) {
    return post('tblgoods/boss-promo-delete', { id })
  },

  /**
   * 桌台列表（桌台点餐页，需登录）
   * @returns {Promise<{areas, list, summary:{idle,dining,reserved,cleaning}}>}
   */
  tableList() {
    return post('tblgoods/boss-table-list', {})
  },

  /** 添加/编辑桌台 {id?, tableNo, area, people} */
  tableSave(acc) {
    return post('tblgoods/boss-table-save', acc)
  },

  /** 开台 {tableId, people?, mode?, depositDest?} mode=reservation|walkin；散客占用有订金预约时必须传 depositDest */
  tableOpen(tableId, people = 0, mode = '', depositDest = '') {
    const data = { tableId, people, mode }
    if (depositDest) data.depositDest = depositDest
    return post('tblgoods/boss-table-open', data)
  },

  /** 清台 / 取消预订 {tableId, cancelReason?, depositDest?} */
  tableClean(tableId, extra = {}) {
    return post('tblgoods/boss-table-clean', Object.assign({ tableId }, extra))
  },

  /** 区域列表（持久化区域 + 历史区域） */
  tableAreaList() {
    return post('tblgoods/boss-table-area-list', {})
  },

  /** 区域新增/重命名/排序 {action:'create'|'rename'|'sort', name?, id?, ids?} */
  tableAreaSave(data) {
    return post('tblgoods/boss-table-area-save', data)
  },

  /** 新增预订 {tableId, customerName, reservedTime, deposit, depositPaid} */
  tableReserve(acc) {
    return post('tblgoods/boss-table-reserve', acc)
  },

  /** 换台 {fromId, toId} */
  tableMove(fromId, toId) {
    return post('tblgoods/boss-table-move', { fromId, toId })
  },

  /** 并台 {fromId, toId} */
  tableMerge(fromId, toId) {
    return post('tblgoods/boss-table-merge', { fromId, toId })
  },

  /**
   * 交班记录列表（分页）
   * @param {object} opts
   *   page / pageSize   分页
   *   status            '' | '全部' | '已交班' | '进行中'
   *   keyword           收银员 / 班次号
   *   onlyDiff          true=只看差额异常（长款/短款）
   * @returns {Promise<{list, total, page, pageSize, pages, summary:{total,todayCount,diffCount,amount}, scope, shopName}>}
   */
  shiftList({ page = 1, pageSize = 10, status = '', keyword = '', onlyDiff = false } = {}) {
    return post('tblgoods/boss-shift-list', { page, pageSize, status, keyword, onlyDiff })
  },

  /**
   * 交班记录详情（含收款汇总、订单明细与菜品快照、现金支出流水）
   * @param {number} id 班次记录 id
   */
  shiftDetail(id) {
    return post('tblgoods/boss-shift-detail', { id })
  },

  /**
   * 交班单远程打印（由服务端直连门店网络小票机出票）
   * @param {object} opts
   *   opts.id        班次记录 id（必填）
   *   opts.preview   true=只回票面文本不打印（排查用）
   *   opts.printerId 指定打印机 id（可选）
   * @returns {Promise<{id, printed?, preview?, printer:{name,address}, text?}>}
   */
  shiftPrint({ id, preview = false, printerId = 0 } = {}) {
    return post('tblgoods/boss-shift-print', { id, preview, printerId })
  },

  // ==================== 经营总览二级页（10-05） ====================

  /**
   * 营业额明细
   * @param {object} p { range:'today'|'week'|'month'|'custom', dateFrom?, dateTo? }
   * @returns {Promise<{Range,Label,Revenue,Received,Growth,Orders,AvgPrice,AvgDishes,Payments,DistLabel,Dist}>}
   */
  salesDetail(p = {}) {
    return post('tblgoods/boss-sales-detail', p)
  },

  /**
   * 订单列表
   * @param {object} p { tab:'all'|'dine'|'scan'|'takeout', page, pageSize }
   * @returns {Promise<{list,total,page,pageSize,pages,counts,sum,summaryText}>}
   */
  orderList(p = {}) {
    return post('tblgoods/boss-order-list', p)
  },

  /** 订单详情 { id } → 菜品明细/优惠/支付信息 */
  orderDetail(id) {
    return post('tblgoods/boss-order-detail', { id })
  },

  /** 对账报表 { date } → 营业额/实收/退款/让利 + 渠道/交班/菜品 */
  recon(date) {
    return post('tblgoods/boss-recon', { date })
  },

  /**
   * 会员列表
   * @param {object} p { keyword, tab:'all'|'stored'|'new'|'sleep', page, pageSize }
   */
  memberList(p = {}) {
    return post('tblgoods/boss-member-list', p)
  },

  /** 会员详情 { id } → 资料/统计/流水/可选等级 */
  memberDetail(id) {
    return post('tblgoods/boss-member-detail', { id })
  },

  /** 会员编辑 { id, action:'profile', name,phone,gender,birthday } 或 { id, action:'level', level } */
  memberSave(p = {}) {
    return post('tblgoods/boss-member-save', p)
  },

  /** 会员充值报价 { memberId, amount, promoId? } → 可用活动/门槛/本金/赠送/到账 */
  memberRechargeQuote(p = {}) {
    return post('tblgoods/boss-member-recharge-quote', p)
  },

  /** 会员储值充值 { memberId, amount, promoId?, payMethod, clientActionId } */
  memberRecharge(p = {}) {
    return post('tblgoods/boss-member-recharge', p)
  },

  /* ---------- 菜品 / 分类 / 规格 / 套餐 ---------- */

  /** 菜品列表（分类 tab / 搜索含拼音首字母 / 统计） */
  goodsList(p = {}) {
    return post('tblgoods/boss-goods-list', p)
  },

  /** 菜品保存（save/toggle/delete/batch） */
  goodsSave(p = {}) {
    return post('tblgoods/boss-goods-save', p)
  },

  /** 菜品图片上传（base64 dataURL） */
  goodsUpload(image) {
    return post('tblgoods/boss-goods-upload', { image })
  },

  /** 分类列表（含菜品计数 / 回收站计数） */
  categoryList() {
    return post('tblgoods/boss-category-list', {})
  },

  /** 分类保存（save/order/toggle/trash-list/restore/purge） */
  categorySave(p = {}) {
    return post('tblgoods/boss-category-save', p)
  },

  /** 分类显隐切换 */
  categoryToggle(id, on) {
    return post('tblgoods/boss-category-toggle', { id, on: !!on })
  },

  /** 规格组列表 */
  specList() {
    return post('tblgoods/boss-spec-list', {})
  },

  /** 规格组保存（save/delete） */
  specSave(p = {}) {
    return post('tblgoods/boss-spec-save', p)
  },

  /* ==================== 结账方式与加料设置 ==================== */

  /**
   * 结账方式列表（启用开关 / 排序 / 自定义显示名）
   * @returns {Promise<{list:[{id,name,displayName,type,desc,enabled,countInCash}]}>}
   */
  payList() {
    return post('tblgoods/boss-pay-list', {})
  },

  /**
   * 结账方式保存（整包提交：启用 + 顺序 + 显示名）
   * @param {Array<{id,enabled,sort,displayName}>} items
   */
  paySave(items) {
    return post('tblgoods/boss-pay-save', { items })
  },

  /**
   * 加料组列表（含关联菜品数）
   * @returns {Promise<{list:[{id,name,required,multi,relate,items:[{id,name,price}]}]}>}
   */
  addonList() {
    return post('tblgoods/boss-addon-list', {})
  },

  /** 加料组保存（save/delete） */
  addonSave(p = {}) {
    return post('tblgoods/boss-addon-save', p)
  },

  /* ==================== 菜品 SKU 组合 ==================== */

  /**
   * 菜品 SKU 列表（定价模式 + 参与 SKU 的规格组 + 组合清单）
   * @param {number} productId
   * @returns {Promise<{productId, productName, priceMode, basePrice, specGroups,
   *                    comboSize, comboLimit,
   *                    skus:[{id,comboKey,specItemIds,name,specNames,skuCode,barcode,
   *                           price,memberPrice,stockQty,useStock,status}]}>}
   */
  skuList(productId) {
    return post('tblgoods/boss-sku-list', { productId })
  },

  /**
   * 按「参与 SKU 的单选规格组」生成组合矩阵（已存在的组合不会被覆盖）
   * @param {number} productId
   * @returns {Promise<{generated:number,total:number}>}
   */
  skuGenerate(productId) {
    return post('tblgoods/boss-sku-generate', { productId })
  },

  /**
   * SKU 批量维护
   * @param {object} p
   *   p.productId          菜品 id
   *   p.priceMode          'unit' | 'sku'（可选，切换定价模式）
   *   p.action             'save'（默认，按 skus 逐行更新）| 'delete' | 'status' | 'stock-zero'
   *   p.ids                批量操作时选中的组合 id
   *   p.on                 action='status' 时的目标状态
   *   p.skus               [{id, price?, memberPrice?, stockQty?, useStock?, barcode?,
   *                          skuCode?, status?, sort?}]
   */
  skuSave(p = {}) {
    return post('tblgoods/boss-sku-save', p)
  },

  /** 当前门店/离线安装的授权摘要 */
  licenseSummary() {
    return post('tblgoods/license-summary', {})
  },

  /** 安装 ID、权益、点位和设备诊断 */
  licenseDiagnostics() {
    return post('tblgoods/license-diagnostics', {})
  },

  /** 离线安装的手工加密备份（固定脚本，不接受路径参数） */
  backupNow() {
    return post('tblgoods/backup-now', {}, { timeout: 60000 })
  },

  /** 最近一次备份报告 */
  backupStatus() {
    return post('tblgoods/backup-status', {}, { timeout: 15000, silent: true })
  },

  /** 离线许可证导入 */
  licenseImport(license, hardwareFingerprintComponents = {}) {
    return post('tblgoods/license-import', { license, hardwareFingerprintComponents })
  },

  /** 在线向厂商 License Service 续约并刷新本地签名租约 */
  licenseRental(deviceId = '') {
    return post('tblgoods/license-rental', { deviceId })
  },

  /** 业务数据翻译语言列表 */
  i18nLocales() {
    return post('tblgoods/boss-i18n-locales', {})
  },

  /** 读取菜品/规格/加料/套餐/档口的源文案与当前翻译 */
  i18nMatrix(entityType, locale, entityIds = []) {
    return post('tblgoods/boss-i18n-matrix', { entityType, locale, entityIds })
  },

  /** 批量保存业务翻译 */
  i18nSave(items) {
    return post('tblgoods/boss-i18n-save', { items })
  },

  /** 生成离线安装申请信息 */
  licenseRequestCode(hardwareFingerprintComponents = {}) {
    return post('tblgoods/license-request-code', { hardwareFingerprintComponents })
  },

  /** 释放一个平板/KDS 点位 */
  licenseDeviceRelease(assignmentId, operatorNo = '') {
    return post('tblgoods/license-device-release', { assignmentId, operatorNo })
  },

  /** 套餐列表 */
  comboList() {
    return post('tblgoods/boss-combo-list', {})
  },

  /** 套餐详情（组 + 项 + 菜品池） */
  comboDetail(id) {
    return post('tblgoods/boss-combo-detail', { id })
  },

  /** 套餐保存（save/toggle） */
  comboSave(p = {}) {
    return post('tblgoods/boss-combo-save', p)
  },

  /** 退出登录（作废令牌） */
  logout() {
    return post('tblgoods/boss-logout', {})
  }
}

export default boss
