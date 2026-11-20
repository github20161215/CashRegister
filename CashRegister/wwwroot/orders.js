/**
 * orders.js — 收银端「订单查询」（设计稿 07 / 63 / 64）
 *
 * 数据通道（C# 透传 pos-order-*）：
 *   列表   App.post({action:'ordersList',   data:{page,pageSize,status,keyword,dateFrom,dateTo,payMethod,cashier,minAmt,maxAmt}})
 *          → ordersListResult     {success,message,data:{list,total,pages,counts,today,cashiers}}
 *   详情   App.post({action:'ordersDetail', data:{id}})
 *          → ordersDetailResult   {success,message,data:{...order,dishes,payments,refund}}
 *   退单   App.post({action:'ordersRefund', data:{orderId,reason,reasonText,fundMode,remark,operatorNo}})
 *          → ordersRefundResult   {success,message,data:{executed,amount}}  收银员 → executed:false 转审批
 *   审批   App.post({action:'ordersRefundApprove', data:{id,approve,operatorNo}})
 *          → ordersRefundApproveResult
 *   挂单   App.post({action:'ordersHold',   data:{orderId,reason,note,remindMin,operatorNo}}) → ordersHoldResult
 *   取回   App.post({action:'ordersResume', data:{orderId,operatorNo}}) → ordersResumeResult
 *   导出   App.post({action:'ordersExport', data:{...筛选}}) → ordersExportResult → 生成 XLSX →
 *          App.post({action:'exportXlsx', data:{name,base64}}) → exportXlsxResult（C# 落盘 文档\立收富导出\）
 *   补打   App.post({action:'printReceipt', data:ReceiptDto}) → printReceiptResult
 */
