/**
 * 员工账号与权限页逻辑
 * 数据来源：Yii2 后端（tbl_cashiers / tbl_roles / tbl_perms / tbl_op_logs）
 * 兼容浏览器调试：非 WebView 环境使用内置模拟数据与 localStorage 日志
 * 公共能力（App.post / App.toast / App.relTime 等）见 common.js
 */

// 页面自身状态（公共对象由 common.js 提供，此处只做扩展）
Object.assign(App, {
    currentFilter: '全部',
    currentStaffId: null,
    currentRoleTab: null,   // 当前编辑套用的角色
    staffList: [],
    permList: [],           // [{key,name,groupLabel,description,sensitive}]
    roleList: [],           // [{id,name,isSystem,permissions,dataScope,remark,staffCount}]
    roleDefaults: {},       // 角色名 -> {permKey: 0|1}
    permState: {},          // staffId -> { permKey: 0|1 }
    rolesReady: false,
    creating: false,
    oplog: { page: 1, pageSize: 20, total: 0, keyword: '' },
    roleEdit: { id: 0, isSystem: 0, perms: {}, scope: 'shop' },
});

// ===== 浏览器调试用兜底定义（与数据库初始化内容一致）=====
const DEFAULT_PERMS = [
    { key: 'open_order',      name: '开台 / 点单 / 结账', groupLabel: '收银与点单', description: '收银与点餐的日常操作', sensitive: 0 },
    { key: 'refund',          name: '退菜 / 整单取消',   groupLabel: '收银与点单', description: '敏感权限 · 每次需店长授权', sensitive: 1 },
    { key: 'discount',        name: '整单折扣（≤20%）',  groupLabel: '收银与点单', description: '敏感权限 · 超额需店长授权', sensitive: 1 },
    { key: 'gift',            name: '赠菜',              groupLabel: '收银与点单', description: '敏感权限', sensitive: 1 },
    { key: 'member_recharge', name: '会员开卡 / 充值',   groupLabel: '会员与营销', description: '含储值金额录入', sensitive: 0 },
    { key: 'member_balance',  name: '手动调整会员余额',  groupLabel: '会员与营销', description: '敏感权限', sensitive: 1 },
    { key: 'coupon_verify',   name: '核销优惠券',        groupLabel: '会员与营销', description: '扫码或输码核销', sensitive: 0 },
    { key: 'price_change',    name: '修改价格 / 数量',   groupLabel: '商品与库存', description: '仅限当日本单', sensitive: 0 },
    { key: 'soldout',         name: '商品沽清',          groupLabel: '商品与库存', description: '售罄 / 补回', sensitive: 0 },
    { key: 'view_cost',       name: '查看成本价',        groupLabel: '商品与库存', description: '敏感权限', sensitive: 1 },
    { key: 'view_report',     name: '查看营业报表',      groupLabel: '报表与交班', description: '当日 / 历史营业数据', sensitive: 0 },
    { key: 'do_shift',        name: '执行交班 / 日结',   groupLabel: '报表与交班', description: '含现金清点确认', sensitive: 0 },
];

const DEFAULT_ROLE_DEFAULTS = {
    '老板':   { open_order:1, refund:1, discount:1, gift:1, member_recharge:1, member_balance:1, coupon_verify:1, price_change:1, soldout:1, view_cost:1, view_report:1, do_shift:1 },
    '店长':   { open_order:1, refund:1, discount:1, gift:1, member_recharge:1, member_balance:1, coupon_verify:1, price_change:1, soldout:1, view_cost:1, view_report:1, do_shift:1 },
    '收银员': { open_order:1, refund:1, discount:1, gift:0, member_recharge:1, member_balance:0, coupon_verify:1, price_change:1, soldout:1, view_cost:0, view_report:0, do_shift:1 },
    '服务员': { open_order:1, refund:0, discount:0, gift:0, member_recharge:0, member_balance:0, coupon_verify:1, price_change:0, soldout:1, view_cost:0, view_report:0, do_shift:0 },
    '后厨':   { open_order:0, refund:0, discount:0, gift:0, member_recharge:0, member_balance:0, coupon_verify:0, price_change:0, soldout:1, view_cost:0, view_report:0, do_shift:0 },
};

// 数据范围（对应 tbl_roles.data_scope）：shop=仅本店 / all=全部门店（老板）
const DEFAULT_ROLE_SCOPES = { '老板': 'all', '店长': 'shop', '收银员': 'shop', '服务员': 'shop', '后厨': 'shop' };

// 数据范围的展示文案
const SCOPE_TEXT = {
    shop: { label: '仅本店',   hint: '只能查看与管理自己所在门店的数据（店长、收银员等）' },
    all:  { label: '全部门店', hint: '可跨门店查看与管理：所有门店数据、全部操作日志（老板）' },
};

// 员工模拟数据（仅浏览器调试用）
const MOCK_STAFF = [
    { id: 1, name: '李梦琪', phone: '15900003308', no: 'GX1008', role: '收银员', lastLogin: '今天 09:41', status: '启用' },
    { id: 2, name: '张磊',   phone: '18600009043', no: 'GX1012', role: '服务员', lastLogin: '昨天 21:30', status: '启用' },
    { id: 3, name: '刘芳',   phone: '13700008812', no: 'GX1006', role: '收银员', lastLogin: '—',          status: '停用' },
    { id: 4, name: '孙倩',   phone: '13500007734', no: 'GX1010', role: '收银员', lastLogin: '3天前',      status: '启用', parttime: true },
];

const AVATAR_COLORS = ['#1677ff', '#ff7a00', '#5b6b7f', '#0fa968', '#7b4dff', '#e0489a'];

