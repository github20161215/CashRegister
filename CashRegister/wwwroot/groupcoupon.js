let currentCoupon = null;
let records = [];
function T(key, params, fallback) { return App.t(key, params, fallback); }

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
    document.getElementById('couponRecord').textContent = currentCoupon.used
        ? T('cashier.groupCoupon.used', null, '已核销')
        : T('cashier.groupCoupon.notUsed', null, '未使用（首次核销）');
    document.getElementById('couponSubsidy').textContent =
        T('cashier.groupCoupon.subsidyValue', {
            amount: `¥${currentCoupon.platformSubsidy.toFixed(2)}`
        }, `平台承担 ¥${currentCoupon.platformSubsidy.toFixed(2)}，门店不贴钱`);
    document.getElementById('verifyTip').textContent = T('cashier.groupCoupon.canVerify', {
        amount: `¥${currentCoupon.deductAmount.toFixed(2)}`
    }, `可以核销。核销后本单立减 ¥${currentCoupon.deductAmount.toFixed(2)}。`);
}

function renderRecords() {
    const list = document.getElementById('recordList');
    if (records.length === 0) {
        list.innerHTML = '<div style="text-align:center;color:#999;padding:40px 0;">' +
            T('cashier.groupCoupon.empty', null, '暂无核销记录') + '</div>';
        return;
    }

    list.innerHTML = records.map(r => `
        <div class="record-item">
            <div class="record-platform ${r.platform}">${r.platform}</div>
            <div class="record-info">
                <div class="record-name">${r.couponName}</div>
                <div class="record-meta">${r.verifiedAt} · ${T('cashier.groupCoupon.cashier', { name: r.cashier }, '收银员 ' + r.cashier)}</div>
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
    document.getElementById('couponSummary').innerHTML = T('cashier.groupCoupon.summary', {
        count: '<b id="sumCount">' + records.length + '</b>',
        amount: '<b id="sumAmount">¥' + total.toFixed(2) + '</b>'
    }, '今日已核销 ' + records.length + ' 张 · ¥' + total.toFixed(2));
    document.getElementById('listSummary').innerHTML = T('cashier.groupCoupon.listSummary', {
        count: '<span id="listCount">' + records.length + '</span>',
        amount: '<span id="listAmount">¥' + total.toFixed(2) + '</span>'
    }, '共 ' + records.length + ' 张 · ¥' + total.toFixed(2));
}

function verifyCoupon() {
    if (!currentCoupon) {
        showToast(T('cashier.groupCoupon.scanFirst', null, '请先扫码'));
        return;
    }
    if (currentCoupon.used) {
        showToast(T('cashier.groupCoupon.alreadyUsed', null, '该券已核销，请勿重复使用'));
        return;
    }
    if (!confirm(T('cashier.groupCoupon.confirmVerify', {
        amount: `¥${currentCoupon.deductAmount.toFixed(2)}`
    }, `确认核销该券？抵扣 ¥${currentCoupon.deductAmount.toFixed(2)}`))) return;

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
