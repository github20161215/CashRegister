// 交接班 · 日结
// 链路：shiftCurrent（有无进行中班次）→ 未开班：开班面板（备用金）→ shiftOpen
//       已开班：loadShiftData（按本班次口径统计）→ renderAll；shiftCashout 记支出；shiftClose 交班落库
let shiftData = null;         // shiftsummary 返回（Scope=shift 本班次 / today 未开班兜底）
let shiftInfo = null;         // 当前进行中的班次 {id,shiftNo,cashierName,openedAt,openingCash,cashOut}
let actualCashInputs = {};    // 现金清点：面额 → 张数
let openScaleInputs = {};     // 开班面板：面额 → 张数
let openCashValue = 0;        // 开班面板金额（手动输入或面额累加）
let outReason = '退菜';
let lastClose = null;         // 交班结果（用于完成弹窗展示）

function $(id) { return document.getElementById(id); }
function T(key, params, fallback) { return App.t(key, params, fallback); }
function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
function hm(dt) { return dt ? String(dt).substring(11, 16) : '--:--'; }

// ===================== 初始化 =====================
window.addEventListener('DOMContentLoaded', () => {
    App.post({ action: 'shiftCurrent' });
});

App.onMessage((event) => {
    const msg = event.data || {};
    if (msg.action === 'shiftCurrentResult') {
        onShiftCurrent(msg.data || {});
    } else if (msg.action === 'renderShiftData') {
        shiftData = msg.data || {};
        renderAll();
    } else if (msg.action === 'shiftOpenResult') {
        onShiftOpenResult(msg.data || {});
    } else if (msg.action === 'shiftCashoutResult') {
        onCashOutResult(msg.data || {});
    } else if (msg.action === 'shiftCloseResult') {
        onCloseResult(msg.data || {});
    }
});

// ===================== 班次状态 =====================
function onShiftCurrent(d) {
    if (d.active && d.shift) {
        shiftInfo = d.shift;
        $('openWrap').hidden = true;
        $('shiftMain').hidden = false;
        $('btnCashOut').hidden = false;
        App.post({ action: 'loadShiftData' });
    } else {
        shiftInfo = null;
        shiftData = null;
        $('openWrap').hidden = false;
        $('shiftMain').hidden = true;
        $('btnCashOut').hidden = true;
        renderOpenPanel();
    }
    renderTopInfo();
}

function renderTopInfo() {
    const info = $('shiftInfo');
    if (shiftInfo) {
        info.innerHTML = T('cashier.shift.shiftTopInfo', {
            name: App.escapeHtml(shiftInfo.cashierName || App.operatorName()),
            time: hm(shiftInfo.openedAt),
            cash: money(shiftInfo.openingCash)
        }, `${App.escapeHtml(shiftInfo.cashierName || App.operatorName())} · 本班 ${hm(shiftInfo.openedAt)} 开始 · 备用金 ${money(shiftInfo.openingCash)}`);
    } else {
        info.innerHTML = T('cashier.shift.notOpened', null, '尚未开班 · 录入备用金后开始营业');
    }
}

// ===================== 开班 =====================
function renderOpenPanel() {
    $('openOperator').textContent = App.operatorName() || '—';
    $('openTime').textContent = App.now();
    renderScaleGrid('scaleGrid', openScaleInputs, 'onOpenScaleInput');
    setOpeningCash(0);
}

function renderScaleGrid(containerId, store, handler) {
    const el = $(containerId);
    el.innerHTML = [100, 50, 20, 10, 5, 1].map(d => `
        <div class="scale-item">
            <span class="scale-denom">${T('cashier.shift.yuan', { count: d }, d + ' 元')}</span>
            <input type="number" min="0" value="0" data-d="${d}" oninput="${handler}">
            <span class="scale-sub" id="${containerId}-sub-${d}">¥0</span>
        </div>
    `).join('');
}

