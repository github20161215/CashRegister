var state = {
    list: [], page: 1, pages: 1, total: 0,
    summary: {},
    keyword: '', searchTimer: null
};

function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (m) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m]; }); }
function T(key, params, fallback) { return App.t(key, params, fallback); }
function money(n) {
    var locale = App.getLocale ? App.getLocale() : 'zh-CN';
    try {
        return Number(n || 0).toLocaleString(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    } catch (e) {
        return Number(n || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
}
function dateShort(s) { return s ? String(s).slice(5).replace('-', '/') : ''; }
function timeShort(s) { return s ? String(s).slice(5, 16) : ''; }

window.addEventListener('DOMContentLoaded', function () {
    renderStats();
    load();
    $('searchInput').addEventListener('input', function () {
        clearTimeout(state.searchTimer);
        state.searchTimer = setTimeout(function () {
            state.keyword = $('searchInput').value.trim();
            state.page = 1;
            load();
        }, 350);
    });
});

function load() {
    App.post({
        action: 'loadCredits',
        data: { page: state.page, pageSize: 10, keyword: state.keyword }
    });
}

App.onMessage(function (event) {
    var msg = event.data || {};
    if (msg.action === 'creditListResult') onListResult(msg.data || {});
    else if (msg.action === 'creditSettleResult') onSettleResult(msg.data || {});
    else if (msg.action === 'creditSaveResult') onSaveResult(msg.data || {});
    else if (msg.action === 'creditRemindResult') onRemindResult(msg.data || {});
});

function onListResult(d) {
    if (d.success === false) {
        App.toast(d.message || T('cashier.credit.loadFailed', null, '加载失败'), 'error');
        return;
    }
    var r = d.data || {};
    state.list = r.list || [];
    state.total = r.total || 0;
    state.pages = r.pages || 1;
    if (r.page) state.page = r.page;
    state.summary = r.summary || state.summary;
    renderTable();
    renderStats();
    renderPager();
}

function renderTable() {
    var tbody = $('creditTableBody');
    if (!state.list.length) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:#999;padding:40px;">' +
            esc(T('cashier.credit.empty', null, '暂无挂账记录')) + '</td></tr>';
        return;
    }
    tbody.innerHTML = state.list.map(function (c) {
        var remain = c.remainAmount;
        var cls = 'unpaid', txt = c.status;
        if (c.status === '已结清') {
            cls = 'done';
            txt = T('cashier.credit.settled', null, '已结清');
        } else if (c.status === '部分结清') {
            cls = 'partial';
            txt = T('cashier.credit.partial', null, '部分结清');
        } else if (c.isOverdue) {
            cls = 'overdue';
            txt = T('cashier.credit.overdueDays', { days: c.overdueDays || 0 }, '超期 ' + (c.overdueDays || 0) + ' 天');
        }
        var amountHtml = '¥' + money(c.amount);
        if (c.paidAmount > 0 && c.status !== '已结清') {
            amountHtml += '<div class="amt-sub">' + esc(T('cashier.credit.paidRemain', {
                paid: '¥' + money(c.paidAmount),
                remain: '¥' + money(remain)
            }, '已收 ¥' + money(c.paidAmount) + ' · 余 ¥' + money(remain))) + '</div>';
        }
        var contact = esc(c.contactName || '—') + (c.contactPhone ? '<div class="contact-phone">' + esc(c.contactPhone) + '</div>' : '');
        var action = c.status === '已结清'
            ? '<span class="settled-at">' + esc(T('cashier.credit.settledAt', {
                time: timeShort(c.settledAt)
            }, timeShort(c.settledAt) + ' 结清')) + '</span>'
            : '<span class="action-link" onclick="settle(' + c.id + ')">' +
                esc(T('cashier.credit.settleAction', null, '结清')) + '</span>';
        return '<tr>' +
            '<td><div class="customer-name">' + esc(c.customerName) + '</div><div class="order-no">' + esc(c.orderNo) + '</div></td>' +
            '<td>' + contact + '</td>' +
            '<td class="amount">' + amountHtml + '</td>' +
            '<td>' + timeShort(c.creditTime) + '</td>' +
            '<td class="due-date ' + (c.isOverdue ? 'overdue' : '') + '">' + dateShort(c.dueDate) + '</td>' +
            '<td><span class="status-tag ' + cls + '">' + esc(txt) + '</span></td>' +
            '<td>' + action + '</td>' +
            '</tr>';
    }).join('');
}

function renderStats() {
    var s = state.summary;
    $('sumCount').textContent = s.unpaidCount || 0;
    $('sumAmount').textContent = '¥' + money(s.unpaidAmount);
    $('creditSummary').innerHTML = T('cashier.credit.summary', {
        count: '<b id="sumCount">' + (s.unpaidCount || 0) + '</b>',
        amount: '<b id="sumAmount">¥' + money(s.unpaidAmount) + '</b>'
    }, '未结清 ' + (s.unpaidCount || 0) + ' 笔 · 合计 ¥' + money(s.unpaidAmount));
    $('statTotal').textContent = money(s.unpaidAmount);
    $('monthSummary').textContent = T('cashier.credit.monthCredit', {
        amount: '¥' + money(s.monthCredit)
    }, '本月累计挂账 ¥' + money(s.monthCredit)) + ' · ' +
        T('cashier.credit.monthSettled', {
            amount: '¥' + money(s.monthSettled)
        }, '已结清 ¥' + money(s.monthSettled));
    $('statCount').textContent = s.unpaidCount || 0;
    $('customerSummary').textContent = T('cashier.credit.customers', {
        count: s.customerCount || 0
    }, '涉及 ' + (s.customerCount || 0) + ' 位客户 / 企业');
    $('statOverdue').textContent = s.overdueCount || 0;
    $('statOverdueAmount').textContent = '¥' + money(s.overdueAmount);
    $('statOverdueSub').textContent = (s.overdueCount > 0)
        ? T('cashier.credit.overdueSummary', {
            days: s.maxOverdueDays || 0
        }, '最长超期 ' + (s.maxOverdueDays || 0) + ' 天，建议今日催收')
        : T('cashier.credit.noOverdue', null, '暂无超期');
}

function pageNumbers(pages, cur) {
    var nums = [];
    if (pages <= 7) {
        for (var i = 1; i <= pages; i++) nums.push(i);
    } else {
        nums.push(1);
        var start = Math.max(2, cur - 2), end = Math.min(pages - 1, cur + 2);
        if (start > 2) nums.push('...');
        for (var j = start; j <= end; j++) nums.push(j);
        if (end < pages - 1) nums.push('...');
        nums.push(pages);
    }
    return nums;
}

function renderPager() {
    var p = $('pager');
    if (state.pages <= 1 && state.total <= 10) { p.hidden = true; return; }
    p.hidden = false;
    $('pgInfo').textContent = T('cashier.credit.pageInfo', {
        total: state.total, page: state.page, pages: state.pages
    }, '共 ' + state.total + ' 条 · 每页 10 条 · ' + state.page + ' / ' + state.pages);
    $('pgPrev').disabled = state.page <= 1;
    $('pgNext').disabled = state.page >= state.pages;
    $('pgNums').innerHTML = pageNumbers(state.pages, state.page).map(function (n) {
        if (n === '...') return '<span class="pg-dots">···</span>';
        return '<button class="pg-num' + (n === state.page ? ' active' : '') + '" onclick="goPage(' + n + ')">' + n + '</button>';
    }).join('');
}

window.goPage = function (n) {
    if (n < 1 || n > state.pages || n === state.page) return;
    state.page = n;
    load();
};
window.turnPage = function (delta) { goPage(state.page + delta); };

window.settle = function (id) {
    var c = state.list.filter(function (x) { return x.id === id; })[0];
    if (!c) return;
    if (!App.confirm) { doSettle(id); return; }
    App.confirm(
        T('cashier.credit.settleTitle', null, '挂账结清'),
        T('cashier.credit.settleConfirm', {
            customer: c.customerName,
            order: c.orderNo,
            amount: '¥' + money(c.remainAmount)
        }, '确认「' + c.customerName + '」' + c.orderNo + '（¥' + money(c.remainAmount) + '）已结清？'),
        function () { doSettle(id); }
    );
};

function doSettle(id) {
    App.post({
        action: 'settleCredit',
        data: { id: id, operatorNo: App.operatorNo ? App.operatorNo() : '', operatorName: App.operatorName ? App.operatorName() : '' }
    });
}

function onSettleResult(d) {
    if (d.success === false) {
        App.toast(d.message || T('cashier.credit.settleFailed', null, '结清失败'), 'error');
        return;
    }
    App.toast(T('cashier.credit.settledToast', null, '已结清'), 'success');
    load();
}

/* ===== 新增挂账 ===== */
window.openAdd = function () {
    var d = new Date();
    $('fCustomer').value = ''; $('fContact').value = ''; $('fPhone').value = '';
    $('fAmount').value = ''; $('fRemark').value = '';
    $('fDue').value = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    $('addMask').hidden = false;
};
window.closeAdd = function () { $('addMask').hidden = true; };

window.submitAdd = function () {
    var customerName = $('fCustomer').value.trim();
    var amount = parseFloat($('fAmount').value);
    var dueDate = $('fDue').value;
    if (!customerName) {
        App.toast(T('cashier.credit.customerRequired', null, '请填写客户名称'), 'warn');
        return;
    }
    if (!amount || amount <= 0) {
        App.toast(T('cashier.credit.amountRequired', null, '请填写正确的挂账金额'), 'warn');
        return;
    }
    if (!dueDate) {
        App.toast(T('cashier.credit.dueRequired', null, '请选择约定结清日期'), 'warn');
        return;
    }
    App.post({
        action: 'addCredit',
        data: {
            customerName: customerName,
            contactName: $('fContact').value.trim(),
            contactPhone: $('fPhone').value.trim(),
            amount: amount, dueDate: dueDate,
            remark: $('fRemark').value.trim(),
            operatorNo: App.operatorNo ? App.operatorNo() : '',
            operatorName: App.operatorName ? App.operatorName() : ''
        }
    });
};

function onSaveResult(d) {
    if (d.success === false) {
        App.toast(d.message || T('cashier.credit.addFailed', null, '新增失败'), 'error');
        return;
    }
    App.toast(T('cashier.credit.added', {
        number: (d.data && d.data.orderNo) || ''
    }, '已挂账 · 单号 ' + ((d.data && d.data.orderNo) || '')), 'success');
    closeAdd();
    state.page = 1;
    load();
}

/* ===== 批量催收 ===== */
window.batchRemind = function () {
    var overdue = (state.summary.overdueCount || 0);
    if (!overdue) {
        App.toast(T('cashier.credit.noOverdueToast', null, '当前没有超期挂账'), 'warn');
        return;
    }
    if (!App.confirm) { doRemind(); return; }
    App.confirm(
        T('cashier.credit.remindTitle', null, '批量催收'),
        T('cashier.credit.remindConfirm', {
            count: overdue
        }, '确定向 ' + overdue + ' 笔超期挂账的客户发送催收提醒？'),
        doRemind
    );
};

function doRemind() {
    App.post({
        action: 'batchRemind',
        data: { operatorNo: App.operatorNo ? App.operatorNo() : '', operatorName: App.operatorName ? App.operatorName() : '' }
    });
}

function onRemindResult(d) {
    if (d.success === false) {
        App.toast(d.message || T('cashier.credit.remindFailed', null, '催收失败'), 'error');
        return;
    }
    App.toast(T('cashier.credit.reminded', {
        count: (d.data && d.data.reminded) || 0
    }, '已向 ' + ((d.data && d.data.reminded) || 0) + ' 位超期客户发送催收提醒'), 'success');
}

function goBack() { App.back(); }
