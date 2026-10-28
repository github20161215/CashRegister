/**
 * main.js — 主工作台（首页）
 * 公共能力（App.isWebView / App.navTo / App.getUser 等）见 common.js
 */

const T = (key, params, fallback) => App.t(key, params, fallback);

// 显示当前登录用户信息（登录页写入 localStorage.currentUser）
function renderCurrentUser() {
    const user = App.getUser();
    if (!user) return;
    const nameEl = document.querySelector('.user-name');
    const roleEl = document.querySelector('.user-role');
    const avatarEl = document.querySelector('.avatar');
    if (nameEl && user.name) nameEl.textContent = user.name;
    if (roleEl) roleEl.textContent = T('cashier.main.employeeLine', {
        role: user.role || T('cashier.common.cashierRole', null, '收银员'),
        employeeNo: user.employeeNo || ''
    }, `${user.role || '收银员'} · 工号 ${user.employeeNo || ''}`);
    if (avatarEl) avatarEl.textContent = App.avatarText(user.name);
}

// 顶栏门店信息：与登录页门店卡片同源（登录/绑定时写入 localStorage.shopInfo）
function renderShopInfo(d) {
    if (!d) {
        try { d = JSON.parse(localStorage.getItem('shopInfo') || 'null'); } catch (e) { d = null; }
    }
    const nameEl = document.getElementById('brandName');
    const subEl = document.getElementById('brandSub');
    if (!nameEl) return;
    if (!d || d.bound === false || !d.shopName) {
        nameEl.textContent = T('cashier.main.unboundShop', null, '立收富 · 未绑定门店');
        if (subEl) subEl.textContent = T('cashier.main.boundShopHint', null, '请回到登录页绑定店铺');
        return;
    }
    nameEl.textContent = d.shopName;
    // 与登录页 shop-meta 保持同一格式
    if (subEl) subEl.textContent = T('cashier.main.shopSummary', {
        shopCode: T('cashier.common.shopCode', { code: d.shopCode || '--' }, `门店编号 ${d.shopCode || '--'}`),
        terminal: d.terminalNo || '01'
    }, `门店编号 ${d.shopCode || '--'} · 本机为 ${d.terminalNo || '01'} 号收银台`);
}

document.addEventListener('DOMContentLoaded', () => {
    renderCurrentUser();
    renderShopInfo();
    renderHomeCards();
    initHomeStatus();
    // WebView 内按机器码实时拉一次门店信息（换绑后也能及时刷新）
    if (App.isWebView) App.post({ action: 'loadShopInfo' });
});

// ===== 首页真实状态：网络 / 小票机 / 今日营业额 / 订单数 / 客单价 =====
function initHomeStatus() {
    // 网络状态指示灯（宿主探测 → common.js 公共模块 → 这里渲染）
    const netEl = document.getElementById('netStatus');
    if (netEl) {
        App.renderNetworkStatus(netEl, App.netState, App.netInfo);
        App.onNetwork((state, info) => App.renderNetworkStatus(netEl, state, info));
        netEl.addEventListener('click', () => App.checkNetwork());
    }

    // 时钟
    const clockEl = document.getElementById('topClock');
    if (clockEl) {
        const tick = () => {
            const d = new Date();
            const p = n => (n < 10 ? '0' : '') + n;
            clockEl.textContent = `🕐 ${p(d.getHours())}:${p(d.getMinutes())}`;
        };
        tick();
        setInterval(tick, 30000);
    }

    // 营业统计 + 小票机状态：宿主一次带回；每 60 秒刷新
    const pull = () => App.post({ action: 'homeStatus' });
    if (App.isWebView) {
        pull();
        setInterval(pull, 60000);

        // 「桌台点餐」卡片：与桌台图同源（复用宿主 loadTables → renderTables 通道）。
        // 实时性升级：改为与桌台图一致的 1.5 秒 table-ping 指纹轮询，指纹变化才拉一次
        // 全量 loadTables——顾客扫码开台/下单约 1.5 秒内反映到首页数字，不再等 30 秒。
        const pullTables = () => App.post({ action: 'loadTables' });
        const pingTables = () => {
            if (document.hidden) return;
            App.post({ action: 'tablePing' });
        };
        pullTables();
        setInterval(pingTables, 1500);
    } else {
        // 浏览器调试：占位
        renderHomeStatus({ success: false, revenue: 0, orders: 0, avg: 0, revPrevWeek: 0, printer: null });
    }
}

/** 桌台汇总 → 首页卡片文案（数据来自宿主 renderTables 回执，与桌台图同一份） */
function renderTableStat(d) {
    const el = document.getElementById('tableStatDesc');
    if (!el) return;
    const list = (d && Array.isArray(d.list)) ? d.list.filter(t => t.state !== 'disabled') : [];
    if (!list.length) { el.textContent = T('cashier.main.noTables', null, '暂无桌台'); return; }
    const s = (d && d.summary) || {};
    el.textContent = T('cashier.main.tableSummary', {
        total: list.length,
        dining: s.dining || 0
    }, list.length + ' 桌 · ' + (s.dining || 0) + ' 桌使用中');
}

function fmtMoney(v) {
    return '¥' + Number(v || 0).toLocaleString(
        window.I18n ? I18n.current() : 'zh-CN',
        { minimumFractionDigits: 2, maximumFractionDigits: 2 }
    );
}