// ===== 页面辅助（通用部分已移至 common.js）=====
function roleNames() {
    return App.roleList.map(r => r.name);
}
function T(key, params, fallback) { return App.t(key, params, fallback); }
const ROLE_KEYS = {
    '老板': 'roleOwner', '店长': 'roleManager', '收银员': 'roleCashier',
    '服务员': 'roleWaiter', '后厨': 'roleKitchen', '兼职收银': 'parttimeCashier'
};
const PERM_KEYS = {
    open_order: { name: 'permOpen', desc: 'permOpenDesc' },
    refund: { name: 'permRefund', desc: 'permRefundDesc' },
    discount: { name: 'permDiscount', desc: 'permDiscountDesc' },
    gift: { name: 'permGift', desc: 'permSensitive' },
    member_recharge: { name: 'permRecharge', desc: 'permRechargeDesc' },
    member_balance: { name: 'permBalance', desc: 'permBalanceDesc' },
    coupon_verify: { name: 'permCoupon', desc: 'permCouponDesc' },
    price_change: { name: 'permPrice', desc: 'permPriceDesc' },
    soldout: { name: 'permSoldout', desc: 'permSoldoutDesc' },
    view_cost: { name: 'permCost', desc: 'permSensitive' },
    view_report: { name: 'permReport', desc: 'permReportDesc' },
    do_shift: { name: 'permShift', desc: 'permShiftDesc' }
};
const GROUP_KEYS = {
    '收银与点单': 'groupOrder', '会员与营销': 'groupMember',
    '商品与库存': 'groupProduct', '报表与交班': 'groupReport'
};
function roleLabel(role) {
    return ROLE_KEYS[role] ? T('cashier.staff.' + ROLE_KEYS[role], null, role) : role;
}
function scopeLabel(scope) {
    return scope === 'all' ? T('cashier.staff.scopeAll', null, '全部门店')
        : T('cashier.staff.scopeShop', null, '仅本店');
}
function permLabel(p) {
    const keys = PERM_KEYS[p.key];
    return keys ? T('cashier.staff.' + keys.name, null, p.name) : p.name;
}
function permDesc(p) {
    const keys = PERM_KEYS[p.key];
    return keys ? T('cashier.staff.' + keys.desc, null, p.description) : p.description;
}
function groupLabel(label) {
    return GROUP_KEYS[label] ? T('cashier.staff.' + GROUP_KEYS[label], null, label) : label;
}

// ===== 初始化 =====
document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('nsName').addEventListener('input', () => clearFieldError('nsName', 'errName'));
    document.getElementById('nsPhone').addEventListener('input', () => clearFieldError('nsPhone', 'errPhone'));

    addOpLog('打开页面', '员工管理', '进入员工账号与权限页');

    if (App.isWebView) {
        renderTableLoading();
        App.post({ action: 'roleList' });    // 角色与权限清单
        App.post({ action: 'staffList' });   // 员工列表
    } else {
        useBuiltInDefaults();
        App.staffList = MOCK_STAFF.map(s => ({ ...s }));
        App.staffList.forEach(initPermStateFor);
        App.currentStaffId = App.staffList[0].id;
        App.currentRoleTab = App.staffList[0].role;
        renderAll();
    }
});

// 兜底：使用内置角色与权限定义
function useBuiltInDefaults() {
    App.permList = DEFAULT_PERMS.map(p => ({ ...p }));
    App.roleList = Object.keys(DEFAULT_ROLE_DEFAULTS).map((n, i) => ({
        id: i + 1, name: n, isSystem: 1,
        permissions: JSON.stringify(DEFAULT_ROLE_DEFAULTS[n]),
        dataScope: DEFAULT_ROLE_SCOPES[n] || 'shop',
        remark: n === '老板' ? '全部门店最高权限' : '', staffCount: 0
    }));
    App.roleDefaults = JSON.parse(JSON.stringify(DEFAULT_ROLE_DEFAULTS));
    App.rolesReady = true;
}

// 后端数据 → 页面模型
function buildRoleData(data) {
    App.permList = (data.perms || []).map(p => ({
        key: p.permKey, name: p.name, groupLabel: p.groupLabel,
        description: p.description || '', sensitive: p.isSensitive ? 1 : 0
    }));
    App.roleList = (data.roles || []).map(r => {
        let perms = {};
        try { perms = r.permissions ? JSON.parse(r.permissions) : {}; } catch (e) { perms = {}; }
        return {
            id: r.id, name: r.name, isSystem: r.isSystem,
            permissions: r.permissions, remark: r.remark || '',
            // shop=仅本店 / all=全部门店（老板）
            dataScope: r.dataScope === 'all' ? 'all' : 'shop',
            staffCount: r.staffCount || 0, parsed: perms
        };
    });
    App.roleDefaults = {};
    App.roleList.forEach(r => { App.roleDefaults[r.name] = { ...r.parsed }; });
    App.rolesReady = true;
}

// 角色默认权限变化后，仅刷新“未单独保存过权限”的员工
function refreshRoleDefaultsForStaff() {
    App.staffList.forEach(s => {
        if (!s.permissions) initPermStateFor(s);
    });
}

// 权限清单按分组聚合（保持库中顺序）
function permGroupsFor() {
    const groups = [];
    App.permList.forEach(p => {
        let g = groups.find(x => x.label === p.groupLabel);
        if (!g) { g = { label: p.groupLabel, items: [] }; groups.push(g); }
        g.items.push(p);
    });
    return groups;
}

function renderAll() {
    renderFilterTabs();
    renderTable();
    renderRoleTabs();
    renderPermissions();
    updateHeaderCounts();
}

function renderTableLoading() {
    document.getElementById('staffTable').innerHTML =
        '<div style="padding:40px;text-align:center;color:#bbb;">正在加载员工数据…</div>';
}

// 初始化单个员工的权限：优先用库中已保存的权限，否则套用角色默认
function initPermStateFor(s) {
    let saved = null;
    try { saved = s.permissions ? JSON.parse(s.permissions) : null; } catch (e) { saved = null; }
    const base = { ...(App.roleDefaults[s.role] || {}) };
    App.permList.forEach(p => { if (!(p.key in base)) base[p.key] = 0; });

    if (saved && typeof saved === 'object') {
        Object.keys(saved).forEach(k => { if (k in base) base[k] = saved[k] ? 1 : 0; });
    } else if (s.role === '收银员' && s.parttime) {
        base.do_shift = 0;   // 兼职收银不参与交班
    }
    App.permState[s.id] = base;
}

// 默认选中第一个启用中的收银员，否则第一个启用账号
function pickDefaultSelection() {
    const pick = App.staffList.find(s => s.status === '启用' && s.role === '收银员')
              || App.staffList.find(s => s.status === '启用')
              || App.staffList[0];
    if (pick) {
        App.currentStaffId = pick.id;
        App.currentRoleTab = pick.role;
    }
}

// ===== 数据库时间格式化见 common.js 的 App.relTime =====

// 后端员工列表 → 页面数据
function applyStaffRows(rows) {
    App.staffList = rows.map(r => ({
        id: r.id,
        name: r.name,
        phone: r.phone || '—',
        no: r.employeeNo,
        role: r.role,
        parttime: !!r.parttime,
        lastLogin: App.relTime(r.lastLogin),
        status: r.status === '启用' ? '启用' : '停用',
        permissions: r.permissions || '',
    }));
    App.staffList.forEach(initPermStateFor);
}

