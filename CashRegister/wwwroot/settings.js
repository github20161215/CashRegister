// ===== 系统设置（10-03 按设计稿 18/42/48/49/43/44/45/51/71 真实化） =====
// 门店资料 → tbl_sys_shop_info；收银/营业时间/点单显示/升级/同步/版本 → tbl_shop_settings(pos_settings JSON)
// 支付方式 → tbl_payment_methods；关于本机/版本号/缓存 → C# deviceInfo 本机实时信息

let data = null;          // { shop, pos, payments, stats }
let device = null;        // C# 本机信息
let currentSection = 'shop';
let renewPlan = 'life';

// 自动升级状态（C# 真实查询结果）
// loading=正在查；hasUpdate=有新版；canApply=本机版本有对应增量包；phase 非空表示升级进行中
let updateState = {
    loading: true, ok: false, current: '', latest: '', hasUpdate: false, canApply: false,
    notes: [], message: '', releasedAt: '', blockReason: '', percent: -1, phase: '', error: ''
};

const DEFAULT_POS = {
    cashier: { autoEnter: false, autoCashbox: true, receiptCount: 1, roundMode: 'jiao', maxDiscount: 20, callPrefix: 'A-', allowNegative: false, forceCashCheck: true, cancelRequirePassword: true },
    hours: {
        segments: [
            { name: '午市', start: '10:00', end: '14:00' },
            { name: '晚市', start: '17:00', end: '22:00' }
        ],
        crossDay: false, autoSwitch: true, offShowRest: true, offlineAccept: true, closeRemind: true
    },
    display: { cardLayout: 'imgTop', perRow: 4, cardSize: '中', fontSize: '中', showMonthSales: true, showStock: true },
    upgrade: { channel: '稳定版', autoDownload: true, installAt: '03:00', backupFirst: true },
    sync: { auto: true, freq: '实时', wifiOnly: true, offlineSave: true, retry: 3, keepDays: 15 },
    license: { edition: '终身版', activated: true, activatedAt: '2026-03-11', remindExpire: true, expireRestrict: true, renewRestore: true }
};

const SECTION_TITLES = {
    shop: '门店信息', cashier: '收银设置', hours: '营业时间', display: '点单显示',
    homecards: '卡片管理', payment: '支付方式', servicefee: '服务费', printer: '打印设置', staff: '账号与权限',
    upgrade: '系统升级', sync: '数据与同步', license: '版本与续费', about: '关于本机'
};

// POS 页面不需要保存按钮的节
const NO_SAVE_SECTIONS = ['payment', 'printer', 'staff', 'about', 'license', 'homecards'];