function renderHomeStatus(d) {
    const ok = !!(d && d.success);
    const revEl = document.getElementById('statRevenue');
    if (revEl) revEl.textContent = ok ? fmtMoney(d.revenue) : '¥ --';

    const cmpEl = document.getElementById('statCompare');
    if (cmpEl) {
        const prev = Number(d && d.revPrevWeek || 0);
        if (ok && prev > 0) {
            const pct = (Number(d.revenue) - prev) / prev * 100;
            cmpEl.innerHTML = Math.abs(pct) < 0.05
                ? T('cashier.main.flat', null, '与上周同期持平')
                : (pct > 0
                    ? T('cashier.main.up', { percent: pct.toFixed(1) }, `同比上周 ↑ ${pct.toFixed(1)}%`)
                        .replace(/↑\s*([\d.]+%)/, '<b class="up">↑ $1</b>')
                    : T('cashier.main.down', { percent: Math.abs(pct).toFixed(1) }, `同比上周 ↓ ${Math.abs(pct).toFixed(1)}%`)
                        .replace(/↓\s*([\d.]+%)/, '<b class="down">↓ $1</b>'));
        } else {
            cmpEl.textContent = '';
        }
    }

    const ordersEl = document.getElementById('statOrders');
    if (ordersEl) ordersEl.textContent = ok ? d.orders : '--';

    const avgEl = document.getElementById('statAvg');
    if (avgEl) avgEl.textContent = ok ? fmtMoney(d.avg) : '¥ --';

    const prEl = document.getElementById('printerStatus');
    if (prEl) {
        const pr = d && d.printer;
        if (!pr || !pr.found) {
            prEl.textContent = '🖨️ ' + T('cashier.main.printerMissing', null, '未检测到小票机');
            prEl.style.color = '#f59e0b';
        } else if (pr.online) {
            prEl.textContent = '🖨️ ' + T('cashier.main.printerReady', null, '小票机就绪');
            prEl.style.color = '';
        } else {
            prEl.textContent = '🖨️ ' + T('cashier.main.printerStatus', {
                status: pr.statusText || T('cashier.main.printerOffline', null, '离线')
            }, `小票机${pr.statusText || '离线'}`);
            prEl.style.color = '#ef4444';
        }
        prEl.title = (pr && pr.name ? pr.name : T('cashier.main.printer', null, '小票机')) +
            (pr && pr.statusText ? ' · ' + pr.statusText : '');
    }
}

// ===== 首页自选卡片（固定卡之后、「更多功能」之前，最多 5 个） =====
function renderHomeCards() {
    const moreCard = document.getElementById('homeMoreCard');
    if (!moreCard) return;
    // 已禁用的卡片不显示（设置 → 卡片管理 中开关）
    const pages = App.getHomeCards().filter(p => !App.isCardDisabled(p));
    const html = pages.map(p => {
        const m = (window.APP_MODULES || []).find(x => x.page === p);
        if (!m) return '';
        return `<div class="module-card" onclick="goToModule('${m.page}')">
                <div class="card-icon">${m.icon}</div>
                <div class="card-title">${App.moduleTitle(m)}</div>
            </div>`;
    }).join('');
    moreCard.insertAdjacentHTML('beforebegin', html);
}
function goToModule(page) { App.navTo(page); }

// 退出登录：清登录态并返回登录页
function logout() {
    if (!App.confirm(T('cashier.main.logoutConfirm', null, '确定退出登录吗？退出后需要重新输入工号和密码。'))) return;
    App.clearUser();
    App.navTo('login');
}

// ===== 各功能模块入口 =====
function goToStaff()    { App.navTo('staff'); }
function goToTable()    { App.navTo('tables'); }
function goToShift()    { App.navTo('shift'); }
function goToMore()     { App.navTo('more'); }

/**
 * 收银点单：独立快餐模式，不关联桌台。点菜后生成取餐号并进入叫号队列。
 * 纯输金额收款保留在点餐页「直接收款」按钮里。
 */
function goToCashier() {
    try {
        sessionStorage.setItem('currentTable', JSON.stringify({
            orderMode: 'quick', pickupNo: '',
            tableId: 0, tableNo: '', area: '收银点餐', people: 0,
            waiter: '', orderId: 0, state: 'new'
        }));
    } catch (e) { /* 忽略 */ }
    App.post({ action: 'navigate', page: 'diancan' });
}

// 首页桌台指纹（table-ping 回执记录；与 tables.js 同一策略：变化才拉全量）
var homeTablePing = '';

App.onMessage(function (event) {
    var msg = event && event.data ? event.data : {};

    // 首页营业统计 + 小票机状态回执
    if (msg.action === 'homeStatusResult') {
        renderHomeStatus(msg.data || {});
        return;
    }

    // 桌台变更指纹回执：与上次不同 → 拉一次全量 loadTables 刷新卡片数字
    if (msg.action === 'tablePingResult') {
        const fp = (msg.data && msg.data.success && msg.data.data && msg.data.data.fingerprint) || '';
        if (fp && homeTablePing && homeTablePing !== fp) App.post({ action: 'loadTables' });
        if (fp) homeTablePing = fp;
        return;
    }

    // 桌台整表回执（由上面 pullTables 触发）：刷新「桌台点餐」卡片数字
    if (msg.action === 'renderTables') {
        renderTableStat(msg.data || {});
        return;
    }

    // 门店信息回执：与登录页 applyShopInfo 同款逻辑，落 localStorage 并刷新顶栏
    if (msg.action === 'shopInfo') {
        const d = msg.data || {};
        try {
            if (d.bound === false || !d.shopName) localStorage.removeItem('shopInfo');
            else localStorage.setItem('shopInfo', JSON.stringify(d));
        } catch (e) { /* 忽略 */ }
        renderShopInfo(d);
        return;
    }
});