// ===== 顶部统计 =====
function updateHeaderCounts() {
    const total = App.staffList.length;
    const active = App.staffList.filter(s => s.status === '启用').length;
    document.getElementById('totalCount').textContent = total;
    document.getElementById('activeCount').textContent = active;
    document.getElementById('pageSub').innerHTML = T('cashier.staff.summary', {
        total: '<b id="totalCount">' + total + '</b>',
        active: '<b id="activeCount">' + active + '</b>'
    }, '共 ' + total + ' 个账号 · ' + active + ' 个启用中');
}

// ===== 角色筛选 Tabs =====
function renderFilterTabs() {
    const roles = ['全部', ...roleNames(), '兼职收银'];
    const el = document.getElementById('filterTabs');
    el.innerHTML = roles.map(r => {
        let cnt;
        if (r === '全部') cnt = App.staffList.length;
        else if (r === '兼职收银') cnt = App.staffList.filter(s => s.parttime).length;
        else cnt = App.staffList.filter(s => s.role === r).length;
        const active = App.currentFilter === r ? ' active' : '';
        const label = r === '全部' ? T('cashier.staff.all', null, '全部')
            : r === '兼职收银' ? T('cashier.staff.parttimeCashier', null, '兼职收银')
                : roleLabel(r);
        return `<button class="filter-tab${active}" onclick="setFilter('${r}')">${label} <span class="cnt">${cnt}</span></button>`;
    }).join('');
}

function setFilter(role) {
    App.currentFilter = role;
    renderFilterTabs();
    renderTable();
}

// ===== 员工表格 =====
function renderTable() {
    const list = App.staffList.filter(s => {
        if (App.currentFilter === '全部') return true;
        if (App.currentFilter === '兼职收银') return s.parttime;
        return s.role === App.currentFilter;
    });

    const el = document.getElementById('staffTable');
    if (!list.length) {
        el.innerHTML = '<div style="padding:40px;text-align:center;color:#bbb;">' +
            T('cashier.staff.emptyStaff', null, '该角色下暂无员工') + '</div>';
        return;
    }

    el.innerHTML = list.map(s => {
        const disabled = s.status !== '启用';
        const color = AVATAR_COLORS[s.id % AVATAR_COLORS.length];
        const roleClass = { '店长': 'r-blue', '收银员': 'r-orange', '服务员': 'r-blue', '后厨': 'r-orange' }[s.role] || 'r-blue';
        const roleText = s.parttime ? T('cashier.staff.parttimeCashier', null, '兼职收银') : roleLabel(s.role);
        const selected = s.id === App.currentStaffId ? ' selected' : '';
        const ops = disabled
            ? `<button class="link-btn" onclick="event.stopPropagation();toggleStaffStatus(${s.id}, '启用')">${T('cashier.staff.enable', null, '启用')}</button>
               <button class="link-btn gray" onclick="event.stopPropagation();viewStaff(${s.id})">${T('cashier.staff.view', null, '查看')}</button>`
            : `<button class="link-btn" onclick="event.stopPropagation();selectStaff(${s.id})">${T('cashier.staff.permissions', null, '权限')}</button>
               <button class="link-btn" onclick="event.stopPropagation();resetPwd(${s.id})">${T('cashier.staff.resetPassword', null, '重置密码')}</button>
               <button class="link-btn danger" onclick="event.stopPropagation();toggleStaffStatus(${s.id}, '停用')">${T('cashier.staff.disable', null, '停用')}</button>`;
        return `
        <div class="staff-row${selected}" onclick="selectStaff(${s.id})">
            <div class="emp-cell">
                <div class="avatar${disabled ? ' disabled' : ''}" style="background:${color}">${s.name.charAt(0)}</div>
                <div>
                    <div class="emp-name${disabled ? ' disabled-name' : ''}">${s.name}</div>
                    <div class="emp-phone">${s.phone}</div>
                </div>
            </div>
            <span class="col-no">${s.no}</span>
            <span><span class="role-tag ${roleClass}">${roleText}</span></span>
            <span class="last-login">${s.lastLogin}</span>
            <span><span class="status-tag ${disabled ? 'status-off' : 'status-on'}">${disabled
                ? T('cashier.staff.disabled', null, '已停用')
                : T('cashier.staff.enabled', null, '启用')}</span></span>
            <span class="row-ops">${ops}</span>
        </div>`;
    }).join('');
}

// ===== 选中员工 → 右侧联动 =====
function selectStaff(id) {
    const staff = App.staffList.find(s => s.id === id);
    if (!staff) return;
    App.currentStaffId = id;
    App.currentRoleTab = staff.role;
    renderTable();
    renderRoleTabs();
    renderPermissions();
}

// ===== 角色套用 Tabs =====
function renderRoleTabs() {
    const staff = App.staffList.find(s => s.id === App.currentStaffId);
    // 高亮优先用用户点选的角色（currentRoleTab），未点选过才显示员工自身角色
    const current = App.currentRoleTab || (staff ? staff.role : null);
    document.getElementById('permName').textContent = staff ? staff.name : '--';
    const el = document.getElementById('roleTabs');
    if (!el) return;
    el.innerHTML = roleNames().map(r =>
        `<button class="role-tab${r === current ? ' active' : ''}" onclick="applyRole('${r}')">${roleLabel(r)}</button>`
    ).join('');
}

// 按角色一键套用
function applyRole(role) {
    const staff = App.staffList.find(s => s.id === App.currentStaffId);
    if (!staff) { showToast(T('cashier.staff.selectStaff', null, '请先在左侧选择员工'), 'error'); return; }
    App.currentRoleTab = role;
    App.permState[staff.id] = { ...(App.roleDefaults[role] || {}) };
    renderRoleTabs();
    renderPermissions();
    addOpLog('套用角色', staff.name, `一键套用「${role}」默认权限`);
    showToast(T('cashier.staff.appliedRole', { name: staff.name, role: roleLabel(role) },
        '已为 ' + staff.name + ' 套用「' + roleLabel(role) + '」默认权限，可继续微调'));
}

// ===== 权限列表 =====
function renderPermissions() {
    const state = App.permState[App.currentStaffId] || {};
    const el = document.getElementById('permGroups');
    el.innerHTML = permGroupsFor().map(g => `
        <div class="perm-group-label">${groupLabel(g.label)}</div>
        ${g.items.map(p => `
            <div class="perm-item">
                <div class="perm-info">
                    <div class="perm-name">${permLabel(p)}${p.sensitive ? '<span class="sensitive-mark">' + T('cashier.staff.sensitive', null, '敏感权限') + '</span>' : ''}</div>
                    <div class="perm-desc${p.sensitive ? ' sensitive' : ''}">${permDesc(p)}</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" ${state[p.key] ? 'checked' : ''} onchange="togglePerm('${p.key}', this.checked)">
                    <span class="track"></span>
                </label>
            </div>
        `).join('')}
    `).join('');
    updateOnCount();
}

