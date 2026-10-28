/**
 * count.js — 收银端「库存盘点」（设计稿 40）
 *
 * 数据通道（C# 透传 stock-*）：
 *   创建/恢复 App.post({action:'stockCountCreate', data:{scope:'全部'|'分类',category,operatorNo}})
 *             → stockCountCreateResult data:{resumed,id,orderNo,scope,category,status,operatorName,startedAt,items:[...]}
 *   暂存     App.post({action:'stockCountSave', data:{id,items:[{productId,actualQty}]}}) → stockCountSaveResult
 *   提交     App.post({action:'stockCountSubmit', data:{id,items,operatorNo}}) → stockCountSubmitResult
 *   记录     App.post({action:'stockCountList', data:{page}}) → stockCountListResult
 *   分类     App.post({action:'stockList'}) → stockListResult 取 data.categories 填分类下拉（无独立分类接口）
 */
(function () {
    'use strict';

    var REC_PAGE = 15;
    var state = {
        count: null,            // 当前盘点单 payload
        recPage: 1, recPages: 1,
        busy: false
    };

    function $(id) { return document.getElementById(id); }
    function money(n) { return '¥' + Math.abs(Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function statusLabel(status) {
        if (status === '已提交') return T('cashier.count.statusSubmitted', null, '已提交');
        if (status === '暂存') return T('cashier.count.statusPaused', null, '暂存');
        return T('cashier.count.statusDoing', null, '进行中');
    }
    function unitLabel(unit) {
        if (unit === '份') return T('cashier.stock.unitPortion', null, '份');
        if (unit === '称重') return T('cashier.stock.unitWeight', null, '称重');
        return unit || '—';
    }
    function num(n) {
        var v = Number(n) || 0;
        return v % 1 === 0 ? String(v) : String(Math.round(v * 100) / 100);
    }
    function operatorNo() { return App.operatorNo ? App.operatorNo() : ''; }

    // ===================== 范围选择 =====================
    function pickScope(mode) {
        document.querySelectorAll('.scope-chips .scope-chip').forEach(function (c) {
            if (c.dataset.scope) c.classList.toggle('active', c.dataset.scope === mode);
        });
        if (mode === 'cat') {
            $('catPicker').hidden = false;
            if (!$('catSelect').options.length) {
                App.post({ action: 'stockList', data: { page: 1, pageSize: 1, filter: 'all' } });
            }
        } else {
            $('catPicker').hidden = true;
            createCount();
        }
    }

    function createCount() {
        if (state.busy) return;
        var chip = document.querySelector('#scopeView .scope-chip.active');
        var mode = chip && chip.dataset.scope === 'cat' ? '分类' : '全部';
        var cat = $('catSelect').value;
        if (mode === '分类' && !cat) {
            App.toast(T('cashier.count.chooseCategory', null, '请选择要盘点的分类'), 'warn');
            return;
        }
        state.busy = true;
        App.post({
            action: 'stockCountCreate',
            data: { scope: mode, category: cat, operatorNo: operatorNo() }
        });
    }

    function startAll() {
        if (state.busy) return;
        state.busy = true;
        App.post({ action: 'stockCountCreate', data: { scope: '全部', operatorNo: operatorNo() } });
    }

    // ===================== 盘点渲染 =====================
    function showCount(c) {
        state.count = c;
        $('scopeView').hidden = true;
        $('countView').hidden = false;
        $('pauseBtn').hidden = false;
        $('submitBtn').hidden = false;

        var scopeDesc = c.scope === '分类'
            ? T('cashier.count.categoryCount', {
                category: c.category,
                count: c.itemCount || c.items.length || 0
            }, '按分类盘点 · ' + c.category + ' · ' + (c.itemCount || c.items.length || 0) + ' 种')
            : T('cashier.count.allProducts', null, '全部商品');
        $('scopeChipAll').hidden = c.scope !== '全部';
        $('scopeChipCat').hidden = c.scope !== '分类';
        $('scopeChipAll').textContent = T('cashier.count.allProductsCount', {
            count: c.itemCount || c.items.length || 0
        }, '全部商品 ' + (c.itemCount || c.items.length || 0));
        if (c.scope === '分类') $('scopeChipCat').textContent = scopeDesc;

        $('subInfo').innerHTML = T('cashier.count.countOrder', {
            orderNo: '<b>' + esc(c.orderNo) + '</b>',
            status: statusLabel(c.status),
            operator: esc(c.operatorName || '—')
        }, '盘点单 <b>' + esc(c.orderNo) + '</b> · ' +
            (c.status === '暂存' ? '暂存' : '进行中') + ' · 盘点人 ' + esc(c.operatorName || '—'));
        $('startedAt').textContent = (c.startedAt || '').replace('T', ' ');

        renderRows();
    }

    function renderRows() {
        var c = state.count;
        if (!c) return;
        var tbody = $('countBody');
        if (!c.items.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="empty-tip">' +
                T('cashier.count.noProducts', null, '该范围内没有启用库存的菜品') + '</td></tr>';
            renderSum();
            return;
        }
        tbody.innerHTML = c.items.map(function (it, i) {
            var diff = it.actualQty === null || it.actualQty === undefined ? 0 : it.actualQty - it.bookQty;
            var diffCls = diff > 0 ? 'pos' : (diff < 0 ? 'neg' : '');
            var diffText = diff === 0 ? '0' : (diff > 0 ? '+' + num(diff) : num(diff));
            var amtText = diff === 0 ? '¥0.00' : (diff > 0 ? '+' : '-') + money(diff);
            var inputCls = diff < 0 ? 'diff-neg' : (diff > 0 ? 'diff-pos' : '');
            return '<tr>' +
                '<td><div class="ct-name">' + esc(it.productName) + '</div>' +
                    (it.productCode ? '<div class="ct-sub">' + esc(it.productCode) + '</div>' : '') + '</td>' +
                '<td>' + esc(unitLabel(it.unit)) + '</td>' +
                '<td class="ct-book">' + num(it.bookQty) + '</td>' +
                '<td class="ct-actual"><input type="number" min="0" step="0.01" ' +
                    'value="' + (it.actualQty === null || it.actualQty === undefined ? '' : it.actualQty) + '" ' +
                    'placeholder="' + num(it.bookQty) + '" ' +
                    'oninput="onActual(' + i + ',this.value)" class="' + inputCls + '"></td>' +
                '<td class="diff-cell ' + diffCls + '">' + diffText + '</td>' +
                '<td class="diff-amt ' + diffCls + '">' + (diff === 0 ? '¥0.00' : (diff > 0 ? '+' : '-') + money(diff)) + '</td>' +
            '</tr>';
        }).join('');
        renderSum();
    }

    function onActual(i, val) {
        var c = state.count;
        if (!c || !c.items[i]) return;
        var v = val === '' ? null : parseFloat(val);
        c.items[i].actualQty = v === null || isNaN(v) ? null : Math.max(0, v);
        // 只更新该行的盈亏列，避免重绘导致输入框失焦
        var tr = $('countBody').children[i];
        if (!tr) return;
        var it = c.items[i];
        var book = it.bookQty;
        var diff = it.actualQty === null ? 0 : it.actualQty - book;
        var diffCls = diff > 0 ? 'pos' : (diff < 0 ? 'neg' : '');
        var diffText = diff === 0 ? '0' : (diff > 0 ? '+' + num(diff) : num(diff));
        var amtText = diff === 0 ? '¥0.00' : (diff > 0 ? '+' : '-') + money(diff);
        tr.children[4].className = 'diff-cell ' + diffCls;
        tr.children[4].textContent = diffText;
        tr.children[5].className = 'diff-amt ' + diffCls;
        tr.children[5].textContent = amtText;
        tr.children[3].firstChild.className = diff < 0 ? 'diff-neg' : (diff > 0 ? 'diff-pos' : '');
        renderSum();
    }

    function renderSum() {
        var c = state.count;
        if (!c) return;
        var done = 0, plant = 0, loss = 0, amount = 0;
        c.items.forEach(function (it) {
            if (it.actualQty === null || it.actualQty === undefined) return;
            done++;
            var diff = it.actualQty - it.bookQty;
            if (diff > 0) { plant++; amount += diff * (it.avgCost || 0); }
            if (diff < 0) { loss++; amount += diff * (it.avgCost || 0); }
        });
        $('sumDoneLine').textContent = T('cashier.count.doneItems', {
            done: done,
            total: c.items.length
        }, '已盘 ' + done + ' / ' + c.items.length + ' 种');
        $('sumPlant').textContent = plant;
        $('sumLoss').textContent = loss;
        var el = $('sumAmount');
        var prefix = amount > 0 ? '+' : (amount < 0 ? '-' : '');
        el.textContent = prefix + '¥' + Math.abs(Math.round(amount * 100) / 100).toFixed(2);
        el.style.color = amount > 0 ? '#16a34a' : (amount < 0 ? '#dc2626' : '#374151');
    }

    function collectItems() {
        return state.count.items.map(function (it) {
            return { productId: it.productId, actualQty: it.actualQty };
        });
    }

    function pauseCount() {
        if (state.busy || !state.count) return;
        state.busy = true;
        App.post({ action: 'stockCountSave', data: { id: state.count.id, items: collectItems() } });
    }

    function submitCount() {
        if (state.busy || !state.count) return;
        var undone = state.count.items.filter(function (it) { return it.actualQty === null || it.actualQty === undefined; }).length;
        var msg = T('cashier.count.submitConfirm', null,
            '提交后账面库存将自动调整为实盘数，并生成盘盈/盘亏流水。');
        if (undone > 0) {
            msg = T('cashier.count.submitUndone', { count: undone },
                '还有 ' + undone + ' 种未填实盘（按账面库存处理）。') + msg;
        }
        if (App.confirm && !App.confirm(msg)) return;
        state.busy = true;
        App.post({
            action: 'stockCountSubmit',
            data: { id: state.count.id, items: collectItems(), operatorNo: operatorNo() }
        });
    }

    function onSubmitted(d) {
        state.busy = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.count.submitFailed', null, '提交失败'), 'error');
            return;
        }
        App.toast(d.message || T('cashier.count.submitted', null, '盘点已提交'), 'success');
        state.count = null;
        $('countView').hidden = true;
        $('pauseBtn').hidden = true;
        $('submitBtn').hidden = true;
        $('scopeView').hidden = false;
        $('subInfo').textContent = T('cashier.count.selectRangeHint', null, '选择盘点范围开始盘点');
    }

    // ===================== 盘点记录 =====================
    function openRecords() {
        $('recordsModal').hidden = false;
        state.recPage = 1;
        App.post({ action: 'stockCountList', data: { page: state.recPage, pageSize: REC_PAGE } });
    }
    function closeRecords() { $('recordsModal').hidden = true; }

    function onRecListResult(d) {
        if (!d || !d.success) {
            $('recList').innerHTML = '<div class="empty-tip">' +
                T('cashier.count.loadFailed', null, '加载失败') + '</div>';
            return;
        }
        var r = d.data || {};
        state.recPages = Math.max(1, r.pages || 1);
        var pg = $('recPager');
        if (pg) pg.hidden = state.recPages <= 1;
        $('recInfo').textContent = T('cashier.count.recordInfo', {
            total: r.total || 0,
            page: state.recPage,
            pages: state.recPages
        }, '共 ' + (r.total || 0) + ' 单 · ' + state.recPage + ' / ' + state.recPages);
        $('recPrev').disabled = state.recPage <= 1;
        $('recNext').disabled = state.recPage >= state.recPages;
        var list = r.list || [];
        if (!list.length) {
            $('recList').innerHTML = '<div class="empty-tip">' +
                T('cashier.count.noRecords', null, '还没有盘点记录') + '</div>';
            return;
        }
        $('recList').innerHTML = list.map(function (p) {
            var cls = p.status === '已提交' ? 'done' : (p.status === '暂存' ? 'pause' : 'doing');
            var amt = p.lossAmount || 0;
            return '<div class="rec-row">' +
                '<div>' +
                    '<div class="rec-no">' + esc(p.orderNo) + '</div>' +
                    '<div class="rec-meta">' + esc(T('cashier.count.recordMeta', {
                        scope: p.scope === '分类' ? T('cashier.count.byCategory', null, '按分类盘点') + ' · ' + p.category : T('cashier.count.allProducts', null, '全部商品'),
                        time: (p.submittedAt || p.startedAt).slice(0, 16),
                        operator: p.operatorName || '—'
                    }, (p.scope === '分类' ? '按分类 · ' + p.category : '全部商品') +
                        ' · ' + (p.submittedAt || p.startedAt).slice(0, 16) + ' · ' + (p.operatorName || '—'))) + '</div>' +
                '</div>' +
                '<div class="rec-right">' +
                    '<span class="rec-status ' + cls + '">' + esc(statusLabel(p.status)) + '</span>' +
                    '<div class="rec-amt' + (amt < 0 ? ' neg' : '') + '">' +
                        esc(T('cashier.count.recordAmount', {
                            amount: (amt > 0 ? '+' : (amt < 0 ? '-' : '')) + '¥' + Math.abs(amt).toFixed(2)
                        }, '盈亏 ' + (amt > 0 ? '+' : (amt < 0 ? '-' : '')) + '¥' + Math.abs(amt).toFixed(2))) + '</div>' +
                    (p.status !== '已提交' ? '<button class="rec-btn" onclick="resumeCount()">' +
                        T('cashier.count.backToCount', null, '回到盘点') + '</button>' : '') +
                '</div>' +
            '</div>';
        }).join('');
    }

    function recPage(delta) {
        var next = state.recPage + delta;
        if (next < 1 || next > state.recPages) return;
        state.recPage = next;
        App.post({ action: 'stockCountList', data: { page: state.recPage, pageSize: REC_PAGE } });
    }

    function resumeCount() {
        closeRecords();
        App.post({ action: 'stockCountCreate', data: { scope: '全部', operatorNo: operatorNo() } });
    }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data ? event.data : {};
        switch (msg.action) {
            case 'stockCountCreateResult':
                state.busy = false;
                if (!msg.data || !msg.data.success) {
                    App.toast((msg.data && msg.data.message) || T('cashier.count.createFailed', null, '创建盘点单失败'), 'error');
                    return;
                }
                var cd = (msg.data.data || {});
                if (cd.none) return;   // 无进行中单，停留在范围选择
                if (cd.resumed) App.toast(msg.data.message || T('cashier.count.resumed', null, '已恢复进行中的盘点单'), 'success');
                showCount(cd);
                break;
            case 'stockCountSaveResult':
                state.busy = false;
                if (!msg.data || !msg.data.success) {
                    App.toast((msg.data && msg.data.message) || T('cashier.count.pauseFailed', null, '暂存失败'), 'error');
                    return;
                }
                if (state.count) state.count.status = '暂存';
                renderRows();
                $('subInfo').innerHTML = T('cashier.count.countOrder', {
                    orderNo: '<b>' + esc(state.count.orderNo) + '</b>',
                    status: T('cashier.count.paused', null, '暂存'),
                    operator: esc(state.count.operatorName || '—')
                }, '盘点单 <b>' + esc(state.count.orderNo) + '</b> · 暂存 · 盘点人 ' + esc(state.count.operatorName || '—'));
                App.toast(T('cashier.count.pausedSuccess', null, '盘点单已暂存'), 'success');
                break;
            case 'stockCountSubmitResult': onSubmitted(msg.data); break;
            case 'stockCountListResult': onRecListResult(msg.data); break;
            case 'stockListResult':
                if (msg.data && msg.data.success) {
                    var cats = (msg.data.data && msg.data.data.categories) || [];
                    if (!$('catSelect').options.length && cats.length) {
                        $('catSelect').innerHTML = '<option value="">' +
                            T('cashier.count.selectCategory', null, '请选择分类') + '</option>' + cats.map(function (n) {
                            return '<option value="' + esc(n) + '">' + esc(n) + '</option>';
                        }).join('');
                    }
                }
                break;
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        // 进入页面：仅尝试恢复进行中的盘点单，没有则停留在范围选择
        App.post({
            action: 'stockCountCreate',
            data: { scope: '全部', resumeOnly: true, operatorNo: operatorNo() }
        });
    });

    window.pickScope = pickScope;
    window.createCount = createCount;
    window.startAll = startAll;
    window.onActual = onActual;
    window.pauseCount = pauseCount;
    window.submitCount = submitCount;
    window.openRecords = openRecords;
    window.closeRecords = closeRecords;
    window.recPage = recPage;
    window.resumeCount = resumeCount;
})();