function onOpenScaleInput() {
    openScaleInputs = {};
    let sum = 0;
    [100, 50, 20, 10, 5, 1].forEach(d => {
        const input = document.querySelector(`#scaleGrid input[data-d="${d}"]`);
        const c = parseInt(input.value) || 0;
        openScaleInputs[d] = c;
        const sub = d * c;
        sum += sub;
        const el = $(`scaleGrid-sub-${d}`);
        if (el) el.textContent = '¥' + sub;
    });
    $('scaleSum').textContent = money(sum);
    // 面额清点优先（有张数时用它作金额）
    if (sum > 0) {
        $('openingCash').value = sum.toFixed(2);
        openCashValue = sum;
    }
}

function quickCash(v) {
    setOpeningCash(v);
    // 清掉面额张数，避免互相冲突
    [100, 50, 20, 10, 5, 1].forEach(d => {
        const input = document.querySelector(`#scaleGrid input[data-d="${d}"]`);
        if (input) input.value = 0;
        const el = $(`scaleGrid-sub-${d}`);
        if (el) el.textContent = '¥0';
    });
    openScaleInputs = {};
    $('scaleSum').textContent = money(0);
}

function setOpeningCash(v) {
    openCashValue = Number(v) || 0;
    $('openingCash').value = openCashValue > 0 ? openCashValue.toFixed(2) : '';
}

function onOpeningCashInput() {
    openCashValue = parseFloat($('openingCash').value) || 0;
}

function confirmOpen() {
    const amount = openCashValue || 0;
    if (amount < 0) { App.toast(T('cashier.shift.negativeOpening', null, '备用金不能为负'), 'warn'); return; }
    $('btnOpenGo').disabled = true;
    App.post({
        action: 'shiftOpen',
        data: { openingCash: amount, operatorNo: App.operatorNo(), operatorName: App.operatorName() }
    });
}

function onShiftOpenResult(d) {
    $('btnOpenGo').disabled = false;
    if (!d.success) { App.toast(d.message || T('cashier.shift.openFailed', null, '开班失败'), 'error'); return; }
    const dd = d.data || {};
    App.toast(T('cashier.shift.openSuccess', {
        shiftNo: dd.shiftNo, cash: money(dd.openingCash)
    }, `已开班（${dd.shiftNo}），备用金 ${money(dd.openingCash)}`));
    App.post({ action: 'shiftCurrent' });
}

// ===================== 汇总渲染（本班次口径） =====================
function renderAll() {
    renderPayList();
    renderOrderSummary();
    renderCashSummary();
    renderCashInputs();
    updateCashResult();
    renderTopInfo();
}

function renderPayList() {
    const list = $('payList');
    const methods = [
        { name: T('cashier.shift.scanPay', null, '扫码支付（微信 / 支付宝）'), key: 'scan', color: '#1677ff' },
        { name: T('cashier.shift.cash', null, '现金'), key: 'cash', color: '#faad14' },
        { name: T('cashier.shift.bankCard', null, '银行卡'), key: 'card', color: '#10b981' },
        { name: T('cashier.shift.memberBalance', null, '会员余额'), key: 'member', color: '#8b5cf6' },
        { name: T('cashier.shift.voucher', null, '团购券核销'), key: 'group', color: '#06b6d4' },
        { name: T('cashier.shift.refundMinus', null, '退款（-）'), key: 'refund', color: '#ff4d4f' }
    ];
    const payments = shiftData.payments || {};
    list.innerHTML = methods.map(m => {
        const amount = payments[m.key] || 0;
        const isRefund = m.key === 'refund';
        return `
            <div class="pay-row">
                <div class="pay-name">
                    <span class="pay-dot" style="background:${m.color}"></span>
                    <span>${m.name}</span>
                </div>
                <div class="pay-amount ${isRefund ? 'red' : ''}">
                    ${isRefund ? '- ' : ''}¥${Math.abs(amount).toFixed(2)}
                </div>
            </div>
        `;
    }).join('');

    $('paySub').textContent = shiftData.scope === 'shift'
        ? T('cashier.shift.paymentDescShift', { time: hm(shiftInfo && shiftInfo.openedAt) },
            `按支付方式统计本班次（${hm(shiftInfo && shiftInfo.openedAt)} 至今）的实收金额`)
        : T('cashier.shift.paymentDescToday', null, '按支付方式统计今日实收金额（未开班）');
}