function permNameOf(key) {
    const p = App.permList.find(x => x.key === key);
    return p ? permLabel(p) : key;
}

function permIsSensitive(key) {
    const p = App.permList.find(x => x.key === key);
    return p && !!p.sensitive;
}

function togglePerm(key, checked) {
    if (!App.currentStaffId) return;
    App.permState[App.currentStaffId][key] = checked ? 1 : 0;
    const staff = App.staffList.find(s => s.id === App.currentStaffId);
    addOpLog('修改权限', staff ? staff.name : '--',
        `${permNameOf(key)} → ${checked ? T('cashier.staff.permissionOn', null, '开启') : T('cashier.staff.permissionOff', null, '关闭')}`,
        permIsSensitive(key) ? 'warn' : '');
    updateOnCount();
}

function updateOnCount() {
    const state = App.permState[App.currentStaffId] || {};
    const total = App.permList.length;
    const on = Object.values(state).filter(Boolean).length;
    document.getElementById('onCount').textContent = on;
    document.getElementById('totalCount2').textContent = total;
    const label = document.querySelector('.perm-count [data-i18n="cashier.staff.enabledCount"]');
    if (label) label.textContent = T('cashier.staff.enabledCount', { count: on, total: total }, '已开启 ' + on + ' / ' + total + ' 项');
}

function resetToRoleDefault() {
    const staff = App.staffList.find(s => s.id === App.currentStaffId);
    if (!staff) { showToast(T('cashier.staff.selectStaff', null, '请先在左侧选择员工'), 'error'); return; }
    App.permState[staff.id] = { ...(App.roleDefaults[staff.role] || {}) };
    if (staff.parttime) App.permState[staff.id].do_shift = 0;
    renderPermissions();
    addOpLog('恢复默认', staff.name, `按「${staff.role}」恢复默认权限`);
    showToast(T('cashier.staff.restoredRole', { role: roleLabel(staff.role) },
        '已恢复「' + roleLabel(staff.role) + '」默认权限'));
}

function savePermissions() {
    const staff = App.staffList.find(s => s.id === App.currentStaffId);
    if (!staff) { showToast(T('cashier.staff.selectStaff', null, '请先在左侧选择员工'), 'error'); return; }
    const perms = App.permState[staff.id];
    const onCount = Object.values(perms).filter(Boolean).length;
    addOpLog('保存权限', staff.name, `保存权限配置（开启 ${onCount} 项）`);
    if (App.isWebView) {
        App.post({
            action: 'saveStaffPermissions',
            data: {
                employeeNo: staff.no, name: staff.name, role: staff.role,
                permissions: perms, operatorNo: App.operatorNo(), device: App.deviceName()
            }
        });
    } else {
        showToast(T('cashier.staff.savedPermissions', { name: staff.name },
            '已保存 ' + staff.name + ' 的权限'), 'success');
    }
}

// ===== 操作日志（数据库分页）=====
const OPLOG_KEY = 'staffOpLogs';     // 仅浏览器调试模式使用
const OPLOG_PAGE_SIZE = 20;

// op: 操作名；target: 对象；detail: 详情；level: ''|warn|danger
// WebView 环境：写后端库（服务端按工号反查姓名，前端伪造不了）
// 浏览器调试：写 localStorage，仅本机可见
function addOpLog(op, target, detail, level = '') {
    if (App.isWebView) {
        App.post({
            action: 'logOp',
            data: {
                operatorNo: App.operatorNo(), action: op, target, detail, level, device: App.deviceName()
            }
        });
    } else {
        const logs = loadLocalLogs();
        logs.unshift({ time: App.now(), operator: App.operatorName(), op, target, detail, level });
        if (logs.length > 2000) logs.length = 2000;
        try { localStorage.setItem(OPLOG_KEY, JSON.stringify(logs)); } catch (e) { }
    }
}

function loadLocalLogs() {
    try { return JSON.parse(localStorage.getItem(OPLOG_KEY) || '[]'); }
    catch (e) { return []; }
}

function opLog() {
    document.getElementById('oplogModal').style.display = 'flex';
    if (App.isWebView) {
        loadOpLog(1);
    } else {
        renderLocalOpLog();
    }
}

function closeOpLog() {
    document.getElementById('oplogModal').style.display = 'none';
}

// 请求指定页（WebView：后端分页）
function loadOpLog(page) {
    App.oplog.page = page || 1;
    document.getElementById('oplogList').innerHTML = '<div class="oplog-empty">' +
        T('cashier.staff.loading', null, '加载中…') + '</div>';
    App.post({
        action: 'oplogList',
        data: {
            page: App.oplog.page, pageSize: OPLOG_PAGE_SIZE,
            operatorNo: App.operatorNo(), keyword: App.oplog.keyword
        }
    });
}

function searchOpLog() {
    App.oplog.keyword = document.getElementById('oplogKeyword').value.trim();
    if (App.isWebView) loadOpLog(1); else { App.oplog.page = 1; renderLocalOpLog(); }
}

function renderOpLogRows(rows) {
    const el = document.getElementById('oplogList');
    el.innerHTML = rows.length ? rows.map(l => `
        <div class="oplog-row">
            <span class="t">${l.time}</span>
            <span>${l.operator}</span>
            <span class="op ${l.level || ''}">${l.op}</span>
            <span>${l.target}</span>
            <span class="detail" title="${l.detail || ''}">${l.detail || ''}</span>
            <span class="dev">${l.device || ''}</span>
        </div>
    `).join('') : '<div class="oplog-empty">' + T('cashier.staff.noLogs', null, '暂无操作记录') + '</div>';
}

function renderOpLogPager(total, page, pageSize) {
    const totalPages = Math.max(1, Math.ceil(total / pageSize));
    document.getElementById('oplogTotal').textContent = T('cashier.staff.oplogTotal', {
        total: total,
        size: pageSize
    }, '共 ' + total + ' 条 · 每页 ' + pageSize + ' 条');
    document.getElementById('oplogPageNo').textContent = `${page} / ${totalPages}`;
    App.oplog.total = total;
    App.oplog.page = page;
}

