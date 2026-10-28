/**
 * suppliers.js — 收银端「供应商管理」（设计稿 41）
 *
 * 数据通道（C# 透传 stock-*）：
 *   列表  App.post({action:'stockSupplierList', data:{page,pageSize,keyword}}) → stockSupplierListResult
 *         data:{list:[{id,name,contact,phone,settleType,category,address,pendingAmount,isDefault,status,m30Count,m30Amount,lastPurchase}],
 *               total,page,pageSize,pages,activeCount,monthCount,pendingCount}
 *   保存  App.post({action:'stockSupplierSave', data:{id,name,contact,phone,settleType,category,address,pendingAmount,isDefault,operatorNo}})
 *         → stockSupplierSaveResult
 *   启停  App.post({action:'stockSupplierToggle', data:{id,operatorNo}}) → stockSupplierToggleResult
 */
(function () {
    'use strict';

    var CATS = ['肉类', '冻品', '蔬菜', '调料', '饮品原料'];
    var PAGE_SIZE = 15;
    var state = {
        list: [],
        currentId: 0,       // 0 = 新建
        current: null,      // 当前选中项缓存（跨页/搜索仍能显示详情）
        page: 1,
        pages: 1,
        total: 0,
        keyword: '',
        editing: false,
        busy: false
    };

    function $(id) { return document.getElementById(id); }
    function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    var CATEGORY_KEYS = {
        '肉类': 'catMeat',
        '冻品': 'catFrozen',
        '蔬菜': 'catVegetable',
        '调料': 'catSeasoning',
        '饮品原料': 'catDrink'
    };
    var SETTLE_KEYS = {
        '现结': 'settleCash',
        '周结': 'settleWeekly',
        '月结': 'settleMonthly'
    };
    function categoryLabel(value) {
        return CATEGORY_KEYS[value] ? T('cashier.suppliers.' + CATEGORY_KEYS[value], null, value) : value;
    }
    function settleLabel(value) {
        return SETTLE_KEYS[value] ? T('cashier.suppliers.' + SETTLE_KEYS[value], null, value) : value;
    }
    function operatorNo() { return App.operatorNo ? App.operatorNo() : ''; }

    function find(id) {
        var hit = state.list.filter(function (s) { return s.id === id; })[0];
        if (hit) return hit;
        return (state.current && state.current.id === id) ? state.current : null;
    }

    // ===================== 列表 =====================
    function load(page) {
        App.post({
            action: 'stockSupplierList',
            data: { page: page || state.page, pageSize: PAGE_SIZE, keyword: state.keyword }
        });
    }

    function onListResult(d) {
        if (!d || !d.success) {
            $('supList').innerHTML = '<div class="empty-tip">' +
                T('cashier.suppliers.loadFailed', null, '加载失败') + '</div>';
            return;
        }
        var r = d.data || {};
        state.list = r.list || [];
        state.page = r.page || 1;
        state.pages = Math.max(1, r.pages || 1);
        state.total = r.total || 0;
        $('subInfo').textContent = (state.keyword
            ? T('cashier.suppliers.matchedSummary', { total: state.total }, '匹配 ' + state.total + ' 家供应商')
            : T('cashier.suppliers.summary', {
                total: state.total,
                count: r.monthCount || 0
            }, '共 ' + state.total + ' 家供应商 · 本月进货 ' + (r.monthCount || 0) + ' 单')) +
            ((r.pendingCount || 0) > 0
                ? T('cashier.suppliers.pendingSummary', { count: r.pendingCount }, ' · 待结款 ' + r.pendingCount + ' 家')
                : '');

        var cur = state.currentId ? state.list.filter(function (s) { return s.id === state.currentId; })[0] : null;
        if (cur) state.current = cur;

        renderList();
        renderPager();

        if (!state.list.length) {
            if (!state.currentId) showEmpty();
        } else if (!state.currentId) {
            select(state.list[0].id);
        } else if (cur) {
            select(state.currentId, true);
        }
        // 当前选中项不在本页（搜索 / 翻页）→ 保持右侧详情不动
    }

    function renderPager() {
        var pager = $('supPager');
        if (!pager) return;
        if (state.pages <= 1) { pager.hidden = true; return; }
        pager.hidden = false;
        $('supInfo').textContent = state.page + ' / ' + state.pages;
        $('supPrev').disabled = state.page <= 1;
        $('supNext').disabled = state.page >= state.pages;
    }

    function pageGo(delta) {
        var next = state.page + delta;
        if (next < 1 || next > state.pages) return;
        state.page = next;
        load(state.page);
    }

    var searchTimer = null;
    function onSearchInput() {
        if (searchTimer) clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            var v = $('sSearch').value.trim();
            if (v === state.keyword) return;
            state.keyword = v;
            state.page = 1;
            load(1);
        }, 300);
    }

    function renderList() {
        var kw = state.keyword;
        var box = $('supList');
        var list = state.list;
        if (!list.length) {
            box.innerHTML = '<div class="empty-tip" style="padding:60px 0;">' +
                (kw ? T('cashier.suppliers.emptySearch', null, '没有匹配的供应商')
                    : T('cashier.suppliers.emptyNew', null, '还没有供应商，点右上角新建')) + '</div>';
            return;
        }
        box.innerHTML = list.map(function (s) {
            var badges = '';
            if (s.isDefault) badges += '<span class="badge badge-default">' +
                T('cashier.suppliers.badgeDefault', null, '默认') + '</span>';
            if (s.category && CATS.indexOf(s.category) > -1) {
                badges += '<span class="badge badge-cat">' + esc(categoryLabel(s.category)) + '</span>';
            }
            if (s.pendingAmount > 0) {
                badges += '<span class="badge badge-pending">' +
                    T('cashier.suppliers.badgePending', null, '待结款') + '</span>';
            }
            if (s.status !== '启用') {
                badges += '<span class="badge badge-stop">' +
                    T('cashier.suppliers.badgeDisabled', null, '已停用') + '</span>';
            }
            var settleDesc = s.settleType === '现结'
                ? settleLabel(s.settleType)
                : settleLabel(s.settleType) + (s.pendingAmount > 0
                    ? ' · ' + T('cashier.suppliers.pendingShort', { amount: money(s.pendingAmount) },
                        '待结 ' + money(s.pendingAmount))
                    : '');
            return '<div class="sup-card' + (s.id === state.currentId ? ' active' : '') + (s.status !== '启用' ? ' disabled' : '') + '" onclick="select(' + s.id + ')">' +
                '<div class="sup-card-head">' +
                    '<span class="sup-card-name">' + esc(s.name) + '</span>' + badges +
                    '<span class="sup-card-count" style="margin-left:auto;">' +
                        esc(T('cashier.suppliers.last30', { count: s.m30Count || 0 }, '近30天 ' + (s.m30Count || 0) + ' 单')) +
                    '</span>' +
                '</div>' +
                '<div class="sup-card-meta">' + esc(s.contact || '—') + ' · ' + esc(s.phone || '—') + ' · ' + esc(settleDesc) + '</div>' +
            '</div>';
        }).join('');
    }

    // ===================== 详情 / 编辑 =====================
    function showEmpty() {
        state.currentId = 0;
        $('emptyView').hidden = false;
        $('editView').hidden = true;
    }

    function select(id, keepMode) {
        state.currentId = id;
        var s = find(id);
        if (s) state.current = s;
        renderList();
        fillForm(s);
        $('emptyView').hidden = true;
        $('editView').hidden = false;
        if (!keepMode) setEditing(false);
    }

    function newSupplier() {
        state.currentId = 0;
        state.current = null;
        renderList();
        fillForm(null);
        $('emptyView').hidden = true;
        $('editView').hidden = false;
        setEditing(true);
        $('fName').focus();
    }

    function segSet(id, v) {
        var seg = $(id);
        seg.querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('on', b.dataset.v === v);
        });
    }
    function segValue(id) {
        var on = $(id).querySelector('button.on');
        return on ? on.dataset.v : '';
    }
    function segEditable(id, enabled) {
        $(id).querySelectorAll('button').forEach(function (b) { b.disabled = !enabled; });
    }

    function fillForm(s) {
        $('fName').value = s ? s.name : '';
        $('fContact').value = s ? s.contact : '';
        $('fPhone').value = s ? s.phone : '';
        $('fPending').value = s ? (s.pendingAmount || 0) : 0;
        $('fAddress').value = s ? s.address : '';
        $('fDefault').checked = s ? !!s.isDefault : false;
        segSet('fSettle', s ? s.settleType : '现结');
        segSet('fCategory', s && s.category ? s.category : '');

        $('dName').textContent = s ? s.name : T('cashier.suppliers.newSupplierTitle', null, '新建供应商');
        $('dDefaultBadge').hidden = !(s && s.isDefault);
        $('dStopBadge').hidden = !(s && s.status !== '启用');
        $('dM30Count').textContent = s
            ? T('cashier.suppliers.purchaseCount', { count: s.m30Count || 0 }, (s.m30Count || 0) + ' 单')
            : T('cashier.suppliers.purchaseCount', { count: 0 }, '0 单');
        $('dM30Amount').textContent = s ? money(s.m30Amount) : '¥0.00';
        $('dLast').textContent = s ? (s.lastPurchase || '—') : '—';
        $('toggleBtn').textContent = s && s.status !== '启用'
            ? T('cashier.suppliers.enable', null, '启用')
            : T('cashier.suppliers.disable', null, '停用');
    }

    function setEditing(on) {
        state.editing = on;
        ['fName', 'fContact', 'fPhone', 'fPending', 'fAddress', 'fDefault'].forEach(function (id) {
            $(id).disabled = !on && state.currentId > 0;   // 详情态只读；新建态可编辑
        });
        segEditable('fSettle', on || state.currentId === 0);
        segEditable('fCategory', on || state.currentId === 0);
        $('saveBtn').textContent = state.currentId > 0
            ? '✓ ' + T('cashier.suppliers.saveChanges', null, '保存修改')
            : '✓ ' + T('cashier.suppliers.save', null, '保存');
    }

    function toggleEdit() {
        if (!state.currentId) return;
        setEditing(!state.editing);
    }

    function saveSupplier() {
        if (state.busy) return;
        var name = $('fName').value.trim();
        var phone = $('fPhone').value.trim();
        if (!name) { App.toast(T('cashier.suppliers.nameRequired', null, '请填写供应商名称'), 'warn'); return; }
        if (!phone) { App.toast(T('cashier.suppliers.phoneRequired', null, '请填写联系电话'), 'warn'); return; }
        if (!/^1\d{10}$/.test(phone) && !/^\d{3,4}-?\d{7,8}$/.test(phone)) {
            App.toast(T('cashier.suppliers.phoneInvalid', null, '联系电话格式不正确'), 'warn');
            return;
        }
        state.busy = true;
        state._wasNew = state.currentId === 0;
        $('saveBtn').disabled = true;
        App.post({
            action: 'stockSupplierSave',
            data: {
                id: state.currentId,
                name: name,
                contact: $('fContact').value.trim(),
                phone: phone,
                settleType: segValue('fSettle') || '现结',
                category: segValue('fCategory'),
                address: $('fAddress').value.trim(),
                pendingAmount: Math.max(0, parseFloat($('fPending').value || '0') || 0),
                isDefault: $('fDefault').checked,
                operatorNo: operatorNo()
            }
        });
    }

    function onSaveResult(d) {
        state.busy = false;
        $('saveBtn').disabled = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.suppliers.saveFailed', null, '保存失败'), 'error');
            return;
        }
        App.toast(d.message || T('cashier.suppliers.saved', null, '已保存'), 'success');
        var newId = (d.data && d.data.id) || 0;
        var wasNew = !!state._wasNew;
        state._wasNew = false;
        if (newId) {
            // 用表单当前值构造缓存，保证翻页 / 搜索后右侧详情不丢失
            state.currentId = newId;
            var prev = (state.current && state.current.id === newId) ? state.current : {};
            var phone = $('fPhone').value.trim();
            state.current = {
                id: newId,
                name: $('fName').value.trim(),
                contact: $('fContact').value.trim(),
                phone: phone,
                settleType: segValue('fSettle') || '现结',
                category: segValue('fCategory'),
                address: $('fAddress').value.trim(),
                pendingAmount: Math.max(0, parseFloat($('fPending').value || '0') || 0),
                isDefault: $('fDefault').checked,
                status: prev.status || '启用',
                m30Count: prev.m30Count || 0,
                m30Amount: prev.m30Amount || 0,
                lastPurchase: prev.lastPurchase || ''
            };
        }
        if (wasNew) { state.page = 1; load(1); }
        else load(state.page);
    }

    function toggleStatus() {
        if (state.busy || !state.currentId) {
            App.toast(T('cashier.suppliers.selectFirst', null, '请先选择供应商'), 'warn');
            return;
        }
        var s = find(state.currentId);
        if (!s) return;
        var action = s.status === '启用'
            ? T('cashier.suppliers.disable', null, '停用')
            : T('cashier.suppliers.enable', null, '启用');
        if (App.confirm && !App.confirm(T('cashier.suppliers.toggleConfirm', {
            action: action,
            name: s.name
        }, '确认' + action + '「' + s.name + '」？'))) return;
        state.busy = true;
        App.post({ action: 'stockSupplierToggle', data: { id: state.currentId, operatorNo: operatorNo() } });
    }

    function onToggleResult(d) {
        state.busy = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.suppliers.operationFailed', null, '操作失败'), 'error');
            return;
        }
        App.toast(d.message || T('cashier.suppliers.operated', null, '已操作'), 'success');
        load();
    }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data ? event.data : {};
        switch (msg.action) {
            case 'stockSupplierListResult': onListResult(msg.data); break;
            case 'stockSupplierSaveResult': onSaveResult(msg.data); break;
            case 'stockSupplierToggleResult': onToggleResult(msg.data); break;
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        // 分段选择（结算方式 / 供货分类）
        ['fSettle', 'fCategory'].forEach(function (id) {
            $(id).addEventListener('click', function (e) {
                var btn = e.target.closest('button');
                if (!btn || btn.disabled) return;
                segSet(id, btn.dataset.v);
            });
        });
        load();
        // 进货页「新建供应商」跳转预设
        var preset = false;
        try {
            preset = localStorage.getItem('lsf_supplier_new') === '1';
            localStorage.removeItem('lsf_supplier_new');
        } catch (e) { }
        if (preset) newSupplier();
    });

    window.select = select;
    window.newSupplier = newSupplier;
    window.toggleEdit = toggleEdit;
    window.saveSupplier = saveSupplier;
    window.toggleStatus = toggleStatus;
    window.renderList = renderList;
    window.pageGo = pageGo;
    window.onSearchInput = onSearchInput;
})();
