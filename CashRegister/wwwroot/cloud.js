let orders = [];
let shop = null;
function T(key, params, fallback) { return App.t(key, params, fallback); }
function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
function localeNumber(value) {
    const locale = App.getLocale ? App.getLocale() : 'zh-CN';
    try { return Number(value || 0).toLocaleString(locale); }
    catch (e) { return String(value || 0); }
}

window.addEventListener('DOMContentLoaded', () => {
    localizeShell();
    App.post({ action: 'loadCloudShop' });
});

App.onMessage( (event) => {
    const msg = event.data;
    if (msg.action === 'renderCloudShop') {
        shop = msg.data.shop;
        orders = msg.data.orders;
        renderShop();
        renderOrders();
    }
});

function localizeShell() {
    const statusText = T('cashier.cloud.storeOnline', null, '营业中');
    document.getElementById('shopStatus').textContent = statusText;
    document.getElementById('shopUrlLine').innerHTML = esc(T('cashier.cloud.onlineAddress', {
        url: document.getElementById('shopUrl') ? document.getElementById('shopUrl').textContent : ''
    }, '线上地址 · 已开通微信小程序 / H5 商城 / 抖音团购'));
    document.getElementById('cloudSummary').innerHTML = T('cashier.cloud.summary', {
        status: '<b class="status-open">' + esc(statusText) + '</b>',
        orders: '<b id="topToday">0</b>',
        pending: '<b id="topPending">0</b>'
    }, '线上店铺 ' + statusText + ' · 今日 0 单 · 待处理 0 单');
    document.getElementById('viewAllOrders').textContent = T('cashier.cloud.viewAll', {
        count: 0
    }, '查看全部 0 单');
}

function renderShop() {
    if (!shop) return;
    const statusText = shop.status === '营业中'
        ? T('cashier.cloud.storeOnline', null, '营业中')
        : (shop.status === '已打烊'
            ? T('cashier.cloud.storeOffline', null, '已打烊')
            : shop.status);
    document.getElementById('shopName').textContent = shop.shopName;
    document.getElementById('shopStatus').textContent = statusText;
    document.getElementById('shopUrlLine').innerHTML = esc(T('cashier.cloud.onlineAddress', {
        url: shop.onlineUrl
    }, '线上地址 ' + shop.onlineUrl + ' · 已开通微信小程序 / H5 商城 / 抖音团购'));
    document.getElementById('statOrders').textContent = shop.todayOrders;
    document.getElementById('statVisits').textContent = localeNumber(shop.todayVisits);
    document.getElementById('statProducts').textContent = shop.onSaleCount;
    document.getElementById('cloudSummary').innerHTML = T('cashier.cloud.summary', {
        status: '<b class="status-open">' + esc(statusText) + '</b>',
        orders: '<b id="topToday">' + esc(shop.todayOrders) + '</b>',
        pending: '<b id="topPending">' + esc(shop.pendingCount) + '</b>'
    }, '线上店铺 ' + statusText + ' · 今日 ' + shop.todayOrders + ' 单 · 待处理 ' + shop.pendingCount + ' 单');
    document.getElementById('viewAllOrders').textContent = T('cashier.cloud.viewAll', {
        count: shop.todayOrders
    }, '查看全部 ' + shop.todayOrders + ' 单');
}

function renderOrders() {
    const list = document.getElementById('orderList');
    if (orders.length === 0) {
        list.innerHTML = '<div style="text-align:center;color:#999;padding:60px 0;">' +
            esc(T('cashier.cloud.empty', null, '暂无线上订单')) + '</div>';
        return;
    }

    list.innerHTML = orders.map(o => {
        const statusClass = { '待接单': 'pending', '待发货': 'shipping', '已完成': 'done' }[o.status] || 'pending';
        const icon = { '待接单': '📄', '待发货': '🚚', '已完成': '✓' }[o.status] || '📄';
        const statusText = o.status === '待接单'
            ? T('cashier.cloud.statusPending', null, '待接单')
            : (o.status === '待发货'
                ? T('cashier.cloud.statusShipping', null, '待发货')
                : (o.status === '已完成' ? T('cashier.cloud.statusDone', null, '已完成') : o.status));

        return `
            <div class="order-item" onclick="openOrder(${o.id})">
                <div class="order-icon ${statusClass}">${icon}</div>
                <div class="order-info">
                    <div class="order-title-row">
                        <span class="order-title">${esc(o.source)} · ${esc(o.orderNo)}</span>
                        <span class="order-tag ${statusClass}">${esc(statusText)}</span>
                    </div>
                    <div class="order-meta">${esc(o.createdAt)} · ${esc(o.customerName)} · ${esc(o.itemsText)}</div>
                </div>
                <div class="order-amount">¥${Number(o.totalAmount || 0).toFixed(2)}</div>
            </div>
        `;
    }).join('');
}

function quickAction(type) {
    App.post({ action: 'cloudQuickAction', data: { type } });
}

function viewAllOrders() {
    App.post({ action: 'navigate', page: 'orders' });
}

function openOrder(id) {
    App.post({ action: 'openOnlineOrder', data: { id } });
}

function openShop() {
    App.post({ action: 'openOnlineShop' });
}

function goBack() {
    App.post({ action: 'goBack' });
}