function renderLocalOpLog() {
    const kw = App.oplog.keyword;
    const logs = loadLocalLogs().filter(l => !kw ||
        (l.op + l.target + l.detail + l.operator).indexOf(kw) >= 0);
    const total = logs.length;
    const totalPages = Math.max(1, Math.ceil(total / OPLOG_PAGE_SIZE));
    const page = Math.min(App.oplog.page, totalPages);
    const start = (page - 1) * OPLOG_PAGE_SIZE;
    renderOpLogRows(logs.slice(start, start + OPLOG_PAGE_SIZE));
    renderOpLogPager(total, page, OPLOG_PAGE_SIZE);
}

function oplogGoPage(p) {
    if (App.isWebView) loadOpLog(p); else { App.oplog.page = p; renderLocalOpLog(); }
}

function oplogPage(delta) {
    const totalPages = Math.max(1, Math.ceil(App.oplog.total / OPLOG_PAGE_SIZE));
    const next = Math.min(totalPages, Math.max(1, App.oplog.page + delta));
    if (next === App.oplog.page) return;
    oplogGoPage(next);
}

function oplogLastPage() {
    const totalPages = Math.max(1, Math.ceil(App.oplog.total / OPLOG_PAGE_SIZE));
    oplogGoPage(totalPages);
}

function clearOpLog() {
    if (!confirm(T('cashier.staff.clearConfirm', null, '确定清空全部操作日志吗？清空后不可恢复。'))) return;
    if (App.isWebView) {
        App.post({ action: 'oplogClear', data: { operatorNo: App.operatorNo() } });
    } else {
        localStorage.removeItem(OPLOG_KEY);
        App.oplog.page = 1;
        renderLocalOpLog();
        showToast(T('cashier.staff.cleared', null, '操作日志已清空'), 'success');
    }
}

function goBack() {
    if (App.isWebView) {
        App.post({ action: 'goBack' });
    } else {
        window.location.href = 'main.html';
    }
}

// ===== 角色管理弹窗 =====
function roleManage() {
    document.getElementById('roleModal').style.display = 'flex';
    addOpLog('点击按钮', '角色管理', '打开角色管理');
    document.getElementById('roleList').innerHTML =
        '<div style="color:#98a2b3;font-size:13px;padding:8px;">' +
        T('cashier.staff.loading', null, '加载中…') + '</div>';
    if (!App.rolesReady && App.isWebView) {
        App.post({ action: 'roleList' });
        return;
    }
    renderRoleManage();
}

function closeRoleManage() {
    document.getElementById('roleModal').style.display = 'none';
}

// 打开弹窗后的默认选中：上次编辑的角色 → 当前员工角色 → 第一个角色
function renderRoleManage() {
    renderRoleList();
    const staff = App.staffList.find(s => s.id === App.currentStaffId);
    let target = App.roleEdit.id ? App.roleList.find(r => r.id === App.roleEdit.id) : null;
    if (!target && staff) target = App.roleList.find(r => r.name === staff.role);
    if (!target) target = App.roleList[0];
    if (target) {
        selectRole(target.id);
    } else {
        renderRoleScope();
    }
}

function renderRoleList() {
    const el = document.getElementById('roleList');
    el.innerHTML = App.roleList.map(r => `
        <div class="role-item${r.id === App.roleEdit.id ? ' active' : ''}" onclick="selectRole(${r.id})">
            <div class="role-item-top">
                ${roleLabel(r.name)}
                ${r.isSystem ? '<span class="badge-sys">' + T('cashier.staff.builtIn', null, '内置') + '</span>' : ''}
                ${r.dataScope === 'all' ? '<span class="badge-scope">' + T('cashier.staff.allStores', null, '全部门店') + '</span>' : ''}
                ${r.staffCount > 0 ? `<span class="badge-using">${T('cashier.staff.staffUsing', { count: r.staffCount }, r.staffCount + '人')}</span>` : ''}
            </div>
            <div class="role-item-sub">${r.remark || '—'}</div>
        </div>
    `).join('') || '<div style="color:#98a2b3;font-size:13px;padding:8px;">' + T('cashier.staff.noRoles', null, '暂无角色') + '</div>';
}

// 数据范围选择器：仅本店 / 全部门店（老板）
function renderRoleScope() {
    const el = document.getElementById('roleScopeTabs');
    if (!el) return;
    const scope = App.roleEdit.scope === 'all' ? 'all' : 'shop';
    el.innerHTML = ['shop', 'all'].map(s => `
        <button class="role-tab${s === scope ? ' active' : ''}" onclick="setRoleScope('${s}')">
            ${scopeLabel(s)}
        </button>
    `).join('');
    const hint = document.getElementById('roleScopeHint');
    if (hint) {
        hint.textContent = isOwnerRoleEdit()
            ? T('cashier.staff.ownerScopeFixed', null, '「老板」是系统最高权限角色，数据范围固定为全部门店，不可修改')
            : (scope === 'all'
                ? T('cashier.staff.scopeAllHint', null, '可跨门店查看与管理所有门店数据和操作日志')
                : T('cashier.staff.scopeShopHint', null, '只能查看与管理自己所在门店的数据'));
    }
}

// 当前正在编辑的是不是内置「老板」角色
function isOwnerRoleEdit() {
    if (!App.roleEdit.id) return false;
    const r = App.roleList.find(x => x.id === App.roleEdit.id);
    return !!(r && r.name === '老板');
}

function setRoleScope(scope) {
    if (isOwnerRoleEdit()) {
        showToast(T('cashier.staff.ownerScopeDenied', null, '「老板」角色固定为全部门店，不可修改'), 'error');
        return;
    }
    App.roleEdit.scope = scope === 'all' ? 'all' : 'shop';
    renderRoleScope();
}

function selectRole(id) {
    const role = App.roleList.find(r => r.id === id);
    if (!role) return;
    let perms = {};
    try { perms = role.permissions ? JSON.parse(role.permissions) : {}; } catch (e) { perms = {}; }
    App.permList.forEach(p => { if (!(p.key in perms)) perms[p.key] = 0; });

    App.roleEdit = {
        id: role.id, isSystem: role.isSystem, perms,
        scope: role.dataScope === 'all' ? 'all' : 'shop'
    };
    document.getElementById('roleName').value = role.name;
    document.getElementById('roleRemark').value = role.remark || '';
    clearFieldError('roleName', 'errRoleName');
    renderRoleList();
    renderRoleScope();
    renderRolePerms();
}

function newRole() {
    const perms = {};
    App.permList.forEach(p => { perms[p.key] = 0; });
    App.roleEdit = { id: 0, isSystem: 0, perms, scope: 'shop' };
    document.getElementById('roleName').value = '';
    document.getElementById('roleRemark').value = '';
    clearFieldError('roleName', 'errRoleName');
    renderRoleList();
    renderRoleScope();
    renderRolePerms();
    setTimeout(() => document.getElementById('roleName').focus(), 50);
}

