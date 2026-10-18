let currentCoupon = null;
let records = [];

window.addEventListener('DOMContentLoaded', () => {
    App.post({ action: 'loadCoupon' });
});

App.onMessage( (event) => {
    const msg = event.data;
    if (msg.action === 'renderCoupon') {
        currentCoupon = msg.data.coupon;
        records = msg.data.records;
        renderCoupon();
        renderRecords();
        updateSummary();
    }
});

function renderCoupon() {
    if (!currentCoupon) return;

    document.getElementById('platformTag').textContent = currentCoupon.platform;
    document.getElementById('platformTag').className = 'platform-tag ' + currentCoupon.platform;

    document.getElementById('couponName').textContent = currentCoupon.couponName;
    document.getElementById('couponAmount').textContent = `¥${currentCoupon.deductAmount.toFixed(2)}`;
    document.getElementById('verifyAmount').textContent = `¥${currentCoupon.deductAmount.toFixed(2)}`;
    document.getElementById('scanCode').textContent = currentCoupon.couponCode;
    document.getElementById('couponCode').textContent = currentCoupon.couponCode;
    document.getElementById('couponValid').textContent = currentCoupon.validRange;
    document.getElementById('couponStore').textContent = currentCoupon.applyStore;
    document.getElementById('couponRecord').textContent = currentCoupon.used ? '已核销' : '未使用（首次核销）';
    document.getElementById('couponSubsidy').textContent =
        `平台承担 ¥${currentCoupon.platformSubsidy.toFixed(2)}，门店不贴钱`;
}

function renderRecords() {
    const list = document.getElementById('recordList');
    if (records.length === 0) {
        list.innerHTML = '<div style="text-align:center;color:#999;padding:40px 0;">暂无核销记录</div>';
        return;
    }

    list.innerHTML = records.map(r => `
        <div class="record-item">
            <div class="record-platform ${r.platform}">${r.platform}</div>
            <div class="record-info">
                <div class="record-name">${r.couponName}</div>
                <div class="record-meta">${r.verifiedAt} · 收银员 ${r.cashier}</div>
            </div>
            <div class="record-amount">-¥${r.deductAmount.toFixed(2)}</div>
        </div>
    `).join('');
}

function updateSummary() {
    const total = records.reduce((sum, r) => sum + r.deductAmount, 0);
    document.getElementById('sumCount').textContent = records.length;
    document.getElementById('sumAmount').textContent = `¥${total.toFixed(2)}`;
    document.getElementById('listCount').textContent = records.length;
    document.getElementById('listAmount').textContent = `¥${total.toFixed(2)}`;
}

function verifyCoupon() {
    if (!currentCoupon) {
        showToast('请先扫码');
        return;
    }
    if (currentCoupon.used) {
        showToast('该券已核销，请勿重复使用');
        return;
    }
    if (!confirm(`确认核销该券？抵扣 ¥${currentCoupon.deductAmount.toFixed(2)}`)) return;

    App.post({
        action: 'verifyCoupon',
        data: { code: currentCoupon.couponCode }
    });
}

function cancelScan() {
    document.getElementById('scanCode').textContent = '—';
    currentCoupon = null;
}

function goBack() {
    App.post({ action: 'goBack' });
}