function renderOrderSummary() {
    const orders = n => T('cashier.shift.ordersCount', { count: n || 0 }, (n || 0) + ' 单');
    $('doneCount').textContent = orders(shiftData.doneCount);
    $('refundCount').textContent = orders(shiftData.refundCount);
    $('pendingCount').textContent = orders(shiftData.pendingCount);
    $('discountTotal').textContent = '- ¥' + (Number(shiftData.discountTotal) || 0).toFixed(2);
    $('totalAmount').textContent = money(shiftData.totalAmount);
}

function renderCashSummary() {
    $('cashSummary').innerHTML = `
        <div class="cash-summary-row"><span>${T('cashier.shift.openingCashShort', null, '备用金（开班）')}</span><b>${money(shiftData.openingCash)}</b></div>
        <div class="cash-summary-row"><span>${T('cashier.shift.cashIncome', null, '现金收入')}</span><b>${money(shiftData.cashIncome)}</b></div>
        <div class="cash-summary-row"><span>${T('cashier.shift.cashExpenseSummary', null, '现金支出（退菜 / 备用）')}</span><b class="red">- ${money(shiftData.cashExpense)}</b></div>
        <div class="cash-summary-row"><span>${T('cashier.shift.expectedCash', null, '应有现金')}</span><b class="blue">${money(shiftData.expectedCash)}</b></div>
    `;
}

function renderCashInputs() {
    const container = $('cashInputs');
    const denominations = [100, 50, 20, 10, 5, 1, 0.5];
    container.innerHTML = denominations.map(d => `
        <div class="cash-input-row">
            <span class="denom">${d >= 1 ? T('cashier.shift.yuan', { count: d }, d + ' 元') : T('cashier.shift.halfYuan', null, '5 角')}</span>
            <input type="number" min="0" value="${actualCashInputs[d] || 0}" data-denom="${d}"
                   oninput="onCashInput(this)">
            <span class="subtotal" id="subtotal-${d}">¥${((actualCashInputs[d] || 0) * d).toFixed(2)}</span>
        </div>
    `).join('');
    updateCashResult();
}

function onCashInput(input) {
    const denom = parseFloat(input.dataset.denom);
    const count = parseInt(input.value) || 0;
    actualCashInputs[denom] = count;
    $('subtotal-' + denom).textContent = '¥' + (denom * count).toFixed(2);
    updateCashResult();
}

function actualCashTotal() {
    let actual = 0;
    for (const denom in actualCashInputs) {
        actual += parseFloat(denom) * (actualCashInputs[denom] || 0);
    }
    return Math.round(actual * 100) / 100;
}

function updateCashResult() {
    const actual = actualCashTotal();
    const expected = Number(shiftData && shiftData.expectedCash) || 0;
    const diff = Math.round((actual - expected) * 100) / 100;

    $('actualCash').textContent = money(actual);
    const diffEl = $('diffCash');
    diffEl.textContent = (diff >= 0 ? '+' : '') + money(diff);
    diffEl.className = Math.abs(diff) < 0.01 ? 'green' : 'red';
    diffEl.textContent += ' ' + (Math.abs(diff) < 0.01
        ? T('cashier.shift.matched', null, '账实相符')
        : T(diff > 0 ? 'cashier.shift.over' : 'cashier.shift.short', null, diff > 0 ? '长款' : '短款'));
}

// ===================== 现金支出 =====================
function openCashOut() {
    $('outAmount').value = '';
    $('outSubmit').disabled = false;
    outReason = '退菜';
    document.querySelectorAll('#outReasons button').forEach(b => b.classList.toggle('on', b.dataset.r === '退菜'));
    $('outMask').hidden = false;
}