function renderRolePerms() {
    const state = App.roleEdit.perms || {};
    document.getElementById('rolePermGroups').innerHTML = permGroupsFor().map(g => `
        <div class="perm-group-label">${groupLabel(g.label)}</div>
        ${g.items.map(p => `
            <div class="perm-item">
                <div class="perm-info">
                    <div class="perm-name">${permLabel(p)}${p.sensitive ? '<span class="sensitive-mark">' + T('cashier.staff.sensitive', null, '敏感权限') + '</span>' : ''}</div>
                    <div class="perm-desc${p.sensitive ? ' sensitive' : ''}">${permDesc(p)}</div>
                </div>
                <label class="toggle">
                    <input type="checkbox" ${state[p.key] ? 'checked' : ''} onchange="toggleRolePerm('${p.key}', this.checked)">
                    <span class="track"></span>
                </label>
            </div>
        `).join('')}
    `).join('');
    updateRoleOnCount();
}

function toggleRolePerm(key, checked) {
    App.roleEdit.perms[key] = checked ? 1 : 0;
    updateRoleOnCount();
}

function updateRoleOnCount() {
    const on = Object.values(App.roleEdit.perms || {}).filter(Boolean).length;
    document.getElementById('roleOnCount').textContent = on;
    document.getElementById('roleTotalCount').textContent = App.permList.length;
    const countText = document.getElementById('roleCountText');
    if (countText) {
        countText.innerHTML = T('cashier.staff.roleDefaultCount', {
            count: '<span id="roleOnCount">' + on + '</span>',
            total: '<span id="roleTotalCount">' + App.permList.length + '</span>'
        }, '该角色默认开启 ' + on + ' / ' + App.permList.length + ' 项');
    }
}

function saveRole() {
    const name = document.getElementById('roleName').value.trim();
    if (!name) {
        setFieldError('roleName', 'errRoleName', T('cashier.staff.roleNameRequired', null, '请输入角色名称'));
        return;
    }
    clearFieldError('roleName', 'errRoleName');
    const remark = document.getElementById('roleRemark').value.trim();
    const permissions = {};
    App.permList.forEach(p => { permissions[p.key] = App.roleEdit.perms[p.key] ? 1 : 0; });
    // 「老板」范围固定全部门店；其它角色按用户选择
    const dataScope = (name === '老板') ? 'all' : (App.roleEdit.scope === 'all' ? 'all' : 'shop');

    addOpLog(App.roleEdit.id ? '保存角色' : '新建角色', name,
        `默认权限开启 ${Object.values(permissions).filter(Boolean).length} 项，数据范围：${SCOPE_TEXT[dataScope].label}`);

    if (App.isWebView) {
        App.post({
            action: 'roleSave',
            data: {
                id: App.roleEdit.id, name, remark, permissions,
                dataScope, operatorNo: App.operatorNo()
            }
        });
    } else {
        applyRoleSaveLocally({ name, remark, permissions, dataScope });
    }
}

function deleteRole() {
    if (!App.roleEdit.id) { showToast(T('cashier.staff.selectRoleFirst', null, '请先选择要删除的角色'), 'error'); return; }
    const role = App.roleList.find(r => r.id === App.roleEdit.id);
    if (!role) return;
    if (role.isSystem) { showToast(T('cashier.staff.systemRoleProtected', null, '系统内置角色不可删除'), 'error'); return; }
    if (role.staffCount > 0) {
        showToast(T('cashier.staff.roleInUse', { count: role.staffCount }, '还有 ' + role.staffCount + ' 名员工使用该角色，请先调整他们的角色'), 'error');
        return;
    }
    if (!confirm(T('cashier.staff.deleteRoleConfirm', { name: roleLabel(role.name) },
        '确定删除角色「' + roleLabel(role.name) + '」吗？删除后不可恢复。'))) return;

    addOpLog('删除角色', role.name, '删除自定义角色', 'danger');
    if (App.isWebView) {
        App.post({ action: 'roleDelete', data: { id: role.id, operatorNo: App.operatorNo() } });
    } else {
        App.roleList = App.roleList.filter(r => r.id !== role.id);
        App.roleEdit.id = 0;
        renderRoleManage();
        showToast(T('cashier.staff.roleDeletedDemo', null, '角色已删除（模拟）'), 'success');
    }
}

// 本地模拟：保存角色后写入内存模型
function applyRoleSaveLocally(payload) {
    const name = payload.name;
    const scope = payload.dataScope === 'all' ? 'all' : 'shop';
    if (App.roleEdit.id) {
        const r = App.roleList.find(x => x.id === App.roleEdit.id);
        if (r) {
            r.name = name;
            r.remark = payload.remark;
            r.permissions = JSON.stringify(payload.permissions);
            r.dataScope = scope;
            r.parsed = { ...payload.permissions };
        }
    } else {
        const newId = Math.max(0, ...App.roleList.map(r => r.id)) + 1;
        App.roleList.push({
            id: newId, name, isSystem: 0, remark: payload.remark,
            permissions: JSON.stringify(payload.permissions),
            dataScope: scope,
            staffCount: 0, parsed: { ...payload.permissions }
        });
        App.roleEdit.id = newId;
    }
    buildRoleData({
        roles: App.roleList.map(r => ({
            id: r.id, name: r.name, isSystem: r.isSystem,
            permissions: r.permissions, remark: r.remark,
            dataScope: r.dataScope, staffCount: r.staffCount
        })),
        perms: App.permList.map(p => ({
            permKey: p.key, name: p.name, groupLabel: p.groupLabel,
            description: p.description, isSensitive: p.sensitive
        }))
    });
    refreshRoleDefaultsForStaff();
    renderRoleManage();
    renderAll();
    showToast(T('cashier.staff.roleSavedDemo', null, '角色已保存（模拟）'), 'success');
}

// ===== 新建员工弹窗 =====
const CreateForm = { role: '', pwd: '' };

function createStaff() { openCreateStaff(); }

