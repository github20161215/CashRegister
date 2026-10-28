/**
 * stock.js — 收银端「库存管理」（设计稿 38）
 *
 * 数据通道（C# 透传 stock-*）：
 *   列表   App.post({action:'stockList', data:{page,pageSize,filter,keyword,category}}) → stockListResult
 *          data:{list,total,pages,kpi:{totalAmount,useCount,noUseCount,lowCount,todayPurchaseCount,todayPurchaseAmount},counts:{all,low,normal}}
 *   商品   App.post({action:'stockProducts'}) → stockProductsResult（退货弹窗用）
 *   退货   App.post({action:'stockReturn', data:{productId,qty,reason,operatorNo}}) → stockReturnResult
 *   导出   App.post({action:'stockExport'}) → stockExportResult → 拼 CSV → exportCsv（C# 落盘）
 *   进货   goPurchase() → localStorage 预选 → navigate purchase
 */
(function () {
    'use strict';

    var PAGE_SIZE = 15;
    var state = {
        page: 1, pages: 1, total: 0,
        filter: 'all',
        keyword: '',
        category: '',
        categories: [],
        list: [],
        products: [],
        busy: false,
        hardBlock: false,     // 门店设置：库存不足是否禁止下单
        settingBusy: false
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
    var FLOW_TYPE_KEYS = {
        '全部': 'typeAll',
        '售卖出库': 'typeSale',
        '退单回补': 'typeRefund',
        '进货': 'typePurchase',
        '退货': 'typeReturn',
        '盘盈': 'typeSurplus',
        '盘亏': 'typeLoss'
    };
    function flowTypeLabel(type) {
        return FLOW_TYPE_KEYS[type] ? T('cashier.stock.' + FLOW_TYPE_KEYS[type], null, type) : type;
    }
    function num(n) {
        var v = Number(n) || 0;
        return v % 1 === 0 ? String(v) : String(Math.round(v * 100) / 100);
    }
    function operatorNo() { return App.operatorNo ? App.operatorNo() : ''; }

    function shopName() {
        try {
            var info = JSON.parse(localStorage.getItem('shopInfo') || '{}');
            return info.shopName || info.name || '';
        } catch (e) { return ''; }
    }

    // ===================== 加载 =====================
    function load(page) {
        App.post({
            action: 'stockList',
            data: { page: page || state.page, pageSize: PAGE_SIZE, filter: state.filter, keyword: state.keyword, category: state.category }
        });
    }

    function onStockListResult(d) {
        if (!d || !d.success) {
            renderEmpty((d && d.message) || T('cashier.stock.loadFailed', null, '加载失败'));
            return;
        }
        var r = d.data || {};
        state.list = r.list || [];
        state.total = r.total || 0;
        state.pages = Math.max(1, r.pages || 1);
        var kpi = r.kpi || {}, counts = r.counts || {};

        $('kpiAmount').textContent = money(kpi.totalAmount);
        $('kpiUse').textContent = kpi.useCount || 0;
        $('kpiNoUse').textContent = T('cashier.stock.noUseSummary', {
            count: kpi.noUseCount || 0
        }, '· 其余 ' + (kpi.noUseCount || 0) + ' 道不管库存');
        $('kpiLow').textContent = kpi.lowCount || 0;
        $('kpiTodayCount').textContent = kpi.todayPurchaseCount || 0;
        $('kpiTodayAmt').textContent = money(kpi.todayPurchaseAmount);

        $('countAll').textContent = counts.all || 0;
        $('countLow').textContent = counts.low || 0;
        $('countNormal').textContent = counts.normal || 0;

        $('storeInfo').innerHTML = esc('立收富' + (shopName() ? ' · ' + shopName() : '')) + ' · ' +
            T('cashier.stock.enabledSummary', {
                enabled: kpi.useCount || 0,
                disabled: kpi.noUseCount || 0
            }, '启用库存菜品 ' + (kpi.useCount || 0) + ' 道 · 未启用 ' + (kpi.noUseCount || 0) + ' 道不参与');

        // 高级查询分类选项（后端全量返回）
        state.categories = r.categories || [];
        renderAdvOptions();

        renderTable();
        renderPager();
    }

    function renderEmpty(msg) {
        $('stockTableBody').innerHTML = '<tr><td colspan="9" class="empty-tip">' +
            esc(msg || T('cashier.stock.loading', null, '暂无数据')) + '</td></tr>';
    }

    function renderTable() {
        var tbody = $('stockTableBody');
        if (!state.list.length) {
            renderEmpty(state.keyword || state.category
                ? T('cashier.stock.emptyFiltered', null, '没有符合条件的菜品')
                : T('cashier.stock.emptyEnabled', null, '还没有启用库存的菜品，去「商品管理 → 编辑菜品」打开开关'));
            return;
        }
        tbody.innerHTML = state.list.map(function (p) {
            var qtyCell = '<span class="qty-cell' + (p.low ? ' low' : '') + '">' +
                num(p.stockQty) + ' ' + esc(unitLabel(p.unit)) + '</span>' +
                '<span class="tag ' + (p.low ? 'tag-low' : 'tag-normal') + '">' +
                (p.low ? T('cashier.stock.insufficient', null, '不足') : T('cashier.stock.normalStatus', null, '正常')) +
                '</span>';
            var tagText = p.tag === '招牌'
                ? T('cashier.products.tagSignatureShort', null, '招牌')
                : p.tag === '新品'
                    ? T('cashier.products.tagNewShort', null, '新品')
                    : p.tag;
            var tagLine = p.tag ? '<div class="product-tag">' + esc(tagText) + '</div>' : '';
            return '<tr>' +
                '<td class="product-code">' + esc(p.code) + '</td>' +
                '<td><div class="product-name">' + esc(p.name) + '</div>' + tagLine + '</td>' +
                '<td>' + esc(unitLabel(p.unit)) + '</td>' +
                '<td>' + esc(p.category || '—') + '</td>' +
                '<td>' + qtyCell + '</td>' +
                '<td>' + num(p.alertQty) + '</td>' +
                '<td class="price">' + money(p.avgCost) + '</td>' +
                '<td class="total-amount">' + money(p.stockAmount) + '</td>' +
                '<td>' +
                    '<span class="action-link" onclick="goPurchase(' + p.id + ')">' +
                    T('cashier.stock.purchaseAction', null, '进货') + '</span>' +
                    '<span class="action-link danger" onclick="openReturnModal(' + p.id + ')">' +
                    T('cashier.stock.returnAction', null, '退货') + '</span>' +
                '</td>' +
            '</tr>';
        }).join('');
    }

    function renderPager() {
        var pager = $('pager');
        if (state.pages <= 1) { pager.hidden = true; return; }
        pager.hidden = false;
        $('pgInfo').textContent = T('cashier.stock.pagerInfo', {
            total: state.total,
            page: state.page,
            pages: state.pages
        }, '共 ' + state.total + ' 项 · ' + state.page + ' / ' + state.pages);
        $('pgPrev').disabled = state.page <= 1;
        $('pgNext').disabled = state.page >= state.pages;
    }

    function goPage(delta) {
        var next = state.page + delta;
        if (next < 1 || next > state.pages) return;
        state.page = next;
        load(next);
    }

    // ===================== 筛选 =====================
    function switchFilter(f) {
        state.filter = f;
        state.page = 1;
        document.querySelectorAll('#filterTabs .tab').forEach(function (t) {
            t.classList.toggle('active', t.dataset.filter === f);
        });
        load(1);
    }

    function onSearch() {
        state.keyword = $('searchInput').value.trim();
        state.page = 1;
        load(1);
    }

    function renderAdvOptions() {
        var sel = $('advCategory');
        var cur = sel.value;
        var opts = '<option value="">' + T('cashier.stock.allCategories', null, '全部分类') + '</option>' +
            state.categories.map(function (c) {
            return '<option value="' + esc(c) + '">' + esc(c) + '</option>';
        }).join('');
        sel.innerHTML = opts;
        sel.value = cur;
        if (sel.value !== cur) sel.value = '';
    }

    function openAdvFilter() { $('advModal').hidden = false; }
    function closeAdvFilter() { $('advModal').hidden = true; }
    function applyAdvFilter() {
        state.category = $('advCategory').value;
        $('advDot').hidden = !state.category;
        state.page = 1;
        closeAdvFilter();
        load(1);
    }
    function resetAdvFilter() {
        $('advCategory').value = '';
        applyAdvFilter();
    }

    // ===================== 退货 =====================
    function fillReturnProducts(selectedId) {
        var sel = $('retProduct');
        var enabled = state.products.filter(function (p) { return p.useStock; });
        if (!enabled.length) {
            sel.innerHTML = '<option value="">' +
                T('cashier.stock.noProducts', null, '（暂无启用库存的菜品）') + '</option>';
            $('retStockTip').textContent = '';
            return;
        }
        sel.innerHTML = enabled.map(function (p) {
            return '<option value="' + p.id + '">' + esc(p.name) + '（' +
                num(p.stockQty) + esc(unitLabel(p.unit)) + '）</option>';
        }).join('');
        if (selectedId) sel.value = String(selectedId);
        if (sel.value !== String(selectedId || '')) sel.selectedIndex = 0;
        updateRetTip();
    }

    function updateRetTip() {
        var p = state.products.filter(function (x) { return x.id === Number($('retProduct').value); })[0];
        $('retStockTip').textContent = p
            ? T('cashier.stock.currentStock', {
                qty: num(p.stockQty),
                unit: unitLabel(p.unit)
            }, '当前库存 ' + num(p.stockQty) + p.unit)
            : '';
    }

    function openReturnModal(productId) {
        fillReturnProducts(productId);
        $('retQty').value = '';
        $('returnModal').hidden = false;
    }
    function closeReturnModal() { $('returnModal').hidden = true; }

    function confirmReturn() {
        if (state.busy) return;
        var productId = Number($('retProduct').value || 0);
        var qty = parseFloat($('retQty').value);
        if (!productId) {
            App.toast(T('cashier.stock.selectProduct', null, '请选择退货菜品'), 'warn');
            return;
        }
        if (isNaN(qty) || qty <= 0) {
            App.toast(T('cashier.stock.invalidQty', null, '请填写正确的退货数量'), 'warn');
            return;
        }
        state.busy = true;
        $('retOkBtn').disabled = true;
        App.post({
            action: 'stockReturn',
            data: { productId: productId, qty: qty, reason: $('retReason').value, operatorNo: operatorNo() }
        });
    }

    function onStockReturnResult(d) {
        state.busy = false;
        $('retOkBtn').disabled = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.stock.returnFailed', null, '退货失败'), 'error');
            return;
        }
        App.toast(d.message || T('cashier.stock.returnSuccess', null, '退货成功'), 'success');
        closeReturnModal();
        load(state.page);
    }

    // ===================== 导出 =====================
    function exportStock() {
        App.post({ action: 'stockExport', data: { filter: state.filter, keyword: state.keyword, category: state.category } });
    }

    function onStockExportResult(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.stock.exportFailed', null, '导出失败'), 'error');
            return;
        }
        var list = (d.data && d.data.list) || [];
        if (!list.length) {
            App.toast(T('cashier.stock.noExportData', null, '没有可导出的数据'), 'warn');
            return;
        }
        var rows = [[
            T('cashier.stock.exportCode', null, '菜品编号'),
            T('cashier.stock.exportName', null, '菜品名称'),
            T('cashier.stock.exportSpec', null, '规格'),
            T('cashier.stock.exportUnit', null, '单位'),
            T('cashier.stock.exportType', null, '菜品类型'),
            T('cashier.stock.exportQty', null, '库存数量'),
            T('cashier.stock.exportStatus', null, '库存状态'),
            T('cashier.stock.exportAlert', null, '预警值'),
            T('cashier.stock.exportAvgCost', null, '平均加权进价'),
            T('cashier.stock.exportAmount', null, '库存总金额')
        ]];
        list.forEach(function (p) {
            rows.push([
                p.code,
                p.name,
                p.spec,
                unitLabel(p.unit),
                p.category,
                p.stockQty,
                p.low ? T('cashier.stock.insufficient', null, '不足') : T('cashier.stock.normalStatus', null, '正常'),
                p.alertQty,
                p.avgCost,
                p.stockAmount
            ]);
        });
        var csv = rows.map(function (r) {
            return r.map(function (v) {
                v = String(v == null ? '' : v);
                return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
            }).join(',');
        }).join('\r\n');
        var date = new Date().toISOString().slice(0, 10);
        App.post({
            action: 'exportCsv',
            data: {
                name: T('cashier.stock.exportFile', { date: date }, '库存导出' + date),
                csv: csv
            }
        });
    }

    // ===================== 库存流水（售卖出库 / 退单回补 / 进货 / 退货 / 盘盈 / 盘亏） =====================
    var FLOW_SIZE = 15;
    var flow = {
        page: 1, pages: 1, productId: 0,
        type: '全部', keyword: '',
        types: ['全部', '售卖出库', '退单回补', '进货', '退货', '盘盈', '盘亏']
    };

    function openFlowModal(productId) {
        flow.productId = Number(productId) || 0;
        flow.type = '全部';
        flow.keyword = '';
        flow.page = 1;
        $('flowKeyword').value = '';
        $('flowModal').hidden = false;
        renderFlowTabs();
        loadFlow(1);
    }
    function closeFlowModal() { $('flowModal').hidden = true; }

    function renderFlowTabs() {
        $('flowTabs').innerHTML = flow.types.map(function (t) {
            return '<button class="flow-tab' + (t === flow.type ? ' active' : '') +
                '" data-type="' + esc(t) + '" onclick="switchFlowType(\'' + t + '\')">' +
                esc(flowTypeLabel(t)) + '</button>';
        }).join('');
    }

    function switchFlowType(t) {
        flow.type = t;
        flow.page = 1;
        renderFlowTabs();
        loadFlow(1);
    }

    function searchFlow() {
        flow.keyword = $('flowKeyword').value.trim();
        flow.page = 1;
        loadFlow(1);
    }

    function loadFlow(page) {
        $('flowBody').innerHTML = '<tr><td colspan="8" class="empty-tip">' +
            T('cashier.stock.loading', null, '加载中…') + '</td></tr>';
        App.post({
            action: 'stockFlowList',
            data: {
                page: page || 1, pageSize: FLOW_SIZE,
                type: flow.type, keyword: flow.keyword, productId: flow.productId
            }
        });
    }

    function flowPage(delta) {
        var next = flow.page + delta;
        if (next < 1 || next > flow.pages) return;
        flow.page = next;
        loadFlow(next);
    }

    function flowTagClass(t) {
        if (t === '售卖出库') return 'sale';
        if (t === '退单回补') return 'back';
        if (t === '进货') return 'buy';
        if (t === '退货') return 'ret';
        return 'check';
    }

    function onStockFlowListResult(d) {
        if (!d || !d.success) {
            $('flowBody').innerHTML = '<tr><td colspan="8" class="empty-tip">' +
                esc((d && d.message) || T('cashier.stock.loadFailed', null, '加载失败')) + '</td></tr>';
            return;
        }
        var r = d.data || {};
        if (r.types && r.types.length) flow.types = r.types;
        flow.pages = Math.max(1, r.pages || 1);
        flow.page = r.page || 1;
        var sum = r.summary || {};
        $('flowSum').innerHTML = T('cashier.stock.todayOut', null, '今日出库') +
            ' <b class="out">' + num(sum.todayOut) + '</b> · ' +
            T('cashier.stock.todayIn', null, '今日入库') +
            ' <b class="in">' + num(sum.todayIn) + '</b>';

        var list = r.list || [];
        if (!list.length) {
            $('flowBody').innerHTML = '<tr><td colspan="8" class="empty-tip">' +
                T('cashier.stock.noFlows', null, '暂无流水记录') + '</td></tr>';
        } else {
            $('flowBody').innerHTML = list.map(function (f) {
                var chg = Number(f.changeQty) || 0;
                return '<tr>' +
                    '<td class="f-ref">' + esc(String(f.createdAt).slice(5, 16)) + '</td>' +
                    '<td class="f-name">' + esc(f.productName) + '</td>' +
                    '<td><span class="flow-tag ' + flowTagClass(f.type) + '">' +
                        esc(flowTypeLabel(f.type)) + '</span></td>' +
                    '<td class="' + (chg >= 0 ? 'f-plus' : 'f-minus') + '">' + (chg > 0 ? '+' : '') + num(chg) + '</td>' +
                    '<td>' + num(f.beforeQty) + '</td>' +
                    '<td>' + num(f.afterQty) + '</td>' +
                    '<td class="f-ref">' + esc(f.refNo || '—') + '</td>' +
                    '<td>' + esc(f.operatorName || '—') + '</td>' +
                    '</tr>';
            }).join('');
        }

        var pager = $('flowPager');
        if (flow.pages <= 1) {
            pager.hidden = true;
        } else {
            pager.hidden = false;
            $('flowInfo').textContent = T('cashier.stock.pagerInfo', {
                total: r.total || 0,
                page: flow.page,
                pages: flow.pages
            }, '共 ' + (r.total || 0) + ' 条 · ' + flow.page + ' / ' + flow.pages);
            $('flowPrev').disabled = flow.page <= 1;
            $('flowNext').disabled = flow.page >= flow.pages;
        }
    }

    // ===================== 跳转 =====================
    function goPurchase(productId) {
        try {
            if (productId) localStorage.setItem('lsf_purchase_preset', String(productId));
            else localStorage.removeItem('lsf_purchase_preset');
        } catch (e) { }
        App.post({ action: 'navigate', page: 'purchase' });
    }
    function goCount() { App.post({ action: 'navigate', page: 'count' }); }
    function goSuppliers() { App.post({ action: 'navigate', page: 'suppliers' }); }

    // ===================== 库存设置（库存不足是否禁止下单） =====================
    function loadHardBlock() {
        App.post({ action: 'stockSettings' });
    }

    function renderHardBlock(on) {
        state.hardBlock = !!on;
        var chk = $('hardBlockChk');
        if (chk) chk.checked = !!on;
        var lb = $('hardLabel');
        if (lb) {
            lb.textContent = on
                ? T('cashier.stock.hardBlockOn', null, '库存不足禁止下单（已开启）')
                : T('cashier.stock.hardBlock', null, '库存不足禁止下单');
        }
    }

    function toggleHardBlock(on) {
        if (state.settingBusy) return;
        state.settingBusy = true;
        App.post({ action: 'stockSettingsSave', data: { hardBlock: !!on, operatorNo: operatorNo() } });
    }

    function onSettingsSaveResult(d) {
        state.settingBusy = false;
        if (d && d.success) {
            renderHardBlock(d.data ? !!d.data.hardBlock : !state.hardBlock);
            App.toast(d.message || T('cashier.stock.settingsSaved', null, '设置已保存'), 'success');
        } else {
            renderHardBlock(state.hardBlock);   // 回滚 UI
            App.toast((d && d.message) || T('cashier.stock.settingsFailed', null, '设置保存失败'), 'error');
        }
    }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data ? event.data : {};
        switch (msg.action) {
            case 'stockListResult': onStockListResult(msg.data); break;
            case 'stockProductsResult':
                if (msg.data && msg.data.success) state.products = (msg.data.data && msg.data.data.list) || [];
                break;
            case 'stockReturnResult': onStockReturnResult(msg.data); break;
            case 'stockFlowListResult': onStockFlowListResult(msg.data); break;
            case 'stockExportResult': onStockExportResult(msg.data); break;
            case 'stockSettingsResult':
                if (msg.data && msg.data.success && msg.data.data) renderHardBlock(!!msg.data.data.hardBlock);
                break;
            case 'stockSettingsSaveResult': onSettingsSaveResult(msg.data); break;
            case 'exportCsvResult':
                if (msg.data && msg.data.success) {
                    App.toast(T('cashier.stock.exported', null, '已导出'), 'success');
                }
                break;
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        $('retProduct').addEventListener('change', updateRetTip);
        load(1);
        App.post({ action: 'stockProducts' });
        loadHardBlock();
    });

    // 暴露给 onclick
    window.switchFilter = switchFilter;
    window.onSearch = onSearch;
    window.goPage = goPage;
    window.openAdvFilter = openAdvFilter;
    window.closeAdvFilter = closeAdvFilter;
    window.applyAdvFilter = applyAdvFilter;
    window.resetAdvFilter = resetAdvFilter;
    window.openReturnModal = openReturnModal;
    window.closeReturnModal = closeReturnModal;
    window.confirmReturn = confirmReturn;
    window.exportStock = exportStock;
    window.openFlowModal = openFlowModal;
    window.closeFlowModal = closeFlowModal;
    window.switchFlowType = switchFlowType;
    window.searchFlow = searchFlow;
    window.flowPage = flowPage;
    window.goPurchase = goPurchase;
    window.goCount = goCount;
    window.goSuppliers = goSuppliers;
    window.toggleHardBlock = toggleHardBlock;
})();
