/**
 * deposit.js — 收银端「订金管理」（设计稿 16 + 58）
 *
 * 数据通道（C# 透传 reservation-*，回执 data = {success,message,data}）：
 *   列表   App.post({action:'loadReservations', data:{page,pageSize,keyword,status}}) → reservationListResult
 *          data:{list:[...],total,page,pageSize,pages,
 *                summary:{todayAmount,todayCount,todayScan,todayCash,todayBalance,
 *                         pendingCount,pendingAmount,pendingLast,monthVerified,monthRefunded,refundAmount},
 *                counts:{all,pending,verified,refunded}}
 *   核销   App.post({action:'verifyReservation', data:{id,operatorNo,operatorName,device}}) → reservationVerifyResult
 *   取消   App.post({action:'cancelReservation', data:{id,depositDest,cancelReason,cancelRemark,...}})
 *          → reservationCancelResult（转门店储值成功时 data.memberTip 提示）
 *   新增订金 → 跳转 reserve 页（桌台预订·付定金）
 */
(function () {
    'use strict';

    var state = {
        list: [], page: 1, pages: 1, total: 0,
        counts: { all: 0, pending: 0, verified: 0, refunded: 0 },
        summary: {},
        filter: '', keyword: '',
        searchTimer: null,
        cancelTarget: null,   // 待取消的预订
        reason: '顾客改期',
        // 订金台账弹窗（独立分页，每页 15 条）
        lgList: [], lgPage: 1, lgPages: 1, lgTotal: 0, lgAgg: null
    };

    function $(id) { return document.getElementById(id); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function fmtMoney(n) { return '¥' + (Number(n) || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function operatorNo() { return App.operatorNo ? App.operatorNo() : ''; }
    function operatorName() { return App.operatorName ? App.operatorName() : ''; }
    function deviceName() { return App.deviceName ? App.deviceName() : ''; }
    function statusName(v) {
        var keys = { '待核销': 'pending', '已核销': 'verified', '已退': 'refunded' };
        return keys[v] ? T('cashier.deposit.' + keys[v], null, v) : v;
    }
    function destName(v) {
        var keys = { '原路退回': 'originalRoute', '转门店储值': 'toBalance', '违约金没收': 'forfeit' };
        return keys[v] ? T('cashier.deposit.' + keys[v], null, v) : v;
    }

    // ===================== 启动 =====================
    window.addEventListener('DOMContentLoaded', function () {
        load();
        bindTabs();
        bindSearch();
    });

    function load() {
        postResv('list', { page: state.page, pageSize: 10, keyword: state.keyword, status: state.filter });
    }

    // 列表 / 台账共用 loadReservations，用队列标记每次请求的归属（回执无 id，靠 FIFO 对齐）
    var resvQueue = [];
    function postResv(intent, data) {
        resvQueue.push(intent);
        App.post({ action: 'loadReservations', data: data });
    }

    // ===================== 列表 =====================
    function onListResult(d) {
        if (!d || !d.success) {
            $('depositTableBody').innerHTML = '<tr><td colspan="7" class="empty-tip">' +
                T('cashier.deposit.loadFailed', { message: esc(d && d.message) }, '加载失败：' + (d && d.message || '')) + '</td></tr>';
            return;
        }
        var r = d.data || {};
        state.list = r.list || [];
        state.total = r.total || 0;
        state.pages = r.pages || 1;
        // 服务端回传页码（防止筛掉记录后当前页越界显示空列表）
        if (r.page) state.page = Number(r.page) || 1;
        if (state.page > state.pages) { state.page = state.pages; load(); return; }
        state.counts = r.counts || state.counts;
        state.summary = r.summary || state.summary;

        var s = state.summary;
        $('sumToday').textContent = fmtMoney(s.todayAmount);
        $('sumPending').textContent = s.pendingCount;
        $('statToday').textContent = (s.todayAmount || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        $('todaySub').innerHTML = T('cashier.deposit.recordsCount', { count: s.todayCount || 0 },
            '共 ' + (s.todayCount || 0) + ' 笔') + ' · ' + T('cashier.pay.payScan', null, '扫码') + ' ' + (s.todayScan || 0) +
            ' / 现金 ' + (s.todayCash || 0) + ' / 余额 ' + (s.todayBalance || 0);
        $('statPendingCount').textContent = s.pendingCount || 0;
        $('statPendingAmount').textContent = fmtMoney(s.pendingAmount);
        $('pendingLast').textContent = s.pendingLast
            ? T('cashier.deposit.pendingLast', { time: s.pendingLast }, '最近一笔 ' + s.pendingLast)
            : T('cashier.deposit.noPending', null, '暂无待核销预订');
        $('statDone').textContent = s.monthVerified || 0;
        $('statRefund').textContent = s.monthRefunded || 0;
        $('refundAmount').textContent = fmtMoney(s.refundAmount);

        $('countAll').textContent = state.counts.all;
        $('countPending').textContent = state.counts.pending;
        $('countVerified').textContent = state.counts.verified;
        $('countRefunded').textContent = state.counts.refunded;

        renderList();
        renderPager();
    }

    function renderList() {
        var tbody = $('depositTableBody');
        if (!state.list.length) {
            tbody.innerHTML = '<tr><td colspan="7" class="empty-tip">' +
                (state.keyword
                    ? T('cashier.deposit.emptySearch', null, '没有匹配的订金记录')
                    : T('cashier.deposit.emptyRecords', null, '暂无订金记录，去桌台预订新增一单')) + '</td></tr>';
            return;
        }
        tbody.innerHTML = state.list.map(function (r) {
            var stCls = r.status === '待核销' ? 'pending' : r.status === '已核销' ? 'done' : 'refund';
            var name = esc(r.customerName) + (r.eventType ? '（' + esc(r.eventType) + '）' : '');
            var when = esc(r.bookDateShort) + ' ' + esc(r.bookTime) + ' ' + esc(r.meal);
            var tables = esc(r.tableNo) + ' / ' + (r.guestCount || 0) + ' 人';
            var amtCls = r.depositAmount > 0 ? 'amount deposit' : 'amount zero';
            var amtTxt = r.depositAmount > 0 ? fmtMoney(r.depositAmount) : T('cashier.deposit.registerOnly', null, '仅登记');
            var status = '<span class="status-tag ' + stCls + '">' + esc(statusName(r.status)) + '</span>';
            var stExtra = '';
            if (r.status === '已退' && r.depositDest) {
                status += '<div class="order-no">' + esc(destName(r.depositDest)) + (r.cancelReason ? ' · ' + esc(r.cancelReason) : '') + '</div>';
            } else if (r.status === '已核销' && r.verifiedAt) {
                status += '<div class="order-no">' + T('cashier.deposit.verifiedAt', { time: esc(r.verifiedAt) },
                    esc(r.verifiedAt) + ' 核销') + '</div>';
            }
            var action;
            if (r.status === '待核销') {
                action = '<span class="action-link" onclick="verifyItem(' + r.id + ')">' +
                    T('cashier.deposit.verify', null, '核销') + '</span>' +
                    '<span class="action-link danger" onclick="openCancel(' + r.id + ')">' +
                    T('cashier.deposit.cancel', null, '取消预订') + '</span>';
            } else {
                action = '<span class="action-link" onclick="viewDetail(' + r.id + ')">' +
                    T('cashier.deposit.detail', null, '详情') + '</span>';
            }
            return '<tr>' +
                '<td><div class="customer-name">' + name + '</div><div class="order-no">' +
                T('cashier.orders.orderNo', null, '单号') + ' ' + esc(r.depositNo) + '</div></td>' +
                '<td>' + esc(r.phone || '—') + '</td>' +
                '<td>' + when + '</td>' +
                '<td>' + tables + '</td>' +
                '<td class="' + amtCls + '">' + amtTxt + (r.depositAmount > 0 && r.payMethod ? '<div class="order-no">' + esc(r.payMethod) + '</div>' : '') + '</td>' +
                '<td>' + status + stExtra + '</td>' +
                '<td>' + action + '</td></tr>';
        }).join('');
    }

    function renderPager() {
        var p = $('pager');
        if (state.pages <= 1) { p.hidden = true; return; }
        p.hidden = false;
        $('pgInfo').textContent = T('cashier.deposit.pageInfo', {
            total: state.total, size: 10, page: state.page, pages: state.pages
        }, '共 ' + state.total + ' 条 · 每页 10 条 · ' + state.page + ' / ' + state.pages);
        $('pgPrev').disabled = state.page <= 1;
        $('pgNext').disabled = state.page >= state.pages;

        // 页码：总数 <= 7 全列出，否则窗口滚动 + 首尾 + 省略号
        $('pgNums').innerHTML = pageNumbers(state.pages, state.page, 'goPage');
    }

    window.goPage = function (n) {
        n = Number(n) || 1;
        if (n < 1 || n > state.pages || n === state.page) return;
        state.page = n;
        load();
    };

    window.turnPage = function (delta) {
        var next = state.page + delta;
        if (next < 1 || next > state.pages) return;
        state.page = next;
        load();
    };

    function bindTabs() {
        var tabs = document.querySelectorAll('#filterTabs .tab');
        tabs.forEach(function (tab) {
            tab.onclick = function () {
                tabs.forEach(function (t) { t.classList.remove('active'); });
                tab.classList.add('active');
                state.filter = tab.dataset.filter || '';
                state.page = 1;
                load();
            };
        });
    }

    function bindSearch() {
        $('searchInput').addEventListener('input', function () {
            clearTimeout(state.searchTimer);
            state.searchTimer = setTimeout(function () {
                state.keyword = $('searchInput').value.trim();
                state.page = 1;
                load();
            }, 300);
        });
    }

    // ===================== 核销 =====================
    window.verifyItem = function (id) {
        var r = state.list.filter(function (x) { return x.id === id; })[0];
        if (!r) return;
        var msg = T('cashier.deposit.verifyConfirm', {
            name: r.customerName, table: r.tableNo,
            deposit: r.depositAmount > 0 ? '\n' + T('cashier.deposit.verifyDeposit', {
                amount: fmtMoney(r.depositAmount)
            }, '定金 ' + fmtMoney(r.depositAmount) + ' 将到店抵扣消费。') : ''
        }, '确认核销「' + r.customerName + ' · ' + r.tableNo + '」？');
        if (!App.confirm(msg)) return;
        App.post({
            action: 'verifyReservation',
            data: { id: id, operatorNo: operatorNo(), operatorName: operatorName(), device: deviceName() }
        });
    };

    function onVerifyResult(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.deposit.verifyFailed', null, '核销失败'), 'error'); return; }
        var r = d.data || {};
        App.toast(T('cashier.deposit.verifySuccess', { name: r.customerName || '', number: r.depositNo || '' },
            '已核销：' + (r.customerName || '') + '（' + (r.depositNo || '') + '）'), 'success');
        load();
    }

    // ===================== 取消预订（设计稿 58） =====================
    window.openCancel = function (id) {
        var r = state.list.filter(function (x) { return x.id === id; })[0];
        if (!r) return;
        state.cancelTarget = r;
        state.reason = '顾客改期';

        var when = r.bookDateShort + ' ' + r.bookTime + ' · ' + (r.guestCount || 0) + ' 人';
        $('cancelSummary').innerHTML =
            '<div><div class="rs-title">' + esc(r.tableNo) + ' · ' + when + (r.eventType ? ' · ' + esc(r.eventType) : '') + '</div>' +
            '<div class="rs-meta">' + esc(r.customerName) + ' ' + esc(r.phone || '') +
            (r.depositAmount > 0
                ? ' · ' + T('cashier.deposit.receivedDeposit', { amount: fmtMoney(r.depositAmount) }, '已收定金 ' + fmtMoney(r.depositAmount))
                : ' · ' + T('cashier.deposit.noDeposit', null, '未收定金')) + '</div></div>' +
            '<span class="rs-tag">' + T('cashier.deposit.pendingTag', null, '待核销') + '</span>';

        // 仅登记（无定金）→ 定金去向禁用
        var hasDeposit = r.depositAmount > 0;
        $('destLabel').style.display = hasDeposit ? '' : 'none';
        document.querySelectorAll('#destList .dest-item').forEach(function (el) {
            el.classList.toggle('disabled', !hasDeposit);
            if (!hasDeposit) el.classList.remove('active');
        });
        if (hasDeposit) {
            document.querySelectorAll('#destList .dest-item').forEach(function (el, i) {
                el.classList.toggle('active', i === 0);
            });
        }
        setActiveChip('reasonChips', '顾客改期');
        $('cancelRemark').value = '';
        $('cancelModal').hidden = false;
    };

    function setActiveChip(boxId, v) {
        document.querySelectorAll('#' + boxId + ' .chip').forEach(function (b) {
            b.classList.toggle('active', b.dataset.v === v);
        });
    }

    // 定金去向单选样式
    $('destList').addEventListener('click', function (e) {
        var item = e.target.closest('.dest-item');
        if (!item || item.classList.contains('disabled')) return;
        document.querySelectorAll('#destList .dest-item').forEach(function (el) {
            el.classList.toggle('active', el === item);
        });
    });

    $('reasonChips').addEventListener('click', function (e) {
        var btn = e.target.closest('.chip');
        if (!btn) return;
        setActiveChip('reasonChips', btn.dataset.v);
        state.reason = btn.dataset.v;
    });

    window.submitCancel = function () {
        var r = state.cancelTarget;
        if (!r) return;
        var dest = '';
        var activeDest = document.querySelector('#destList .dest-item.active:not(.disabled)');
        if (r.depositAmount > 0 && activeDest) dest = activeDest.dataset.v;
        if (r.depositAmount > 0 && !dest) { App.toast(T('cashier.deposit.destRequiredToast', null, '请选择定金去向'), 'warn'); return; }
        if (!state.reason) { App.toast(T('cashier.deposit.reasonRequired', null, '请选择取消原因'), 'warn'); return; }
        App.post({
            action: 'cancelReservation',
            data: {
                id: r.id,
                depositDest: dest,
                cancelReason: state.reason,
                cancelRemark: $('cancelRemark').value.trim(),
                operatorNo: operatorNo(),
                operatorName: operatorName(),
                device: deviceName()
            }
        });
    };

    function onCancelResult(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.deposit.cancelFailed', null, '取消失败'), 'error'); return; }
        var r = d.data || {};
        closeModal('cancelModal');
        var tip = T('cashier.deposit.cancelSuccess', { number: r.depositNo || '' }, '已取消预订 ' + (r.depositNo || ''));
        if (r.depositAmount > 0) tip += T('cashier.deposit.cancelDeposit', {
            amount: fmtMoney(r.depositAmount), dest: r.depositDest
        }, ' · 定金 ' + fmtMoney(r.depositAmount) + '（' + r.depositDest + '）');
        App.toast(tip, 'success');
        if (r.memberTip) setTimeout(function () { App.toast(r.memberTip, 'success', 4000); }, 400);
        load();
    }

    // ===================== 详情 / 台账 / 新增 =====================
    window.viewDetail = function (id) {
        var r = state.list.filter(function (x) { return x.id === id; })[0];
        if (!r) return;
        App.toast(T('cashier.deposit.detailText', {
            name: r.customerName, table: r.tableNo, date: r.bookDateShort, time: r.bookTime,
            deposit: r.depositAmount > 0
                ? ' · ' + T('cashier.deposit.receivedDeposit', { amount: fmtMoney(r.depositAmount) }, '已收定金 ' + fmtMoney(r.depositAmount))
                : ' · ' + T('cashier.deposit.noDeposit', null, '未收定金')
        }, r.customerName + ' · ' + r.tableNo + ' · ' + r.bookDateShort + ' ' + r.bookTime), 'info', 4000);
    };

    // 台账：每页 15 条分页展示（服务端汇总 ledger 不受分页影响）
    window.openLedger = function () {
        $('ledgerBody').innerHTML = '<div class="empty-tip">' + T('cashier.deposit.loading', null, '加载中…') + '</div>';
        $('ledgerPager').hidden = true;
        $('ledgerModal').hidden = false;
        state.lgPage = 1;
        loadLedger();
    };

    function loadLedger() {
        $('ledgerBody').innerHTML = '<div class="empty-tip">' + T('cashier.deposit.loading', null, '加载中…') + '</div>';
        postResv('ledger', { page: state.lgPage, pageSize: 15, keyword: '', status: '' });
    }

    window.goLedgerPage = function (n) {
        n = Number(n) || 1;
        if (n < 1 || n > state.lgPages || n === state.lgPage) return;
        state.lgPage = n;
        loadLedger();
    };

    window.turnLedgerPage = function (delta) {
        var next = state.lgPage + delta;
        if (next < 1 || next > state.lgPages) return;
        state.lgPage = next;
        loadLedger();
    };

    function onLedgerResult(d) {
        if (!d || !d.success) {
            $('ledgerBody').innerHTML = '<div class="empty-tip">' +
                T('cashier.deposit.loadFailed', { message: esc(d && d.message) }, '加载失败：' + (d && d.message || '')) + '</div>';
            $('ledgerPager').hidden = true;
            return;
        }
        var r = d.data || {};
        state.lgList = r.list || [];
        state.lgTotal = r.total || 0;
        state.lgPages = r.pages || 1;
        if (r.page) state.lgPage = Number(r.page) || 1;
        state.lgAgg = r.ledger || null;
        renderLedger(state.lgList, state.lgAgg);
        renderLedgerPager();
    }

    function renderLedgerPager() {
        var p = $('ledgerPager');
        if (state.lgPages <= 1) { p.hidden = true; return; }
        p.hidden = false;
        $('lgInfo').textContent = T('cashier.deposit.ledgerPageInfo', {
            total: state.lgTotal, page: state.lgPage, pages: state.lgPages
        }, '共 ' + state.lgTotal + ' 条 · 每页 15 条 · ' + state.lgPage + ' / ' + state.lgPages);
        $('lgPrev').disabled = state.lgPage <= 1;
        $('lgNext').disabled = state.lgPage >= state.lgPages;
        $('lgNums').innerHTML = pageNumbers(state.lgPages, state.lgPage, 'goLedgerPage');
    }

    // 页码序列：<=7 页全列出，否则窗口滚动 + 首尾 + 省略号
    function pageNumbers(pages, cur, fn) {
        var nums = [], i;
        if (pages <= 7) {
            for (i = 1; i <= pages; i++) nums.push(i);
        } else {
            nums.push(1);
            var start = Math.max(2, cur - 2), end = Math.min(pages - 1, cur + 2);
            if (start > 2) nums.push('...');
            for (i = start; i <= end; i++) nums.push(i);
            if (end < pages - 1) nums.push('...');
            nums.push(pages);
        }
        return nums.map(function (n) {
            if (n === '...') return '<span class="pg-dots">···</span>';
            return '<button class="pg-num' + (n === cur ? ' active' : '') + '" onclick="' + fn + '(' + n + ')">' + n + '</button>';
        }).join('');
    }

    function renderLedger(list, agg) {
        // 汇总优先取服务端全量聚合（分页下才不会只统计当页）
        var totalIn = 0, refunded = 0, forfeited = 0, pendingAmt = 0, verifiedCnt = 0, pendingCnt = 0;
        if (agg) {
            totalIn = Number(agg.verifiedAmount) || 0;
            pendingAmt = Number(agg.pendingAmount) || 0;
            refunded = Number(agg.refundedAmount) || 0;
            forfeited = Number(agg.forfeitedAmount) || 0;
            verifiedCnt = Number(agg.verifiedCount) || 0;
            pendingCnt = Number(agg.pendingCount) || 0;
        } else {
            list.forEach(function (r) {
                var amt = Number(r.depositAmount) || 0;
                if (r.status === '已退') {
                    if (r.depositDest === '违约金没收') forfeited += amt; else refunded += amt;
                } else if (r.status === '已核销') { totalIn += amt; verifiedCnt++; }
                else { pendingAmt += amt; pendingCnt++; }
            });
        }
        var rows = list.map(function (r) {
            var amt = Number(r.depositAmount) || 0;
            var cls = '', amtTxt = '—';
            if (r.status === '已退') {
                cls = r.depositDest === '违约金没收' ? 'bad' : 'out';
                amtTxt = r.depositDest === '违约金没收'
                    ? fmtMoney(amt) + ' ' + T('cashier.deposit.ledgerForfeit', null, '没收')
                    : '-' + fmtMoney(amt).slice(1);
            } else {
                cls = 'in'; amtTxt = amt > 0 ? fmtMoney(amt) : T('cashier.deposit.registerOnly', null, '仅登记');
            }
            return '<div class="ledger-row">' +
                '<div class="lr-main"><b>' + esc(r.customerName) + '</b> · ' + esc(r.tableNo) +
                '<div class="lr-sub">' + T('cashier.orders.orderNo', null, '单号') + ' ' + esc(r.depositNo) + ' · ' + esc(r.bookDateShort) + ' ' + esc(r.bookTime) +
                ' · ' + esc(statusName(r.status)) + (r.depositDest ? '（' + esc(destName(r.depositDest)) + '）' : '') + '</div></div>' +
                '<div class="lr-amt ' + cls + '">' + amtTxt + '</div></div>';
        }).join('');
        $('ledgerBody').innerHTML =
            '<div class="ledger-sum">' +
            '<div class="ls-item"><div class="ls-label">' + T('cashier.deposit.ledgerVerified', null, '已核销订金（到店抵扣）') +
            '</div><div class="ls-value">' + fmtMoney(totalIn) + '<small> ' + verifiedCnt + ' ' + T('cashier.deposit.unitCount', null, '笔') + '</small></div></div>' +
            '<div class="ls-item"><div class="ls-label">' + T('cashier.deposit.ledgerPending', null, '待核销（在订金额）') +
            '</div><div class="ls-value">' + fmtMoney(pendingAmt) + '<small> ' + pendingCnt + ' ' + T('cashier.deposit.unitCount', null, '笔') + '</small></div></div>' +
            '<div class="ls-item"><div class="ls-label">' + T('cashier.deposit.ledgerRefunded', null, '已退') +
            '</div><div class="ls-value">' + fmtMoney(refunded) + '</div></div>' +
            (forfeited > 0 ? '<div class="ls-item"><div class="ls-label">' + T('cashier.deposit.ledgerForfeit', null, '违约金没收') +
                '</div><div class="ls-value">' + fmtMoney(forfeited) + '</div></div>' : '') +
            '</div><div class="ledger-list">' + (rows || '<div class="empty-tip">' + T('cashier.deposit.ledgerEmpty', null, '暂无记录') + '</div>') + '</div>';
    }

    window.addDeposit = function () {
        App.navTo ? App.navTo('reserve') : App.post({ action: 'navigate', page: 'reserve' });
    };

    // ===================== 公共 =====================
    function closeModal(id) { $(id).hidden = true; }
    window.closeModal = closeModal;
    function maskClose(e, id) { if (e.target.classList.contains('modal-mask')) closeModal(id); }
    window.maskClose = maskClose;
    function goBack() { App.back(); }
    window.goBack = goBack;

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data;
        if (!msg || !msg.action) return;
        if (msg.action === 'reservationListResult') {
            // 按请求队列对齐：台账（每页 15 条）与主列表（每页 10 条）各自渲染
            var intent = resvQueue.shift() || 'list';
            if (intent === 'ledger') onLedgerResult(msg.data || {});
            else onListResult(msg.data || {});
        }
        else if (msg.action === 'reservationVerifyResult') onVerifyResult(msg.data || {});
        else if (msg.action === 'reservationCancelResult') onCancelResult(msg.data || {});
    });
})();