function openCreateStaff() {
    document.getElementById('nsName').value = '';
    document.getElementById('nsPhone').value = '';
    document.getElementById('nsParttime').checked = false;
    clearFieldError('nsName', 'errName');
    clearFieldError('nsPhone', 'errPhone');

    // 工号与初始密码由后端生成
    document.getElementById('nsNo').value = T('cashier.staff.autoGenerate', null, '自动生成');
    CreateForm.pwd = '';
    document.getElementById('nsPwd').value = T('cashier.staff.generatedAfterSubmit', null, '提交后自动生成');

    CreateForm.role = roleNames().includes('收银员') ? '收银员' : (roleNames()[0] || '');
    renderCreateRoleTabs();
    updateParttimeRow();

    document.getElementById('createModal').style.display = 'flex';
    setTimeout(() => document.getElementById('nsName').focus(), 50);
}

function closeCreateStaff() {
    document.getElementById('createModal').style.display = 'none';
}

function renderCreateRoleTabs() {
    const el = document.getElementById('nsRoleTabs');
    el.innerHTML = roleNames().map(r =>
        `<button class="role-tab${r === CreateForm.role ? ' active' : ''}" onclick="setCreateRole('${r}')">${roleLabel(r)}</button>`
    ).join('');
}

function setCreateRole(role) {
    CreateForm.role = role;
    renderCreateRoleTabs();
    updateParttimeRow();
}

function updateParttimeRow() {
    document.getElementById('nsParttimeRow').style.display =
        CreateForm.role === '收银员' ? 'block' : 'none';
}

// ---- 表单验证 ----
function setFieldError(inputId, errId, msg) {
    const input = document.getElementById(inputId);
    if (input) input.classList.add('invalid');
    const err = document.getElementById(errId);
    if (err) { err.textContent = msg; err.classList.add('show'); }
}
function clearFieldError(inputId, errId) {
    const input = document.getElementById(inputId);
    if (input) input.classList.remove('invalid');
    const err = document.getElementById(errId);
    if (err) { err.textContent = ''; err.classList.remove('show'); }
}

function validateCreateForm() {
    let ok = true;
    const name = document.getElementById('nsName').value.trim();
    const phone = document.getElementById('nsPhone').value.trim();

    if (!name) {
        setFieldError('nsName', 'errName', T('cashier.staff.nameRequired', null, '请输入员工姓名'));
        ok = false;
    } else if (App.staffList.some(s => s.name === name && s.status === '启用')) {
        setFieldError('nsName', 'errName', T('cashier.staff.duplicateName', null, '已存在同名在职员工'));
        ok = false;
    } else {
        clearFieldError('nsName', 'errName');
    }

    if (!phone) {
        setFieldError('nsPhone', 'errPhone', T('cashier.staff.phoneRequired', null, '请输入手机号'));
        ok = false;
    } else if (!/^1\d{10}$/.test(phone)) {
        setFieldError('nsPhone', 'errPhone', T('cashier.staff.phoneInvalid', null, '手机号格式不正确（11位数字）'));
        ok = false;
    } else {
        clearFieldError('nsPhone', 'errPhone');
    }

    return ok;
}

function submitCreateStaff() {
    if (App.creating) return;
    if (!validateCreateForm()) return;

    const name = document.getElementById('nsName').value.trim();
    const phone = document.getElementById('nsPhone').value.trim();
    const parttime = CreateForm.role === '收银员' && document.getElementById('nsParttime').checked;

    addOpLog('提交新建', name, T('cashier.staff.submittedCreate', { role: parttime
        ? T('cashier.staff.parttimeCashier', null, '兼职收银')
        : roleLabel(CreateForm.role) }, '角色：' + (parttime ? '兼职收银' : CreateForm.role) + '，等待后端创建'));
    App.creating = true;

    if (App.isWebView) {
        App.post({
            action: 'createStaff',
            data: {
                name, phone, role: CreateForm.role, parttime,
                operatorNo: App.operatorNo(), device: App.deviceName()
            }
        });
    } else {
        const no = 'GX' + (1000 + App.staffList.length + 1);
        const pwd = String(Math.floor(100000 + Math.random() * 900000));
        App.creating = false;
        onCreateSuccess({ employeeNo: no, initPwd: pwd, name });
    }
}

// 新建成功：重新拉库并提示真实工号/初始密码
function onCreateSuccess(d) {
    closeCreateStaff();
    showToast(d.message || T('cashier.staff.created', {
        no: d.employeeNo,
        password: d.initPwd
    }, '已创建员工，工号 ' + d.employeeNo + '，初始密码 ' + d.initPwd), 'success', 4500);
    if (App.isWebView) {
        renderTableLoading();
        App.post({ action: 'staffList' });
    } else {
        const parttime = CreateForm.role === '收银员' && document.getElementById('nsParttime').checked;
        App.staffList.push({
            id: Math.max(0, ...App.staffList.map(s => s.id)) + 1,
            name: d.name || T('cashier.staff.newEmployee', null, '新员工'), phone: '—', no: d.employeeNo,
            role: CreateForm.role, lastLogin: '—', status: '启用', parttime
        });
        App.staffList.forEach(initPermStateFor);
        pickDefaultSelection();
        renderAll();
    }
    addOpLog('新建员工', `${d.name || ''}（${d.employeeNo}）`, `初始密码 ${d.initPwd}`);
}

// ===== 查看 / 启停 / 重置 / 删除 =====
function viewStaff(id) {
    const s = App.staffList.find(x => x.id === id);
    if (s) {
        addOpLog('查看账号', `${s.name}（${s.no}）`, '查看已停用账号');
        showToast(T('cashier.staff.viewDisabled', { name: s.name, no: s.no }, s.name + '（' + s.no + '）已停用，仅可查看'));
    }
}

function toggleStaffStatus(id, target) {
    const s = App.staffList.find(x => x.id === id);
    if (!s) return;

    if (target === '停用') {
        if (s.role === '店长') {
            const activeBoss = App.staffList.filter(x => x.role === '店长' && x.status === '启用').length;
            if (activeBoss <= 1) {
                showToast(T('cashier.staff.managerRequired', null, '门店至少需要保留一位启用的店长'), 'error');
                return;
            }
        }
        if (!confirm(T('cashier.staff.disableConfirm', { name: s.name, no: s.no },
            '确定停用员工「' + s.name + '（' + s.no + '）」吗？停用后该账号将无法登录。'))) return;
    }

    if (App.isWebView) {
        App.post({
            action: 'toggleStaffStatus',
            data: {
                employeeNo: s.no, name: s.name, targetStatus: target,
                operatorNo: App.operatorNo(), device: App.deviceName()
            }
        });
    } else {
        s.status = target;
        renderTable();
        renderFilterTabs();
        updateHeaderCounts();
        showToast(target === '启用'
            ? T('cashier.staff.enabledToast', { name: s.name, no: s.no }, '已启用 ' + s.name + '（' + s.no + '），该账号可重新登录')
            : T('cashier.staff.disabledToast', { name: s.name, no: s.no }, '已停用 ' + s.name + '（' + s.no + '），该账号无法登录'), 'success');
    }
}