function closeCashOut() { $('outMask').hidden = true; }

function confirmCashOut() {
    const amount = parseFloat($('outAmount').value) || 0;
    if (amount <= 0) { App.toast(T('cashier.shift.invalidExpense', null, '请输入大于 0 的支出金额'), 'warn'); return; }
    $('outSubmit').disabled = true;
    App.post({
        action: 'shiftCashout',
        data: { amount: amount, reason: outReason, operatorNo: App.operatorNo(), operatorName: App.operatorName() }
    });
}

function onCashOutResult(d) {
    $('outSubmit').disabled = false;
    if (!d.success) { App.toast(d.message || T('cashier.shift.cashOutFailed', null, '记账失败'), 'error'); return; }
    const dd = d.data || {};
    closeCashOut();
    App.toast(T('cashier.shift.cashOutSuccess', {
        amount: money(dd.amount), reason: dd.reason, total: money(dd.cashOut)
    }, `已记支出 ${money(dd.amount)}（${dd.reason}），本班支出合计 ${money(dd.cashOut)}`));
    App.post({ action: 'loadShiftData' });
}

// ===================== 确认交班 =====================
function askConfirmShift() {
    if (!shiftData || !shiftInfo) { App.toast(T('cashier.shift.shiftNotReady', null, '班次信息还没加载好'), 'warn'); return; }
    const actual = actualCashTotal();
    const expected = Number(shiftData.expectedCash) || 0;
    const diff = Math.round((actual - expected) * 100) / 100;

    $('closeBody').innerHTML = `
        <div class="cb-row"><span>${T('cashier.shift.closeShift', null, '班次')}</span><b>${T('cashier.shift.closeRange', {
            shiftNo: App.escapeHtml(shiftInfo.shiftNo), time: hm(shiftInfo.openedAt)
        }, `${App.escapeHtml(shiftInfo.shiftNo)}（${hm(shiftInfo.openedAt)} 至今）`)}</b></div>
        <div class="cb-row"><span>${T('cashier.shift.paymentDone', null, '收款笔数 / 已完成')}</span><b>${T('cashier.shift.paymentsOrders', {
            payments: (shiftData.details || []).length, orders: shiftData.doneCount || 0
        }, `${(shiftData.details || []).length} 笔 / ${shiftData.doneCount || 0} 单`)}</b></div>
        <div class="cb-row"><span>${T('cashier.shift.shiftTotal', null, '本班次实收合计')}</span><b class="blue">${money(shiftData.totalAmount)}</b></div>
        <div class="cb-sep"></div>
        <div class="cb-row"><span>${T('cashier.shift.openingCashShort', null, '备用金（开班）')}</span><b>${money(shiftData.openingCash)}</b></div>
        <div class="cb-row"><span>${T('cashier.shift.cashIncome', null, '现金收入')}</span><b>+ ${money(shiftData.cashIncome)}</b></div>
        <div class="cb-row"><span>${T('cashier.shift.cashExpenseSummary', null, '现金支出')}</span><b>- ${money(shiftData.cashExpense)}</b></div>
        <div class="cb-row"><span>${T('cashier.shift.expectedCash', null, '应有现金')}</span><b>${money(expected)}</b></div>
        <div class="cb-row big"><span>${T('cashier.shift.actualCash', null, '实点现金')}</span><b>${money(actual)}</b></div>
        <div class="cb-row big"><span>${T('cashier.shift.difference', null, '差额')}</span><b class="${Math.abs(diff) < 0.01 ? 'green' : 'red'}">${(diff >= 0 ? '+' : '')}${money(diff)} ${Math.abs(diff) < 0.01 ? T('cashier.shift.matched', null, '账实相符') : T(diff > 0 ? 'cashier.shift.over' : 'cashier.shift.short', null, diff > 0 ? '长款' : '短款')}</b></div>
    `;

    const warn = $('closeWarn');
    if (actual <= 0 && expected > 0.005) {
        warn.hidden = false;
        warn.textContent = '⚠️ ' + T('cashier.shift.zeroCountWarn', { expected: money(expected) },
            '实点现金为 0，但应有现金 ' + money(expected) + '，请确认是否已清点钱箱。');
    } else if (Math.abs(diff) > 0.005) {
        warn.hidden = false;
        warn.textContent = '⚠️ ' + T('cashier.shift.differenceWarn', {
            amount: (diff > 0 ? '+' : '') + money(diff)
        }, '存在差额 ' + (diff > 0 ? '+' : '') + money(diff) + '，交班后将记录在案，请确认无误。');
    } else {
        warn.hidden = true;
    }

    $('closeOk').disabled = false;
    $('closeMask').hidden = false;
}