function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m]); }
function T(key, params, fallback) { return App.t(key, params, fallback); }
function sectionTitle(section) {
    return T('cashier.settings.' + section, null, SECTION_TITLES[section] || T('cashier.settings.title', null, '系统设置'));
}
function money(n) { return Number(n || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
function pos() { return (data && data.pos) || JSON.parse(JSON.stringify(DEFAULT_POS)); }

window.addEventListener('DOMContentLoaded', () => {
    App.post({ action: 'loadAllSettings', data: {} });
    App.post({ action: 'deviceInfo', data: {} });
});

App.onMessage((event) => {
    const msg = event.data || {};
    if (msg.action === 'settingsGetResult') {
        const d = msg.data || {};
        if (d.success === false) {
            $('settingsPanel').innerHTML = '<div class="module-title">' +
                esc(T('cashier.settings.loadFailed', { message: d.message || '' }, '加载失败：' + (d.message || ''))) + '</div>';
            return;
        }
        data = d.data;
        renderSection(currentSection);
        // 设置读到后再决定要不要自动检查（升级设置里可关），避免和 settingsGet 抢请求
        if (((data.pos || {}).upgrade || {}).autoCheck !== false) checkUpdate(false);
    } else if (msg.action === 'deviceInfoResult') {
        device = msg.data || {};
        updateTopSummary();
        if (currentSection === 'about' || currentSection === 'sync') renderSection(currentSection);
    } else if (msg.action === 'checkUpdateResult') {
        onUpdateChecked(msg.data || {});
    } else if (msg.action === 'updateProgress') {
        const d = msg.data || {};
        updateState.percent = Number(d.percent) || 0;
        if (currentSection === 'upgrade') renderSection('upgrade');
    } else if (msg.action === 'updateResult') {
        onUpdateResult(msg.data || {});
    } else if (msg.action === 'settingsSaveResult') {
        const d = msg.data || {};
        if (d.success === false) { App.toast(d.message || T('cashier.settings.saveFailed', null, '保存失败'), 'error'); return; }
        App.toast(T('cashier.settings.saved', null, '设置已保存'), 'success');
    } else if (msg.action === 'paymentToggleResult') {
        const d = msg.data || {};
        if (d.success === false) { App.toast(d.message || T('cashier.settings.operationFailed', null, '操作失败'), 'error'); App.post({ action: 'loadAllSettings', data: {} }); return; }
        const r = d.data || {};
        const p = (data.payments || []).find(x => x.id === r.id);
        if (p) p[r.field] = r.value;
        renderSection('payment');
        App.toast(T('cashier.settings.updated', null, '已更新'), 'success');
    } else if (msg.action === 'serviceFeeGetResult') {
        onServiceFeeConfig(msg.data || {});
    } else if (msg.action === 'serviceFeeSaveResult') {
        onServiceFeeSaved(msg.data || {});
    }
});

function updateTopSummary() {
    const shopName = (data && data.shop && data.shop.shop_name) || '';
    const ver = updateState.current
        ? T(updateState.hasUpdate ? 'cashier.settings.versionNew' : 'cashier.settings.versionLatest',
            { version: updateState.current },
            '版本 v' + updateState.current + (updateState.hasUpdate ? '（有新版本）' : '（已是最新）'))
        : '';
    $('topSummary').textContent = [shopName, ver].filter(Boolean).join(' · ');
    updateMenuBadge();
}

/** 左侧「系统升级」菜单的红点 */
function updateMenuBadge() {
    const item = document.querySelector('.menu-item[data-section="upgrade"]');
    if (!item) return;
    let dot = item.querySelector('.up-dot');
    if (updateState.hasUpdate && !updateState.phase) {
        if (!dot) {
            dot = document.createElement('span');
            dot.className = 'up-dot';
            item.appendChild(dot);
        }
        dot.textContent = T('cashier.settings.newVersion', null, '有新版本');
    } else if (dot) {
        dot.remove();
    }
}

/** 检查更新（manual=true 时给用户提示，否则静默） */
function checkUpdate(manual) {
    updateState.loading = true;
    updateState.error = '';
    App.post({ action: 'checkUpdate', data: {} });
    if (manual) App.toast(T('cashier.settings.checkingUpdate', null, '正在检查更新…'), 'info', 1200);
    if (currentSection === 'upgrade') renderSection('upgrade');
}
window.checkUpdate = checkUpdate;

function onUpdateChecked(d) {
    updateState.loading = false;
    if (d.ok === false) {
        updateState.error = d.message || T('cashier.settings.checkUpdateFailed', null, '检查更新失败');
        updateState.ok = false;
        // 检查失败时旧「有新版本」状态已不可信，一并清掉，避免红点残留
        updateState.hasUpdate = false;
        updateState.canApply = false;
    } else {
        updateState.ok = true;
        updateState.error = '';
        updateState.current = d.current || updateState.current;
        updateState.latest = d.latest || '';
        updateState.hasUpdate = !!d.hasUpdate;
        updateState.canApply = !!d.canApply;
        updateState.notes = d.notes || [];
        updateState.releasedAt = d.releasedAt || '';
        updateState.blockReason = d.blockReason || '';
        updateState.message = d.message || '';
        // 没在升级流程里时，百分比重置
        if (!updateState.phase) updateState.percent = -1;
    }
    updateTopSummary();
    if (currentSection === 'upgrade') renderSection('upgrade');
}

function onUpdateResult(d) {
    updateState.phase = d.phase || '';
    updateState.message = d.message || '';
    if (d.success === false) {
        updateState.phase = '';
        updateState.percent = -1;
        updateTopSummary(); // phase 清掉后同步菜单红点（否则停留在「升级中」态）
        App.toast(d.message || T('cashier.settings.upgradeFailed', null, '升级失败'), 'error', 4000);
    }
    if (currentSection === 'upgrade') renderSection('upgrade');
}

/** 点「立即升级」：确认后交给 C# 下载安装，程序会自己重启 */
window.startUpdate = function () {
    if (updateState.phase) { App.toast(T('cashier.settings.upgradeBusy', null, '正在升级，请稍候…'), 'warn'); return; }
    const tip = T('cashier.settings.upgradeConfirm', { version: updateState.latest || '' },
        '升级到 v' + (updateState.latest || '') + ' 后收银机会自动关闭并重新打开。\n请确认当前没有正在结账的订单，升级过程中不要断电。\n\n现在开始升级吗？');
    if (!(App.confirm ? App.confirm(tip) : window.confirm(tip))) return;
    updateState.phase = 'check';
    updateState.message = T('cashier.settings.checkingUpdate', null, '正在检查更新…');
    updateState.percent = -1;
    renderSection('upgrade');
    App.post({ action: 'doUpdate', data: {} });
};

function switchSection(el) {
    document.querySelectorAll('.menu-item').forEach(m => m.classList.remove('active'));
    el.classList.add('active');
    currentSection = el.dataset.section;
    renderSection(currentSection);
}

function renderSection(section) {
    const panel = $('settingsPanel');
    $('secTitle').textContent = sectionTitle(section);
    $('topActions').style.display = NO_SAVE_SECTIONS.includes(section) ? 'none' : 'flex';
    if (section === 'homecards') { renderHomeCards(); return; }   // 不依赖后端数据
    if (!data) return;
    switch (section) {
        case 'shop': panel.innerHTML = renderShop(); break;
        case 'cashier': panel.innerHTML = renderCashier(); break;
        case 'hours': panel.innerHTML = renderHours(); break;
        case 'display': panel.innerHTML = renderDisplay(); break;
        case 'payment': panel.innerHTML = renderPayment(); break;
        case 'servicefee': renderServiceFee(); break;
        case 'printer': panel.innerHTML = renderJump(
            T('cashier.settings.jumpPrinterTitle', null, '打印机管理'),
            T('cashier.settings.jumpPrinterDesc', null, '打印机列表、状态探测、收银小票机指定、打印测试'),
            'printer'
        ); break;
        case 'staff': panel.innerHTML = renderJump(
            T('cashier.settings.jumpStaffTitle', null, '员工账号与权限'),
            T('cashier.settings.jumpStaffDesc', null, '员工账号、角色权限、敏感操作授权、登录锁定与解锁'),
            'staff'
        ); break;
        case 'upgrade': panel.innerHTML = renderUpgrade(); break;
        case 'sync': panel.innerHTML = renderSync(); break;
        case 'license': panel.innerHTML = renderLicense(); break;
        case 'about': panel.innerHTML = renderAbout(); break;
    }
}

// ============ 门店信息（设计稿 42，真实落库 tbl_sys_shop_info） ============
function renderShop() {
    const s = (data.shop || {});
    const bizOptions = ['快餐小吃', '中餐正常', '火锅', '茶饮烘焙'];
    const curBiz = s.business_type || '中餐正常';
    const bizKeys = { '快餐小吃': 'bizFast', '中餐正常': 'bizChinese', '火锅': 'bizHotpot', '茶饮烘焙': 'bizCafe' };
    const qual = (label, key, fileId) => {
        const has = !!s[key];
        return `<div class="qual-row">
            <div class="qual-info"><div class="form-label">${label}</div>
            <div class="form-desc">${has ? T('cashier.settings.uploadedValid', null, '已上传 · 有效') : T('cashier.settings.notUploaded', null, '未上传')}</div></div>
            ${has ? '<span class="status-tag opened">' + T('cashier.settings.archived', null, '已存档') + '</span>'
                : '<span class="status-tag closed">' + T('cashier.settings.notArchived', null, '未存档') + '</span>'}
            <button class="btn-mini" onclick="document.getElementById('${fileId}').click()">${has ? T('cashier.settings.replace', null, '更换') : T('cashier.settings.upload', null, '上传')}</button>
        </div>`;
    };
    return `
        <div class="module-title">${T('cashier.settings.basicInfo', null, '基础信息')}</div>
        <div class="module-sub">${T('cashier.settings.requiredSyncHint', null, '带 * 的会同步显示在小票抬头与扫码点餐页')}</div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.shopName', null, '门店名称')}<span class="required">*</span></div><div class="form-desc">${T('cashier.settings.shopNameHint', null, '小票抬头、H5 点餐页顶部展示名')}</div></div>
            <div class="form-control"><input type="text" id="shopName" value="${esc(s.shop_name || '')}"></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.shopCode', null, '门店编码')}</div><div class="form-desc">${T('cashier.settings.shopCodeHint', null, '系统分配，多店数据汇总用，不可修改')}</div></div>
            <div class="form-control"><input type="text" value="${esc(s.shop_code || '')}" disabled></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.businessType', null, '经营业态')}</div><div class="form-desc">${T('cashier.settings.businessTypeHint', null, '影响默认点餐模式与取餐叫号样式')}</div></div>
            <div class="form-control"><div class="segment" id="bizSeg">${bizOptions.map(b => `<button data-v="${b}" class="${b === curBiz ? 'active' : ''}" onclick="pickBiz('${b}')">${T('cashier.settings.' + bizKeys[b], null, b)}</button>`).join('')}</div></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.phone', null, '联系电话')}<span class="required">*</span></div><div class="form-desc">${T('cashier.settings.phoneHint', null, '印在小票底部，顾客售后能直接找到店')}</div></div>
            <div class="form-control"><input type="text" id="shopPhone" value="${esc(s.phone || '')}"></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.businessHours', null, '营业时间')}</div><div class="form-desc">${T('cashier.settings.businessHoursHint', null, '只读展示，修改请去「系统设置 · 营业时间」')}</div></div>
            <div class="form-control"><input type="text" value="${esc(s.business_hours || '')}" disabled></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.address', null, '门店地址')}<span class="required">*</span></div><div class="form-desc">${T('cashier.settings.addressHint', null, '小票与扫码点餐页展示的门店地址')}</div></div>
            <div class="form-control"><input type="text" id="shopAddress" value="${esc(s.address || '')}"></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.invoice', null, '发票抬头 / 税号')}</div><div class="form-desc">${T('cashier.settings.invoiceHint', null, '顾客扫码开发票时默认带出')}</div></div>
            <div class="form-control"><input type="text" id="shopInvoice" value="${esc(s.invoice_title || '')}"></div>
        </div>

        <div class="module-title" style="margin-top:30px;">${T('cashier.settings.customerWifi', null, '顾客 WiFi')}</div>
        <div class="module-sub">${T('cashier.settings.wifiHint', null, '留空则小票不打印 WiFi 信息')}</div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.wifiName', null, 'WiFi 名称')}</div><div class="form-desc">${T('cashier.settings.wifiNameHint', null, '小票底部印出，顾客可连接')}</div></div>
            <div class="form-control"><input type="text" id="wifiName" value="${esc(s.wifi_name || '')}"></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.wifiPassword', null, 'WiFi 密码')}</div><div class="form-desc">${T('cashier.settings.wifiHint', null, '留空则小票不打印 WiFi 信息')}</div></div>
            <div class="form-control"><input type="text" id="wifiPwd" value="${esc(s.wifi_password || '')}"></div>
        </div>

        <div class="module-title" style="margin-top:30px;">${T('cashier.settings.qualification', null, '资质与展示')}</div>
        <div class="module-sub">${T('cashier.settings.qualificationHint', null, '证照仅存档备查；LOGO 与 WiFi 信息会出现在顾客端')}</div>
        ${qual(T('cashier.settings.logo', null, '门店 LOGO'), 'logo_path', 'fileLogo')}
        ${qual(T('cashier.settings.licenseImage', null, '营业执照'), 'license_path', 'fileLicense')}
        ${qual(T('cashier.settings.foodLicense', null, '食品经营许可证'), 'food_license_path', 'fileFood')}
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.shopIntro', null, '门店简介')}</div><div class="form-desc">${T('cashier.settings.shopIntroHint', null, 'H5 点餐页「关于我们」一段，60 字以内')}</div></div>
            <div class="form-control"><input type="text" id="shopIntro" maxlength="60" value="${esc(s.shop_intro || '')}"></div>
        </div>
    `;
}

function pickBiz(b) {
    document.querySelectorAll('#bizSeg button').forEach(x => x.classList.toggle('active', x.dataset.v === b));
}

// ============ 收银设置（设计稿 18） ============
function renderCashier() {
    const c = pos().cashier || {};
    const seg = (cur, items) => items.map(([v, label]) => `<button class="${cur === v ? 'active' : ''}" data-v="${v}" onclick="segPick(this)">${label}</button>`).join('');
    return `
        <div class="module-title">${T('cashier.settings.cashier', null, '收银设置')}</div>
        <div class="module-sub">${T('cashier.settings.cashierHint', null, '影响收银员日常操作流程，建议由店长统一配置')}</div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.autoEnter', null, '开机自动进入收银台')}</div><div class="form-desc">${T('cashier.settings.autoEnterHint', null, '收银机开机后直接跳到点单页，跳过主菜单')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="ckAutoEnter" ${c.autoEnter ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.autoCashbox', null, '结账后自动弹钱箱')}</div><div class="form-desc">${T('cashier.settings.autoCashboxHint', null, '现金结账完成后自动打开钱箱')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="ckCashbox" ${c.autoCashbox ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.receiptCopies', null, '小票自动打印份数')}</div><div class="form-desc">${T('cashier.settings.receiptCopiesHint', null, '结账时自动打印小票，0 表示不自动打印')}</div></div>
            <div class="form-control"><input type="number" id="ckReceipt" min="0" max="5" value="${c.receiptCount ?? 1}"> ${T('cashier.settings.copyUnit', null, '份')}</div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.roundMode', null, '抹零方式')}</div><div class="form-desc">${T('cashier.settings.roundModeHint', null, '现金收款时的尾数处理方式')}</div></div>
            <div class="form-control"><div class="segment" id="ckRound">${seg(c.roundMode || 'jiao', [
                ['none', T('cashier.settings.roundNone', null, '不抹零')],
                ['jiao', T('cashier.settings.roundJiao', null, '抹到角')],
                ['yuan', T('cashier.settings.roundYuan', null, '抹到元')]
            ])}</div></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.maxDiscount', null, '整单折扣上限')}</div><div class="form-desc">${T('cashier.settings.maxDiscountHint', null, '收银员可自行打折的最高比例，超限需店长授权')}</div></div>
            <div class="form-control"><input type="number" id="ckMaxDisc" min="0" max="100" value="${c.maxDiscount ?? 20}"> %</div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.callPrefix', null, '取餐号前缀')}</div><div class="form-desc">${T('cashier.settings.callPrefixHint', null, '叫号取餐的号码前缀，可按业态自定义')}</div></div>
            <div class="form-control"><input type="text" id="ckPrefix" value="${esc(c.callPrefix || 'A-')}"></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.allowNegative', null, '允许负库存售卖')}</div><div class="form-desc">${T('cashier.settings.allowNegativeHint', null, '开启后库存为 0 也能点单，适合先卖后补录的门店')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="ckNegative" ${c.allowNegative ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.forceCashCheck', null, '交接班强制点钞')}</div><div class="form-desc">${T('cashier.settings.forceCashCheckHint', null, '交班时必须输入实点现金才能结束班次')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="ckForceCash" ${c.forceCashCheck ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.cancelRequirePassword', null, '撤台/撤单需要密码')}</div><div class="form-desc">${T('cashier.settings.cancelRequirePasswordHint', null, '开启后，收银员撤单必须输入本人退菜/撤单密码；店长、管理员、老板免密')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="ckCancelPwd" ${c.cancelRequirePassword !== false ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
    `;
}

function segPick(btn) {
    btn.parentElement.querySelectorAll('button').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    if (currentSection === 'display' && btn.closest('#settingsPanel')) previewDisplayChange();
}

// ============ 营业时间（设计稿 48） ============
function renderHours() {
    const h = pos().hours || {};
    const segs = h.segments || [];
    const st = hoursStatus();
    return `
        <div class="hours-banner ${st.open ? 'open' : 'closed'}">
            <div class="hb-left">
                <div class="hb-status">${st.open ? T('cashier.settings.openNow', null, '正常营业中') : T('cashier.settings.closed', null, '关店中')}</div>
                <div class="hb-tags">
                    <span class="hb-tag">${st.open ? T('cashier.settings.allOpen', null, '到店 / 扫码点餐 / 线上商店 全开放') : T('cashier.settings.closedOnline', null, '非营业时段 · 扫码点餐显示休息中')}</span>
                </div>
                <div class="hb-today">${T('cashier.settings.todayHours', null, '今日营业时段')} <b>${segs.map(s => `${s.start}~${s.end}`).join(' · ') || T('cashier.settings.notSet', null, '未设置')}</b> · ${T('cashier.settings.now', { time: st.nowText }, '现在 ' + st.nowText)}</div>
            </div>
            <div class="hb-right">
                <div class="hb-badge ${st.open ? 'on' : ''}">${st.open ? T('cashier.settings.normalOpen', null, '正常营业') : T('cashier.settings.closed', null, '关店中')}<small>${st.open ? T('cashier.settings.currentStatus', null, '当前状态') : (st.nextText || '')}</small></div>
            </div>
        </div>
        <div style="display:flex;gap:20px;margin-top:20px;align-items:flex-start;">
            <div style="flex:1;">
                <div class="module-title">${T('cashier.settings.dailyHours', null, '每日营业时段')}</div>
                <div class="module-sub">${T('cashier.settings.dailyHoursHint', null, '扫码点餐按此时间自动开放，到点不用人管（最多 4 段）')}</div>
                <div id="hoursList">${segs.map((s, i) => hourRow(s, i)).join('')}</div>
                ${segs.length < 4 ? '<button class="btn-ghost" style="margin-top:12px;" onclick="addHour()">＋ ' + T('cashier.settings.addHours', null, '添加时段（最多 4 段）') + '</button>' : ''}
                <div class="form-row-item" style="margin-top:10px;">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.crossDay', null, '跨零点营业')}</div><div class="form-desc">${T('cashier.settings.crossDayHint', null, '夜宵店启用，如 17:00 至次日 02:00')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="hrCross" ${h.crossDay ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.autoSwitch', null, '按时段自动切换状态')}</div><div class="form-desc">${T('cashier.settings.autoSwitchHint', null, '到点自动切换「正常营业」，落场自动转「休息中」')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="hrAuto" ${h.autoSwitch ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
            </div>
            <div style="width:400px;">
                <div class="module-title">${T('cashier.settings.linkSwitches', null, '联动开关')}</div>
                <div class="module-sub">${T('cashier.settings.linkHint', null, '状态变化后各端怎么反应')}</div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.offShowRest', null, '非营业时段扫码点餐显示「休息中」')}</div><div class="form-desc">${T('cashier.settings.offShowRestHint', null, '顾客能逛菜单、不能下单')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="hrOffRest" ${h.offShowRest ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.offlineAccept', null, '关店中暂停线上接单')}</div><div class="form-desc">${T('cashier.settings.offlineAcceptHint', null, '线上店铺同步挂出「休息中」，已接订单正常处理')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="hrOffAccept" ${h.offlineAccept ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.closeRemind', null, '关店前提醒未结订单')}</div><div class="form-desc">${T('cashier.settings.closeRemindHint', null, '切「关店中」时若还有在桌或待结的单，先弹确认')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="hrCloseRemind" ${h.closeRemind ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
                <div class="bottom-tip">${T('cashier.settings.hoursBottomTip', null, '堂食收银不受限：「关店中」只拦线上入口，收银机点单结账照常。')}</div>
            </div>
        </div>
    `;
}

function hourRow(s, i) {
    return `<div class="hour-row" data-idx="${i}">
        <b class="hr-name" contenteditable="true" spellcheck="false">${esc(s.name || T('cashier.settings.period', { number: i + 1 }, '时段 ' + (i + 1)))}</b>
        <input type="time" class="hr-start" value="${s.start}"> <span>${T('cashier.settings.to', null, '至')}</span> <input type="time" class="hr-end" value="${s.end}">
        <button class="btn-mini danger" onclick="delHour(${i})">${T('cashier.products.delete', null, '删除')}</button>
    </div>`;
}

function readHours() {
    const segs = [];
    document.querySelectorAll('#hoursList .hour-row').forEach(row => {
        segs.push({
            name: row.querySelector('.hr-name').textContent.trim() || T('cashier.settings.period', { number: 1 }, '时段'),
            start: row.querySelector('.hr-start').value || '10:00',
            end: row.querySelector('.hr-end').value || '22:00'
        });
    });
    return segs;
}

window.addHour = function () {
    const h = pos().hours;
    h.segments = readHours();
    if (h.segments.length >= 4) return;
    const number = h.segments.length + 1;
    h.segments.push({ name: T('cashier.settings.period', { number: number }, '时段 ' + number), start: '09:00', end: '21:00' });
    renderSection('hours');
};
window.delHour = function (i) {
    const h = pos().hours;
    h.segments = readHours();
    h.segments.splice(i, 1);
    renderSection('hours');
};

function hoursStatus() {
    const h = pos().hours;
    const segs = h.segments || [];
    const now = new Date();
    const n = now.getHours() * 60 + now.getMinutes();
    const toMin = t => { const [a, b] = (t || '0:0').split(':').map(Number); return a * 60 + (b || 0); };
    let open = false, next = null;
    segs.forEach(s => {
        const st = toMin(s.start), en = toMin(s.end);
        if (st <= en) {
            if (n >= st && n < en) open = true;
            else if (n < st && (next === null || st < next)) next = st;
        } else if (h.crossDay) {
            if (n >= st || n < en) open = true;
            else if (next === null || st < next) next = st;
        }
    });
    const fmt = m => String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
    return {
        open,
        nowText: fmt(n),
        nextText: (!open && next !== null)
            ? T('cashier.settings.autoOpen', { time: fmt(next) }, fmt(next) + ' 自动开')
            : ''
    };
}

// ============ 点单显示（设计稿 49） ============
const SAMPLE_DISHES = [
    { name: '小炒黄牛肉', price: 68, color: '#ff7a00', month: 326, stock: 12 },
    { name: '炭烤羊肉串', price: 45, color: '#e64340', month: 512, stock: 88 },
    { name: '油泼刀削面', price: 26, color: '#faad14', month: 208, stock: 6 },
    { name: '手撕包菜', price: 22, color: '#10b981', month: 154, stock: 40 },
    { name: '冰镇酸梅汤', price: 28, color: '#1677ff', month: 431, stock: 3 },
    { name: '红糖糍粑', price: 16, color: '#8b5cf6', month: 96, stock: 25 },
    { name: '扬州炒饭', price: 24, color: '#2f54eb', month: 187, stock: 0 },
    { name: '蒜蓉粉丝扇贝', price: 58, color: '#13c2c2', month: 265, stock: 52 }
];

function renderDisplay() {
    const d = pos().display || {};
    const sizeScale = { '大': 1.15, '中': 1, '小': 0.85 }[d.cardSize || '中'];
    const fontScale = { '大': 1.15, '中': 1, '小': 0.85 }[d.fontSize || '中'];
    const sizeLabel = v => ({
        '大': T('cashier.settings.sizeLarge', null, '大'),
        '中': T('cashier.settings.sizeMedium', null, '中'),
        '小': T('cashier.settings.sizeSmall', null, '小')
    }[v] || v);
    const layoutLabel = v => ({
        imgTop: T('cashier.settings.layoutImageTop', null, '图片在上'),
        imgLeft: T('cashier.settings.layoutImageLeft', null, '图片在左'),
        textOnly: T('cashier.settings.layoutTextOnly', null, '无图纯文字')
    }[v] || v);
    const cards = SAMPLE_DISHES.map(it => {
        let inner = '';
        if (d.cardLayout === 'imgTop') {
            inner = `<div class="pv-img" style="background:${it.color};height:${52 * sizeScale}px"></div><div class="pv-name" style="font-size:${13 * fontScale}px">${it.name}</div><div class="pv-price" style="font-size:${13 * fontScale}px">¥${it.price}</div>${d.showMonthSales ? `<div class="pv-sub" style="font-size:${10 * fontScale}px">${T('cashier.settings.monthSales', { count: it.month }, '月售 ' + it.month)}</div>` : ''}${d.showStock ? `<div class="pv-sub" style="font-size:${10 * fontScale}px">${T('cashier.settings.stockQty', { count: it.stock }, '库存 ' + it.stock)}</div>` : ''}`;
        } else if (d.cardLayout === 'imgLeft') {
            inner = `<div class="pv-row"><div class="pv-img" style="background:${it.color};width:${38 * sizeScale}px;height:${38 * sizeScale}px;flex-shrink:0"></div><div><div class="pv-name" style="font-size:${13 * fontScale}px">${it.name}</div><div class="pv-price" style="font-size:${13 * fontScale}px">¥${it.price}</div>${d.showMonthSales ? `<div class="pv-sub" style="font-size:${10 * fontScale}px">${T('cashier.settings.monthSales', { count: it.month }, '月售 ' + it.month)}</div>` : ''}${d.showStock ? `<div class="pv-sub" style="font-size:${10 * fontScale}px">${T('cashier.settings.stockQty', { count: it.stock }, '库存 ' + it.stock)}</div>` : ''}</div></div>`;
        } else {
            inner = `<div class="pv-name" style="font-size:${13 * fontScale}px">${it.name}</div><div class="pv-price" style="font-size:${13 * fontScale}px">¥${it.price}</div>${d.showMonthSales ? `<div class="pv-sub" style="font-size:${10 * fontScale}px">${T('cashier.settings.monthSales', { count: it.month }, '月售 ' + it.month)}</div>` : ''}${d.showStock ? `<div class="pv-sub" style="font-size:${10 * fontScale}px">${T('cashier.settings.stockQty', { count: it.stock }, '库存 ' + it.stock)}</div>` : ''}`;
        }
        return `<div class="pv-card ${d.cardLayout}" style="padding:${8 * sizeScale}px">${inner}</div>`;
    }).join('');
    return `
        <div style="display:flex;gap:20px;align-items:flex-start;">
            <div style="flex:1;">
                <div class="module-title">${T('cashier.settings.displayStyle', null, '卡片样式')}</div>
                <div class="module-sub">${T('cashier.settings.displayStyleHint', null, '只改显示，不改菜品数据；快餐建议「图在左」一屏放更多菜')}</div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.cardLayout', null, '卡片布局')}</div><div class="form-desc"></div></div>
                    <div class="form-control"><div class="segment" id="dpLayout">
                        <button data-v="imgTop" class="${d.cardLayout === 'imgTop' ? 'active' : ''}" onclick="segPick(this)">${T('cashier.settings.layoutImageTop', null, '图片在上')}</button>
                        <button data-v="imgLeft" class="${d.cardLayout === 'imgLeft' ? 'active' : ''}" onclick="segPick(this)">${T('cashier.settings.layoutImageLeft', null, '图片在左')}</button>
                        <button data-v="textOnly" class="${d.cardLayout === 'textOnly' ? 'active' : ''}" onclick="segPick(this)">${T('cashier.settings.layoutTextOnly', null, '无图纯文字')}</button>
                    </div></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.perRow', null, '每行卡片数')}</div><div class="form-desc">${T('cashier.settings.perRowHint', null, '菜多的店 5~6 个，一屏看得全')}</div></div>
                    <div class="form-control"><div class="segment" id="dpPerRow">${[3, 4, 5, 6].map(n => `<button data-v="${n}" class="${Number(d.perRow) === n ? 'active' : ''}" onclick="segPick(this)">${n}</button>`).join('')}</div></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.cardSize', null, '卡片大小')}</div><div class="form-desc">${T('cashier.settings.cardSizeHint', null, '大卡片适合立屏远距离操作')}</div></div>
                    <div class="form-control"><div class="segment" id="dpSize">${['大', '中', '小'].map(v => `<button data-v="${v}" class="${d.cardSize === v ? 'active' : ''}" onclick="segPick(this)">${sizeLabel(v)}</button>`).join('')}</div></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.fontSize', null, '字体大小')}</div><div class="form-desc">${T('cashier.settings.fontSizeHint', null, '菜名与价格字号同步缩放')}</div></div>
                    <div class="form-control"><div class="segment" id="dpFont">${['大', '中', '小'].map(v => `<button data-v="${v}" class="${d.fontSize === v ? 'active' : ''}" onclick="segPick(this)">${sizeLabel(v)}</button>`).join('')}</div></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.showMonthSales', null, '显示月售')}</div><div class="form-desc">${T('cashier.settings.showMonthSalesHint', null, '卡片角落显示「月售 326」')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="dpMonth" ${d.showMonthSales ? 'checked' : ''} onchange="previewDisplayChange()"><span class="slider"></span></label></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.showStock', null, '显示库存余量')}</div><div class="form-desc">${T('cashier.settings.showStockHint', null, '图片标角「剩 12」，沽清的菜自动置灰')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="dpStock" ${d.showStock ? 'checked' : ''} onchange="previewDisplayChange()"><span class="slider"></span></label></div>
                </div>
            </div>
            <div style="width:420px;">
                <div class="module-title">${T('cashier.settings.livePreview', null, '实时预览')}</div>
                <div class="module-sub">${T('cashier.settings.previewCurrent', {
                    layout: layoutLabel(d.cardLayout || 'imgTop'),
                    perRow: d.perRow || 4,
                    size: sizeLabel(d.cardSize || '中'),
                    font: sizeLabel(d.fontSize || '中')
                }, '当前预览')}</div>
                <div class="pv-screen">
                    <div class="pv-head">${T('cashier.settings.previewOrder', null, '点单')} <span>${T('cashier.settings.previewTable', null, 'A08 · 堂食 · 4 人')}</span></div>
                    <div class="pv-grid" style="grid-template-columns:repeat(${d.perRow || 4},1fr)">${cards}</div>
                </div>
            </div>
        </div>
    `;
}

function readDisplayDraft() {
    const seg = id => {
        const el = $(id);
        const b = el && el.querySelector('button.active');
        return b ? b.dataset.v : '';
    };
    const checked = id => {
        const el = $(id);
        return el ? !!el.checked : true;
    };
    return {
        cardLayout: seg('dpLayout') || 'imgTop',
        perRow: Math.max(3, Math.min(6, parseInt(seg('dpPerRow'), 10) || 4)),
        cardSize: seg('dpSize') || '中',
        fontSize: seg('dpFont') || '中',
        showMonthSales: checked('dpMonth'),
        showStock: checked('dpStock')
    };
}

window.previewDisplayChange = function () {
    if (currentSection !== 'display' || !data) return;
    data.pos = data.pos || {};
    data.pos.display = readDisplayDraft();
    renderSection('display');
};

// ============ 卡片管理（固定到首页最多 5 个 / 禁用整张卡片；存本机 localStorage） ============
let homeCardsSel = null;
let homeCardsDis = null;
function renderHomeCards() {
    if (!homeCardsSel) homeCardsSel = App.getHomeCards();
    if (!homeCardsDis) homeCardsDis = App.getDisabledCards();
    const chips = (window.APP_MODULES || []).map(m => {
        const dis = homeCardsDis.indexOf(m.page) >= 0;
        const locked = (App.CARD_LOCKED || []).indexOf(m.page) >= 0;
        const on = !dis && homeCardsSel.indexOf(m.page) >= 0;
        const cls = dis ? 'disabled' : (on ? 'on' : '');
        const tag = dis ? T('cashier.settings.disabled', null, '已禁用')
            : (on ? T('cashier.settings.pinned', null, '已固定') : '');
        return `<div class="hc-chip ${cls}" onclick="hcToggle('${m.page}')">
                <span class="hc-ico">${m.icon}</span>
                <span class="hc-name">${App.moduleTitle(m)}</span>
                ${tag ? `<span class="hc-tag">${tag}</span>` : ''}
                ${locked
                    ? '<span class="hc-lock">' + T('cashier.settings.systemRequired', null, '系统必需') + '</span>'
                    : `<button class="hc-dis-btn" onclick="event.stopPropagation();hcToggleDisable('${m.page}')">${dis
                        ? T('cashier.settings.enable', null, '启用')
                        : T('cashier.settings.disable', null, '禁用')}</button>`}
            </div>`;
    }).join('');
    const selCount = homeCardsSel.filter(p => homeCardsDis.indexOf(p) < 0).length;
    $('settingsPanel').innerHTML = `
        <div class="panel-header">
            <div class="panel-title">${T('cashier.settings.homeCardTitle', null, '卡片管理')}</div>
            <div class="panel-sub">${T('cashier.settings.homeCardHint', null, '点击卡片可固定 / 取消固定到首页（最多 5 个）；禁用后不再出现，随时可恢复。')}</div>
        </div>
        <div class="hc-count">${T('cashier.settings.homeCardPinnedCount', {
            pinned: '<b id="hcCount">' + selCount + '</b>',
            disabled: '<b>' + homeCardsDis.length + '</b>'
        }, '首页已固定 ' + selCount + ' / 5 · 已禁用 ' + homeCardsDis.length + ' 个')}</div>
        <div class="hc-grid">${chips}</div>
        <div class="hc-actions"><button class="btn-primary" onclick="hcSave()">${T('cashier.settings.homeCardSave', null, '保存')}</button></div>`;
}
window.hcToggle = function (page) {
    if (homeCardsDis.indexOf(page) >= 0) {
        App.toast(T('cashier.settings.cardDisabledSelect', null, '该卡片已禁用，请先点「启用」再固定到首页'), 'error');
        return;
    }
    const i = homeCardsSel.indexOf(page);
    if (i >= 0) homeCardsSel.splice(i, 1);
    else {
        if (homeCardsSel.length >= 5) { App.toast(T('cashier.settings.homeCardMax', null, '最多选择 5 个功能，请先取消一个再选'), 'error'); return; }
        homeCardsSel.push(page);
    }
    renderHomeCards();
};
// 禁用 / 启用整张卡片（立即生效）
window.hcToggleDisable = function (page) {
    const m = (window.APP_MODULES || []).find(x => x.page === page);
    const name = m ? App.moduleTitle(m) : page;
    const i = homeCardsDis.indexOf(page);
    if (i >= 0) {
        // 启用：回到「更多」页（如需上首页再点一下卡片）
        homeCardsDis.splice(i, 1);
        App.setDisabledCards(homeCardsDis);
        renderHomeCards();
        App.toast(T('cashier.settings.cardEnabled', { name: name }, '已启用「' + name + '」，已回到「更多」页面'), 'success');
    } else {
        if (!confirm(T('cashier.settings.cardDisableConfirm', { name: name },
            '确定禁用「' + name + '」吗？禁用后该卡片不再出现在首页和「更多」里，随时可以再启用。'))) return;
        const wasPinned = homeCardsSel.indexOf(page) >= 0;
        homeCardsDis.push(page);
        if (wasPinned) homeCardsSel.splice(homeCardsSel.indexOf(page), 1); // 同时取消首页固定，避免计数与上限错乱
        App.setDisabledCards(homeCardsDis);
        App.setHomeCards(homeCardsSel);
        renderHomeCards();
        App.toast(T('cashier.settings.cardDisabled', {
            name: name,
            pinned: wasPinned ? T('cashier.settings.removedFromHome', null, '，并已从首页移除') : ''
        }, '已禁用「' + name + '」' + (wasPinned ? '，并已从首页移除' : '') + '，可随时点「启用」恢复'), 'success');
    }
};
window.hcSave = function () {
    App.setHomeCards(homeCardsSel);
    App.setDisabledCards(homeCardsDis);
    App.toast(T('cashier.settings.homeCardSaved', null, '已保存，回到首页即可看到新卡片'), 'success');
};

function renderPayment() {
    const list = data.payments || [];
    return `
        <div class="module-title">${T('cashier.settings.paymentTitle', null, '支付方式自定义')}</div>
        <div class="module-sub">${T('cashier.settings.paymentHint', {
            total: list.length,
            open: list.filter(p => p.openToCustomer).length
        }, '共 ' + list.length + ' 种 · 对顾客开放 ' + list.filter(p => p.openToCustomer).length + ' 种 · 启用后出现在结账页')}</div>
        <div class="card-block">
            ${list.map(p => `
                <div class="pay-row">
                    <div class="pay-info">
                        <div class="pay-name">${esc(p.name)}${p.isCustom ? '<span class="custom-tag">' + T('cashier.settings.custom', null, '自定义') + '</span>' : ''}</div>
                        <div class="pay-desc">${esc(p.remark || p.type)}</div>
                    </div>
                    <div class="pay-col ${p.countInCash ? 'green' : ''}">${p.countInCash
                        ? T('cashier.settings.countCash', null, '计入交班现金')
                        : T('cashier.settings.noReconcile', null, '不参与对账')}</div>
                    <div class="pay-col">
                        <span class="status-tag ${p.openToCustomer ? 'opened' : 'front'}">${p.openToCustomer
                            ? T('cashier.settings.openCustomer', null, '对顾客开放')
                            : T('cashier.settings.frontOnly', null, '仅前台')}</span>
                    </div>
                    <div class="pay-col" style="width:150px;display:flex;align-items:center;gap:6px;">
                        <span style="font-size:12px;color:#999;">${T('cashier.settings.enable', null, '启用')}</span>
                        <label class="switch"><input type="checkbox" ${p.enabled ? 'checked' : ''} onchange="togglePayment(${p.id},'enabled',this.checked)"><span class="slider"></span></label>
                    </div>
                    <div class="pay-col" style="width:170px;display:flex;align-items:center;gap:6px;">
                        <span style="font-size:12px;color:#999;">${T('cashier.settings.openCustomer', null, '对顾客开放')}</span>
                        <label class="switch"><input type="checkbox" ${p.openToCustomer ? 'checked' : ''} onchange="togglePayment(${p.id},'openToCustomer',this.checked)"><span class="slider"></span></label>
                    </div>
                </div>
            `).join('')}
        </div>
        <div class="bottom-tip">${T('cashier.settings.paymentBottomTip', null, '「计入交班现金」只勾现金类；「对顾客开放」决定是否出现在扫码点餐里。')}</div>
    `;
}

window.togglePayment = function (id, field, value) {
    App.post({
        action: 'paymentToggle',
        data: { id, field, value, operatorNo: App.operatorNo(), operatorName: App.operatorName() }
    });
};

// ============ 服务费（沿用真实实现） ============
let serviceFeeCfg = null;
let serviceFeeLoading = false;

function renderServiceFee() {
    const panel = $('settingsPanel');
    if (!serviceFeeCfg && !serviceFeeLoading) {
        serviceFeeLoading = true;
        App.post({ action: 'serviceFeeGet', data: {} });
    }
    if (!serviceFeeCfg) {
        panel.innerHTML = '<div class="module-title">' + T('cashier.settings.servicefee', null, '服务费') +
            '</div><div class="module-sub">' + T('cashier.settings.serviceLoading', null, '正在读取本店服务费配置…') + '</div>';
        return;
    }
    const c = serviceFeeCfg;
    const segBtn = (m, label) => `<button data-m="${m}" class="${c.mode === m ? 'active' : ''}" onclick="sfSetMode('${m}')">${label}</button>`;
    panel.innerHTML = `
        <div class="module-title">${T('cashier.settings.servicefee', null, '服务费')}</div>
        <div class="module-sub">${T('cashier.settings.serviceSubtitle', null, '结账时在「菜品小计 − 优惠」基础上自动加收，收银员可临时调整或免收')}</div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.serviceMode', null, '计费方式')}</div><div class="form-desc">${T('cashier.settings.serviceModeHint', null, '按比例、按人头或每单固定金额')}</div></div>
            <div class="form-control"><div class="segment">
                ${segBtn('不收', T('cashier.settings.serviceNoCharge', null, '不收'))}
                ${segBtn('比例', T('cashier.settings.serviceRateMode', null, '按比例'))}
                ${segBtn('人头', T('cashier.settings.servicePerMode', null, '按人头'))}
                ${segBtn('固定', T('cashier.settings.serviceFixedMode', null, '固定金额'))}
            </div></div>
        </div>
        <div class="form-row-item" id="sfRateRow" ${c.mode === '比例' ? '' : 'hidden'}>
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.serviceRate', null, '服务费率')}</div><div class="form-desc">${T('cashier.settings.serviceRateHint', null, '按菜品小计的百分比加收，常见 10%')}</div></div>
            <div class="form-control"><input type="number" id="sfRate" min="0" max="100" step="0.5" value="${c.ratePercent}"> %</div>
        </div>
        <div class="form-row-item" id="sfPerRow" ${c.mode === '人头' ? '' : 'hidden'}>
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.servicePerPerson', null, '每位茶位费')}</div><div class="form-desc">${T('cashier.settings.servicePerPersonHint', null, '按就餐人数收取，如 ¥2/位')}</div></div>
            <div class="form-control"><input type="number" id="sfPer" min="0" step="0.5" value="${c.perPerson}"> ${T('cashier.settings.perPersonUnit', null, '元/人')}</div>
        </div>
        <div class="form-row-item" id="sfFixedRow" ${c.mode === '固定' ? '' : 'hidden'}>
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.serviceFixed', null, '每单固定服务费')}</div><div class="form-desc">${T('cashier.settings.serviceFixedHint', null, '不论人数与金额，每单加收固定金额')}</div></div>
            <div class="form-control"><input type="number" id="sfFixed" min="0" step="0.5" value="${c.fixedAmount}"> ${T('cashier.settings.perOrderUnit', null, '元/单')}</div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.serviceMin', null, '最低消费门槛')}</div><div class="form-desc">${T('cashier.settings.serviceMinHint', null, '菜品小计达到该金额才收服务费，0 = 不限')}</div></div>
            <div class="form-control"><input type="number" id="sfMin" min="0" step="1" value="${c.minConsume}"> ${T('cashier.settings.currencyUnit', null, '元')}</div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.serviceAuto', null, '结账自动加收')}</div><div class="form-desc">${T('cashier.settings.serviceAutoHint', null, '关闭后结账页服务费默认为 0，收银员可手动添加')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="sfAuto" ${c.autoEnabled ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-actions" style="margin-top:16px">
            <button class="btn-primary" onclick="saveServiceFee()">✓ ${T('cashier.settings.saveService', null, '保存服务费设置')}</button>
        </div>`;
}
function sfSetMode(m) {
    if (!serviceFeeCfg) return;
    serviceFeeCfg.mode = m;
    renderServiceFee();
}
function saveServiceFee() {
    const g = id => document.getElementById(id);
    const dat = {
        mode: serviceFeeCfg.mode,
        ratePercent: parseFloat(g('sfRate') && g('sfRate').value) || 0,
        perPerson: parseFloat(g('sfPer') && g('sfPer').value) || 0,
        fixedAmount: parseFloat(g('sfFixed') && g('sfFixed').value) || 0,
        minConsume: parseFloat(g('sfMin') && g('sfMin').value) || 0,
        autoEnabled: !!(g('sfAuto') && g('sfAuto').checked),
        operatorNo: App.operatorNo()
    };
    App.post({ action: 'serviceFeeSave', data: dat });
}
function onServiceFeeConfig(d) {
    serviceFeeLoading = false;
    if (d && d.success !== false && d.data) {
        serviceFeeCfg = d.data;
    } else {
        serviceFeeCfg = { mode: '不收', ratePercent: 10, perPerson: 0, fixedAmount: 0, minConsume: 0, autoEnabled: true };
        if (currentSection === 'servicefee') App.toast((d && d.message) || T('cashier.settings.serviceLoadFailed', null, '读取服务费配置失败，已显示默认值'), 'warn');
    }
    if (currentSection === 'servicefee') renderServiceFee();
}
function onServiceFeeSaved(d) {
    if (d && d.success) App.toast(d.message || T('cashier.settings.serviceSaved', null, '服务费设置已保存'), 'success');
    else App.toast((d && d.message) || T('cashier.settings.saveFailed', null, '保存失败'), 'error');
}

// ============ 打印设置 / 账号与权限：跳转真实页 ============
function renderJump(title, desc, page) {
    return `
        <div class="module-title">${title}</div>
        <div class="module-sub">${T('cashier.settings.independentPage', null, '该功能已有独立管理页面')}</div>
        <div class="jump-card">
            <div class="jc-icon">${page === 'printer' ? '🖨️' : '👤'}</div>
            <div class="jc-main"><b>${title}</b><small>${desc}</small></div>
            <button class="btn-primary" onclick="openPage('${page}')">${T('cashier.settings.openPage', { title: title }, '打开' + title)}</button>
        </div>
    `;
}
window.openPage = function (page) { App.post({ action: 'navigate', page }); };

// ============ 系统升级（真实：查清单 → 下载 → 校验 → 调 upgrade.ps1 安装） ============
function renderUpgrade() {
    const u = pos().upgrade || {};
    const cur = updateState.current || (device && device.appVersion) || '—';
    const pct = updateState.percent;
    const latest = updateState.latest || '';
    let banner = '';

    if (updateState.phase) {
        const phaseText = {
            check: T('cashier.settings.phaseCheck', null, '正在检查最新版本…'),
            download: T('cashier.settings.phaseDownload', null, '正在下载安装包…'),
            verify: T('cashier.settings.phaseVerify', null, '正在校验安装包…'),
            install: T('cashier.settings.phaseInstall', null, '正在安装，收银机会自动重启…')
        }[updateState.phase] || updateState.message || T('cashier.settings.upgrading', null, '正在升级…');
        banner = `
        <div class="up-banner busy">
            <span class="up-ico">⬇</span>
            <div style="flex:1;">
                <div class="up-t">${esc(phaseText)}</div>
                <div class="up-s">${pct >= 0
                    ? T('cashier.settings.downloadPercent', { percent: pct }, '已下载 ' + pct + '% · 请勿关闭程序或断电')
                    : T('cashier.settings.doNotClose', null, '请勿关闭程序或断电')}</div>
                ${pct >= 0 ? `<div class="up-bar"><i style="width:${pct}%"></i></div>` : ''}
            </div>
        </div>`;
    } else if (updateState.loading) {
        banner = `
        <div class="up-banner busy">
            <span class="up-ico">⟳</span>
            <div style="flex:1;">
                <div class="up-t">${T('cashier.settings.checkingTitle', null, '正在检查最新版本…')}</div>
                <div class="up-s">${T('cashier.settings.connectingServer', null, '正在连接升级服务器')}</div>
            </div>
        </div>`;
    } else if (updateState.error) {
        banner = `
        <div class="up-banner error">
            <span class="up-ico">!</span>
            <div style="flex:1;">
                <div class="up-t">${T('cashier.settings.checkUpdateFailed', null, '检查更新失败')}</div>
                <div class="up-s">${esc(updateState.error)}</div>
            </div>
            <button class="btn-ghost" onclick="checkUpdate(true)">⟳ ${T('cashier.settings.retry', null, '重试')}</button>
        </div>`;
    } else if (updateState.hasUpdate && updateState.canApply) {
        banner = `
        <div class="up-banner new">
            <span class="up-ico">🎉</span>
            <div style="flex:1;">
                <div class="up-t">${T('cashier.settings.foundVersion', { version: esc(latest) }, '发现新版本 v' + esc(latest))}</div>
                <div class="up-s">${T('cashier.settings.currentRelease', {
                    current: esc(cur),
                    released: updateState.releasedAt
                        ? T('cashier.settings.releasedAt', { date: esc(updateState.releasedAt) }, ' · 发布于 ' + esc(updateState.releasedAt))
                        : ''
                }, '当前 v' + esc(cur))}</div>
            </div>
            <button class="btn-primary" onclick="startUpdate()">${T('cashier.settings.upgradeNow', null, '立即升级')}</button>
        </div>`;
    } else if (updateState.hasUpdate && !updateState.canApply) {
        banner = `
        <div class="up-banner warn">
            <span class="up-ico">!</span>
            <div style="flex:1;">
                <div class="up-t">${T('cashier.settings.cannotAuto', { version: esc(latest) }, '有新版本 v' + esc(latest) + '，但这台机器不能一键升级')}</div>
                <div class="up-s">${esc(updateState.blockReason || T('cashier.settings.downloadFull', null, '请下载完整安装包升级'))}</div>
            </div>
            <button class="btn-ghost" onclick="checkUpdate(true)">⟳ ${T('cashier.settings.recheck', null, '重新检查')}</button>
        </div>`;
    } else {
        banner = `
        <div class="up-banner ok">
            <span class="up-ico">✓</span>
            <div style="flex:1;">
                <div class="up-t">${T('cashier.settings.latestTitle', { version: esc(cur) }, '当前已是最新版本 v' + esc(cur))}</div>
                <div class="up-s">${T('cashier.settings.latestHint', null, '有新版本时这里会自动提醒，点一下就能升级')}</div>
            </div>
            <button class="btn-ghost" onclick="checkUpdate(true)">⟳ ${T('cashier.settings.checkNow', null, '立即检查')}</button>
        </div>`;
    }

    const notes = (updateState.notes || []).map(n => `<li>${esc(n)}</li>`).join('');

    return `
        <div class="module-title">${T('cashier.settings.versionUpdate', null, '版本更新')}</div>
        <div class="module-sub">${T('cashier.settings.versionUpdateHint', null, '进入本页会自动检查；有新版本时左侧菜单亮红点')}</div>
        ${banner}

        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.autoCheck', null, '自动检查更新')}</div><div class="form-desc">${T('cashier.settings.autoCheckHint', null, '每次打开设置页自动查一次；关闭后只能手动点「立即检查」')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="upAutoCheck" ${u.autoCheck !== false ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.backupBefore', null, '升级前自动备份')}</div><div class="form-desc">${T('cashier.settings.backupBeforeHint', null, '升级前备份门店后端地址和旧版本文件，可回滚')}</div></div>
            <div class="form-control"><span class="status-tag opened">${T('cashier.settings.alwaysOn', null, '始终开启')}</span></div>
        </div>

        <div class="module-title" style="margin-top:30px;">${T('cashier.settings.changelog', null, '更新内容')}</div>
        <div class="module-sub">${T('cashier.settings.changelogHint', null, '升级包附带说明，出问题好对照版本')}</div>
        <div class="changelog">
            <div class="cl-item"><span class="cl-tag current">${T('cashier.settings.currentTag', null, '当前')}</span><b>v${esc(cur)}</b><span class="cl-date">${esc(updateState.releasedAt || '')}</span>
                <div class="cl-desc">${notes ? '<ul class="up-notes">' + notes + '</ul>' : T('cashier.settings.noNotes', null, '暂无新版本说明')}</div>
            </div>
        </div>
    `;
}

// ============ 数据与同步（设计稿 44） ============
function renderSync() {
    const s = pos().sync || {};
    const st = data.stats || {};
    const online = App.netState === 'online';
    return `
        <div class="module-title">${T('cashier.settings.syncTitle', null, '同步策略')}</div>
        <div class="module-sub">${T('cashier.settings.syncHint', null, '本地优先：断网照常收银，联网后自动补齐')}</div>
        <div class="sync-banner ${online ? 'ok' : 'warn'}">
            <span style="font-size:24px;">${online ? '☁️' : '🔌'}</span>
            <div style="flex:1;">
                <div style="font-weight:600;">${online ? T('cashier.settings.syncedCloud', null, '数据已同步至云端') : T('cashier.settings.offlineLocal', null, '当前离线 · 数据保存在本机')}</div>
                <div style="font-size:13px;${online ? 'color:#1677ff' : 'color:#d46b08'};margin-top:4px;">${online ? T('cashier.settings.realtimeWrite', null, '收银数据实时写入门店服务 · 老板助手可实时看账') : T('cashier.settings.autoUpload', null, '恢复联网后自动补传')}</div>
            </div>
            <button class="btn-primary" onclick="syncNow()">⟳ ${T('cashier.settings.syncNow', null, '立即同步')}</button>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.autoSync', null, '自动同步')}</div><div class="form-desc">${T('cashier.settings.autoSyncHint', null, '关闭后订单只存在本机，老板助手看不到实时账')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="syAuto" ${s.auto ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.syncFrequency', null, '同步频率')}</div><div class="form-desc">${T('cashier.settings.syncFrequencyHint', null, '实时最及时；店内网差可降为每 5 分钟批量传')}</div></div>
            <div class="form-control"><div class="segment" id="syFreq">${[
                ['实时', T('cashier.settings.realtime', null, '实时')],
                ['5 分钟', T('cashier.settings.fiveMinutes', null, '5 分钟')]
            ].map(([v, label]) => `<button data-v="${v}" class="${(s.freq || '实时') === v ? 'active' : ''}" onclick="segPick(this)">${label}</button>`).join('')}</div></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.wifiImages', null, '仅 WiFi 下同步图片')}</div><div class="form-desc">${T('cashier.settings.wifiImagesHint', null, '菜品图等大文件不走 4G 备份链路，省流量')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="syWifi" ${s.wifiOnly ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.offlineOrders', null, '离线订单本地保存')}</div><div class="form-desc">${T('cashier.settings.offlineOrdersHint', null, '断网期间的单据存本机，恢复联网自动补传')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="syOffline" ${s.offlineSave ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.retryUpload', null, '补传失败重试')}</div><div class="form-desc">${T('cashier.settings.retryUploadHint', null, '网络抖动导致失败时自动重试，超限提醒店长')}</div></div>
            <div class="form-control"><input type="number" id="syRetry" min="1" max="10" value="${s.retry ?? 3}"> ${T('cashier.settings.timesUnit', null, '次')}</div>
        </div>

        <div class="module-title" style="margin-top:30px;">${T('cashier.settings.backupRestore', null, '备份与恢复')}</div>
        <div class="module-sub">${T('cashier.settings.backupRestoreHint', null, '云端一份、本地一份，双保险')}</div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.autoBackup', null, '本地自动备份')}</div><div class="form-desc">${T('cashier.settings.autoBackupHint', null, '每日打烊后在本机留一份完整数据副本')}</div></div>
            <div class="form-control"><label class="switch"><input type="checkbox" id="syBak" ${s.autoBak !== false ? 'checked' : ''}><span class="slider"></span></label></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.keepDuration', null, '备份保留时长')}</div><div class="form-desc">${T('cashier.settings.keepDurationHint', null, '超期自动清理旧备份，防止占满硬盘')}</div></div>
            <div class="form-control"><div class="segment" id="syKeep">${[7, 15, 30].map(v => `<button data-v="${v}" class="${Number(s.keepDays || 15) === v ? 'active' : ''}" onclick="segPick(this)">${T('cashier.settings.daysUnit', { count: v }, v + ' 天')}</button>`).join('')}</div></div>
        </div>
        <div class="form-row-item">
            <div class="form-label-block"><div class="form-label">${T('cashier.settings.exportBackup', null, '导出备份')}</div><div class="form-desc">${T('cashier.settings.exportBackupHint', null, '换机 / 送修前手动导一份，含全部门店设置')}</div></div>
            <div class="form-control"><button class="btn-ghost" onclick="exportBackup()">💾 ${T('cashier.settings.exportBackupAction', null, '导出备份')}</button></div>
        </div>

        <div class="stats-card">
            <b>${T('cashier.settings.localOverview', null, '本机数据概况')}</b>
            <div class="sc-row">
                <span>${T('cashier.settings.productsCount', { count: st.products ?? '—' }, '菜品 ' + (st.products ?? '—'))}</span>
                <span>${T('cashier.settings.membersCount', { count: st.members ?? '—' }, '会员 ' + (st.members ?? '—'))}</span>
                <span>${T('cashier.settings.ordersCount', { count: st.orders ?? '—' }, '历史订单 ' + (st.orders ?? '—'))}</span>
                <span>${T('cashier.settings.localUsage', { size: device ? device.cacheSize + ' MB' : T('cashier.settings.counting', null, '统计中') }, '本机占用 ' + (device ? device.cacheSize + ' MB' : '统计中'))}</span>
            </div>
        </div>
    `;
}

window.syncNow = function () {
    App.post({ action: 'loadAllSettings', data: {} });
    App.toast(T('cashier.settings.syncedToast', null, '已重新同步门店数据'), 'success');
};

window.exportBackup = function () {
    const blob = new Blob([JSON.stringify({ exportedAt: new Date().toISOString(), data, device }, null, 2)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'lishoufu-backup-' + new Date().toISOString().slice(0, 10) + '.json';
    a.click();
    App.toast(T('cashier.settings.backupExported', null, '备份已导出'), 'success');
};

// ============ 版本与续费（设计稿 51 + 71） ============
function renderLicense() {
    const l = pos().license || {};
    const trial = l.edition === '试用版';
    const editionLabel = value => {
        if (value === '试用版') return T('cashier.settings.trialEdition', null, '试用版');
        if (value === '终身版') return T('cashier.settings.lifetime', null, '终身版');
        return value || T('cashier.settings.trialEdition', null, '试用版');
    };
    return `
        <div class="lic-banner">
            <div class="lic-icon">👑</div>
            <div class="lic-main">
                <div class="lic-title">${esc(editionLabel(l.edition))} <span class="status-tag opened">${l.activated
                    ? T('cashier.settings.activatedForever', null, '已激活 · 永久有效')
                    : T('cashier.settings.notActivated', null, '未激活')}</span></div>
                <div class="lic-sub">${T('cashier.settings.licensedStore', { shop: '<b>' + esc((data.shop && data.shop.shop_name) || '') + '</b>' }, '授权门店')} · ${T('cashier.settings.deviceNo', { device: '<b>' + esc(l.deviceNo || (device && device.sn) || '') + '</b>' }, '设备号')} · ${T('cashier.settings.licenseTime', { time: esc(l.activatedAt || '') }, '授权时间')}</div>
            </div>
            <div class="lic-right">${T('cashier.settings.remaining', null, '剩余可用')}<b>${l.activated
                ? T('cashier.settings.unlimited', null, '不限期') : '—'}</b></div>
        </div>
        <div style="display:flex;gap:20px;margin-top:20px;align-items:flex-start;">
            <div style="flex:1;">
                <div class="module-title">${T('cashier.settings.compareUpgrade', null, '版本对比与升级')}</div>
                <div class="module-sub">${T('cashier.settings.compareHint', null, '当前版本的功能边界一眼看全，升级只在这里发生')}</div>
                <div class="plan-grid">
                    <div class="plan-card ${trial ? '' : 'current'}">
                        <div class="pc-head">${T('cashier.settings.trialEdition', null, '试用版')} <span class="pc-tag">${T('cashier.settings.trial30', null, '30 天')}</span></div>
                        <div class="pc-item">${T('cashier.settings.allTrial', null, '全部功能可用')}</div>
                        <div class="pc-item dim">${T('cashier.settings.trialExpiredLimit', null, '到期后仅可查看与交接班')}</div>
                        <div class="pc-item dim">${T('cashier.settings.trialKeepsData', null, '不锁数据、不清除历史订单')}</div>
                        <div class="pc-fit dim">${T('cashier.settings.trialFit', null, '适合：新店试机、临时门店')}</div>
                    </div>
                    <div class="plan-card current">
                        <div class="pc-head">${T('cashier.settings.lifetime', null, '终身版')} <span class="status-tag opened">${T('cashier.settings.current', null, '当前')}</span></div>
                        <div class="pc-item">${T('cashier.settings.allForever', null, '全部功能永久可用')}</div>
                        <div class="pc-item">${T('cashier.settings.freeUpgrade', null, '含后续版本免费升级')}</div>
                        <div class="pc-item">${T('cashier.settings.remoteInstall', null, '含 1 次远程装机指导')}</div>
                        <div class="pc-fit">${T('cashier.settings.lifetimeFit', null, '适合：长期经营门店')}</div>
                    </div>
                </div>
                <div class="module-title" style="margin-top:24px;">${T('cashier.settings.openedModules', null, '已开通模块')}</div>
                <div class="module-grid">
                    ${[
                        T('cashier.settings.qrOrder', null, '扫码点餐'),
                        T('cashier.settings.membersTopup', null, '会员与储值'),
                        T('cashier.settings.stockTitle', null, '库存管理'),
                        T('cashier.settings.language', null, '多语言'),
                        T('cashier.settings.offlineSync', null, '离线补传'),
                        T('cashier.settings.kitchenPrint', null, '档口厨打'),
                        T('cashier.settings.reservations', null, '订金预订'),
                        T('cashier.settings.pickup', null, '叫号取餐')
                    ].map(m => `<span class="mg-item on">✓ ${m}</span>`).join('')}
                    <span class="mg-item">🔒 ${T('cashier.settings.chainLocked', null, '连锁总部（未开）')}</span>
                </div>
            </div>
            <div style="width:420px;">
                <div class="module-title">${T('cashier.settings.expiryReminder', null, '到期与续费提醒')}</div>
                <div class="module-sub">${T('cashier.settings.expiryReminderHint', null, '试用版剩余不足 7 天时，每天首次登录弹一次')}</div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.remindBefore', null, '到期前提醒')}</div><div class="form-desc">${T('cashier.settings.remindBeforeHint', null, '剩余 7/3/1 天各提醒一次')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="lcRemind" ${l.remindExpire ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.restrictAfter', null, '到期后限制')}</div><div class="form-desc">${T('cashier.settings.restrictAfterHint', null, '停止下单与结账，保留查询与交接班')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="lcRestrict" ${l.expireRestrict ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
                <div class="form-row-item">
                    <div class="form-label-block"><div class="form-label">${T('cashier.settings.autoRestore', null, '续费后自动恢复')}</div><div class="form-desc">${T('cashier.settings.autoRestoreHint', null, '无需重装，数据完整保留')}</div></div>
                    <div class="form-control"><label class="switch"><input type="checkbox" id="lcRestore" ${l.renewRestore ? 'checked' : ''}><span class="slider"></span></label></div>
                </div>
                <div class="module-title" style="margin-top:24px;">${T('cashier.settings.supportBusiness', null, '客服与商务')}</div>
                <div class="contact-block">
                    <div class="ct-row"><span class="ct-icon">📞</span><div><small>${T('cashier.settings.hotline', null, '服务热线（7×24）')}</small><b>400-000-0000</b></div></div>
                    <div class="ct-row"><span class="ct-icon">🤝</span><div><small>${T('cashier.settings.businessCoop', null, '商务合作（渠道 / 连锁）')}</small><b>400-000-0001</b></div></div>
                    <div class="ct-row"><span class="ct-icon">💬</span><div><small>${T('cashier.settings.onlineSupport', null, '在线客服 · 企业微信')}</small><b>${T('cashier.settings.supportHours', null, '扫码添加 · 工作日 9:00-21:00')}</b></div></div>
                </div>
                <div class="bottom-tip">${T('cashier.settings.supportWarning', null, '联系电话由厂商维护，门店不可编辑。')}</div>
            </div>
        </div>
        <div style="display:flex;justify-content:flex-end;margin-top:24px;">
            <button class="btn-primary" style="padding:12px 30px;" onclick="openRenew()">⟳ ${T('cashier.settings.renewNow', null, '立即续费 / 升级')}</button>
        </div>
    `;
}

// ---- 续费弹窗 ----
const PLANS = {
    year: { nameKey: 'planYear', origin: 1280, discount: 200 },
    life: { nameKey: 'planLife', origin: 3980, discount: 400 },
    trial: { nameKey: 'planTrial', origin: 0, discount: 0 }
};

window.openRenew = function () { pickPlan(renewPlan || 'life'); $('renewMask').hidden = false; };
window.closeRenew = function () { $('renewMask').hidden = true; };
window.pickPlan = function (p) {
    renewPlan = p;
    document.querySelectorAll('.plan-pick').forEach(el => el.classList.toggle('selected', el.dataset.plan === p));
    const cfg = PLANS[p];
    $('prName').textContent = T('cashier.settings.' + cfg.nameKey, null,
        cfg.nameKey === 'planYear' ? '套餐原价（年费版）' : cfg.nameKey === 'planLife' ? '套餐原价（终身版）' : '续费 30 天试用');
    $('prOrigin').textContent = '¥' + money(cfg.origin);
    $('prDiscount').textContent = cfg.discount ? '- ¥' + money(cfg.discount) : '—';
    const total = Math.max(0, cfg.origin - cfg.discount);
    $('prTotal').textContent = '¥' + money(total);
    $('qrAmount').textContent = '¥' + money(total);
};
window.confirmRenew = function () {
    App.toast(T('cashier.settings.renewDemo', null, '演示环境未接入在线支付，请联系服务热线完成续费'), 'warn');
    closeRenew();
};

// ============ 关于本机（设计稿 45，C# 实时数据） ============
function renderAbout() {
    if (!device) return '<div class="module-title">' + T('cashier.settings.about', null, '关于本机') +
        '</div><div class="module-sub">' + T('cashier.settings.readingDevice', null, '正在读取本机信息…') + '</div>';
    return `
        <div style="display:flex;gap:20px;align-items:flex-start;">
            <div style="flex:1;">
                <div class="module-title">${T('cashier.settings.deviceProfile', null, '设备档案')}</div>
                <div class="module-sub">${T('cashier.settings.deviceProfileHint', null, '报修与远程协助时，客服按这页逐项核对')}</div>
                <div class="about-row"><span>${T('cashier.settings.deviceSn', null, '设备编号 SN')}</span><b>${esc(device.sn || '—')}</b><button class="btn-mini" onclick="copyText('${esc(device.sn || '')}')">${T('cashier.settings.copy', null, '复制')}</button></div>
                <div class="about-row"><span>${T('cashier.settings.deviceModel', null, '设备型号')}</span><b>${esc(device.model || T('cashier.settings.defaultPos', null, '立收富 POS 收银机'))}</b></div>
                <div class="about-row"><span>${T('cashier.settings.osVersion', null, '系统版本')}</span><b>${esc(device.osVersion || '—')}</b></div>
                <div class="about-row"><span>${T('cashier.settings.appVersion', null, '软件版本')}</span><b>v${esc(device.appVersion || '—')}（${T('cashier.settings.stableChannel', null, '稳定版通道')}）</b></div>
                <div class="about-row"><span>${T('cashier.settings.resolution', null, '屏幕分辨率')}</span><b>${esc(device.resolution || '—')}</b></div>
                <div class="about-row"><span>${T('cashier.settings.memory', null, '运行内存')}</span><b>${esc(device.ram || '—')}</b></div>
                <div class="about-row"><span>${T('cashier.settings.localIp', null, '本机 IP')}</span><b>${esc(device.ip || '—')}${device.connection ? '（' + esc(device.connection) + '）' : ''}</b> ${device.online === '在线' ? '<span class="status-tag opened">' + T('cashier.settings.online', null, '在线') + '</span>' : '<span class="status-tag closed">' + T('cashier.settings.offline', null, '离线') + '</span>'}</div>
                <div class="about-row"><span>${T('cashier.settings.storeCode', null, '门店编码')}</span><b>${esc(device.shopCode || '')}</b></div>
                <div class="about-row" style="display:block;">
                    <span>${T('cashier.settings.storage', null, '存储空间')}</span><b style="margin-left:10px;">${esc(device.disk || '—')}</b>
                </div>
            </div>
            <div style="width:420px;">
                <div class="module-title">${T('cashier.settings.serviceLicense', null, '服务与授权')}</div>
                <div class="module-sub">${T('cashier.settings.serviceLicenseHint', null, '授权信息与服务入口')}</div>
                <div class="about-row"><span>${T('cashier.settings.licensedStoreShort', null, '授权门店')}</span><b>${esc((data.shop && data.shop.shop_name) || '—')}</b></div>
                <div class="about-row"><span>${T('cashier.settings.serviceValidity', null, '服务有效期')}</span><b>${T('cashier.settings.longTerm', null, '长期有效')}</b></div>
                <div class="about-row"><span>${T('cashier.settings.provider', null, '服务商')}</span><b>${T('cashier.settings.providerName', null, '立收富科技')}</b></div>
                <div class="about-row"><span>${T('cashier.settings.supportPhone', null, '客服热线')}</span><b>400-000-0000</b><button class="btn-mini" onclick="App.toast('${esc(T('cashier.settings.callTip', null, '请在手机上拨打 400-000-0000'))}', 'info')">${T('cashier.settings.callNow', null, '一键拨号')}</button></div>
                <div class="about-row"><span>${T('cashier.settings.serviceTime', null, '服务时间')}</span><b>${T('cashier.settings.serviceTimeValue', null, '7 × 24 小时 · 饭口加急通道')}</b></div>
                <div class="about-row"><span>${T('cashier.settings.licenseRenew', null, '版本与续费')}</span><b></b><button class="btn-mini" onclick="switchTo('license')">${T('cashier.settings.view', null, '前往查看')}</button></div>
            </div>
        </div>
    `;
}

window.copyText = function (t) {
    if (navigator.clipboard) navigator.clipboard.writeText(t).then(() => App.toast(T('cashier.settings.copied', null, '已复制'), 'success'));
    else App.toast(t, 'info');
};
window.switchTo = function (sec) {
    const el = document.querySelector('.menu-item[data-section="' + sec + '"]');
    if (el) switchSection(el);
};

// ============ 资质上传（base64 → product/upload-image，保存时写入 logo_path 等） ============
// 后端只回相对路径（uploads/products/...），入库时保持相对；展示时用 App.imgUrl() 补基址。
// 接口地址交给 App.getApiBase() 解析（由 C# 宿主注入），不再写死 localhost。
window.uploadQual = function (input, kind) {
    const file = input.files && input.files[0];
    if (!file) return;
    if (file.size > 2 * 1024 * 1024) { App.toast(T('cashier.settings.uploadTooLarge', null, '图片不能超过 2MB'), 'warn'); input.value = ''; return; }
    const reader = new FileReader();
    reader.onload = function () {
        fetch(App.getApiBase() + '/index.php?r=product/upload-image', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Locale': App.getLocale() },
            body: JSON.stringify({ base64: reader.result })
        }).then(r => r.json()).then(j => {
            if (!j.success) { App.toast(j.message || T('cashier.settings.uploadFailed', null, '上传失败'), 'error'); return; }
            const map = { logo: 'logo_path', license: 'license_path', food: 'food_license_path' };
            data.shop[map[kind]] = j.path || j.url;
            App.toast(T('cashier.settings.uploadSavedHint', null, '图片已上传，点击「保存设置」生效'), 'success');
            renderSection('shop');
        }).catch(() => App.toast(T('cashier.settings.uploadFailed', null, '上传失败'), 'error'));
    };
    reader.readAsDataURL(file);
    input.value = '';
};

// ============ 保存 / 恢复默认 ============
function collectSection(section) {
    const g = id => { const el = $(id); return el ? el.value : undefined; };
    const chk = id => { const el = $(id); return el ? el.checked : undefined; };
    const segV = id => { const el = $(id); const b = el && el.querySelector('button.active'); return b ? b.dataset.v : undefined; };
    const out = {};
    if (section === 'shop') {
        out.shop = {
            shop_name: g('shopName'), business_type: (document.querySelector('#bizSeg button.active') || {}).dataset?.v || '',
            phone: g('shopPhone'), address: g('shopAddress'), invoice_title: g('shopInvoice'),
            wifi_name: g('wifiName'), wifi_password: g('wifiPwd'), shop_intro: g('shopIntro'),
            logo_path: data.shop.logo_path, license_path: data.shop.license_path, food_license_path: data.shop.food_license_path
        };
    } else if (section === 'cashier') {
        out.pos = { cashier: { autoEnter: chk('ckAutoEnter'), autoCashbox: chk('ckCashbox'), receiptCount: parseInt(g('ckReceipt')) || 0, roundMode: segV('ckRound'), maxDiscount: parseFloat(g('ckMaxDisc')) || 0, callPrefix: g('ckPrefix') || 'A-', allowNegative: chk('ckNegative'), forceCashCheck: chk('ckForceCash'), cancelRequirePassword: chk('ckCancelPwd') } };
    } else if (section === 'hours') {
        const segs = readHours();
        out.pos = { hours: { segments: segs, crossDay: chk('hrCross'), autoSwitch: chk('hrAuto'), offShowRest: chk('hrOffRest'), offlineAccept: chk('hrOffAccept'), closeRemind: chk('hrCloseRemind') } };
        out.shop = { business_hours: segs.map(s => `${s.start}-${s.end}`).join(',') };
    } else if (section === 'display') {
        out.pos = { display: { cardLayout: segV('dpLayout'), perRow: parseInt(segV('dpPerRow')) || 4, cardSize: segV('dpSize'), fontSize: segV('dpFont'), showMonthSales: chk('dpMonth'), showStock: chk('dpStock') } };
        // 同步给点单页（localStorage，点单页下次进入生效）
        try { localStorage.setItem('posDisplay', JSON.stringify(out.pos.display)); } catch (e) { }
    } else if (section === 'upgrade') {
        // 只保留真实生效的开关；升级方式由 C# UpdateService + upgrade.ps1 决定
        out.pos = { upgrade: { channel: '稳定版', autoCheck: chk('upAutoCheck') !== false } };
    } else if (section === 'sync') {
        out.pos = { sync: { auto: chk('syAuto'), freq: segV('syFreq'), wifiOnly: chk('syWifi'), offlineSave: chk('syOffline'), retry: parseInt(g('syRetry')) || 3, autoBak: chk('syBak'), keepDays: parseInt(segV('syKeep')) || 15 } };
    } else if (section === 'license') {
        out.pos = { license: { edition: (pos().license || {}).edition || '终身版', activated: (pos().license || {}).activated !== false, activatedAt: (pos().license || {}).activatedAt || '', remindExpire: chk('lcRemind'), expireRestrict: chk('lcRestrict'), renewRestore: chk('lcRestore') } };
    }
    return out;
}

window.saveSettings = function () {
    if (!data) return;
    if (currentSection === 'servicefee') { saveServiceFee(); return; }
    const payload = collectSection(currentSection);
    payload.section = SECTION_TITLES[currentSection] || currentSection;
    payload.operatorNo = App.operatorNo();
    payload.operatorName = App.operatorName();
    App.post({ action: 'saveAllSettings', data: payload });
};

window.resetDefault = function () {
    if (!data) return;
    if (currentSection === 'shop') { App.toast(T('cashier.settings.shopNoDefault', null, '门店资料不提供恢复默认'), 'info'); return; }
    if (currentSection === 'servicefee') { App.toast(T('cashier.settings.serviceManual', null, '请在服务费页调整后保存'), 'info'); return; }
    const fn = () => {
        const key = { cashier: 'cashier', hours: 'hours', display: 'display', upgrade: 'upgrade', sync: 'sync', license: 'license' }[currentSection];
        data.pos[key] = JSON.parse(JSON.stringify(DEFAULT_POS[key]));
        App.post({ action: 'saveAllSettings', data: { pos: data.pos, section: '恢复默认·' + SECTION_TITLES[currentSection], operatorNo: App.operatorNo(), operatorName: App.operatorName() } });
        renderSection(currentSection);
        App.toast(T('cashier.settings.resetDone', null, '已恢复默认并保存'), 'success');
    };
    if (App.confirm) App.confirm(T('cashier.settings.restoreDefault', null, '恢复默认'),
        T('cashier.settings.resetConfirm', { section: sectionTitle(currentSection) },
            '将「' + sectionTitle(currentSection) + '」恢复为出厂默认并立即保存？'), fn);
    else fn();
};

function goBack() { App.back(); }