function resetPwd(id) {
    const s = App.staffList.find(x => x.id === id);
    if (!s) return;
    App.pendingResetId = id;
    document.getElementById('resetPwdWho').textContent = `${s.name}（${s.no}）`;
    document.getElementById('resetPwdInput').value = '';
    const errInit = document.getElementById('errResetPwd');
    errInit.textContent = '';
    errInit.classList.remove('show');
    document.getElementById('resetPwdModal').style.display = 'flex';
    setTimeout(() => document.getElementById('resetPwdInput').focus(), 60);
}

function closeResetPwd() {
    document.getElementById('resetPwdModal').style.display = 'none';
}

function confirmResetPwd() {
    const pwd = document.getElementById('resetPwdInput').value.trim();
    const err = document.getElementById('errResetPwd');
    if (pwd.length < 6 || pwd.length > 20) {
        err.textContent = T('cashier.staff.passwordRange', null, '密码长度需为 6~20 位');
        err.classList.add('show');
        return;
    }
    err.textContent = '';
    err.classList.remove('show');
    closeResetPwd();
    const s = App.staffList.find(x => x.id === App.pendingResetId);
    if (!s) return;
    if (App.isWebView) {
        App.post({
            action: 'resetStaffPwd',
            data: { employeeNo: s.no, newPwd: pwd, name: s.name, operatorNo: App.operatorNo(), device: App.deviceName() }
        });
    } else {
        showToast(T('cashier.staff.passwordSet', { name: s.name }, '已为 ' + s.name + ' 设置自定义密码'), 'success', 4000);
    }
}

// 员工账号只允许停用，不提供删除（历史遗留调用一并拦截）
function deleteStaff() {
    showToast(T('cashier.staff.deleteUnsupported', null, '员工账号仅支持停用，不支持删除'), 'error');
}

// ===== Toast =====
// Toast 提示由 common.js 的 App.toast 提供（全局 showToast 别名）

// ===== 监听C#消息 =====
App.onMessage((event) => {
        const msg = event.data;
        if (!msg || !msg.action) return;
        switch (msg.action) {
            // ---- 角色与权限清单 ----
            case 'roleListResult':
                buildRoleData(msg.data || {});
                refreshRoleDefaultsForStaff();
                renderAll();
                if (document.getElementById('roleModal').style.display === 'flex') {
                    renderRoleManage();
                }
                break;

            case 'roleSaveResult':
                if (msg.data && msg.data.success) {
                    showToast(msg.data.message, 'success');
                    App.post({ action: 'roleList' });   // 角色可能改名，员工也要重拉
                    App.post({ action: 'staffList' });
                } else {
                    showToast(T('cashier.staff.saveFailed', { message: msg.data?.message || T('cashier.staff.unknownError', null, '未知错误') },
                        '保存失败：' + (msg.data?.message || '未知错误')), 'error');
                }
                break;

            case 'roleDeleteResult':
                if (msg.data && msg.data.success) {
                    showToast(msg.data.message, 'success');
                    App.roleEdit.id = 0;
                    App.post({ action: 'roleList' });
                } else {
                    showToast(msg.data?.message || T('cashier.staff.deleteFailed', null, '删除失败'), 'error');
                }
                break;

            // ---- 员工列表 ----
            case 'staffListResult':
                if (msg.data && Array.isArray(msg.data)) {
                    applyStaffRows(msg.data);
                    if (!App.staffList.some(s => s.id === App.currentStaffId)) {
                        pickDefaultSelection();
                    } else {
                        App.currentRoleTab = App.staffList.find(s => s.id === App.currentStaffId).role;
                    }
                    renderAll();
                }
                break;

            case 'staffCreateResult':
                App.creating = false;
                if (msg.data && msg.data.success) {
                    onCreateSuccess(msg.data);
                } else {
                    showToast(T('cashier.staff.createFailed', { message: msg.data?.message || T('cashier.staff.unknownError', null, '未知错误') },
                        '创建失败：' + (msg.data?.message || '未知错误')), 'error');
                }
                break;

            case 'staffToggleResult':
                if (msg.data && msg.data.success) {
                    App.post({ action: 'staffList' });
                    showToast(msg.data.message, 'success');
                } else {
                    showToast((msg.data?.message || T('cashier.staff.operationFailed', null, '操作失败')), 'error');
                }
                break;

            case 'saveStaffPermissionsResult':
                if (msg.data && msg.data.success) {
                    showToast(msg.data.message || T('cashier.staff.permissionsSaved', null, '权限已保存'), 'success');
                } else {
                    showToast(T('cashier.staff.saveFailed', { message: msg.data?.message || T('cashier.staff.unknownError', null, '未知错误') },
                        '保存失败：' + (msg.data?.message || '未知错误')), 'error');
                }
                break;

            case 'staffResetPwdResult':
                if (msg.data && msg.data.success) {
                    showToast(msg.data.message, 'success', 4500);
                } else {
                    showToast(T('cashier.staff.resetFailed', { message: msg.data?.message || T('cashier.staff.unknownError', null, '未知错误') },
                        '重置失败：' + (msg.data?.message || '未知错误')), 'error');
                }
                App.pendingResetId = null;
                break;

            // 员工账号不允许删除：即使收到删除结果也一律提示不支持
            case 'staffDeleteResult':
                showToast((msg.data && msg.data.message) || T('cashier.staff.deleteUnsupported', null, '员工账号仅支持停用，不支持删除'), 'error');
                break;

            // ---- 操作日志 ----
            case 'oplogListResult':
                if (msg.data && msg.data.notice) {
                    showToast(msg.data.notice, 'error', 3500);
                    renderOpLogRows([]);
                    renderOpLogPager(0, 1, OPLOG_PAGE_SIZE);
                } else if (msg.data) {
                    renderOpLogRows(msg.data.list || []);
                    renderOpLogPager(msg.data.total || 0, msg.data.page || 1, msg.data.pageSize || OPLOG_PAGE_SIZE);
                } else {
                    showToast(T('cashier.staff.oplogFailed', null, '加载操作日志失败'), 'error');
                    renderOpLogRows([]);
                }
                break;

            case 'oplogClearResult':
                if (msg.data && msg.data.success) {
                    showToast(msg.data.message, 'success');
                    loadOpLog(1);
                } else {
                    showToast(msg.data?.message || T('cashier.staff.clearFailed', null, '清空失败'), 'error');
                }
                break;
        }
    });
