let orders = [];
let currentPlatform = '全部';

window.addEventListener('DOMContentLoaded', () => {
    App.post({ action: 'loadTakeoutOrders' });
});

App.onMessage( (event) => {
    const msg = event.data;
    if (msg.action === 'renderTakeoutOrders') {
        orders = msg.data;
        renderTabs();
        renderGrid();
        updateSummary();
    }
});

function renderTabs() {
    const tabs = document.getElementById('platformTabs');
    tabs.querySelectorAll('.tab').forEach(tab => {
        const p = tab.dataset.platform;
        const count = p === '全部' ? orders.length : orders.filter(o => o.platform === p).length;
        tab.querySelector('span').textContent = count;
    });

    tabs.querySelectorAll('.tab').forEach(tab => {
        tab.onclick = () => {
            tabs.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
            tab.classList.add('active');
            currentPlatform = tab.dataset.platform;
            renderGrid();
        };
    });
}

function renderGrid() {
    console.log('takeout orders:', orders[0]);
    const keyword = document.getElementById('searchInput').value.trim().toLowerCase();
    const grid = document.getElementById('orderGrid');

    let filtered = orders.filter(o => {
        if (currentPlatform !== '全部' && o.platform !== currentPlatform) return false;
        if (keyword && !o.orderNo.toLowerCase().includes(keyword)) return false;
        return true;
    });

    if (filtered.length === 0) {
        grid.innerHTML = '<div style="grid-column:1/-1;text-align:center;color:#999;padding:60px 0;">暂无外卖订单</div>';
        return;
    }

    grid.innerHTML = filtered.map(o => {
        const statusClass = { '待接单': 'pending', '配送中': 'progress', '待骑手': 'waiting', '已完成': 'done' }[o.status] || 'progress';

        let footerHtml = '';
        if (o.status === '待接单') {
            footerHtml = `
                <div class="footer-actions">
                    <button class="btn-sm" onclick="rejectOrder(${o.id})">拒单</button>
                    <button class="btn-sm primary" onclick="acceptOrder(${o.id})">接单</button>
                </div>
            `;
        } else if (o.status === '配送中') {
            footerHtml = `<span class="footer-detail blue">${o.statusDetail || '骑手已取餐'}</span>`;
        } else if (o.status === '待骑手') {
            footerHtml = `<span class="footer-detail orange">${o.statusDetail || ''}</span>`;
        } else {
            footerHtml = `<span class="footer-detail green">${o.statusDetail || '顾客已收餐'}</span>`;
        }

        return `
            <div class="order-card ${statusClass}">
                <div class="card-header">
                    <span class="platform-tag ${o.platform}">${o.platform}</span>
                    <span class="status-tag ${statusClass}">${o.status}</span>
                    <span class="card-time">${o.createdAt}</span>
                </div>
                <div class="card-body">
                    <div class="order-no">${o.orderNo} <span class="customer">${o.customerName}</span></div>
                    <div class="items-text">${o.itemsText}</div>
                </div>
                <div class="card-footer">
                    <span class="price">¥${o.totalAmount.toFixed(2)}</span>
                    ${footerHtml}
                </div>
            </div>
        `;
    }).join('');
}

function updateSummary() {
    const pending = orders.filter(o => o.status === '待接单').length;
    const progress = orders.filter(o => o.status === '配送中' || o.status === '待骑手').length;
    document.getElementById('sumPending').textContent = pending;
    document.getElementById('sumProgress').textContent = progress;
    document.getElementById('sumToday').textContent = orders.length;
}

function acceptOrder(id) {
    App.post({ action: 'acceptTakeoutOrder', data: { id } });
}

function rejectOrder(id) {
    if (!confirm('确定要拒单吗？')) return;
    App.post({ action: 'rejectTakeoutOrder', data: { id } });
}

function acceptAll() {
    if (!confirm('确定要一键接单所有待接单订单吗？')) return;
    App.post({ action: 'acceptAllTakeout' });
}

function refresh() {
    App.post({ action: 'loadTakeoutOrders' });
}

document.getElementById('searchInput').addEventListener('input', renderGrid);

function goBack() {
    App.post({ action: 'goBack' });
}