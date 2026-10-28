/**
 * soldout.js — 收银端「沽清管理」（设计稿 14）
 *
 * 数据通道（C# RelayPosApi 透传 soldout-*，回执 data = {success,message,data}）：
 *   列表     App.post({action:'loadSoldoutProducts'}) → renderProducts
 *            data:{list:[{id,name,category,price,unit,soldout,soldoutAuto,soldoutAt,useStock,stockQty}],
 *                  summary:{soldout,low,total},categories:[{name,count}]}
 *   单品开关 toggleSoldout {id,soldout} → soldoutToggleResult（回执同列表载荷）
 *   全部恢复 restoreAllSoldout / 全部沽清 soldoutAll / 按份数沽清 soldoutByQty {qty}
 *            → renderProducts
 * 语义：人工沽清 soldoutAuto=false（补货不自动恢复）；库存卖空自动估清 soldoutAuto=true
 */
(function () {
    'use strict';

    var LOW_QTY = 3;   // 「剩余不足 N 份」阈值（设计稿固定 3）
    var state = {
        list: [],
        summary: {},
        categories: [],
        cat: '全部'
    };

    function $(id) { return document.getElementById(id); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function qtyTxt(n) {
        n = Number(n) || 0;
        return (n % 1 === 0) ? String(n) : n.toFixed(1);
    }
    function opData(extra) {
        var d = extra || {};
        d.operatorNo = App.operatorNo ? App.operatorNo() : '';
        d.operatorName = App.operatorName ? App.operatorName() : '';
        d.device = App.deviceName ? App.deviceName() : '';
        return d;
    }

    // ===================== 加载 =====================
    function load() { App.post({ action: 'loadSoldoutProducts' }); }

    function onData(d, fromToggle) {
        if (!d || !d.success) {
            $('productGrid').innerHTML = '<div class="empty-tip">' +
                esc((d && d.message) || T('cashier.soldout.loadFailed', null, '加载失败')) + '</div>';
            return;
        }
        if (fromToggle) App.toast(d.message || T('cashier.combo.updated', null, '已更新'), 'success');
        var r = d.data || {};
        state.list = r.list || [];
        state.summary = r.summary || {};
        state.categories = r.categories || [];
        renderSummary();
        renderTabs();
        renderGrid();
    }

    function renderSummary() {
        var s = state.summary;
        $('subInfo').textContent = T('cashier.soldout.summary', {
            soldout: s.soldout || 0,
            threshold: LOW_QTY,
            low: s.low || 0
        }, '已沽清 ' + (s.soldout || 0) + ' 项 · 剩余不足 ' + LOW_QTY + ' 份 ' + (s.low || 0) + ' 项');
    }

    // ===================== 分类 tabs =====================
    function renderTabs() {
        var tabs = [{ name: '全部', count: state.list.length }].concat(state.categories);
        $('categoryTabs').innerHTML = tabs.map(function (c) {
            return '<button class="cat-tab' + (state.cat === c.name ? ' active' : '') +
                '" data-cat="' + esc(c.name) + '">' +
                esc(c.name === '全部' ? T('cashier.soldout.all', null, '全部') : c.name) +
                ' <b>' + c.count + '</b></button>';
        }).join('');
        Array.prototype.forEach.call($('categoryTabs').querySelectorAll('.cat-tab'), function (tab) {
            tab.onclick = function () {
                state.cat = tab.getAttribute('data-cat');
                renderTabs();
                renderGrid();
            };
        });
    }

    // ===================== 卡片网格 =====================
    function renderGrid() {
        var kw = $('searchInput').value.trim().toLowerCase();
        var grid = $('productGrid');
        var filtered = state.list.filter(function (p) {
            if (state.cat !== '全部' && p.category !== state.cat) return false;
            if (kw && (p.name || '').toLowerCase().indexOf(kw) < 0) return false;
            return true;
        });
        if (!filtered.length) {
            grid.innerHTML = '<div class="empty-tip" style="grid-column:1/-1;padding:60px 0;">' +
                T('cashier.soldout.noDishes', null, '暂无菜品') + '</div>';
            return;
        }
        grid.innerHTML = filtered.map(function (p) {
            var soldout = !!p.soldout;
            var low = !soldout && (Number(p.stockQty) || 0) <= LOW_QTY;
            var badge = soldout
                ? '<span class="status-tag soldout">' + T('cashier.soldout.statusSoldout', null, '已沽清') + '</span>'
                : low
                    ? '<span class="status-tag low">' + T('cashier.soldout.statusLow', null, '即将售罄') + '</span>'
                    : '<span class="status-tag onsale">' + T('cashier.soldout.statusOnSale', null, '在售') + '</span>';
            var meta = soldout
                ? p.category + ' · ' + T('cashier.soldout.statusSoldout', null, '已沽清')
                : T('cashier.soldout.metaRemaining', {
                    category: p.category,
                    qty: qtyTxt(p.stockQty)
                }, p.category + ' · 剩余 ' + qtyTxt(p.stockQty) + ' 份');
            return '' +
                '<div class="product-card' + (soldout ? ' soldout' : '') + '">' +
                    '<div class="product-name">' + esc(p.name) + '</div>' +
                    '<div class="product-meta">' + esc(meta) + '</div>' +
                    '<div class="product-footer">' + badge +
                        '<label class="switch"><input type="checkbox"' + (soldout ? '' : ' checked') +
                            ' onchange="toggleSoldout(' + p.id + ', this.checked)"><span class="slider"></span></label>' +
                    '</div>' +
                '</div>';
        }).join('');
    }

    // ===================== 操作 =====================
    window.toggleSoldout = function (id, onSale) {
        App.post({ action: 'toggleSoldout', data: opData({ id: id, soldout: !onSale }) });
    };

    window.restoreAll = function () {
        var n = state.summary.soldout || 0;
        if (!n) { App.toast(T('cashier.soldout.nothingSoldout', null, '当前没有已沽清的菜品'), 'info'); return; }
        if (!App.confirm(T('cashier.soldout.restoreConfirm', { count: n },
            '确定将全部 ' + n + ' 个已沽清菜品恢复在售吗？'))) return;
        App.post({ action: 'restoreAllSoldout', data: opData({}) });
    };

    window.soldoutAll = function () {
        var n = (state.summary.total || 0) - (state.summary.soldout || 0);
        if (!n) { App.toast(T('cashier.soldout.allAlreadySoldout', null, '所有菜品已是沽清状态'), 'info'); return; }
        if (!App.confirm(T('cashier.soldout.soldoutConfirm', { count: n },
            '确定将全部 ' + n + ' 个在售菜品沽清吗？沽清后顾客无法下单这些菜品。'))) return;
        App.post({ action: 'soldoutAll', data: opData({}) });
    };

    // ---- 按份数沽清弹窗 ----
    window.openQtyModal = function () {
        $('qtyInput').value = LOW_QTY;
        $('qtyMask').hidden = false;
        refreshQtyPreview();
        setTimeout(function () { $('qtyInput').focus(); $('qtyInput').select(); }, 50);
    };
    window.closeQtyModal = function () { $('qtyMask').hidden = true; };
    function refreshQtyPreview() {
        var q = parseInt($('qtyInput').value, 10);
        if (isNaN(q) || q < 0) {
            $('qtyPreview').textContent = T('cashier.soldout.qtyInvalid', null, '请输入不小于 0 的份数');
            return;
        }
        var names = state.list.filter(function (p) { return !p.soldout && (Number(p.stockQty) || 0) <= q; })
            .map(function (p) { return p.name; });
        $('qtyPreview').innerHTML = names.length
            ? T('cashier.soldout.preview', {
                count: names.length,
                names: esc(names.slice(0, 6).join('、')) +
                    (names.length > 6 ? T('cashier.soldout.previewMore', null, ' 等') : '')
            }, '将沽清 ' + names.length + ' 项：' + esc(names.slice(0, 6).join('、')) +
                (names.length > 6 ? ' 等' : ''))
            : T('cashier.soldout.previewNone', { qty: q }, '没有剩余 ≤ ' + q + ' 份的在售菜品');
    }
    window.refreshQtyPreview = refreshQtyPreview;
    window.confirmQty = function () {
        var q = parseInt($('qtyInput').value, 10);
        if (isNaN(q) || q < 0) {
            App.toast(T('cashier.soldout.qtyInvalid', null, '请输入不小于 0 的份数'), 'warn');
            return;
        }
        App.post({ action: 'soldoutByQty', data: opData({ qty: q }) });
        $('qtyMask').hidden = true;
    };

    window.goBack = function () { App.back(); };

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event.data || {};
        switch (msg.action) {
            case 'renderProducts': onData(msg.data); break;
            case 'soldoutToggleResult': onData(msg.data, true); break;
        }
    });

    window.addEventListener('DOMContentLoaded', load);
})();