function closeCloseMask() { $('closeMask').hidden = true; }

function doConfirmShift() {
    const actual = actualCashTotal();
    $('closeOk').disabled = true;
    App.post({
        action: 'shiftClose',
        data: {
            actualCash: actual,
            remark: ($('closeRemark').value || '').trim(),
            operatorNo: App.operatorNo(),
            operatorName: App.operatorName()
        }
    });
}

function onCloseResult(d) {
    $('closeOk').disabled = false;
    if (!d.success) { App.toast(d.message || T('cashier.shift.closeFailed', null, '交班失败'), 'error'); return; }
    const dd = d.data || {};
    lastClose = dd;
    closeCloseMask();

    const diff = Number(dd.diffCash) || 0;
    $('doneBody').innerHTML = `
        <div class="done-ok">${T('cashier.shift.archived', null, '本班次已交班归档')}</div>
        <div class="cb-row"><span>${T('cashier.shift.shiftNo', null, '班次号')}</span><b>${App.escapeHtml(dd.shiftNo || '')}</b></div>
        <div class="cb-row"><span>${T('cashier.shift.shiftRevenue', null, '本班实收')}</span><b class="blue">${money(dd.totalAmount)}</b></div>
        <div class="cb-row"><span>${T('cashier.shift.expectedActual', null, '应有 / 实点现金')}</span><b>${money(dd.expectedCash)} / ${money(dd.actualCash)}</b></div>
        <div class="cb-row big"><span>${T('cashier.shift.difference', null, '差额')}</span><b class="${Math.abs(diff) < 0.01 ? 'green' : 'red'}">${(diff >= 0 ? '+' : '')}${money(diff)} ${Math.abs(diff) < 0.01 ? T('cashier.shift.matched', null, '账实相符') : T(diff > 0 ? 'cashier.shift.over' : 'cashier.shift.short', null, diff > 0 ? '长款' : '短款')}</b></div>
    `;
    $('doneMask').hidden = false;
}

function goHome() {
    $('doneMask').hidden = true;
    actualCashInputs = {};
    App.navTo('main');
}

// ===================== 打印 / 返回 =====================
// 打印交接单（带真实明细：收款汇总/现金清点/订单明细/菜品销量汇总）
function printShift() {
    const src = shiftData || { payments: {} };
    const actual = actualCashTotal();
    App.post({
        action: 'printShift',
        data: Object.assign({}, src, {
            actualCash: actual,
            operator: App.operatorName(),
            openingCash: src.openingCash || (shiftInfo ? shiftInfo.openingCash : 0)
        })
    });
}

function goBack() { App.post({ action: 'goBack' }); }

// 支出原因选择
document.addEventListener('click', (e) => {
    const btn = e.target.closest && e.target.closest('#outReasons button');
    if (btn) {
        outReason = btn.dataset.r;
        document.querySelectorAll('#outReasons button').forEach(b => b.classList.toggle('on', b === btn));
    }
});

// 蒙层点击关闭
['outMask', 'closeMask'].forEach(id => {
    document.addEventListener('click', (e) => {
        if (e.target && e.target.id === id) $(id).hidden = true;
    });
});