(function () {
    'use strict';

    var PAGE_SIZE = 15;
    var T = function (key, params, fallback) { return App.t(key, params, fallback); };
    var PAY_KEYS = {
        '扫码支付': 'wechatAlipay', '现金': 'cash', '银行卡': 'bankCard',
        '会员余额': 'memberBalance', '团购券核销': 'voucher', '退款': 'refund'
    };
    var STATUS_KEYS = {
        '进行中': 'ongoing', '已结账': 'done', '待结账': 'pending',
        '已退单': 'refunded', '待审批': 'approval'
    };
    var FUND_KEYS = { origin: 'originalRoute', cash: 'refundCash', balance: 'toBalance' };
    var REFUND_REASON_KEYS = {
        '顾客取消': 'clientCancelled', '上错菜': 'wrongItem',
        '菜品问题': 'dishProblem', '其它': 'other'
    };
    function payName(method) {
        var key = PAY_KEYS[method];
        return key ? T('cashier.orders.' + key, null, method) : (method || '—');
    }
    function statusText(status) {
        var key = STATUS_KEYS[status];
        return key ? T('cashier.orders.' + key, null, status) : status;
    }
    function fundName(mode) {
        var key = FUND_KEYS[mode];
        return key ? T('cashier.orders.' + key, null, mode) : mode;
    }
    function refundReasonName(reason) {
        var key = REFUND_REASON_KEYS[reason];
        return key ? T('cashier.orders.' + key, null, reason) : (reason || '');
    }

    var state = {
        tab: 'all',                 // all | 进行中 | 已结账 | 待结账 | 已退单 | 待审批
        page: 1, pages: 1, total: 0,
        list: [],
        detail: null,
        detailId: null,
        loading: false,
        filters: {
            keyword: '',
            datePreset: 'today',    // today/yesterday/week/month/lastMonth/custom
            dateFrom: '', dateTo: '',
            payMethod: '', cashier: '',
            minAmt: 0, maxAmt: 0
        },
        refundOrderId: 0,
        refundAmount: 0,
        refundItems: [],
        refundActionId: '',
        approveActionId: '',
        approveKey: '',
        fundMode: 'cash',
        busy: false,                // 防重复提交
        // 订单页撤单 / 退菜
        cancelBusy: false,
        cancelRequirePassword: true,   // 门店设置：撤台/撤单是否要求密码（缺省开启）
        cancelActionId: '',            // 本次撤单幂等键（网络重试复用）
        // 撤单记录
        auditModalOpen: false,
        auditPage: 1,
        auditPages: 1,
        auditBusy: false,
        returnOrderId: 0,
        returnOpts: null,
        returnQueue: [],
        returnBusy: false
    };

    function $(id) { return document.getElementById(id); }
    function newPosActionId(kind) {
        return 'pos_' + kind + '_' + Date.now().toString(16) + '_' + Math.random().toString(16).slice(2, 10);
    }
    function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }

    /** 当前登录角色：店长/管理员/老板 有审批与直退权限 */
    function role() {
        var u = App.getUser() || {};
        return String(u.role || T('cashier.common.cashierRole', null, '收银员'));
    }
    function canApprove() {
        var r = role();
        return r === '店长' || r === '管理员' || r === '老板';
    }

    // ===================== 日期预设 =====================
    function presetRange(preset) {
        var d = new Date();
        function fmt(x) { return x.getFullYear() + '-' + String(x.getMonth() + 1).padStart(2, '0') + '-' + String(x.getDate()).padStart(2, '0'); }
        if (preset === 'today') return { from: fmt(d), to: fmt(d) };
        if (preset === 'yesterday') { d.setDate(d.getDate() - 1); return { from: fmt(d), to: fmt(d) }; }
        if (preset === 'week') { var e = new Date(); var s = new Date(); s.setDate(s.getDate() - 6); return { from: fmt(s), to: fmt(e) }; }
        if (preset === 'month') return { from: fmt(new Date(d.getFullYear(), d.getMonth(), 1)), to: fmt(d) };
        if (preset === 'lastMonth') {
            var first = new Date(d.getFullYear(), d.getMonth() - 1, 1);
            var last = new Date(d.getFullYear(), d.getMonth(), 0);
            return { from: fmt(first), to: fmt(last) };
        }
        return { from: state.filters.dateFrom, to: state.filters.dateTo };
    }

    function buildQuery(page) {
        var f = state.filters;
        var range = presetRange(f.datePreset);
        return {
            page: page || 1,
            pageSize: PAGE_SIZE,
            status: state.tab === 'all' ? '' : state.tab,
            keyword: f.keyword || '',
            dateFrom: range.from || '',
            dateTo: range.to || '',
            payMethod: f.payMethod || '',
            cashier: f.cashier || '',
            minAmt: f.minAmt || 0,
            maxAmt: f.maxAmt || 0
        };
    }

    function appliedText() {
        var f = state.filters;
        var names = {
            today: T('cashier.orders.today', null, '今天'),
            yesterday: T('cashier.orders.yesterday', null, '昨天'),
            week: T('cashier.orders.last7', null, '近 7 天'),
            month: T('cashier.orders.thisMonth', null, '本月'),
            lastMonth: T('cashier.orders.lastMonth', null, '上月'),
            custom: T('cashier.orders.custom', null, '自定义')
        };
        var range = presetRange(f.datePreset);
        var parts = [(f.datePreset === 'custom' ? (range.from + '~' + range.to) : names[f.datePreset])];
        parts.push(state.tab === 'all' ? T('cashier.orders.allStatuses', null, '全部状态') : statusText(state.tab));
        if (f.payMethod) parts.push(payName(f.payMethod));
        if (f.cashier) parts.push(f.cashier);
        if (f.keyword) parts.push('“' + f.keyword + '”');
        return T('cashier.orders.applied', { value: parts.join(' · ') }, '已选条件：' + parts.join(' · '));
    }

    // ===================== 列表加载 =====================
    function loadList(page) {
        if (state.loading) return;
        state.loading = true;
        if (page === 1) $('orderList').innerHTML = '<div class="empty-tip">' + T('cashier.orders.loading', null, '加载中…') + '</div>';
        App.post({ action: 'ordersList', data: buildQuery(page || 1) });
        setTimeout(function () { state.loading = false; }, 5000);   // 回执丢失兜底
    }

    // 分页：step = -1 上一页 / 1 下一页
    window.goPage = function (step) {
        var target = state.page + step;
        if (target < 1 || target > state.pages) return;
        loadList(target);
        $('orderList').scrollTop = 0;
    };

    function renderPager() {
        var pager = $('pager');
        if (state.pages <= 1 && state.total <= PAGE_SIZE) { pager.hidden = true; return; }
        pager.hidden = false;
        $('pgInfo').textContent = T('cashier.orders.pageInfo', {
            page: state.page, pages: state.pages, total: state.total
        }, state.page + ' / ' + state.pages + ' 页 · 共 ' + state.total + ' 单');
        $('pgPrev').disabled = state.page <= 1;
        $('pgNext').disabled = state.page >= state.pages;
    }

    function switchTab(tab) {
        state.tab = tab;
        document.querySelectorAll('#filterTabs .tab').forEach(function (b) {
            b.classList.toggle('active', b.getAttribute('data-tab') === tab);
        });
        state.detailId = null;
        renderDetailEmpty();
        loadList(1);
    }

    function onSearch() {
        state.filters.keyword = $('searchInput').value.trim();
        loadList(1);
    }

    // orders.html 用内联 onclick="switchTab('...')" / onSearch() 调用，
    // 而本文件整体包在 IIFE 里——不挂到 window 就会「函数未定义」，表现为
    // 页签点不动、搜索点了没反应（此前 goPage/openFilter/exportOrders 已挂，唯独这两个漏了）。
    window.switchTab = switchTab;
    window.onSearch = onSearch;

    // ===================== 回执渲染 =====================
    function renderListResult(data) {
        state.page = data.page || 1;
        state.pages = data.pages || 1;
        state.total = data.total || 0;

        var summary = data.summary || data.today || {};
        $('todayCount').textContent = summary.count || 0;
        $('todayAmount').textContent = money(summary.amount || 0);
        var dateNames = {
            today: T('cashier.orders.today', null, '今天'),
            yesterday: T('cashier.orders.yesterday', null, '昨天'),
            week: T('cashier.orders.last7', null, '近 7 天'),
            month: T('cashier.orders.thisMonth', null, '本月'),
            lastMonth: T('cashier.orders.lastMonth', null, '上月'),
            custom: (state.filters.dateFrom + '~' + state.filters.dateTo)
        };
        var filterLabel = dateNames[state.filters.datePreset] || T('cashier.orders.currentFilter', null, '当前筛选');
        $('summaryLabel').textContent = T('cashier.orders.summary', {
            range: filterLabel,
            status: state.tab === 'all'
                ? T('cashier.orders.orderStatus', null, '订单')
                : statusText(state.tab)
        }, filterLabel + (state.tab === 'all' ? '订单' : state.tab));

        var c = data.counts || {};
        $('countAll').textContent = c.all || 0;
        $('countOngoing').textContent = c.ongoing || 0;
        $('countDone').textContent = c.done || 0;
        $('countPending').textContent = c.pending || 0;
        $('countRefunded').textContent = c.refunded || 0;
        $('countApproval').textContent = c.approval || 0;

        // 收银员下拉（首次）
        var cashiers = data.cashiers || [];
        if (cashiers.length && $('fCashier').options.length <= 1) {
            cashiers.forEach(function (n) {
                var op = document.createElement('option');
                op.value = n; op.textContent = n;
                $('fCashier').appendChild(op);
            });
        }

        state.list = data.list || [];

        renderList();
        renderPager();
    }

    function statusTag(s) {
        var classes = { '进行中': 'ongoing', '已结账': 'done', '待结账': 'pending', '已退单': 'refunded', '待审批': 'approval' };
        return '<span class="tag ' + (classes[s] || '') + '">' + esc(statusText(s)) + '</span>';
    }

    function renderList() {
        var box = $('orderList');
        if (!state.list.length) {
            box.innerHTML = '<div class="empty-tip"><span style="font-size:28px">🗒</span><br><br>' +
                T('cashier.orders.emptyOrders', null, '当前条件下暂无订单') +
                '<br><small style="color:#b0b7c3">' +
                T('cashier.orders.emptyOrdersHint', null, '换个日期或清空筛选试试') + '</small></div>';
            return;
        }
        box.innerHTML = state.list.map(function (o) {
            var isRefund = o.status === '已退单';
            var holdBadge = o.holdFlag ? '<span class="tag hold">' +
                esc(T('cashier.orders.hold', { number: o.holdNo || '' }, '挂单 ' + (o.holdNo || ''))) + '</span>' : '';
            var orderLabel = o.orderMode === 'quick'
                ? (o.pickupNo
                    ? (T('cashier.orders.pickupNo', { number: o.pickupNo }, '取餐号 ' + o.pickupNo) + ' · ' +
                        T('cashier.orders.quickMode', null, '收银点餐'))
                    : T('cashier.orders.quickMode', null, '收银点餐'))
                : (esc(o.tableNo || '—') + ' · ' + T('cashier.orders.dineIn', null, '堂食') + ' ' +
                    T('cashier.orders.personCount', { count: o.people || 0 }, (o.people || 0) + ' 人'));
            var displayAmount = Number(o.settledAmount != null ? o.settledAmount : o.amount) || 0;
            var amountHtml = isRefund
                ? '<div class="amt"><del>' + money(displayAmount) + '</del><small class="refunded-amt">' +
                    T('cashier.orders.refundedAmount', { amount: money(o.refundAmount || displayAmount) },
                        '已退 ' + money(o.refundAmount || displayAmount)) + '</small></div>'
                : '<div class="amt">' + money(displayAmount) + '</div>';
            return '<div class="order-item' + (o.id === state.detailId ? ' active' : '') + '" onclick="selectOrder(' + o.id + ')">' +
                '<div class="oi-top"><span class="oi-table">' + orderLabel + '</span>' +
                statusTag(o.status) + holdBadge + amountHtml + '</div>' +
                '<div class="oi-bottom"><span class="oi-no">#' + esc(o.orderNo) + '</span>' +
                '<span class="oi-meta">' + esc((o.time || '').length > 16 ? (o.time || '').substring(5, 16) : (o.time || '')) +
                (o.payMethod ? ' · ' + esc(payName(o.payMethod)) : '') +
                ' · ' + esc(o.cashier || '—') + '</span>' +
                '<span class="oi-count">' +
                T('cashier.orders.itemCount', { count: o.itemCount || 0 }, (o.itemCount || 0) + ' 项') + ' / ' +
                T('cashier.orders.qtyCount', { count: o.qtyCount || 0 }, (o.qtyCount || 0) + ' 件') + '</span></div>' +
                (Number(o.tenderedAmount) > 0.001
                    ? '<div class="oi-tender">' +
                        T('cashier.orders.tenderedTotal', null, '顾客实交') + ' ' + money(o.tenderedAmount) +
                        ' · ' + T('cashier.pay.change', null, '应找零') + ' ' + money(o.changeAmount || 0) +
                      '</div>'
                    : '') +
                (o.status === '待审批' ? '<div class="oi-approve">' +
                    T('cashier.orders.refundRequest', null, '退单申请') + ' · ' + esc(refundReasonName(o.refundReason)) + ' ' + money(o.amount) +
                    ' · ' + T('cashier.orders.applicant', { name: o.requestedName || '—' }, '申请人 ' + (o.requestedName || '—')) +
                    '</div>' : '') +
                '</div>';
        }).join('');
    }

    // ===================== 详情 =====================
    window.selectOrder = function (id) {
        state.detailId = id;
        renderList();
        $('detailPanel').innerHTML = '<div class="empty-tip">' + T('cashier.orders.loading', null, '加载中…') + '</div>';
        App.post({ action: 'ordersDetail', data: { id: id, operatorNo: App.operatorNo() } });
    };

    function renderDetailEmpty() {
        $('detailPanel').innerHTML = '<div class="empty-tip">' + T('cashier.orders.selectOrder', null, '请从左侧选择订单') + '</div>';
    }

    function dishRow(d) {
        var name = esc(d.name) + (d.spec ? ' <small>（' + esc(d.spec) + '）</small>' : '');
        return '<div class="dish-row"><span>' + name + ' × ' + d.qty + '</span><b>' + money(d.price * d.qty) + '</b></div>';
    }

    function renderDetail(d) {
        state.detail = d;
        var isApprovalRow = d.status === '待审批';
        var isRefunded = d.status === '已退单';
        var isPending = d.status === '待结账';

        // ---- 头部按钮 ----
        var headBtns = '';
        if (!isApprovalRow) headBtns += '<button class="btn-mini" onclick="reprintReceipt()">🧾 ' +
            T('cashier.orders.reprint', null, '补打小票') + '</button>';
        if (d.status === '已结账') headBtns += '<button class="btn-mini danger" onclick="openRefund()">⊘ ' +
            T('cashier.orders.refund', null, '退单') + '</button>';
        if (isRefunded && d.refund) {
            headBtns = '<span class="refund-badge">' +
                T('cashier.orders.refundedAmount', { amount: money(d.refundAmount || d.refund.amount) },
                    '已退 ' + money(d.refundAmount || d.refund.amount)) + ' · ' +
                esc(fundName(d.refund.fundMode)) + '</span>' + headBtns;
        }

        // ---- 基础信息 ----
        var payText = (d.payments && d.payments.length)
            ? d.payments.map(function (p) { return payName(p.method); }).filter(function (v, i, a) { return a.indexOf(v) === i; }).join(' + ')
            : payName(d.payMethod);

        var html =
            '<div class="dp-head"><span class="dp-no">#' + esc(d.orderNo) + '</span><span class="dp-btns">' + headBtns + '</span></div>' +
            '<div class="dp-info">' +
            (d.orderMode === 'quick'
                ? row(T('cashier.orders.orderMode', null, '订单模式'), d.pickupNo
                    ? (T('cashier.orders.pickupNo', { number: d.pickupNo }, '取餐号 ' + d.pickupNo) + ' · ' +
                        T('cashier.orders.quickMode', null, '收银点餐'))
                    : T('cashier.orders.quickMode', null, '收银点餐'))
                : row(T('cashier.orders.tablePeople', null, '桌台 / 人数'), esc(d.tableNo || '—') + ' · ' +
                    T('cashier.orders.dineIn', null, '堂食') + ' ' +
                    T('cashier.orders.personCount', { count: d.people || 0 }, (d.people || 0) + ' 人'))) +
            row(T('cashier.orders.time', null, '时间'), esc(d.time || '—')) +
            row(T('cashier.orders.serverCashier', null, '服务员 / 收银员'), esc(d.waiter || '—') + ' / ' + esc(d.cashier || '—')) +
            row(T('cashier.orders.dishes', null, '菜品'), T('cashier.orders.itemCount', { count: d.itemCount || 0 },
                (d.itemCount || 0) + ' 项') + ' / ' + T('cashier.orders.qtyCount', { count: d.qtyCount || 0 },
                (d.qtyCount || 0) + ' 件')) +
            (d.memberName ? row(T('cashier.orders.member', null, '会员'), esc(d.memberName) +
                (d.memberLevel ? '（' + esc(d.memberLevel) + '）' : '')) : '') +
            row(T('cashier.orders.payment', null, '支付方式'), esc(payText)) +
            '</div>';

        // ---- 金额 ----
        // 应收口径必须与结账内核一致：菜品金额 + 服务费 − 活动让利 − 会员折扣 − 优惠券
        // 原先直接显示 Amount（只有菜品原价），服务费与会员折扣没计入合计，
        // 导致「应收合计」和下面「收款记录」对不上（差额 = 服务费 − 折扣）。
        var fee = Number(d.serviceFee) || 0;
        var totalDue = round2(Number(d.amount) + fee
            - (Number(d.promoAmount) || 0) - (Number(d.memberDiscount) || 0) - (Number(d.couponDiscount) || 0));
        if (d.payableTotal != null) totalDue = round2(Number(d.payableTotal));
        else if (Number(d.settledAmount) > 0.001) totalDue = round2(Number(d.settledAmount));
        html += '<div class="dp-amounts">';
        html += arow(T('cashier.orders.subtotal', null, '菜品小计'), money(d.subtotal));
        if (fee > 0.005) html += arow(T('cashier.orders.serviceFee', null, '服务费'), '+' + money(fee));
        if (d.promoAmount > 0.005) html += arow(T('cashier.orders.promotion', {
            name: esc(d.promoName || '')
        }, '优惠活动（' + (d.promoName || '') + '）'), '-' + money(d.promoAmount), 'red');
        if (d.memberDiscount > 0.005) html += arow(T('cashier.orders.memberDiscount', null, '会员折扣') +
            (d.memberLevel ? '（' + esc(d.memberLevel) + '）' : ''), '-' + money(d.memberDiscount), 'red');
        if (d.couponDiscount > 0.005) html += arow(T('cashier.orders.coupon', {
            name: esc(d.couponName || T('cashier.orders.couponFallback', null, '券'))
        }, '优惠券（' + (d.couponName || '券') + '）'), '-' + money(d.couponDiscount), 'red');
        html += arow(T('cashier.orders.totalDue', null, '应收合计'), money(totalDue), 'big blue');
        // 顾客实交 / 找零 / 实际收入分开显示：实交含找零，实际收入=净收款+会员抵扣，
        // 有退款时再显示退款合计和净收入，禁止把三者混成一个数字。
        if (d.tenderedTotal != null) {
            html += arow(T('cashier.orders.tenderedTotal', null, '顾客实交'), money(d.tenderedTotal));
            html += arow(T('cashier.pay.change', null, '应找零'), money(d.changeTotal || 0));
        }
        if (Number(d.balanceUsedTotal) > 0.001) {
            html += arow(T('cashier.pay.balanceDeduction', null, '会员余额抵扣'), money(d.balanceUsedTotal));
        }
        if (d.discountTotal != null) {
            html += arow(T('cashier.orders.discountTotal', null, '优惠合计'), '-' + money(d.discountTotal), 'red');
        }
        if (d.actualIncome != null) {
            html += arow(T('cashier.orders.actualIncome', null, '实际收入'), money(d.actualIncome), 'big');
        }
        if (Number(d.refundedTotal) > 0.001) {
            html += arow(T('cashier.orders.refundedAmountHeader', null, '已退金额'), '-' + money(d.refundedTotal), 'red');
            if (d.netIncome != null) html += arow(T('cashier.orders.netIncome', null, '净收入'), money(d.netIncome), 'big');
        }
        html += '</div>';

        // ---- 菜品明细 ----
        html += '<div class="dp-card"><div class="dp-card-title">' + T('cashier.orders.dishDetails', null, '菜品明细') + '</div>';
        if (d.dishes && d.dishes.length) html += d.dishes.map(dishRow).join('');
        else html += '<div class="dp-muted">' + T('cashier.orders.noDishes', null, '（无菜品记录）') + '</div>';
        html += '</div>';

        // ---- 收款记录 ----
        if (d.payments && d.payments.length) {
            html += '<div class="dp-card"><div class="dp-card-title">' +
                T('cashier.orders.paymentRecords', { count: d.payments.length }, '收款记录（' + d.payments.length + ' 笔）') + '</div>';
            d.payments.forEach(function (p) {
                var tendered = p.tenderedAmount != null ? Number(p.tenderedAmount) : Number(p.amount) + Number(p.changeAmount || 0);
                var income = p.actualIncome != null ? Number(p.actualIncome) : Number(p.amount) + Number(p.balanceUsed || 0);
                html += '<div class="dish-row"><span>' + esc(payName(p.method)) +
                    (p.payerName ? ' · ' + esc(p.payerName) : '') + ' <small>' + esc((p.paidAt || '').substring(5, 16)) + '</small>' +
                    '<br><small>' + T('cashier.orders.tenderedTotal', null, '顾客实交') + ' ' + money(tendered) +
                    ' · ' + T('cashier.pay.change', null, '应找零') + ' ' + money(p.changeAmount || 0) +
                    ' · ' + T('cashier.orders.payIncome', null, '入账') + ' ' + money(income) +
                    '</small></span><b>' + money(income) + '</b></div>';
            });
            html += '</div>';
        }

        // ---- 挂单信息 ----
        if (d.holdFlag) {
            html += '<div class="hold-strip">🕐 ' +
                esc(T('cashier.orders.hold', { number: d.holdNo || '' }, '挂单 ' + (d.holdNo || ''))) + ' · ' + esc(d.holdReason || '') +
                (d.holdNote ? ' · ' + esc(d.holdNote) : '') + '</div>';
        }

        // ---- 退单信息 ----
        if (isRefunded && d.refund) {
            var refundReason = d.refund.reasonText
                ? refundReasonName(d.refund.reason) + '（' + d.refund.reasonText + '）'
                : refundReasonName(d.refund.reason);
            html += '<div class="refund-strip">' + T('cashier.orders.refundStrip', {
                amount: money(d.refund.amount),
                reason: esc(refundReason)
            }, '已退单：' + money(d.refund.amount) + ' · ' + refundReason) + ' · ' + esc(fundName(d.refund.fundMode)) +
                ' · ' + T('cashier.orders.applicant', { name: d.refund.requestedName || '—' },
                    '申请人 ' + (d.refund.requestedName || '—')) +
                ' · ' + T('cashier.orders.approvedBy', { name: d.refund.approvedName || '—' },
                    '审批 ' + (d.refund.approvedName || '—')) + '</div>';
        }
        if (d.remark && !isApprovalRow) html += '<div class="dp-remark">' +
            T('cashier.orders.remarkLine', { text: esc(d.remark) }, '备注：' + d.remark) + '</div>';

        // ---- 底部动作 ----
        if (isApprovalRow) {
            var rid = d.refundId;
            if (canApprove()) {
                html += '<div class="dp-actions two">' +
                    '<button class="btn-ghost-big" onclick="approveRefund(' + rid + ', false)">' +
                    T('cashier.orders.reject', null, '驳回申请') + '</button>' +
                    '<button class="btn-primary-big" onclick="approveRefund(' + rid + ', true)">✓ ' +
                    T('cashier.orders.approveRefund', { amount: money(d.amount) }, '批准退款 ' + money(d.amount)) + '</button></div>';
            } else {
                html += '<div class="hold-strip">⏳ ' +
                    T('cashier.orders.waitingApproval', { name: d.requestedName || '—' },
                        '退单申请待店长审批（' + (d.requestedName || '—') + '）') + '</div>';
            }
        } else if (isPending || d.status === '进行中') {
            // 挂单中的单必须先取回（取回后状态回到进行中），否则收款会被后端拒；
            // 进行中 / 非挂单的待结账单可直接进结账页（收款内核只接受「进行中」状态）
            if (d.holdFlag) {
                html += '<div class="dp-actions"><button class="btn-hold-big" onclick="resumeHold(' + d.id + ')">🕐 ' +
                    T('cashier.orders.resumeHold', null, '取回挂单 · 继续点餐 / 收银') + '</button></div>' +
                    '<div class="hold-strip">' + T('cashier.orders.resumeHoldHint', null, '挂单中的订单需先取回，取回后即可继续收银结账') + '</div>';
            } else {
                html += '<div class="dp-actions"><button class="btn-primary-big" onclick="continuePay(' + d.id + ')">' +
                    T('cashier.orders.continuePay', null, '继续收银 · 去结账') + '</button></div>';
                // 进行中订单：订单查询页直接撤单 / 退菜（与点餐页共享同一套后端流程）
                if (d.status === '进行中') {
                    html += '<div class="dp-actions two">' +
                        '<button class="btn-ghost-big" onclick="openReturn()">↩ ' +
                        T('cashier.orders.returnDish', null, '退菜') + '</button>' +
                        '<button class="btn-hold-big danger" onclick="cancelOrder()">⊘ ' +
                        T('cashier.orders.cancelOrder', null, '撤单') + '</button></div>';
                }
            }
        }

        $('detailPanel').innerHTML = html;
        $('detailPanel').scrollTop = 0;
    }

    function row(k, v) { return '<div class="i-row"><span>' + k + '</span><b>' + v + '</b></div>'; }
    function arow(k, v, cls) { return '<div class="a-row ' + (cls || '') + '"><span>' + k + '</span><b>' + v + '</b></div>'; }

    // ===================== 详情动作 =====================
    /** 继续收银：组装 checkoutData 跳结账页 */
    window.continuePay = function (id) {
        var d = state.detail;
        if (!d || d.id !== id) return;
        var data = {
            items: (d.dishes || []).map(function (x) { return { name: x.name, spec: x.spec, price: x.price, qty: x.qty }; }),
            totalAmount: Number(d.settledAmount != null ? d.settledAmount : d.amount),
            orderId: d.id,
            orderNo: d.orderNo,
            orderMode: d.orderMode,
            pickupNo: d.pickupNo,
            tableNo: d.tableNo,
            people: d.people,
            waiter: d.waiter,
            openTime: d.time,
            remark: d.remark || '',
            dishCount: d.qtyCount || 0
        };
        try { sessionStorage.setItem('checkoutData', JSON.stringify(data)); } catch (e) { /* 忽略 */ }
        App.navTo('pay');
    };

    /** 取回挂单 */
    window.resumeHold = function (id) {
        App.post({ action: 'ordersResume', data: { orderId: id, operatorNo: App.operatorNo() } });
    };

    // ===================== 撤单 / 退菜（进行中订单） =====================
    /** 撤单原因快捷项 */
    var CANCEL_REASONS = [
        { key: 'cashier.orders.customerCancelled', text: '顾客取消' },
        { key: 'cashier.orders.cancelReasonWrongTable', text: '开错台/点错单' },
        { key: 'cashier.orders.cancelReasonMoveTable', text: '客人换桌' },
        { key: 'cashier.orders.cancelReasonDuplicate', text: '重复开单' },
        { key: 'cashier.orders.other', text: '其他' }
    ];

    /** 与后端 tableOrderCancelCore 一致：门店开启后所有角色撤单/撤台都必须验密 */
    function needsCancelPassword() {
        return state.cancelRequirePassword !== false;
    }

    function showCancelErr(msg) {
        var el = $('cancelErr');
        if (!el) return;
        el.textContent = msg || '';
        el.hidden = !msg;
    }

    /** 撤单：整单作废，释放桌台/取餐号，撤销后厨票；原因必填，密码按门店设置 */
    window.cancelOrder = function () {
        var d = state.detail;
        if (!d || !d.id) return;
        if (state.cancelBusy) return;
        var quick = d.orderMode === 'quick';
        var items = (d.dishes || []).filter(function (it) { return Number(it.effectiveQty || it.qty) > 0; });
        var summary = items.slice(0, 8).map(function (it) {
            return (it.name || '') + ' ×' + Number(it.effectiveQty || it.qty || 1);
        }).join('、') || T('cashier.orders.cancelNoItems', null, '无有效菜品');
        if (items.length > 8) summary += '…';
        $('cancelInfo').innerHTML =
            '<div><small>' + esc(T('cashier.orders.orderNo', null, '订单号')) + '</small><b>#' + esc(d.orderNo || d.id) + '</b></div>' +
            '<div><small>' + esc(T('cashier.orders.orderMode', null, '订单模式')) + '</small><b>' +
                esc(quick ? T('cashier.orders.auditModeQuick', null, '直接点餐') : T('cashier.orders.auditModeTable', null, '桌台')) +
                (quick ? '' : ' · ' + esc(d.tableNo || '—')) + '</b></div>' +
            '<div><small>' + esc(T('cashier.orders.amount', null, '金额')) + '</small><b class="danger">' +
                money(d.settledAmount != null ? d.settledAmount : d.amount) + '</b></div>' +
            '<div style="flex:2;"><small>' + esc(T('cashier.orders.dishes', null, '菜品')) + '</small><b style="font-weight:500;">' +
                esc(summary) + '</b></div>';

        // 原因快捷项：点击填入输入框；「其他」清空供自定义
        var chips = $('cancelReasonChips');
        chips.querySelectorAll('.chip').forEach(function (btn) {
            btn.classList.toggle('on', false);
            btn.onclick = function () {
                chips.querySelectorAll('.chip').forEach(function (x) { x.classList.remove('on'); });
                btn.classList.add('on');
                var val = btn.getAttribute('data-reason') || '';
                var label = (btn.textContent || '').trim() || val;
                var inp = $('cancelReasonText');
                if (val === '其他') { inp.value = ''; inp.focus(); }
                else inp.value = label;
            };
        });
        var first = chips.querySelector('.chip');
        if (first) { first.classList.add('on'); }
        $('cancelReasonText').value = T('cashier.orders.customerCancelled', null, '顾客取消');
        showCancelErr('');
        var needPwd = needsCancelPassword();
        $('cancelPwdWrap').hidden = !needPwd;
        $('cancelPassword').value = '';
        var u = App.getUser() || {};
        $('cancelPwdTip').textContent = needPwd
            ? (u.hasReturnPwd === false
                ? T('cashier.orders.cancelPasswordNotSet', null, '该账号尚未设置退菜/撤单密码，请联系店长设置')
                : T('cashier.orders.cancelPasswordHint', null, '门店已开启撤单密码，请输入本人退菜/撤单密码'))
            : '';
        $('cancelSubmitBtn').disabled = false;
        state.cancelActionId = newPosActionId('cancel');
        $('cancelModal').hidden = false;
        setTimeout(function () { try { (needPwd ? $('cancelPassword') : $('cancelReasonText')).focus(); } catch (e) { /* 触摸屏 */ } }, 80);
    };

    window.closeCancel = function () {
        if (state.cancelBusy) return;
        $('cancelModal').hidden = true;
        $('cancelPassword').value = '';
        $('cancelReasonText').value = '';
        showCancelErr('');
    };

    window.submitCancelOrder = function () {
        var d = state.detail;
        if (!d || !d.id || state.cancelBusy) return;
        var reason = ($('cancelReasonText').value || '').trim();
        if (reason.length < 2 || reason.length > 100) {
            showCancelErr(T('cashier.orders.cancelReasonRequired', null, '请填写 2-100 字的撤单原因'));
            return;
        }
        var needPwd = needsCancelPassword();
        var pwd = needPwd ? ($('cancelPassword').value || '').trim() : '';
        if (needPwd && !/^\d{4,8}$/.test(pwd)) {
            showCancelErr(T('cashier.orders.cancelPasswordInvalid', null, '请输入 4-8 位数字撤单密码'));
            return;
        }
        state.cancelBusy = true;
        $('cancelSubmitBtn').disabled = true;
        showCancelErr('');
        var data = {
            orderId: Number(d.id),
            tableId: 0,
            reason: reason,
            operatorNo: App.operatorNo(),
            device: App.deviceName ? App.deviceName() : '收银机',
            clientActionId: state.cancelActionId || (state.cancelActionId = newPosActionId('cancel'))
        };
        if (needPwd) data.cancelPassword = pwd;   // 仅本次请求内存携带，不落存储
        App.post({ action: 'cancelTableOrder', data: data });
    };

    // ===================== 撤单记录（老板/店长/管理员） =====================
    window.caPage = 1;

    function renderCancelAuditRows(d) {
        state.auditBusy = false;
        state.auditPage = Number(d.page) || 1;
        state.auditPages = Number(d.pages) || 1;
        window.caPage = state.auditPage;

        // 操作员工下拉：保留当前选择
        var sel = $('caOperator');
        var cur = sel.value;
        var opts = ['<option value="">' + esc(T('cashier.orders.unlimited', null, '不限')) + '</option>'];
        (d.operators || []).forEach(function (op) {
            opts.push('<option value="' + esc(op.operatorNo) + '">' +
                esc(op.operatorName ? (op.operatorName + '（' + op.operatorNo + '）') : op.operatorNo) + '</option>');
        });
        sel.innerHTML = opts.join('');
        sel.value = cur;

        var summary = d.summary || {};
        $('cancelAuditSummary').textContent = T('cashier.orders.cancelAuditSummary', {
            count: Number(d.total) || 0,
            amount: money(summary.amount || 0)
        }, '共 ' + (Number(d.total) || 0) + ' 条撤单记录 · 合计 ' + money(summary.amount || 0));

        var list = d.list || [];
        if (!list.length) {
            $('cancelAuditList').innerHTML = '<div class="audit-empty">' +
                esc(T('cashier.orders.cancelAuditEmpty', null, '当前条件下暂无撤单记录')) + '</div>';
        } else {
            $('cancelAuditList').innerHTML = list.map(function (r) {
                var mode = r.orderMode === 'table'
                    ? T('cashier.orders.auditModeTable', null, '桌台')
                    : T('cashier.orders.auditModeQuick', null, '直接点餐');
                var pwd = r.passwordVerified
                    ? '<span class="audit-badge pwd">' + esc(T('cashier.orders.auditPasswordYes', null, '已验证密码')) + '</span>'
                    : '<span class="audit-badge free">' + esc(T('cashier.orders.auditPasswordNo', null, '免密')) + '</span>';
                var table = r.tableNo ? ' · ' + esc(T('cashier.orders.table', null, '桌台')) + ' ' + esc(r.tableNo) : '';
                return '<div class="audit-row">' +
                    '<div class="audit-main">' +
                        '<div class="audit-title">#' + esc(r.orderNo || r.orderId) +
                            '<span class="audit-mode">' + esc(mode) + '</span>' + table + '</div>' +
                        '<div class="audit-sub">' + esc(r.canceledAt || '') + ' · ' +
                            esc(r.operatorName || r.operatorNo || '—') +
                            (r.operatorRole ? '（' + esc(r.operatorRole) + '）' : '') +
                            ' · ' + esc(r.device || '—') + '</div>' +
                        '<div class="audit-reason">' + esc(T('cashier.orders.cancelReason', null, '撤单原因')) +
                            '：' + esc(r.reason || '—') + '</div>' +
                    '</div>' +
                    '<div class="audit-side">' +
                        '<div class="audit-amount">' + money(r.totalAmount || 0) + '</div>' +
                        '<div class="audit-sub">' +
                            esc(T('cashier.orders.itemCount', { count: r.itemCount || 0 }, (r.itemCount || 0) + ' 项')) +
                        '</div>' + pwd +
                    '</div>' +
                '</div>';
            }).join('');
        }

        $('caPager').hidden = state.auditPages <= 1;
        $('caPageInfo').textContent = T('cashier.orders.pageInfo', {
            page: state.auditPage, pages: state.auditPages, total: Number(d.total) || 0
        }, state.auditPage + ' / ' + state.auditPages + ' 页 · 共 ' + (Number(d.total) || 0) + ' 单');
        $('caPrev').disabled = state.auditPage <= 1;
        $('caNext').disabled = state.auditPage >= state.auditPages;
    }

    window.openCancelAudits = function () {
        if (!canApprove()) {
            App.toast(T('cashier.orders.auditNoPermission', null, '仅老板/店长可查看撤单记录'), 'warn');
            return;
        }
        $('cancelAuditModal').hidden = false;
        var d = new Date();
        var fmt = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        if (!$('caDateFrom').value) $('caDateFrom').value = fmt;
        if (!$('caDateTo').value) $('caDateTo').value = fmt;
        window.loadCancelAudits(1);
    };

    window.closeCancelAudits = function () {
        $('cancelAuditModal').hidden = true;
    };

    window.loadCancelAudits = function (page) {
        if (state.auditBusy) return;
        page = Math.max(1, Number(page) || 1);
        window.caPage = page;
        state.auditBusy = true;
        $('cancelAuditList').innerHTML = '<div class="audit-empty">' +
            esc(T('cashier.orders.loading', null, '加载中…')) + '</div>';
        App.post({
            action: 'cancelAudits',
            data: {
                page: page,
                pageSize: 20,
                dateFrom: $('caDateFrom').value || '',
                dateTo: $('caDateTo').value || '',
                operatorNo: $('caOperator').value || '',
                orderMode: $('caMode').value || '',
                keyword: ($('caKeyword').value || '').trim()
            }
        });
    };

    /** 打开退菜弹窗：只列出未上桌且未退的数量 */
    window.openReturn = function () {
        var d = state.detail;
        if (!d || !d.id) return;
        state.returnOrderId = Number(d.id);
        state.returnOpts = null;
        state.returnQueue = [];
        state.returnBusy = false;
        $('returnReason').value = '订单查询页手动退菜';
        $('returnPassword').value = '';
        $('returnSubmit').disabled = false;
        renderReturnItems();
        $('returnModal').hidden = false;
    };

    window.closeReturn = function () {
        if (state.returnBusy) return;
        $('returnModal').hidden = true;
    };

    function renderReturnItems() {
        var box = $('returnItems');
        var items = (state.detail && state.detail.items) || [];
        var rows = items.filter(function (it) { return Number(it.returnableQty) > 0; });
        if (!rows.length) {
            box.innerHTML = '<div class="dp-muted" style="padding:10px 0;">' +
                T('cashier.orders.noReturnable', null, '没有可退的菜品（已上桌 / 已退 / 已退款）') + '</div>';
            return;
        }
        box.innerHTML = rows.map(function (it) {
            var max = Number(it.returnableQty) || 0;
            return '<div class="dish-row" style="align-items:center;gap:8px;">' +
                '<span style="flex:1;">' + esc(it.name) +
                (it.spec ? ' <small>（' + esc(it.spec) + '）</small>' : '') +
                '<br><small>可退 ' + max + ' 份 · ' + money(it.price) + '/份</small></span>' +
                '<input type="number" class="return-qty" data-item="' + Number(it.id) + '"' +
                ' min="0" max="' + max + '" value="0" style="width:64px;text-align:center;">' +
                '</div>';
        }).join('');
    }

    window.submitReturn = function () {
        if (state.returnBusy) return;
        var orderId = state.returnOrderId;
        if (!orderId) return;
        var queue = [];
        var items = (state.detail && state.detail.items) || [];
        var bad = false;
        document.querySelectorAll('#returnItems .return-qty').forEach(function (inp) {
            var qty = Math.max(0, parseInt(inp.value, 10) || 0);
            if (qty <= 0) return;
            var itemId = Number(inp.dataset.item);
            var it = items.filter(function (x) { return Number(x.id) === itemId; })[0];
            var max = it ? Number(it.returnableQty) || 0 : 0;
            if (qty > max) { bad = true; return; }
            queue.push({ itemId: itemId, qty: qty });
        });
        if (bad) { App.toast(T('cashier.orders.returnQtyTooLarge', null, '退菜数量不能超过可退数量'), 'warn'); return; }
        if (!queue.length) { App.toast(T('cashier.orders.returnPick', null, '请填写要退的份数'), 'warn'); return; }
        state.returnQueue = queue;
        state.returnOpts = {
            reason: ($('returnReason').value || '').trim() || '订单查询页手动退菜',
            returnPassword: ($('returnPassword').value || '').trim()
        };
        state.returnBusy = true;
        $('returnSubmit').disabled = true;
        sendNextReturn();
    };

    function sendNextReturn() {
        if (!state.returnQueue.length) { finishReturn(); return; }
        var it = state.returnQueue[0];
        App.post({
            action: 'orderItemReturn',
            data: {
                orderId: state.returnOrderId,
                itemId: it.itemId,
                qty: it.qty,
                reason: state.returnOpts.reason,
                returnPassword: state.returnOpts.returnPassword,
                clientActionId: newPosActionId('return'),
                operatorNo: App.operatorNo(),
                device: App.deviceName ? App.deviceName() : '收银机'
            }
        });
    }

    function finishReturn() {
        state.returnBusy = false;
        state.returnQueue = [];
        $('returnSubmit').disabled = false;
        $('returnModal').hidden = true;
        App.toast(T('cashier.orders.returnSuccess', null, '退菜成功，金额与后厨票已同步'), 'success', 3000);
        if (state.detailId) selectOrder(state.detailId);
        loadList(state.page);
    }

    /** 补打小票：由订单详情组装 ReceiptDto（与 pay.js buildReceipt 字段对齐） */
    window.reprintReceipt = function () {
        var d = state.detail;
        if (!d) return;
        var shop = {};
        try { shop = JSON.parse(localStorage.getItem('shopInfo') || '{}'); } catch (e) { /* 忽略 */ }
        var payments = (d.payments || []).map(function (p) {
            return { method: p.method, amount: p.amount, balanceUsed: p.balanceUsed, changeAmount: p.changeAmount, payerName: p.payerName };
        });
        var received = (d.payments || []).reduce(function (s, p) { return s + (Number(p.amount) + Number(p.balanceUsed || 0)); }, 0);
        // 补打小票的应收必须与详情页同口径（菜品 + 服务费 − 各类优惠），
        // 否则小票上「应收金额」会小于下面「收款明细」的合计
        var fee = Number(d.serviceFee) || 0;
        var totalDue = round2(Number(d.amount) + fee
            - (Number(d.promoAmount) || 0) - (Number(d.memberDiscount) || 0) - (Number(d.couponDiscount) || 0));
        if (Number(d.settledAmount) > 0.001) totalDue = round2(Number(d.settledAmount));
        var opName = App.operatorName ? App.operatorName() : '';
        var opNo = App.operatorNo ? App.operatorNo() : '';
        var receipt = {
            // V2 生效模板按 docType 查询（无模板时宿主保持旧固定版式）
            docType: d.status === '已结账' ? 'settle' : 'prebill',
            shopName: shop.shopName || T('cashier.common.brandName', null, '立收富'),
            title: d.status === '已结账' ? T('cashier.orders.reprintSettle', null, '结账单（补打）') : T('cashier.orders.reprintPre', null, '预结单（补打）'),
            address: shop.address || '',
            phone: shop.phone || '',
            contact: shop.phone || '',
            orderTime: d.time || '',
            orderNo: String(d.orderNo || ''),
            pickupNo: String(d.pickupNo || ''),
            tableNo: String(d.tableNo || ''),
            people: Number(d.people) || 0,
            waiter: d.waiter || '',
            operator: opName + (opNo ? '（' + opNo + '）' : ''),
            openTime: d.time || '',
            remark: d.remark || '',
            items: (d.dishes || []).map(function (x) { return { name: x.name, spec: x.spec, price: x.price, qty: x.qty }; }),
            payments: payments,
            totalAmount: totalDue,
            serviceFee: fee,
            serviceMode: d.serviceMode || '',
            serviceRate: Number(d.serviceRate) || 0,
            promoName: d.promoName || '',
            promoAmount: Number(d.promoAmount) || 0,
            memberLevel: d.memberLevel || '',
            memberDiscount: Number(d.memberDiscount) || 0,
            couponName: d.couponName || '',
            couponDiscount: Number(d.couponDiscount) || 0,
            received: received,
            balanceUsed: (d.payments || []).reduce(function (s, p) { return s + Number(p.balanceUsed || 0); }, 0),
            change: (d.payments || []).reduce(function (s, p) { return s + Number(p.changeAmount || 0); }, 0),
            remain: 0,
            payMethod: (PAY_NAMES[d.payMethod] || d.payMethod || ''),
            memberName: d.memberName || '',
            settled: d.status === '已结账'
        };
        App.toast(T('cashier.orders.printSending', null, '正在发送补打…'), 'info');
        App.post({ action: 'printReceipt', data: receipt });
    };

    // ===================== 退单弹窗（64） =====================
    window.openRefund = function () {
        var d = state.detail;
        if (!d) return;
        if (d.status !== '已结账') { App.toast(T('cashier.orders.onlySettled', null, '仅已结账订单可以退单'), 'warn'); return; }
        state.refundOrderId = d.id;
        state.refundActionId = newPosActionId('refund');
        state.refundAmount = (d.payments && d.payments.length)
            ? d.payments.reduce(function (s, p) { return s + p.amount + p.balanceUsed; }, 0)
            : d.amount;
        // 部分退款：列出剩余可退行；不勾选任何行 = 整单退款（服务端按剩余实收计算）
        state.refundItems = (d.items || []).filter(function (it) { return Number(it.effectiveQty) > 0; });
        var rfBox = $('rfItems');
        if (rfBox) {
            if (!state.refundItems.length) {
                rfBox.innerHTML = '<div style="padding:8px 0;color:#8A94A6;font-size:12px;">' +
                    T('cashier.orders.noRefundableItems', null, '没有可退款菜品') + '</div>';
            } else {
                rfBox.innerHTML = state.refundItems.map(function (it, i) {
                    return '<label style="display:flex;align-items:center;gap:8px;padding:7px 0;border-bottom:1px solid #F6F7FA;">' +
                        '<input type="checkbox" data-rf-check="' + i + '" style="flex:none;">' +
                        '<span style="flex:1;min-width:0;">' + esc(it.name) +
                        (it.itemNote ? ' <small style="color:#8A94A6;">· ' + esc(it.itemNote) + '</small>' : '') +
                        '<small style="color:#8A94A6;">（' + T('cashier.dining.canReturn', { count: it.effectiveQty }, '可退 ' + it.effectiveQty + ' 份') + '）</small></span>' +
                        '<input type="number" data-rf-qty="' + i + '" min="1" max="' + Number(it.effectiveQty) + '" value="1" disabled ' +
                        'style="width:56px;flex:none;padding:4px 6px;border:1px solid #E2E8F0;border-radius:6px;">' +
                        '</label>';
                }).join('');
                rfBox.querySelectorAll('[data-rf-check]').forEach(function (cb) {
                    cb.addEventListener('change', function () {
                        var i = cb.getAttribute('data-rf-check');
                        var qty = rfBox.querySelector('[data-rf-qty="' + i + '"]');
                        if (qty) qty.disabled = !cb.checked;
                    });
                });
            }
        }
        $('rfOrderNo').textContent = '#' + d.orderNo;
        $('rfTable').textContent = (d.tableNo || '—') + ' · ' +
            T('cashier.orders.personCount', { count: d.people || 0 }, (d.people || 0) + ' 人');
        $('rfAmount').textContent = money(state.refundAmount);
        $('rfRemark').value = '';
        state.fundMode = 'cash';
        document.querySelectorAll('#fundTabs .chip').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-fund') === 'cash'); });
        // 权限提示：店长及以上直接退款，收银员走审批
        var tip = $('rfPermTip'), bottom = $('rfBottomTip');
        if (canApprove()) {
            tip.textContent = '🔐 ' + T('cashier.orders.hasPermission', { role: role() },
                '当前账号（' + role() + '）有退单权限，确定后立即执行退款');
            tip.classList.remove('warn-tip'); tip.classList.add('ok-tip');
            bottom.textContent = T('cashier.orders.hasPermissionTip', null, '有权限 · 确定后立即执行退款');
        } else {
            tip.textContent = '🔐 ' + T('cashier.orders.needsPermission', { role: role() },
                '退单需要店长及以上权限：当前账号为' + role() + '，提交后进入待审批');
            tip.classList.add('warn-tip'); tip.classList.remove('ok-tip');
            bottom.textContent = T('cashier.orders.refundApprovalTip', null, '退单需店长审批，提交后自动发起退款');
        }
        $('refundModal').hidden = false;
    };

    window.closeRefund = function () { $('refundModal').hidden = true; };

    window.submitRefund = function () {
        if (state.busy) return;
        var reasonEl = document.querySelector('input[name="rfReason"]:checked');
        var reason = reasonEl ? reasonEl.value : '';
        var reasonText = '';
        if (reason === '上错菜') reason = '上错菜';
        if (reason === '其它') {
            reasonText = ($('rfRemark').value || '').trim();
            if (!reasonText) { App.toast(T('cashier.orders.otherReasonRequired', null, '选择「其它」时请在备注中说明原因'), 'warn'); return; }
        }
        if (!reason) { App.toast(T('cashier.orders.reasonRequired', null, '请选择退单原因'), 'warn'); return; }
        // 勾选行 = 部分退款；未勾选 = 整单退款
        var lines = [];
        var rfBox = $('rfItems');
        if (rfBox) {
            rfBox.querySelectorAll('[data-rf-check]:checked').forEach(function (cb) {
                var idx = Number(cb.getAttribute('data-rf-check'));
                var qtyEl = rfBox.querySelector('[data-rf-qty="' + idx + '"]');
                var qty = qtyEl ? Math.floor(Number(qtyEl.value) || 0) : 0;
                var it = state.refundItems[idx];
                if (!it || qty <= 0) return;
                if (qty > Number(it.effectiveQty)) qty = Number(it.effectiveQty);
                lines.push({ itemId: it.id, qty: qty });
            });
            if (rfBox.querySelector('[data-rf-check]:checked') && !lines.length) {
                App.toast(T('cashier.orders.refundQtyRequired', null, '请填写部分退款的菜品数量'), 'warn');
                return;
            }
        }
        state.busy = true;
        App.post({
            action: 'ordersRefund',
            data: {
                orderId: state.refundOrderId,
                items: lines,
                reason: reason,
                reasonText: reasonText,
                fundMode: state.fundMode,
                remark: ($('rfRemark').value || '').trim(),
                operatorNo: App.operatorNo(),
                // 同一退单弹窗的网络重试复用同一动作 ID；服务端返回首次响应快照。
                clientActionId: state.refundActionId || (state.refundActionId = newPosActionId('refund'))
            }
        });
        setTimeout(function () { state.busy = false; }, 5000);
    };

    window.approveRefund = function (refundId, approve) {
        if (state.busy) return;
        if (!approve && !confirm(T('cashier.orders.rejectConfirm', null, '确定驳回该退单申请？'))) return;
        if (approve && !confirm(T('cashier.orders.approveConfirm', null, '确定批准退款？批准后立即执行退款，不可撤销。'))) return;
        state.busy = true;
        var key = refundId + ':' + (approve ? '1' : '0');
        if (state.approveKey !== key) {
            state.approveKey = key;
            state.approveActionId = newPosActionId('approve');
        }
        App.post({
            action: 'ordersRefundApprove',
            data: {
                id: refundId, approve: approve, operatorNo: App.operatorNo(),
                clientActionId: state.approveActionId || (state.approveActionId = newPosActionId('approve'))
            }
        });
        setTimeout(function () { state.busy = false; }, 5000);
    };

    // ===================== 筛选弹窗（63） =====================
    window.openFilter = function () {
        var f = state.filters;
        document.querySelectorAll('#dateChips .chip').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-preset') === f.datePreset); });
        $('dateRange').hidden = f.datePreset !== 'custom';
        var range = presetRange(f.datePreset);
        $('dateFrom').value = range.from || '';
        $('dateTo').value = range.to || '';
        document.querySelectorAll('#statusChips .chip').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-status') === (state.tab === 'all' ? '' : state.tab)); });
        document.querySelectorAll('#payChips .chip').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-pay') === f.payMethod); });
        $('fCashier').value = f.cashier || '';
        $('fMinAmt').value = f.minAmt || '';
        $('fMaxAmt').value = f.maxAmt || '';
        $('fKeyword').value = f.keyword || '';
        $('filterModal').hidden = false;
    };

    window.closeFilter = function () { $('filterModal').hidden = true; };

    window.applyFilter = function () {
        var on = function (sel, attr) {
            var el = document.querySelector(sel + ' .chip.on');
            return el ? el.getAttribute(attr) : '';
        };
        state.filters.datePreset = on('#dateChips', 'data-preset') || 'today';
        state.filters.payMethod = on('#payChips', 'data-pay');
        state.filters.cashier = $('fCashier').value;
        state.filters.minAmt = Number($('fMinAmt').value) || 0;
        state.filters.maxAmt = Number($('fMaxAmt').value) || 0;
        state.filters.keyword = ($('fKeyword').value || '').trim();
        $('searchInput').value = state.filters.keyword;
        if (state.filters.datePreset === 'custom') {
            state.filters.dateFrom = $('dateFrom').value;
            state.filters.dateTo = $('dateTo').value;
            if (!state.filters.dateFrom || !state.filters.dateTo) {
                App.toast(T('cashier.orders.customDateRequired', null, '请选择自定义日期区间'), 'warn');
                return;
            }
        }
        // 弹窗内状态与左侧 tab 联动
        var st = on('#statusChips', 'data-status');
        var tab = st === '' ? 'all' : st;
        document.querySelectorAll('#filterTabs .tab').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-tab') === tab); });
        state.tab = tab;
        $('filterDot').hidden = false;
        $('appliedText').textContent = appliedText();
        closeFilter();
        state.detailId = null;
        renderDetailEmpty();
        loadList(1);
    };

    // chips 单选样式（事件委托）
    document.addEventListener('click', function (ev) {
        // 退单原因卡片：卡片里没有 .chip，必须放在 .chip 提前 return 之前，
        // 否则永远走不到 —— 线上「退单原因点不动」就是这个顺序问题
        var reason = ev.target.closest('.reason');
        if (reason) {
            document.querySelectorAll('#reasonGrid .reason').forEach(function (b) { b.classList.remove('on'); });
            reason.classList.add('on');
            var input = reason.querySelector('input');
            if (input) input.checked = true;
            return;
        }
        var chip = ev.target.closest('.chip');
        if (!chip) return;
        var group = chip.parentElement;
        // fund-tabs（退单弹窗的资金处理）和 chips（筛选弹窗）都是单选 chip 组
        if (group && (group.classList.contains('chips') || group.classList.contains('fund-tabs'))) {
            group.querySelectorAll('.chip').forEach(function (b) { b.classList.remove('on'); });
            chip.classList.add('on');
            if (chip.getAttribute('data-preset')) {
                $('dateRange').hidden = chip.getAttribute('data-preset') !== 'custom';
                if (chip.getAttribute('data-preset') !== 'custom') {
                    var r = presetRange(chip.getAttribute('data-preset'));
                    $('dateFrom').value = r.from || '';
                    $('dateTo').value = r.to || '';
                }
            }
            if (chip.getAttribute('data-fund')) state.fundMode = chip.getAttribute('data-fund');
            if (chip.closest('#reasonGrid') === null && chip.getAttribute('data-status')) {
                $('appliedText').textContent = appliedText();
            }
        }
    });

    // ===================== 导出 =====================
    window.exportOrders = function () {
        if (state.busy) return;
        state.busy = true;
        var q = buildQuery(1);
        q.pageSize = 2000;
        App.post({ action: 'ordersExport', data: q });
        setTimeout(function () { state.busy = false; }, 8000);
    };

    function exportXlsx(rows) {
        var header = [
            T('cashier.orders.orderNo', null, '订单号'),
            T('cashier.orders.orderMode', null, '订单模式'),
            T('cashier.orders.pickupNumber', null, '取餐号'),
            T('cashier.orders.table', null, '桌台'),
            T('cashier.orders.people', null, '人数'),
            T('cashier.orders.status', null, '状态'),
            T('cashier.orders.time', null, '时间'),
            T('cashier.orders.amount', null, '金额'),
            T('cashier.orders.refundedAmountHeader', null, '已退金额'),
            T('cashier.orders.payment', null, '支付方式'),
            T('cashier.orders.member', null, '会员'),
            T('cashier.orders.cashier', null, '收银员'),
            T('cashier.orders.server', null, '服务员'),
            T('cashier.orders.dishLineCount', null, '菜品项数'),
            T('cashier.orders.quantityCount', null, '件数'),
            T('cashier.orders.holdNo', null, '挂单号')
        ];
        var body = (rows || []).map(function (o) {
            return [
                o.orderNo,
                o.orderMode === 'quick'
                    ? T('cashier.orders.quickMode', null, '收银点餐')
                    : T('cashier.main.tableOrdering', null, '桌台点餐'),
                o.pickupNo || '',
                o.tableNo, Number(o.people) || 0, statusText(o.status), o.time,
                round2(o.settledAmount != null ? o.settledAmount : o.amount), round2(o.refundAmount),
                payName(o.payMethod), o.memberName || '', o.cashier || '', o.waiter || '',
                Number(o.itemCount) || 0, Number(o.qtyCount) || 0, o.holdNo || ''
            ];
        });
        var sheetName = T('cashier.orders.exportSheet', null, '订单导出');
        App.post({ action: 'exportXlsx', data: {
            name: sheetName, base64: bytesToBase64(buildXlsx(header, body, sheetName))
        } });
    }

    function round2(v) { return Math.round((Number(v) || 0) * 100) / 100; }

    // ============ 最小 XLSX 生成（无第三方依赖） ============
    // 客户反馈「导出的订单打不开」：原先是纯文本 CSV，客户要的是能直接双击打开的 Excel。
    // 这里按 OOXML 规范直接拼一个标准 .xlsx（zip 存储、inlineStr 免共享串表），
    // 生成逻辑已用 openpyxl 实测校验（中文/含逗号引号的字段/数字类型均正确）。
    function utf8Bytes(str) {
        var out = [];
        for (var i = 0; i < str.length; i++) {
            var c = str.charCodeAt(i);
            if (c < 0x80) out.push(c);
            else if (c < 0x800) out.push(0xc0 | (c >> 6), 0x80 | (c & 0x3f));
            else if (c >= 0xd800 && c <= 0xdbff) {
                var c2 = str.charCodeAt(++i);
                var cp = 0x10000 + ((c - 0xd800) << 10) + (c2 - 0xdc00);
                out.push(0xf0 | (cp >> 18), 0x80 | ((cp >> 12) & 0x3f), 0x80 | ((cp >> 6) & 0x3f), 0x80 | (cp & 0x3f));
            } else { out.push(0xe0 | (c >> 12), 0x80 | ((c >> 6) & 0x3f), 0x80 | (c & 0x3f)); }
        }
        return new Uint8Array(out);
    }
    function xmlEsc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' }[c];
        });
    }
    var CRC_TABLE = (function () {
        var t = new Uint32Array(256);
        for (var n = 0; n < 256; n++) {
            var c = n;
            for (var k = 0; k < 8; k++) c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
            t[n] = c >>> 0;
        }
        return t;
    })();
    function crc32(bytes) {
        var c = 0xffffffff;
        for (var i = 0; i < bytes.length; i++) c = CRC_TABLE[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
        return (c ^ 0xffffffff) >>> 0;
    }
    function colName(n) {                       // 1 → A，27 → AA
        var s = '';
        while (n > 0) { var r = (n - 1) % 26; s = String.fromCharCode(65 + r) + s; n = (n - r - 1) / 26; }
        return s;
    }
    function cellXml(ref, v, styleIdx) {
        var st = styleIdx ? ' s="' + styleIdx + '"' : '';
        if (v == null || v === '') return '<c r="' + ref + '"' + st + '/>';
        if (typeof v === 'number' && isFinite(v)) return '<c r="' + ref + '"' + st + '><v>' + v + '</v></c>';
        return '<c r="' + ref + '"' + st + ' t="inlineStr"><is><t xml:space="preserve">' + xmlEsc(v) + '</t></is></c>';
    }
    function concatBytes(arrs) {
        var total = 0, i;
        for (i = 0; i < arrs.length; i++) total += arrs[i].length;
        var out = new Uint8Array(total), p = 0;
        for (i = 0; i < arrs.length; i++) { out.set(arrs[i], p); p += arrs[i].length; }
        return out;
    }
    function u32(n) { var b = new Uint8Array(4); new DataView(b.buffer).setUint32(0, n >>> 0, true); return b; }
    function u16(n) { var b = new Uint8Array(2); new DataView(b.buffer).setUint16(0, n & 0xffff, true); return b; }

    function buildXlsx(header, rows, sheetName) {
        var head = '<row r="1">' + header.map(function (h, i) { return cellXml(colName(i + 1) + '1', h, 1); }).join('') + '</row>';
        var body = rows.map(function (r, ri) {
            var n = ri + 2;
            return '<row r="' + n + '">' + (r || []).map(function (v, ci) { return cellXml(colName(ci + 1) + n, v); }).join('') + '</row>';
        }).join('');
        var sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' +
            head + body + '</sheetData></worksheet>';
        var files = [
            ['[Content_Types].xml',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' +
                '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' +
                '<Default Extension="xml" ContentType="application/xml"/>' +
                '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' +
                '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' +
                '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' +
                '</Types>'],
            ['_rels/.rels',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
                '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' +
                '</Relationships>'],
            ['xl/workbook.xml',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" ' +
                'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' +
                '<sheet name="' + xmlEsc(String(sheetName || 'Sheet1').substring(0, 31)) + '" sheetId="1" r:id="rId1"/>' +
                '</sheets></workbook>'],
            ['xl/_rels/workbook.xml.rels',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' +
                '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' +
                '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' +
                '</Relationships>'],
            ['xl/styles.xml',
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' +
                '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' +
                '<fonts count="2"><font><sz val="11"/><name val="宋体"/></font>' +
                '<font><b/><sz val="11"/><name val="宋体"/></font></fonts>' +
                '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>' +
                '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>' +
                '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' +
                '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>' +
                '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>' +
                '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>'],
            ['xl/worksheets/sheet1.xml', sheet]
        ];

        // zip（STORED，不压缩）
        var chunks = [], central = [], offset = 0;
        function push(a) { chunks.push(a); offset += a.length; }
        files.forEach(function (f) {
            var nameBytes = utf8Bytes(f[0]);
            var bytes = utf8Bytes(f[1]);
            var crc = crc32(bytes), size = bytes.length;
            var localStart = offset;
            push(concatBytes([u32(0x04034b50), u16(20), u16(0x0800), u16(0), u16(0), u16(0),
                u32(crc), u32(size), u32(size), u16(nameBytes.length), u16(0)]));
            push(nameBytes);
            push(bytes);
            central.push(concatBytes([u32(0x02014b50), u16(20), u16(20), u16(0x0800), u16(0), u16(0), u16(0),
                u32(crc), u32(size), u32(size), u16(nameBytes.length), u16(0), u16(0), u16(0), u16(0),
                u32(0), u32(localStart), nameBytes]));
        });
        var cdSize = 0, i;
        for (i = 0; i < central.length; i++) cdSize += central[i].length;
        var cdOffset = offset;
        for (i = 0; i < central.length; i++) push(central[i]);
        push(concatBytes([u32(0x06054b50), u16(0), u16(0), u16(files.length), u16(files.length),
            u32(cdSize), u32(cdOffset), u16(0)]));
        return concatBytes(chunks);
    }

    function bytesToBase64(bytes) {
        var s = '', chunk = 0x8000;
        for (var i = 0; i < bytes.length; i += chunk) {
            s += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
        }
        return btoa(s);
    }

    // ===================== 消息回执 =====================
    App.onMessage(function (event) {
        var msg = event.data;
        if (!msg || !msg.action) return;
        var ok = msg.data && msg.data.success;
        var message = (msg.data && msg.data.message) || '';
        var data = (msg.data && msg.data.data) || null;

        switch (msg.action) {
            // 撤单 / 退菜共用 C# 的桌台动作回执（actionKind 区分）
            case 'tableActionResult': {
                var kind = (msg.data && msg.data.actionKind) || '';
                if (kind === 'cancel') {
                    state.cancelBusy = false;
                    $('cancelSubmitBtn').disabled = false;
                    if (ok) {
                        $('cancelModal').hidden = true;
                        $('cancelPassword').value = '';
                        state.cancelActionId = '';
                        App.toast(message || T('cashier.orders.cancelSuccess', null, '已撤单'), 'success', 3000);
                        state.detailId = null;
                        renderDetailEmpty();
                        loadList(1);
                    } else {
                        // 密码错/原因非法/审计回滚等：保留弹窗，原样展示后端业务错误
                        if (!$('cancelModal').hidden) {
                            showCancelErr(message || T('cashier.orders.cancelFailed', null, '撤单失败'));
                        }
                        App.toast(message || T('cashier.orders.cancelFailed', null, '撤单失败'), 'error', 4000);
                    }
                } else if (kind === 'return') {
                    if (!state.returnBusy) break;
                    if (!ok) {
                        state.returnBusy = false;
                        state.returnQueue = [];
                        $('returnSubmit').disabled = false;
                        App.toast(message || T('cashier.orders.returnFailed', null, '退菜失败'), 'error', 4000);
                        break;
                    }
                    state.returnQueue.shift();
                    sendNextReturn();
                }
                break;
            }

            case 'ordersListResult':
                state.loading = false;
                if (ok) renderListResult(data);
                else { $('orderList').innerHTML = '<div class="empty-tip">⚠ ' +
                    esc(message || T('cashier.orders.loadFailed', null, '加载失败')) + '</div>'; }
                break;

            case 'settingsGetResult':
                if (ok && data && data.pos && data.pos.cashier
                    && typeof data.pos.cashier.cancelRequirePassword === 'boolean') {
                    state.cancelRequirePassword = data.pos.cashier.cancelRequirePassword;
                }
                break;

            case 'cancelAuditsResult':
                state.auditBusy = false;
                if (ok) {
                    renderCancelAuditRows(data || {});
                } else {
                    $('cancelAuditList').innerHTML = '<div class="audit-empty">⚠ ' +
                        esc(message || T('cashier.orders.cancelAuditLoadFailed', null, '加载撤单记录失败')) + '</div>';
                    App.toast(message || T('cashier.orders.cancelAuditLoadFailed', null, '加载撤单记录失败'), 'error', 4000);
                }
                break;

            case 'ordersDetailResult':
                if (ok) renderDetail(data);
                else {
                    $('detailPanel').innerHTML = '<div class="empty-tip">⚠ ' +
                        esc(message || T('cashier.orders.loadFailed', null, '加载失败')) + '</div>';
                    App.toast(message || T('cashier.orders.detailLoadFailed', null, '加载订单详情失败'), 'error');
                }
                break;

            case 'ordersRefundResult':
                state.busy = false;
                closeRefund();
                if (ok) {
                    state.refundActionId = '';
                    App.toast(message || T('cashier.orders.refundSuccess', null, '退单成功'), 'success', 3000);
                    loadList(1);
                    if (state.detailId === (data && data.orderId)) state.detailId = null;
                    renderDetailEmpty();
                } else {
                    App.toast(message || T('cashier.orders.refundFailed', null, '退单失败'), 'error', 3000);
                }
                break;

            case 'ordersRefundApproveResult':
                state.busy = false;
                if (ok) {
                    state.approveActionId = '';
                    state.approveKey = '';
                    App.toast(message || T('cashier.orders.processed', null, '已处理'), 'success', 3000);
                    state.detailId = null;
                    renderDetailEmpty();
                    loadList(1);
                } else {
                    App.toast(message || T('cashier.orders.approvalFailed', null, '审批失败'), 'error', 3000);
                }
                break;

            case 'ordersHoldResult':
                if (ok) App.toast(message || T('cashier.orders.held', null, '已挂单'), 'success', 3000);
                break;

            case 'ordersResumeResult':
                if (ok) {
                    App.toast(message || T('cashier.orders.resumed', null, '已取回挂单'), 'success', 3000);
                    if (state.detailId) selectOrder(state.detailId);
                    loadList(state.page);
                } else {
                    App.toast(message || T('cashier.orders.resumeFailed', null, '取回失败'), 'error', 3000);
                }
                break;

            case 'ordersExportResult':
                state.busy = false;
                if (ok && data && data.rows) {
                    if (!data.rows.length) { App.toast(T('cashier.orders.noExport', null, '当前条件下没有可导出的订单'), 'warn'); return; }
                    App.toast(T('cashier.orders.exporting', { count: data.count }, '正在导出 ' + data.count + ' 条订单…'), 'info');
                    exportXlsx(data.rows);
                } else {
                    App.toast(message || T('cashier.orders.exportFailed', null, '导出失败'), 'error');
                }
                break;

            case 'exportXlsxResult':
                if (ok) App.toast(T('cashier.orders.exportDone', null, '已导出 Excel，文件位置见弹出的文件夹'), 'success', 4000);
                else App.toast(message || T('cashier.orders.exportFailed', null, '导出失败'), 'error', 3000);
                break;

            case 'printReceiptResult':
                if (ok) App.toast(T('cashier.orders.printSent', {
                    printer: data && data.printer ? '：' + data.printer : ''
                }, '小票已发送到打印机' + (data && data.printer ? '：' + data.printer : '')), 'success', 3000);
                else App.toast(message || T('cashier.orders.printFailed', null, '打印失败'), 'error', 3000);
                break;
        }
    });

    // ===================== 启动 =====================
    window.addEventListener('DOMContentLoaded', function () {
        $('appliedText').textContent = appliedText();
        // 撤单记录仅老板/店长/管理员可见；后端 cancel-audits 还会二次校验
        var auditBtn = $('cancelAuditBtn');
        if (auditBtn) auditBtn.hidden = !canApprove();
        // 读取门店撤单密码开关（缺省开启）
        App.post({ action: 'loadAllSettings', data: {} });
        loadList(1);
    });
})();
