/**
 * main.js — 主工作台（首页）
 * 公共能力（App.isWebView / App.navTo / App.getUser 等）见 common.js
 */

// 显示当前登录用户信息（登录页写入 localStorage.currentUser）
function renderCurrentUser() {
    const user = App.getUser();
    if (!user) return;
    const nameEl = document.querySelector('.user-name');
    const roleEl = document.querySelector('.user-role');
    const avatarEl = document.querySelector('.avatar');
    if (nameEl && user.name) nameEl.textContent = user.name;
    if (roleEl) roleEl.textContent = `${user.role || '收银员'} · 工号 ${user.employeeNo || ''}`;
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
        nameEl.textContent = '立收富 · 未绑定门店';
        if (subEl) subEl.textContent = '请回到登录页绑定店铺';
        return;
    }
    nameEl.textContent = d.shopName;
    // 与登录页 shop-meta 保持同一格式
    if (subEl) subEl.textContent = `门店编号 ${d.shopCode || '--'} · 本机为 ${d.terminalNo || '01'} 号收银台`;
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

        // 「桌台点餐」卡片：与桌台图同源（复用宿主已有的 loadTables → renderTables 通道，
        // 因此顾客扫码下单/其它端开台后首页数字也会跟着走，不再写死）。每 30 秒拉一次。
        const pullTables = () => App.post({ action: 'loadTables' });
        pullTables();
        setInterval(pullTables, 30000);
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
    if (!list.length) { el.textContent = '暂无桌台'; return; }
    const s = (d && d.summary) || {};
    el.textContent = list.length + ' 桌 · ' + (s.dining || 0) + ' 桌使用中';
}

function fmtMoney(v) {
    return '¥' + Number(v || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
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
                ? '与上周同期持平'
                : (pct > 0
                    ? `同比上周 <b class="up">↑ ${pct.toFixed(1)}%</b>`
                    : `同比上周 <b class="down">↓ ${Math.abs(pct).toFixed(1)}%</b>`);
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
            prEl.textContent = '🖨️ 未检测到小票机';
            prEl.style.color = '#f59e0b';
        } else if (pr.online) {
            prEl.textContent = '🖨️ 小票机就绪';
            prEl.style.color = '';
        } else {
            prEl.textContent = `🖨️ 小票机${pr.statusText || '离线'}`;
            prEl.style.color = '#ef4444';
        }
        prEl.title = (pr && pr.name ? pr.name : '小票机') + (pr && pr.statusText ? ' · ' + pr.statusText : '');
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
                <div class="card-title">${m.title}</div>
            </div>`;
    }).join('');
    moreCard.insertAdjacentHTML('beforebegin', html);
}
function goToModule(page) { App.navTo(page); }

// 退出登录：清登录态并返回登录页
function logout() {
    if (!App.confirm('确定退出登录吗？退出后需要重新输入工号和密码。')) return;
    App.clearUser();
    App.navTo('login');
}

// ===== 各功能模块入口 =====
function goToStaff()    { App.navTo('staff'); }
function goToTable()    { App.navTo('tables'); }
function goToShift()    { App.navTo('shift'); }
function goToMore()     { App.navTo('more'); }

/**
 * 收银点单：快捷收款 —— 不进桌台、不进点菜页，直接打开结账页。
 * 服务端 table-default 每次生成一笔 0000 新单（不占桌、不续旧单），
 * 回执 → defaultTableResult → 写入结账上下文（无菜品、金额由收银员在结账页输入）→ 跳结账页。
 */
var enteringCashier = false;
function goToCashier() {
    if (!App.isWebView) { App.navTo('pay'); return; }   // 浏览器调试：直接进结账页
    if (enteringCashier) return;
    enteringCashier = true;
    App.toast('正在打开收银结账…');
    App.post({
        action: 'loadDefaultTable',
        data: { operatorNo: App.operatorNo(), device: App.deviceName() }
    });
}

App.onMessage(function (event) {
    var msg = event && event.data ? event.data : {};

    // 首页营业统计 + 小票机状态回执
    if (msg.action === 'homeStatusResult') {
        renderHomeStatus(msg.data || {});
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

    if (msg.action !== 'defaultTableResult') return;
    enteringCashier = false;
    var d = msg.data || {};
    if (!d.success) {
        App.toast(d.message || '无法进入收银结账，请检查收银服务', 'error');
        return;
    }
    var t = d.data || {};
    try {
        // 快捷收款上下文：无菜品、金额由收银员在结账页输入（结账页据此显示「快捷收款」面板）
        sessionStorage.setItem('checkoutData', JSON.stringify({
            items: [], totalAmount: 0,
            orderId: t.orderId || 0, orderNo: '',
            tableNo: t.tableNo || '0000', area: t.area || '',
            people: t.people || 1, waiter: t.waiter || '',
            openTime: '', durationMin: 0, remark: '', dishCount: 0
        }));
    } catch (e) { /* 忽略 */ }
    App.post({ action: 'navigate', page: 'pay' });
});
