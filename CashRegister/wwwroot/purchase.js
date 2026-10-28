/**
 * purchase.js — 收银端「进货管理」（设计稿 39）
 *
 * 数据通道（C# 透传 stock-*）：
 *   可选商品 App.post({action:'stockProducts'}) → stockProductsResult data:{list:[{id,code,name,unit,useStock,stockQty,avgCost,lastPrice}]}
 *   供应商   App.post({action:'stockSupplierList'}) → stockSupplierListResult data:{list:[{id,name,status,isDefault}]}
 *   保存     App.post({action:'stockPurchaseSave', data:{id,draft,supplierId,purchaseDate,items:[{productId,qty,price}],operatorNo}})
 *            → stockPurchaseSaveResult（草稿回 data:{id,orderNo}，确认入库后清空表单）
 *   记录     App.post({action:'stockPurchaseList', data:{page}}) → stockPurchaseListResult
 *   草稿回填 App.post({action:'stockPurchaseDetail', data:{id}}) → stockPurchaseDetailResult
 *   草稿入库 App.post({action:'stockPurchaseStockin', data:{id,operatorNo}}) → stockPurchaseStockinResult
 */
(function () {
    'use strict';

    var REC_PAGE = 15;
    var state = {
        products: [],
        suppliers: [],
        items: [],              // {productId,name,unit,qty,price,lastPrice,stockQty}
        purchaseId: 0,          // >0 = 正在编辑草稿
        orderNo: '',
        recPage: 1, recPages: 1,
        busy: false
    };

    function $(id) { return document.getElementById(id); }
    function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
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
    function operatorName() { return App.operatorName ? App.operatorName() : '—'; }

    // ===================== 渲染：左侧商品 =====================
    function renderPickList() {
        var kw = $('pSearch').value.trim().toLowerCase();
        var box = $('pickList');
        var list = state.products.filter(function (p) {
            if (!kw) return true;
            return (p.name || '').toLowerCase().indexOf(kw) > -1 || (p.code || '').toLowerCase().indexOf(kw) > -1;
        });
        if (!list.length) {
            box.innerHTML = '<div class="empty-tip">' +
                (kw ? T('cashier.purchase.noMatch', null, '没有匹配的商品')
                    : T('cashier.purchase.noProducts', null, '本店还没有商品')) + '</div>';
            return;
        }
        var html = '';
        var enabledStopped = false;
        list.forEach(function (p) {
            if (!p.useStock && !enabledStopped) {
                enabledStopped = true;
                html += '<div style="padding:10px 6px 4px;color:#9ca3af;font-size:12px;">' +
                    T('cashier.purchase.disabledSection', null, '— 以下未启用库存 —') + '</div>';
            }
            var added = state.items.some(function (it) { return it.productId === p.id; });
            if (p.useStock) {
                html += '<div class="pick-row">' +
                    '<div style="flex:1;min-width:0;"><div class="pick-name">' + esc(p.name) + '</div>' +
                    '<div class="pick-sub">' + esc(p.code) + ' · ' + esc(unitLabel(p.unit)) + '</div></div>' +
                    '<span class="pick-qty' + (p.stockQty < 10 ? ' low' : '') + '">' + num(p.stockQty) + ' ' + esc(unitLabel(p.unit)) + '</span>' +
                    '<span class="pick-price">' +
                        T('cashier.purchase.lastPrice', {
                            amount: p.lastPrice > 0 ? money(p.lastPrice) : '—'
                        }, '上次 ' + (p.lastPrice > 0 ? money(p.lastPrice) : '—')) + '</span>' +
                    (added
                        ? '<span style="color:#16a34a;font-size:13px;">' +
                            T('cashier.purchase.added', null, '✓ 已加') + '</span>'
                        : '<span class="action-link" onclick="addItem(' + p.id + ')">' +
                            T('cashier.purchase.add', null, '＋ 添加') + '</span>') +
                '</div>';
            } else {
                html += '<div class="pick-row disabled">' +
                    '<div style="flex:1;min-width:0;"><div class="pick-name">' + esc(p.name) + '</div>' +
                    '<div class="pick-sub">' + esc(p.code) + ' · ' + esc(unitLabel(p.unit)) + '</div></div>' +
                    '<span class="pick-price">' + T('cashier.purchase.notStockEnabled', null, '未启用库存') + '</span>' +
                    '<span class="action-link" onclick="goProducts()" data-i18n="cashier.purchase.goEnable">' +
                        T('cashier.purchase.goEnable', null, '去开启') + '</span>' +
                '</div>';
            }
        });
        box.innerHTML = html;
    }

    // ===================== 渲染：右侧进货单 =====================
    function renderItems() {
        var tbody = $('itemsBody');
        if (!state.items.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="empty-tip">' +
                T('cashier.purchase.emptyItems', null, '从左侧点「＋ 添加」选择进货商品') + '</td></tr>';
            $('orderSum').innerHTML = T('cashier.purchase.orderSum', {
                types: 0,
                qty: 0,
                amount: '<b>' + money(0) + '</b>'
            }, '0 种商品 · 共 0 件 · 合计 <b>¥0.00</b>');
            return;
        }
        var totalQty = 0, totalAmt = 0;
        tbody.innerHTML = state.items.map(function (it, i) {
            var sub = Math.round(it.qty * it.price * 100) / 100;
            totalQty += it.qty;
            totalAmt += sub;
            return '<tr>' +
                '<td><div class="it-name">' + esc(it.name) + '</div><div class="it-sub">' + esc(unitLabel(it.unit)) + '</div></td>' +
                '<td><input type="number" min="0" step="0.01" value="' + it.qty + '" onchange="setItem(' + i + ',\'qty\',this.value)"></td>' +
                '<td><input type="number" min="0" step="0.01" value="' + it.price + '" onchange="setItem(' + i + ',\'price\',this.value)"></td>' +
                '<td class="it-subtotal">' + money(sub) + '</td>' +
                '<td><span class="it-del" onclick="removeItem(' + i + ')">🗑</span></td>' +
            '</tr>';
        }).join('');
        $('orderSum').innerHTML = T('cashier.purchase.orderSum', {
            types: state.items.length,
            qty: num(totalQty),
            amount: '<b>' + money(totalAmt) + '</b>'
        }, state.items.length + ' 种商品 · 共 ' + num(totalQty) + ' 件 · 合计 <b>' + money(totalAmt) + '</b>');
    }

    function renderSuppliers(selectedId) {
        var sel = $('pSupplier');
        var enabled = state.suppliers.filter(function (s) { return s.status === '启用'; });
        if (!enabled.length) {
            sel.innerHTML = '<option value="">' +
                T('cashier.purchase.noSupplierOption', null, '（暂无供应商，点下方「新建供应商」）') + '</option>';
            return;
        }
        sel.innerHTML = '<option value="">' +
            T('cashier.purchase.selectSupplier', null, '请选择供应商') + '</option>' + enabled.map(function (s) {
            return '<option value="' + s.id + '">' + esc(s.name) +
                (s.isDefault ? T('cashier.purchase.defaultSuffix', null, '（默认）') : '') + '</option>';
        }).join('');
        if (selectedId) sel.value = String(selectedId);
    }

    function renderSubInfo() {
        var el = $('subInfo');
        if (state.orderNo) {
            el.innerHTML = T('cashier.purchase.draftOrder', {
                orderNo: '<b>' + esc(state.orderNo) + '</b>',
                operator: esc(operatorName())
            }, '进货单 <b>' + esc(state.orderNo) + '</b> · 草稿 · 经办人 ' + esc(operatorName()));
        } else {
            el.textContent = T('cashier.purchase.newOrder', { operator: operatorName() },
                '新建进货单 · 经办人 ' + operatorName());
        }
    }

    function addItem(id) {
        var p = state.products.filter(function (x) { return x.id === id; })[0];
        if (!p || !p.useStock) return;
        if (state.items.some(function (it) { return it.productId === id; })) return;
        state.items.push({
            productId: p.id, name: p.name, unit: p.unit,
            qty: 1, price: p.lastPrice > 0 ? p.lastPrice : 0,
            stockQty: p.stockQty
        });
        renderItems();
        renderPickList();
    }

    function setItem(i, field, val) {
        var it = state.items[i];
        if (!it) return;
        var v = parseFloat(val);
        it[field] = isNaN(v) || v < 0 ? 0 : v;
        renderItems();
    }

    function removeItem(i) {
        state.items.splice(i, 1);
        renderItems();
        renderPickList();
    }

    function resetForm() {
        state.items = [];
        state.purchaseId = 0;
        state.orderNo = '';
        $('pSearch').value = '';
        $('pDate').value = today();
        renderItems();
        renderPickList();
        renderSubInfo();
    }

    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    // ===================== 保存 / 入库 =====================
    function buildPayload(draft) {
        return {
            id: state.purchaseId,
            draft: draft,
            supplierId: Number($('pSupplier').value || 0),
            purchaseDate: $('pDate').value || today(),
            operatorNo: operatorNo(),
            items: state.items.map(function (it) {
                return { productId: it.productId, qty: it.qty, price: it.price };
            })
        };
    }

    function saveDraft() {
        if (state.busy) return;
        if (!state.items.length) {
            App.toast(T('cashier.purchase.pleaseAdd', null, '请先添加进货商品'), 'warn');
            return;
        }
        state.busy = true;
        App.post({ action: 'stockPurchaseSave', data: buildPayload(true) });
    }

    function stockin() {
        if (state.busy) return;
        if (!state.items.length) {
            App.toast(T('cashier.purchase.pleaseAdd', null, '请先添加进货商品'), 'warn');
            return;
        }
        if (!Number($('pSupplier').value || 0)) {
            App.toast(T('cashier.purchase.pleaseSupplier', null, '请选择供应商'), 'warn');
            return;
        }
        if (App.confirm && !App.confirm(T('cashier.purchase.confirmStockin', {
            count: state.items.length
        }, '确认入库？库存将立即增加 ' + state.items.length + ' 种商品。'))) return;
        state.busy = true;
        App.post({ action: 'stockPurchaseSave', data: buildPayload(false) });
    }

    function onSaveResult(d) {
        state.busy = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.purchase.saveFailed', null, '保存失败'), 'error');
            return;
        }
        if (d.data && d.data.draft) {
            state.purchaseId = d.data.id;
            state.orderNo = d.data.orderNo || '';
            renderSubInfo();
            App.toast(d.message || T('cashier.purchase.draftSaved', null, '草稿已保存'), 'success');
        } else {
            App.toast(d.message || T('cashier.purchase.stockedIn', null, '已确认入库'), 'success');
            resetForm();
            App.post({ action: 'stockProducts' });
        }
    }

    // ===================== 进货记录 =====================
    function openRecords() {
        $('recordsModal').hidden = false;
        state.recPage = 1;
        loadRecords();
    }
    function closeRecords() { $('recordsModal').hidden = true; }

    function loadRecords() {
        App.post({ action: 'stockPurchaseList', data: { page: state.recPage, pageSize: REC_PAGE } });
    }

    function onRecListResult(d) {
        if (!d || !d.success) {
            $('recList').innerHTML = '<div class="empty-tip">' +
                T('cashier.purchase.loadFailed', null, '加载失败') + '</div>';
            return;
        }
        var r = d.data || {};
        state.recPages = Math.max(1, r.pages || 1);
        var pg = $('recPager');
        if (pg) pg.hidden = state.recPages <= 1;
        $('recInfo').textContent = T('cashier.purchase.recordInfo', {
            total: r.total || 0,
            page: state.recPage,
            pages: state.recPages
        }, '共 ' + (r.total || 0) + ' 单 · ' + state.recPage + ' / ' + state.recPages);
        $('recPrev').disabled = state.recPage <= 1;
        $('recNext').disabled = state.recPage >= state.recPages;
        var list = r.list || [];
        if (!list.length) {
            $('recList').innerHTML = '<div class="empty-tip">' +
                T('cashier.purchase.noRecords', null, '还没有进货记录') + '</div>';
            return;
        }
        $('recList').innerHTML = list.map(function (p) {
            var draft = p.status === '草稿';
            return '<div class="rec-row">' +
                '<div style="flex:1;min-width:0;">' +
                    '<div class="rec-no">' + esc(p.orderNo) +
                        (draft ? T('cashier.purchase.draftSuffix', null, '（草稿）') : '') + '</div>' +
                    '<div class="rec-sup">' + esc(p.supplierName ||
                        T('cashier.purchase.noSupplier', null, '未选供应商')) + ' · ' +
                        esc(p.purchaseDate) + ' · ' + esc(p.operatorName) + '</div>' +
                    '<div class="rec-items">' + esc(p.itemDesc) + '</div>' +
                '</div>' +
                '<div class="rec-right">' +
                    '<div class="rec-amt">' + money(p.totalAmount) + '</div>' +
                    '<div style="margin-top:4px;">' +
                        '<span class="rec-status ' + (draft ? 'draft' : 'done') + '">' + esc(p.status) + '</span>' +
                        (draft ? '<button class="rec-btn" onclick="loadDraft(' + p.id + ')">' +
                            T('cashier.purchase.continueStockin', null, '继续入库') + '</button>' : '') +
                    '</div>' +
                '</div>' +
            '</div>';
        }).join('');
    }

    function recPage(delta) {
        var next = state.recPage + delta;
        if (next < 1 || next > state.recPages) return;
        state.recPage = next;
        loadRecords();
    }

    function loadDraft(id) {
        App.post({ action: 'stockPurchaseDetail', data: { id: id } });
    }

    function onDetailResult(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.purchase.loadDraftFailed', null, '加载草稿失败'), 'error');
            return;
        }
        var p = d.data || {};
        if (p.status !== '草稿') {
            App.toast(T('cashier.purchase.cannotEdit', null, '该单已入库，不能编辑'), 'warn');
            return;
        }
        state.purchaseId = p.id;
        state.orderNo = p.orderNo;
        state.items = (p.items || []).map(function (it) {
            return { productId: it.productId, name: it.productName, unit: it.unit, qty: it.qty, price: it.price };
        });
        renderSuppliers(p.supplierId);
        $('pDate').value = p.purchaseDate || today();
        renderItems();
        renderPickList();
        renderSubInfo();
        closeRecords();
        App.toast(T('cashier.purchase.loadedDraft', { orderNo: p.orderNo },
            '已载入草稿 ' + p.orderNo), 'success');
    }

    function goProducts() { App.post({ action: 'navigate', page: 'products' }); }
    function goSuppliers(mode) {
        try {
            if (mode === 'new') localStorage.setItem('lsf_supplier_new', '1');
            else localStorage.removeItem('lsf_supplier_new');
        } catch (e) { }
        App.post({ action: 'navigate', page: 'suppliers' });
    }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data ? event.data : {};
        switch (msg.action) {
            case 'stockProductsResult':
                if (msg.data && msg.data.success) {
                    state.products = (msg.data.data && msg.data.data.list) || [];
                    renderPickList();
                    applyPreset();
                }
                break;
            case 'stockSupplierListResult':
                if (msg.data && msg.data.success) {
                    state.suppliers = (msg.data.data && msg.data.data.list) || [];
                    renderSuppliers();
                }
                break;
            case 'stockPurchaseSaveResult': onSaveResult(msg.data); break;
            case 'stockPurchaseListResult': onRecListResult(msg.data); break;
            case 'stockPurchaseDetailResult': onDetailResult(msg.data); break;
            case 'stockPurchaseStockinResult':
                state.busy = false;
                if (msg.data && msg.data.success) {
                    App.toast(msg.data.message || T('cashier.purchase.stockedIn', null, '已入库'), 'success');
                    resetForm();
                    App.post({ action: 'stockProducts' });
                } else {
                    App.toast((msg.data && msg.data.message) || T('cashier.purchase.stockinFailed', null, '入库失败'), 'error');
                }
                break;
        }
    });

    function applyPreset() {
        var preset = 0;
        try { preset = Number(localStorage.getItem('lsf_purchase_preset') || 0); } catch (e) { }
        try { localStorage.removeItem('lsf_purchase_preset'); } catch (e) { }
        if (preset) addItem(preset);
    }

    document.addEventListener('DOMContentLoaded', function () {
        $('pDate').value = today();
        renderItems();
        renderSubInfo();
        App.post({ action: 'stockProducts' });
        App.post({ action: 'stockSupplierList' });
    });

    window.addItem = addItem;
    window.setItem = setItem;
    window.removeItem = removeItem;
    window.saveDraft = saveDraft;
    window.stockin = stockin;
    window.openRecords = openRecords;
    window.closeRecords = closeRecords;
    window.recPage = recPage;
    window.loadDraft = loadDraft;
    window.goProducts = goProducts;
    window.goSuppliers = goSuppliers;
    window.renderPickList = renderPickList;
})();
