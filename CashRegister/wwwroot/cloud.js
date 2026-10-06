let orders = [];
let shop = null;

window.addEventListener('DOMContentLoaded', () => {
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

function renderShop() {
    if (!shop) return;
    document.getElementById('shopName').textContent = shop.shopName;
    document.getElementById('shopStatus').textContent = shop.status;
    document.getElementById('shopUrl').textContent = shop.onlineUrl;
    document.getElementById('statOrders').textContent = shop.todayOrders;
    document.getElementById('statVisits').textContent = shop.todayVisits.toLocaleString('zh-CN');
    document.getElementById('statProducts').textContent = shop.onSaleCount;
    document.getElementById('topToday').textContent = shop.todayOrders;
    document.getElementById('topPending').textContent = shop.pendingCount;
}

function renderOrders() {
    const list = document.getElementById('orderList');
    if (orders.length === 0) {
        list.innerHTML = '<div style="text-align:center;color:#999;padding:60px 0;">暂无线上订单</div>';
        return;
    }

    list.innerHTML = orders.map(o => {
        const statusClass = { '待接单': 'pending', '待发货': 'shipping', '已完成': 'done' }[o.status] || 'pending';
        const icon = { '待接单': '📄', '待发货': '🚚', '已完成': '✓' }[o.status] || '📄';

        return `
            <div class="order-item" onclick="openOrder(${o.id})">
                <div class="order-icon ${statusClass}">${icon}</div>
                <div class="order-info">
                    <div class="order-title-row">
                        <span class="order-title">${o.source} · ${o.orderNo}</span>
                        <span class="order-tag ${statusClass}">${o.status}</span>
                    </div>
                    <div class="order-meta">${o.createdAt} · ${o.customerName} · ${o.itemsText}</div>
                </div>
                <div class="order-amount">¥${o.totalAmount.toFixed(2)}</div>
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