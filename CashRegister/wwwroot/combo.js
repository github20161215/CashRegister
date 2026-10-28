// 套餐设置（图35）——左侧套餐列表 + 右侧分组编辑
(function () {
    'use strict';

    var PAGE = 'combo';
    var DOTS = ['#f87171', '#f59e0b', '#34d399', '#60a5fa', '#a78bfa', '#f472b6'];
    var G_ICONS = ['🍲', '🥩', '🥤', '🍚', '🥗', '🍰', '🍱', '🍺'];

    var state = {
        list: [],            // 套餐列表（服务端）
        products: [],        // 在售菜品（选菜数据源）
        activeCount: 0,
        curId: 0,            // 当前选中套餐 id（0=新建未保存）
        combo: null,         // 编辑中套餐头 {id,name,price,timeType,timeDesc,status}
        groups: [],          // 编辑中分组 [{name,pickCount,required,items:[{productId,name,price,extraPrice}]}]
        dirty: false,
        saving: false,
        expanded: {},        // 分组展开状态
        pickCtx: null,       // {gi, picked:{pid:true}, tab:'全部', kw:''}
        extraCtx: null,      // {gi, ii}
        loading: false
    };

    function $(id) { return document.getElementById(id); }
    function money(n) { return (Number(n) || 0).toFixed(2); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function statusLabel(status) {
        return status === '停用'
            ? T('cashier.combo.off', null, '已停用')
            : T('cashier.combo.on', null, '在用');
    }
    function shopInfo() {
        try { return JSON.parse(localStorage.getItem('shopInfo') || '{}') || {}; }
        catch (e) { return {}; }
    }
    function opNo() { return App.operatorNo() || ''; }

    // 原价合计（与服务端同规则：必选组 pick_count × 组内最贵单价；选做组不计）
    function calcOrigTotal() {
        var total = 0;
        state.groups.forEach(function (g) {
            if (!g.required || g.pickCount <= 0) return;
            var prices = g.items.map(function (i) { return Number(i.price) || 0; });
            prices.sort(function (a, b) { return b - a; });
            for (var i = 0; i < Math.min(g.pickCount, prices.length); i++) total += prices[i];
        });
        return Math.round(total * 100) / 100;
    }

    function markDirty() {
        state.dirty = true;
        $('dirtyTag').hidden = false;
        $('fOrigTotal').textContent = money(calcOrigTotal());
    }

    // ===================== 数据加载 =====================
    function loadList() {
        if (state.loading) return;
        state.loading = true;
        App.post({ action: 'loadCombos', data: {} });
    }

    function onComboListResult(d) {
        state.loading = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.combo.loadFailed', null, '加载套餐失败'), 'error');
            return;
        }
        var data = d.data || {};
        state.list = data.list || [];
        state.products = data.products || [];
        state.activeCount = data.activeCount || 0;
        renderTop();
        renderCards();
        // 保持当前选中；无则选第一个
        if (state.curId && findRow(state.curId)) {
            // 当前编辑中的不刷新（避免覆盖未保存修改）
            if (!state.dirty) loadDetail(state.curId);
        } else if (state.list.length) {
            selectCombo(state.list[0].id);
        } else {
            state.curId = 0; state.combo = null; state.groups = [];
            $('editorWrap').hidden = true;
            $('emptyTip').hidden = false;
        }
    }

    function findRow(id) {
        for (var i = 0; i < state.list.length; i++) if (state.list[i].id === id) return state.list[i];
        return null;
    }

    function loadDetail(id) {
        App.post({ action: 'comboDetail', data: { id: id } });
    }

    function onComboDetailResult(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.combo.detailFailed', null, '加载套餐详情失败'), 'error');
            return;
        }
        var data = d.data || {};
        state.combo = data.combo || null;
        state.groups = (data.groups || []).map(function (g) {
            return {
                name: g.name, pickCount: g.pickCount, required: g.required,
                items: (g.items || []).map(function (i) {
                    return { productId: i.productId, name: i.name, price: i.price, extraPrice: i.extraPrice };
                })
            };
        });
        state.curId = state.combo ? state.combo.id : 0;
        state.dirty = false;
        state.expanded = {};
        $('dirtyTag').hidden = true;
        fillEditor();
        renderGroups();
        $('editorWrap').hidden = false;
        $('emptyTip').hidden = true;
    }

    function fillEditor() {
        var c = state.combo || {};
        $('editorTitle').textContent = c.id
            ? T('cashier.combo.editTitle', null, '编辑套餐') + ' · ' + c.name
            : T('cashier.combo.newTitle', null, '新建套餐');
        $('fName').value = c.name || '';
        $('fPrice').value = c.id ? money(c.price) : (c.price || '');
        $('fTimeType').value = c.timeType || '全天';
        $('fTimeDesc').value = c.timeDesc || '';
        $('timeDescLine').hidden = ($('fTimeType').value !== '时段');
        $('fOrigTotal').textContent = money(calcOrigTotal());
    }

    // ===================== 顶部与左列表 =====================
    function renderTop() {
        var s = shopInfo();
        $('shopChip').textContent = (s.shopName || '立收富') + (s.shopCode ? ' · ' + s.shopCode : '');
        $('topSummary').textContent = state.dirty
            ? T('cashier.combo.summaryUnsaved', { total: state.list.length },
                '共 ' + state.list.length + ' 个套餐 · 有未保存修改')
            : T('cashier.combo.summary', {
                total: state.list.length,
                active: state.activeCount
            }, '共 ' + state.list.length + ' 个套餐 · 其中 ' + state.activeCount + ' 个在用');
    }

    function statusTag(c) {
        if (c.status === '停用') return '<span class="cc-status off">' + T('cashier.combo.off', null, '已停用') + '</span>';
        if (c.timeType === '时段') return '<span class="cc-status limited">' + T('cashier.combo.limited', null, '限时') + '</span>';
        return '<span class="cc-status on">' + T('cashier.combo.on', null, '在用') + '</span>';
    }

    function renderCards() {
        var box = $('comboCards');
        if (!state.list.length) {
            box.innerHTML = '<div class="g-empty">' + T('cashier.combo.noCombos', null, '还没有套餐') + '</div>';
            return;
        }
        box.innerHTML = state.list.map(function (c) {
            var save = c.origTotal > c.price
                ? '<span class="cc-save">' + T('cashier.combo.saveAmount', {
                    amount: '¥' + money(c.origTotal - c.price)
                }, '省 ¥' + money(c.origTotal - c.price)) + '</span>' : '';
            var sub = T('cashier.combo.groupOption', {
                groups: c.groupCount,
                items: c.itemCount
            }, c.groupCount + ' 组可选 · 共 ' + c.itemCount + ' 道可选');
            var apply = c.timeType === '时段'
                ? T('cashier.combo.applyTime', { time: esc(c.timeDesc || T('cashier.combo.timeRange', null, '时段')) },
                    '适用：' + esc(c.timeDesc || '时段'))
                : T('cashier.combo.applyAllDay', null, '适用：全天');
            var toggle = c.status === '在用'
                ? '<span class="cc-op warn" onclick="event.stopPropagation();toggleCombo(' + c.id + ',\'停用\')">' +
                    T('cashier.combo.disable', null, '停用') + '</span>'
                : '<span class="cc-op" onclick="event.stopPropagation();toggleCombo(' + c.id + ',\'在用\')">' +
                    T('cashier.combo.enable', null, '启用') + '</span>';
            return '<div class="combo-card' + (c.id === state.curId ? ' active' : '') + '" onclick="selectCombo(' + c.id + ')">' +
                '<div class="cc-head"><div class="cc-icon">🍱</div>' +
                '<div class="cc-name">' + esc(c.name) +
                '<div class="cc-sub">' + sub + '</div></div>' + statusTag(c) + '</div>' +
                '<div class="cc-price-row"><span class="cc-price">¥' + money(c.price) + '</span>' +
                (c.origTotal > 0 ? '<span class="cc-orig">¥' + money(c.origTotal) + '</span>' : '') + save + '</div>' +
                '<div class="cc-meta"><span>' + apply + '</span>' +
                '<span class="cc-ops"><span class="cc-op" onclick="event.stopPropagation();selectCombo(' + c.id + ')">' +
                    T('cashier.combo.edit', null, '编辑') + '</span>' + toggle + '</span></div>' +
                '</div>';
        }).join('');
    }

    function selectCombo(id) {
        if (state.dirty && !App.confirm(T('cashier.combo.switchDirty', null,
            '当前套餐有未保存的修改，切换将丢失，确定继续？'))) return;
        state.dirty = false;
        $('dirtyTag').hidden = true;
        state.curId = id;
        renderCards();
        loadDetail(id);
    }

    function newCombo() {
        if (state.dirty && !App.confirm(T('cashier.combo.abandonDirty', null,
            '当前套餐有未保存的修改，放弃将丢失，确定继续？'))) return;
        state.curId = 0;
        state.combo = { id: 0, name: '', price: '', timeType: '全天', timeDesc: '', status: '在用' };
        state.groups = [{ name: T('cashier.combo.groupDefault', { number: 1 }, '分组 1'), pickCount: 1, required: true, items: [] }];
        state.dirty = false;
        state.expanded = {};
        $('dirtyTag').hidden = true;
        fillEditor();
        renderGroups();
        $('editorWrap').hidden = false;
        $('emptyTip').hidden = true;
        renderCards();
        setTimeout(function () { $('fName').focus(); }, 50);
    }

    // ===================== 分组渲染 =====================
    function groupBadge(g) {
        var n = g.items.length;
        return '<span class="g-badge' + (g.required ? '' : ' opt') + '">' +
            T('cashier.combo.chooseCount', { items: n, count: g.pickCount }, n + ' 选 ' + g.pickCount) +
            '</span>';
    }

    function renderGroups() {
        var box = $('groupsBox');
        if (!state.groups.length) {
            box.innerHTML = '<div class="g-empty">' +
                T('cashier.combo.noGroups', null, '还没有分组，点下方「添加分组」') + '</div>';
            return;
        }
        box.innerHTML = state.groups.map(function (g, gi) {
            var icon = G_ICONS[gi % G_ICONS.length];
            var reqTxt = g.required
                ? (g.pickCount > 0
                    ? T('cashier.combo.requiredCount', { count: g.pickCount }, '必选 ' + g.pickCount + ' 份')
                    : T('cashier.combo.required', null, '必选'))
                : T('cashier.combo.notRequired', null, '可以不选');

            var items = g.items.map(function (it, ii) {
                var dot = DOTS[ii % DOTS.length];
                var extraCls = (Number(it.extraPrice) > 0) ? 'g-extra' : 'g-extra zero';
                return '<div class="g-item' + (g.required && ii < g.pickCount ? ' selected' : '') + '">' +
                    '<span class="g-dot" style="background:' + dot + '"></span>' +
                    '<div class="g-info"><div class="g-dish">' + esc(it.name) + '</div>' +
                    '<div class="g-price">' +
                        T('cashier.combo.soldPrice', { amount: '¥' + money(it.price) }, '单点 ¥' + money(it.price)) +
                    '</div></div>' +
                    '<span class="' + extraCls + '" onclick="openExtra(' + gi + ',' + ii + ')">+' + (Number(it.extraPrice) || 0) + '</span>' +
                    '<span class="g-remove" onclick="removeItem(' + gi + ',' + ii + ')">✕</span></div>';
            });

            // 备选折叠（超过 4 道默认收起）
            var moreHtml = '';
            if (g.items.length > 4 && !state.expanded[gi]) {
                items = items.slice(0, 4).join('');
                moreHtml = '<div class="g-more" onclick="expandGroup(' + gi + ')">' +
                    T('cashier.combo.moreOptions', { count: g.items.length - 4 }, '＋ 备选还有 ' + (g.items.length - 4) + ' 道') +
                    '</div>';
            }
            if (!g.items.length) {
                items = '<div class="g-empty">' +
                    T('cashier.combo.noGroupItems', null, '还没有选菜品，点右上「选择菜品」') + '</div>';
            }

            return '<div class="group-card">' +
                '<div class="group-head"><div class="g-icon">' + icon + '</div>' +
                '<span class="g-name">' + esc(g.name) + '</span>' + groupBadge(g) +
                '<span class="g-req">' + reqTxt + '</span>' +
                '<div class="g-head-right"><span class="g-edit" onclick="editGroup(' + gi + ')">' +
                    T('cashier.combo.editGroup', null, '编辑') + '</span>' +
                '<span class="g-pick" onclick="openPick(' + gi + ')">' +
                    T('cashier.combo.pickDishes', null, '选择菜品') + '</span>' +
                '<span class="g-del" onclick="removeGroup(' + gi + ')">' +
                    T('cashier.combo.deleteGroup', null, '删除组') + '</span></div></div>' +
                '<div class="g-items">' + items + moreHtml + '</div></div>';
        }).join('');
    }

    function expandGroup(gi) { state.expanded[gi] = true; renderGroups(); }

    // ---- 分组编辑（行内切换为编辑态） ----
    function editGroup(gi) {
        var g = state.groups[gi];
        // 用内联小表单替换头部
        var card = $('groupsBox').children[gi];
        if (!card) return;
        var head = card.querySelector('.group-head');
        head.innerHTML =
            '<input id="geName" type="text" value="' + esc(g.name) + '" maxlength="20" style="width:110px;height:30px;border:1px solid #e5e6eb;border-radius:7px;padding:0 8px;font-size:13px;">' +
            '<label style="font-size:12px;color:#555;">' +
                T('cashier.combo.pickCountLabel', null, '选') +
                ' <input id="gePick" type="number" min="0" max="20" value="' + g.pickCount + '" style="width:52px;height:30px;border:1px solid #e5e6eb;border-radius:7px;padding:0 6px;font-size:13px;"> ' +
                T('cashier.combo.unitPortion', null, '份') + '</label>' +
            '<label style="font-size:12px;color:#555;"><input id="geReq" type="checkbox" ' +
                (g.required ? 'checked' : '') + ' style="vertical-align:-2px;"> ' +
                T('cashier.combo.requiredLabel', null, '必选') + '</label>' +
            '<div class="g-head-right"><span class="g-pick" onclick="confirmGroupEdit(' + gi + ')">' +
                T('cashier.combo.confirm', null, '确定') + '</span>' +
            '<span class="g-del" onclick="renderGroups()">' +
                T('cashier.combo.cancel', null, '取消') + '</span></div>';
    }

    function confirmGroupEdit(gi) {
        var g = state.groups[gi];
        var name = ($('geName') || {}).value || '';
        var pick = parseInt(($('gePick') || {}).value, 10);
        var req = !!($('geReq') || {}).checked;
        name = name.trim();
        if (!name) { App.toast(T('cashier.combo.groupNameRequired', null, '请填写分组名称'), 'warn'); return; }
        if (isNaN(pick) || pick < 0) { App.toast(T('cashier.combo.pickInvalid', null, '请填写正确的份数'), 'warn'); return; }
        if (req && pick > g.items.length) {
            App.toast(T('cashier.combo.requiredTooMany', {
                pick: pick,
                items: g.items.length
            }, '必选 ' + pick + ' 份，但组内只有 ' + g.items.length + ' 道菜品'), 'warn');
            return;
        }
        g.name = name; g.pickCount = pick; g.required = req;
        markDirty();
        renderGroups();
    }

    function addGroup() {
        var number = state.groups.length + 1;
        state.groups.push({
            name: T('cashier.combo.groupDefault', { number: number }, '分组 ' + number),
            pickCount: 1,
            required: true,
            items: []
        });
        markDirty();
        renderGroups();
    }

    function removeGroup(gi) {
        if (!App.confirm(T('cashier.combo.deleteGroupConfirm', { name: state.groups[gi].name },
            '删除分组「' + state.groups[gi].name + '」？'))) return;
        state.groups.splice(gi, 1);
        markDirty();
        renderGroups();
    }

    function removeItem(gi, ii) {
        state.groups[gi].items.splice(ii, 1);
        markDirty();
        renderGroups();
    }

    // ===================== 加价 =====================
    function openExtra(gi, ii) {
        state.extraCtx = { gi: gi, ii: ii };
        var it = state.groups[gi].items[ii];
        $('extraTitle').textContent = T('cashier.combo.extraNamed', { name: it.name }, '设置加价 · ' + it.name);
        $('extraDishName').textContent = T('cashier.combo.extraDishInfo', {
            price: '¥' + money(it.price)
        }, '单点价 ¥' + money(it.price) + '，套餐内加价');
        $('extraInput').value = it.extraPrice ? money(it.extraPrice) : '';
        $('extraOverlay').hidden = false;
        setTimeout(function () { $('extraInput').focus(); }, 50);
    }
    function closeExtra() { $('extraOverlay').hidden = true; state.extraCtx = null; }
    function confirmExtra() {
        if (!state.extraCtx) return;
        var v = parseFloat($('extraInput').value);
        if (isNaN(v) || v < 0) {
            App.toast(T('cashier.combo.extraInvalid', null, '请填写正确的加价金额'), 'warn');
            return;
        }
        state.groups[state.extraCtx.gi].items[state.extraCtx.ii].extraPrice = Math.round(v * 100) / 100;
        closeExtra();
        markDirty();
        renderGroups();
    }

    // ===================== 选菜弹窗 =====================
    function openPick(gi) {
        var g = state.groups[gi];
        var picked = {};
        g.items.forEach(function (i) { picked[i.productId] = true; });
        state.pickCtx = { gi: gi, picked: picked, tab: '全部', kw: '' };
        var rule = g.required
            ? T('cashier.combo.requiredCount', { count: g.pickCount }, '必选 ' + g.pickCount + ' 份')
            : T('cashier.combo.optional', null, '选做');
        $('pickTitle').textContent = T('cashier.combo.pickNamed', {
            name: g.name,
            rule: rule
        }, '选择菜品 · ' + g.name + '（' + rule + '）');
        $('pickSearch').value = '';
        renderPickTabs();
        renderPickList();
        $('pickOverlay').hidden = false;
    }
    function closePick() { $('pickOverlay').hidden = true; state.pickCtx = null; }

    function pickCategories() {
        var set = [];
        state.products.forEach(function (p) {
            if (set.indexOf(p.category) === -1) set.push(p.category);
        });
        return ['全部'].concat(set);
    }

    function renderPickTabs() {
        $('pickTabs').innerHTML = pickCategories().map(function (c) {
            return '<button class="pick-tab' + (state.pickCtx.tab === c ? ' on' : '') +
                '" data-c="' + esc(c) + '">' +
                esc(c === '全部' ? T('cashier.combo.all', null, '全部') : c) + '</button>';
        }).join('');
        Array.prototype.forEach.call($('pickTabs').querySelectorAll('.pick-tab'), function (b) {
            b.onclick = function () {
                state.pickCtx.tab = b.dataset.c;
                renderPickTabs();
                renderPickList();
            };
        });
    }

    function renderPickList() {
        var kw = state.pickCtx.kw.toLowerCase();
        var rows = state.products.filter(function (p) {
            if (state.pickCtx.tab !== '全部' && p.category !== state.pickCtx.tab) return false;
            if (kw && p.name.toLowerCase().indexOf(kw) === -1) return false;
            return true;
        });
        $('pickList').innerHTML = rows.length ? rows.map(function (p) {
            var on = !!state.pickCtx.picked[p.id];
            return '<div class="pick-row' + (on ? ' on' : '') + '" data-pid="' + p.id + '">' +
                '<input class="pick-check" type="checkbox" ' + (on ? 'checked' : '') + '>' +
                '<span class="pick-name">' + esc(p.name) + '</span>' +
                '<span class="pick-price">¥' + money(p.price) + '</span></div>';
        }).join('') : '<div class="g-empty">' + T('cashier.combo.noMatch', null, '没有匹配的菜品') + '</div>';

        Array.prototype.forEach.call($('pickList').querySelectorAll('.pick-row'), function (r) {
            r.onclick = function () {
                var pid = parseInt(r.dataset.pid, 10);
                if (state.pickCtx.picked[pid]) delete state.pickCtx.picked[pid];
                else state.pickCtx.picked[pid] = true;
                r.classList.toggle('on');
                var cb = r.querySelector('.pick-check');
                if (cb) cb.checked = !!state.pickCtx.picked[pid];
            };
        });
    }

    function confirmPick() {
        if (!state.pickCtx) return;
        var g = state.groups[state.pickCtx.gi];
        Object.keys(state.pickCtx.picked).forEach(function (k) {
            var pid = parseInt(k, 10);
            var dup = g.items.some(function (i) { return i.productId === pid; });
            if (dup) return;
            var p = null;
            state.products.forEach(function (x) { if (x.id === pid) p = x; });
            if (p) g.items.push({ productId: p.id, name: p.name, price: p.price, extraPrice: 0 });
        });
        closePick();
        markDirty();
        renderGroups();
    }

    // ===================== 保存 / 删除 / 启停 =====================
    function saveCombo() {
        if (state.saving) return;
        var name = $('fName').value.trim();
        var price = parseFloat($('fPrice').value);
        var timeType = $('fTimeType').value;
        var timeDesc = $('fTimeDesc').value.trim();
        if (!name) { App.toast(T('cashier.combo.nameRequired', null, '请填写套餐名称'), 'warn'); return; }
        if (isNaN(price) || price <= 0) { App.toast(T('cashier.combo.priceInvalid', null, '请填写正确的套餐价'), 'warn'); return; }
        if (timeType === '时段' && !timeDesc) { App.toast(T('cashier.combo.timeDescRequired', null, '选择时段时请填写时段描述'), 'warn'); return; }
        if (!state.groups.length) { App.toast(T('cashier.combo.groupRequired', null, '请至少添加一个分组'), 'warn'); return; }
        for (var i = 0; i < state.groups.length; i++) {
            var g = state.groups[i];
            if (!g.name.trim()) { App.toast(T('cashier.combo.emptyGroupName', null, '分组名称不能为空'), 'warn'); return; }
            if (!g.items.length) {
                App.toast(T('cashier.combo.groupDishRequired', { name: g.name },
                    '分组「' + g.name + '」请至少选择一道菜品'), 'warn');
                return;
            }
            if (g.required && g.pickCount > g.items.length) {
                App.toast(T('cashier.combo.groupTooFew', {
                    name: g.name,
                    pick: g.pickCount,
                    items: g.items.length
                }, '分组「' + g.name + '」必选 ' + g.pickCount + ' 份，但只选了 ' + g.items.length + ' 道菜品'), 'warn');
                return;
            }
        }

        state.saving = true;
        $('saveBtn').disabled = true;
        App.post({
            action: 'comboSave',
            data: {
                id: state.curId,
                name: name,
                price: Math.round(price * 100) / 100,
                timeType: timeType,
                timeDesc: timeType === '时段' ? timeDesc : '',
                status: (state.combo && state.combo.id) ? state.combo.status : '在用',
                groups: state.groups.map(function (g) {
                    return {
                        name: g.name.trim(), pickCount: g.pickCount, required: g.required,
                        items: g.items.map(function (it) {
                            return { productId: it.productId, extraPrice: it.extraPrice || 0 };
                        })
                    };
                }),
                operatorNo: opNo()
            }
        });
    }

    function onComboSaveResult(d) {
        state.saving = false;
        $('saveBtn').disabled = false;
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.combo.saveFailed', null, '保存失败'), 'error');
            return;
        }
        App.toast(d.message || T('cashier.combo.saved', null, '已保存'), 'success');
        state.dirty = false;
        $('dirtyTag').hidden = true;
        state.curId = (d.data && d.data.id) || state.curId;
        loadList();
        loadDetail(state.curId);
    }

    function toggleCombo(id, status) {
        var row = findRow(id);
        if (!row) return;
        if (!App.confirm(T('cashier.combo.toggleConfirm', {
            name: row.name,
            status: statusLabel(status)
        }, '确定将「' + row.name + '」设为「' + status + '」？'))) return;
        App.post({ action: 'comboToggle', data: { id: id, status: status, operatorNo: opNo() } });
    }

    function onComboToggleResult(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.combo.operationFailed', null, '操作失败'), 'error'); return; }
        App.toast(d.message || T('cashier.combo.updated', null, '已更新'), 'success');
        loadList();
    }

    function deleteCombo() {
        if (!state.curId) { App.toast(T('cashier.combo.unsavedDelete', null, '新套餐还未保存，无需删除'), 'warn'); return; }
        var row = findRow(state.curId);
        if (!App.confirm(T('cashier.combo.deleteConfirm', { name: row ? row.name : '' },
            '确定删除套餐「' + (row ? row.name : '') + '」？删除后不可恢复。'))) return;
        App.post({ action: 'comboDelete', data: { id: state.curId, operatorNo: opNo() } });
    }

    function onComboDeleteResult(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.combo.deleteFailed', null, '删除失败'), 'error'); return; }
        App.toast(d.message || T('cashier.combo.deleted', null, '已删除'), 'success');
        state.curId = 0; state.combo = null; state.groups = []; state.dirty = false;
        $('editorWrap').hidden = true;
        $('emptyTip').hidden = false;
        loadList();
    }

    // ===================== 预览 =====================
    function previewCombo() {
        var name = $('fName').value.trim() || T('cashier.combo.unnamed', null, '未命名套餐');
        var price = parseFloat($('fPrice').value) || 0;
        var html = '<div class="pv-line"><span>' + T('cashier.combo.price', null, '套餐价') + '</span><b>¥' + money(price) + '</b></div>' +
            '<div class="pv-line"><span>' + T('cashier.combo.originalTotal', null, '原价合计') + '</span><span>¥' +
            money(calcOrigTotal()) + '（' + T('cashier.combo.auto', null, '自动算') + '）</span></div>' +
            '<div class="pv-line"><span>' + T('cashier.combo.timeType', null, '可用时段') + '</span><span>' +
            ($('fTimeType').value === '时段'
                ? esc($('fTimeDesc').value.trim() || T('cashier.combo.timeRange', null, '时段'))
                : T('cashier.combo.allDay', null, '全天')) + '</span></div>';
        state.groups.forEach(function (g) {
            var rule = g.required
                ? T('cashier.combo.requiredCount', { count: g.pickCount }, '必选 ' + g.pickCount + ' 份')
                : T('cashier.combo.optional', null, '选做');
            html += '<div class="pv-group"><div class="pv-group-head">' +
                esc(T('cashier.combo.groupMeta', {
                    name: g.name,
                    rule: rule + '，',
                    count: g.items.length
                }, g.name + '（' + rule + '，组内 ' + g.items.length + ' 道）')) + '</div>';
            g.items.forEach(function (it) {
                html += '<div class="pv-dish">' + esc(it.name) + ' · ' +
                    T('cashier.combo.soldPrice', { amount: '¥' + money(it.price) }, '单点 ¥' + money(it.price)) +
                    (it.extraPrice > 0 ? ' <em>+' + money(it.extraPrice) + '</em>' : '') + '</div>';
            });
            html += '</div>';
        });
        html += '<div class="pv-total"><span>' + T('cashier.combo.price', null, '套餐价') + '</span><b>¥' + money(price) + '</b></div>';
        $('previewTitle').textContent = T('cashier.combo.previewNamed', { name: name }, '预览效果 · ' + name);
        $('previewBody').innerHTML = html;
        $('previewOverlay').hidden = false;
    }

    function showQrTip() {
        App.toast(T('cashier.combo.qrUnsupported', null,
            '套餐二维码需对接点餐小程序后生成，当前版本暂不支持'), 'warn');
    }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event.data || {};
        if (!msg.action) return;
        if (msg.action === 'comboListResult') onComboListResult(msg.data || {});
        else if (msg.action === 'comboDetailResult') onComboDetailResult(msg.data || {});
        else if (msg.action === 'comboSaveResult') onComboSaveResult(msg.data || {});
        else if (msg.action === 'comboToggleResult') onComboToggleResult(msg.data || {});
        else if (msg.action === 'comboDeleteResult') onComboDeleteResult(msg.data || {});
    });

    // ===================== 事件绑定 & 启动 =====================
    $('fName').addEventListener('input', markDirty);
    $('fPrice').addEventListener('input', markDirty);
    $('fTimeDesc').addEventListener('input', markDirty);
    $('fTimeType').addEventListener('change', markDirty);
    $('pickSearch').addEventListener('input', function () {
        state.pickCtx && (state.pickCtx.kw = $('pickSearch').value.trim());
        state.pickCtx && renderPickList();
    });
    document.querySelectorAll('.modal-overlay').forEach(function (ov) {
        ov.addEventListener('click', function (e) { if (e.target === ov) ov.hidden = true; });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal-overlay').forEach(function (ov) { ov.hidden = true; });
        }
    });

    window.selectCombo = selectCombo;
    window.newCombo = newCombo;
    window.saveCombo = saveCombo;
    window.deleteCombo = deleteCombo;
    window.toggleCombo = toggleCombo;
    window.previewCombo = previewCombo;
    window.showQrTip = showQrTip;
    window.addGroup = addGroup;
    window.removeGroup = removeGroup;
    window.editGroup = editGroup;
    window.confirmGroupEdit = confirmGroupEdit;
    window.removeItem = removeItem;
    window.openExtra = openExtra;
    window.closeExtra = closeExtra;
    window.confirmExtra = confirmExtra;
    window.openPick = openPick;
    window.closePick = closePick;
    window.confirmPick = confirmPick;
    window.expandGroup = expandGroup;
    window.closeModal = function (id) { $(id).hidden = true; };
    window.goBack = function () { App.post({ action: 'goBack' }); };

    // 启动
    loadList();
})();
