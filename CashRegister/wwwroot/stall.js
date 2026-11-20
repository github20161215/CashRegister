/**
 * stall.js — 收银端「档口管理」（设计稿 12 / 33）
 *
 * 数据通道（C# RelayPosApi 透传 stall-*，回执 data = {success,message,data}）：
 *   列表   App.post({action:'loadStalls'}) → renderStalls
 *          data:{list:[{id,name,code,status,autoPrint,printerId,printerName,printerConnection,
 *                printerAddress,printerStatus,printerLocalName,todayRevenue,todayOrders,todayTickets,
 *                productCount}],summary:{total,open,closed,bound,unmapped},printers:[...]}
 *   保存   stallSave → stallSaveResult（回执同列表载荷）
 *   开关   stallAuto / 营业停业 stallStatus（回执同列表载荷）
 *   矩阵   loadStallMap / stallRecommend → renderStallMap
 *          data:{categories:[{id,name,productCount,stallIds:[]}],stalls:[{id,name,status}],unmapped}
 *   保存矩阵 stallMapSave → stallMapSaveResult
 *   重连   stallReconnect → renderStalls（网口机逐台探测）
 *   打印测试 复用打印机管理 printTest（回执 renderPrinters，本页监听做 toast）
 */
(function () {
    'use strict';

    var state = {
        list: [],
        summary: {},
        printers: [],
        areas: [],          // 本店桌台区域（打印规则「生效区域」多选源）
        map: null,          // 矩阵当前（可编辑）状态
        mapDirty: false,
        item: null,         // 单品例外矩阵
        itemDirty: false,
        itemFilter: '',
        editId: 0,
        busy: false
    };

    function $(id) { return document.getElementById(id); }
    function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    var RULE_TYPES = ['make', 'refund_cancel', 'transfer_merge', 'rush'];
    function ruleLabel(type) {
        var keys = {
            make: 'ticketMake',
            refund_cancel: 'ticketRefundCancel',
            transfer_merge: 'ticketTransferMerge',
            rush: 'ticketRush'
        };
        var fallbacks = {
            make: '制作单',
            refund_cancel: '退菜/撤台',
            transfer_merge: '转台/并台',
            rush: '催菜单'
        };
        return keys[type] ? T('cashier.stall.' + keys[type], null, fallbacks[type]) : type;
    }
    function ruleSummary(rules) {
        if (!rules) return '';
        var out = [];
        RULE_TYPES.forEach(function (k) {
            var r = rules[k];
            if (r && r.enabled) out.push(ruleLabel(k) + '×' + (Number(r.copies) || 1));
        });
        return out.join('、');
    }
    function legacyRules(s) {
        var types = String((s && s.ticketTypes) || '').split(',');
        var make = !s || !s.ticketTypes || types.indexOf('制作单') >= 0;
        var c = Number(s && s.copies) || 1;
        if (c < 1) c = 1;
        if (c > 5) c = 5;
        return {
            make: { enabled: make, copies: c },
            refund_cancel: { enabled: true, copies: c },
            transfer_merge: { enabled: false, copies: 1 },
            rush: { enabled: true, copies: c }
        };
    }
    function allRulesDisabled() {
        var out = {};
        RULE_TYPES.forEach(function (k) { out[k] = { enabled: false, copies: 1 }; });
        return out;
    }
    function opData(extra) {
        var d = extra || {};
        d.operatorNo = App.operatorNo ? App.operatorNo() : '';
        d.operatorName = App.operatorName ? App.operatorName() : '';
        d.device = App.deviceName ? App.deviceName() : '';
        return d;
    }
    function find(id) {
        for (var i = 0; i < state.list.length; i++) if (state.list[i].id === id) return state.list[i];
        return null;
    }

    // ===================== 列表 =====================
    function load() { App.post({ action: 'loadStalls' }); }

    function onList(d) {
        if (!d || !d.success) {
            $('stallGrid').innerHTML = '<div class="empty-tip">' +
                esc(T('cashier.stall.loadFailed', { message: (d && d.message) || '' },
                    '加载失败：' + ((d && d.message) || ''))) + '</div>';
            return;
        }
        var r = d.data || {};
        state.list = r.list || [];
        state.summary = r.summary || {};
        state.printers = r.printers || [];
        state.areas = r.areas || state.areas;
        renderSummary();
        renderCards();
    }

    function renderSummary() {
        var s = state.summary;
        $('subInfo').innerHTML = T('cashier.stall.summary', {
            total: '<b>' + (s.total || 0) + '</b>',
            bound: (s.bound || 0) > 0
                ? T('cashier.stall.boundSummary', { count: '<b>' + s.bound + '</b>' }, ' · 已绑定厨打机 ' + s.bound + ' 台')
                : '',
            unmapped: (s.unmapped || 0) > 0
                ? ' · <span class="warn-text">' +
                    T('cashier.stall.unmappedSummary', { count: s.unmapped }, '未分配的分类 ' + s.unmapped + ' 个') + '</span>'
                : ''
        }, '档口 ' + (s.total || 0) + ' 个');
    }

    function renderCards() {
        var grid = $('stallGrid');
        if (!state.list.length) {
            grid.innerHTML = '<div class="empty-tip" style="grid-column:1/-1;padding:60px 0;">' +
                T('cashier.stall.noStalls', null, '还没有档口，点右上角「新增档口」') + '</div>';
            return;
        }
        grid.innerHTML = state.list.map(function (s) {
            var open = s.status === '营业中';
            var cardCls = !open ? ' offline' : (s.printerStatus === '离线' ? ' warning' : '');
            var tag = open
                ? '<span class="status-tag open">' + T('cashier.stall.open', null, '营业中') + '</span>'
                : '<span class="status-tag closed">' + T('cashier.stall.closed', null, '已停业') + '</span>';

            // 多对多：printerIds 为权威关系，printerId 仅主打印机兼容列
            var pids = (s.printerIds && s.printerIds.length)
                ? s.printerIds : (s.printerId ? [s.printerId] : []);
            var hasPrinter = pids.length > 0;
            var printerText = (s.printers && s.printers.length)
                ? s.printers.map(function (p) { return p.name; }).join(' / ')
                : (s.printerName || '');

            // 厨打机状态列
            var printerHtml;
            if (!hasPrinter) printerHtml = '<span class="stat-value gray">—</span>';
            else if (s.printerStatus === '在线') printerHtml = '<span class="stat-value green">' + T('cashier.stall.online', null, '在线') + '</span>';
            else if (s.printerStatus === '离线') printerHtml = '<span class="stat-value red">' +
                T('cashier.stall.offlineMinutes', { count: s.offlineMinutes || 0 },
                    '离线 ' + (s.offlineMinutes || 0) + ' 分钟') + '</span>';
            else printerHtml = '<span class="stat-value gray">' + esc(s.printerStatus) + '</span>';

            // 出单打印开关行
            var ruleBits = [];
            var summary = s.ticketRules ? ruleSummary(s.ticketRules) : (s.rulesSummary || '');
            ruleBits.push(summary || T('cashier.stall.noTicketRules', null, '未配置后厨单据'));
            ruleBits.push((s.areas && s.areas.length) ? s.areas.join('/') : T('cashier.stall.allAreas', null, '全区域'));
            if (s.tplHeader) ruleBits.push(T('cashier.stall.customHeader', null, '票头自定义'));
            if (s.tplFooter) ruleBits.push(T('cashier.stall.customFooter', null, '票尾自定义'));
            var autoText = s.autoPrint
                ? T('cashier.stall.autoOn', { rules: ruleBits.join(' · ') }, '已开启 · ' + ruleBits.join(' · '))
                : T('cashier.stall.autoOff', null, '已关闭 · 该档口不打印厨房单');
            var autoRight = s.autoPrint
                ? '<span class="auto-on">' + T('cashier.stall.printOn', null, '打印') + '</span>'
                : '<span class="auto-off">' + T('cashier.stall.printOff', null, '不打印') + '</span>';

            // 操作按钮
            var actions;
            if (open) {
                actions =
                    '<button class="btn-action" onclick="printTest(' + s.id + ')">' + T('cashier.stall.printTest', null, '打印测试') + '</button>' +
                    '<button class="btn-action" onclick="openEdit(' + s.id + ')">' + T('cashier.stall.settings', null, '设置') + '</button>' +
                    '<button class="btn-action danger" onclick="setStatus(' + s.id + ',\'已停业\')">' + T('cashier.stall.disable', null, '停业') + '</button>';
            } else {
                actions =
                    '<button class="btn-action" onclick="openEdit(' + s.id + ')">' +
                        (hasPrinter ? T('cashier.stall.settings', null, '设置') : T('cashier.stall.bindDevice', null, '绑定设备')) + '</button>' +
                    '<button class="btn-action primary" onclick="setStatus(' + s.id + ',\'营业中\')">' + T('cashier.stall.restoreBusiness', null, '恢复营业') + '</button>';
            }

            var sub = T('cashier.stall.stallCode', { code: esc(s.code || '-') }, '档口 ' + esc(s.code || '-')) + ' · ' +
                (hasPrinter ? esc(printerText) : T('cashier.stall.unbound', null, '未绑定设备'));

            return '' +
                '<div class="stall-card' + cardCls + '">' +
                    '<div class="card-header">' +
                        '<div class="stall-icon">🍳</div>' +
                        '<div class="stall-info">' +
                            '<div class="stall-name">' + esc(s.name) + '</div>' +
                            '<div class="stall-code">' + sub + '</div>' +
                        '</div>' + tag +
                    '</div>' +
                    '<div class="stall-stats">' +
                        '<div class="stat-item"><div class="stat-label">' + T('cashier.stall.todayRevenue', null, '今日营业额') + '</div><div class="stat-value">' + money(s.todayRevenue) + '</div></div>' +
                        '<div class="stat-item"><div class="stat-label">' + T('cashier.stall.orders', null, '订单数') + '</div><div class="stat-value">' + (s.todayOrders || 0) + '</div></div>' +
                        '<div class="stat-item"><div class="stat-label">' + T('cashier.stall.kitchenPrinter', null, '厨打机') + '</div>' + printerHtml + '</div>' +
                    '</div>' +
                    '<div class="auto-row">' +
                        '<label class="switch"><input type="checkbox"' + (s.autoPrint ? ' checked' : '') +
                            ' onchange="toggleAuto(' + s.id + ', this.checked)"><span class="slider"></span></label>' +
                        '<span class="auto-text"><b>' + T('cashier.stall.autoPrint', null, '档口出单打印') + '</b> ' + autoText + '</span>' +
                        '<span class="auto-right">' + autoRight + '</span>' +
                    '</div>' +
                    '<div class="card-actions">' + actions + '</div>' +
                '</div>';
        }).join('');
    }

    // ===================== 出单打印开关 / 营业状态 =====================
    window.toggleAuto = function (id, on) {
        App.post({ action: 'stallAuto', data: opData({ id: id, autoPrint: on ? 1 : 0 }) });
    };
    function onAuto(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.stall.operationFailed', null, '操作失败'), 'error'); load(); return; }
        App.toast(d.message || T('cashier.stall.updated', null, '已更新'), 'success');
        applyList(d);
    }

    window.setStatus = function (id, status) {
        if (status === '已停业' && !App.confirm(T('cashier.stall.disableConfirm', {
            name: (find(id) || {}).name || ''
        }, '确定停业「' + (find(id) || {}).name + '」吗？停业后该档口不再出单。'))) return;
        App.post({ action: 'stallStatus', data: opData({ id: id, status: status }) });
    };
    function onStatus(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.stall.operationFailed', null, '操作失败'), 'error'); load(); return; }
        App.toast(d.message || T('cashier.stall.updated', null, '已更新'), 'success');
        applyList(d);
    }

    function applyList(d) {
        var r = d.data || {};
        state.list = r.list || state.list;
        state.summary = r.summary || state.summary;
        state.printers = r.printers || state.printers;
        state.areas = r.areas || state.areas;
        renderSummary();
        renderCards();
    }

    window.reconnectAll = function () {
        if (state.busy) return;
        state.busy = true;
        App.toast(T('cashier.stall.probing', null, '正在探测厨打机…'));
        App.post({ action: 'stallReconnect' });
    };
    function onReconnect(d) {
        state.busy = false;
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.stall.reconnectFailed', null, '重连失败'), 'error'); return; }
        var s = d.data && d.data.summary || {};
        App.toast(T('cashier.stall.reconnected', { count: s.bound || 0 }, '重连完成：已绑定 ' + (s.bound || 0) + ' 台'), 'success');
        applyList(d);
    }

    // ===================== 打印测试（复用打印机管理 printTest） =====================
    window.printTest = function (id) {
        var s = find(id);
        if (!s) return;
        if (!s.printerId) { App.toast(T('cashier.stall.printerRequired', null, '该档口未绑定厨打机，请先在「设置」里绑定'), 'warn'); return; }
        var shop = App.getUser ? (App.getUser() || {}) : {};
        App.post({
            action: 'printTest',
            data: {
                dbId: s.printerId,
                pcName: s.printerLocalName || '',
                connection: s.printerConnection || '',
                address: s.printerAddress || '',
                name: s.printerName || '',
                paperSpec: '',
                shopName: shop.shopName || '',
                operatorName: App.operatorName ? App.operatorName() : ''
            }
        });
        App.toast(T('cashier.stall.testSent', null, '测试页已发送…'));
    };

    /** 打印规则：生效区域多选（全部不勾 = 不限区域） */
    function renderAreaPick(checked) {
        var box = $('fAreas');
        if (!box) return;
        var on = checked || [];
        if (!state.areas.length) {
            box.innerHTML = '<span class="rule-none">' +
                T('cashier.stall.noAreas', null, '本店还没有桌台区域') + '</span>';
            return;
        }
        box.innerHTML = state.areas.map(function (a) {
            var c = on.indexOf(a.name) >= 0 ? ' checked' : '';
            return '<label class="chk"><input type="checkbox" value="' + esc(a.name) + '"' + c + '>'
                + esc(T('cashier.stall.areaTables', { name: a.name, count: a.tableCount },
                    a.name + '（' + a.tableCount + ' 桌）')) + '</label>';
        }).join('');
    }

    function pickAreas() {
        var box = $('fAreas');
        if (!box) return [];
        var out = [];
        Array.prototype.forEach.call(box.querySelectorAll('input[type="checkbox"]'), function (c) {
            if (c.checked) out.push(c.value);
        });
        return out;
    }

    /** 四类单据独立开关/份数 */
    function renderTicketRules(rules) {
        RULE_TYPES.forEach(function (k) {
            var row = document.querySelector('#fTicketRules .ticket-rule-row[data-doc="' + k + '"]');
            if (!row) return;
            var cb = row.querySelector('input[type="checkbox"]');
            var sel = row.querySelector('select');
            var r = (rules && rules[k]) || { enabled: false, copies: 1 };
            cb.checked = !!r.enabled;
            var copies = Number(r.copies) || 1;
            if (copies < 1) copies = 1;
            if (copies > 5) copies = 5;
            sel.innerHTML = [1, 2, 3, 4, 5].map(function (n) {
                return '<option value="' + n + '"' + (n === copies ? ' selected' : '') + '>' +
                    T('cashier.stall.copyCount', { count: n }, n + ' 份') + '</option>';
            }).join('');
            sel.disabled = !cb.checked;
        });
    }
    window.onTicketToggle = function (cb) {
        var row = cb.closest ? cb.closest('.ticket-rule-row') : null;
        if (!row) return;
        var sel = row.querySelector('select');
        if (sel) sel.disabled = !cb.checked;
    };
    function pickTicketRules() {
        var out = {};
        RULE_TYPES.forEach(function (k) {
            var row = document.querySelector('#fTicketRules .ticket-rule-row[data-doc="' + k + '"]');
            var cb = row ? row.querySelector('input[type="checkbox"]') : null;
            var sel = row ? row.querySelector('select') : null;
            out[k] = {
                enabled: !!(cb && cb.checked),
                copies: Math.max(1, Math.min(5, parseInt(sel && sel.value, 10) || 1))
            };
        });
        return out;
    }

    // ===================== 新增 / 设置弹窗 =====================
    window.openEdit = function (id) {
        state.editId = id;
        var s = id > 0 ? find(id) : null;
        $('editTitle').textContent = s
            ? T('cashier.stall.editNamed', { name: s.name }, '设置档口 · ' + s.name)
            : T('cashier.stall.editTitle', null, '新增档口');
        $('fName').value = s ? s.name : '';
        $('fCode').value = s ? s.code : '';
        $('fAuto').checked = s ? !!s.autoPrint : true;
        var sel = $('fPrinter');
        sel.innerHTML = '<option value="0">' +
            T('cashier.stall.noBinding', null, '不绑定（仅登记档口）') + '</option>' + state.printers.map(function (p) {
            return '<option value="' + p.id + '">' + esc(p.name) + '（' + esc(p.connection) +
                (p.address ? ' ' + esc(p.address) : '') + ' · ' + esc(p.status) + '）</option>';
        }).join('');
        var chosen = s
            ? ((s.printerIds && s.printerIds.length) ? s.printerIds : (s.printerId ? [s.printerId] : []))
            : [];
        Array.prototype.forEach.call(sel.options, function (o) {
            o.selected = o.value !== '0' && chosen.map(Number).indexOf(Number(o.value)) >= 0;
        });
        // 打印规则：四类独立开关/份数；新档口默认全不勾选。
        var rules = s ? (s.ticketRules || legacyRules(s)) : allRulesDisabled();
        renderTicketRules(rules);
        renderAreaPick(s ? (s.areas || []) : []);
        $('fTplHeader').value = s ? (s.tplHeader || '') : '';
        $('fTplFooter').value = s ? (s.tplFooter || '') : '';
        $('editMask').hidden = false;
        setTimeout(function () { $('fName').focus(); }, 50);
    };
    window.closeEdit = function () { $('editMask').hidden = true; };
    window.saveStall = function () {
        var name = $('fName').value.trim();
        if (!name) { App.toast(T('cashier.stall.nameRequired', null, '请填写档口名称'), 'warn'); return; }
        var printerIds = [];
        Array.prototype.forEach.call($('fPrinter').options, function (o) {
            if (o.selected && Number(o.value) > 0) printerIds.push(Number(o.value));
        });
        App.post({
            action: 'stallSave',
            data: opData({
                id: state.editId,
                name: name,
                code: $('fCode').value.trim(),
                printerIds: printerIds,
                autoPrint: $('fAuto').checked ? 1 : 0,
                ticketRules: pickTicketRules(),
                areas: pickAreas().join(','),
                tplHeader: $('fTplHeader').value.trim(),
                tplFooter: $('fTplFooter').value.trim()
            })
        });
    };
    function onSave(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.stall.saveFailed', null, '保存失败'), 'error'); return; }
        App.toast(d.message || T('cashier.stall.saved', null, '已保存'), 'success');
        $('editMask').hidden = true;
        applyList(d);
        refreshMapKeep();
    }

    // ===================== 分类 → 档口 分配矩阵 =====================
    function loadMap() { App.post({ action: 'loadStallMap' }); }
    function refreshMapKeep() { loadMap(); }   // 保存档口后刷新矩阵（列可能增减）

    function onMap(d, fromSave) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.stall.loadFailed', null, '加载失败'), 'error'); return; }
        if (!fromSave) state.map = d.data || {};
        state.mapDirty = false;
        renderMap();
    }

    function renderMap() {
        var m = state.map;
        if (!m) return;
        var stalls = m.stalls || [];
        var cats = m.categories || [];
        var thead = '<thead><tr><th class="cat-col">' + T('cashier.stall.categoryHeader', null, '菜品分类') +
            '</th><th>' + T('cashier.stall.productCount', null, '菜品数') + '</th>' +
            stalls.map(function (s) { return '<th>' + esc(s.name) + '</th>'; }).join('') + '</tr></thead>';
        var tbody = '<tbody>' + cats.map(function (c) {
            var set = {};
            (c.stallIds || []).forEach(function (x) { set[x] = true; });
            return '<tr>' +
                '<td class="cat-name">' + esc(c.name) + '</td>' +
                '<td class="cat-count">' + c.productCount + '</td>' +
                stalls.map(function (s) {
                    return '<td><input type="checkbox" class="map-check" data-cat="' + c.id + '" data-stall="' + s.id + '"' +
                        (set[s.id] ? ' checked' : '') + ' onchange="markDirty()"></td>';
                }).join('') +
                '</tr>';
        }).join('') + '</tbody>';
        $('mapTable').innerHTML = thead + tbody;
        var tip = $('mapTip');
        if (m.unmapped > 0) {
            var names = cats.filter(function (c) { return !(c.stallIds || []).length; }).map(function (c) { return esc(c.name); });
            tip.innerHTML = '<span class="warn-text">' +
                T('cashier.stall.unassigned', { names: names.join('、') }, names.join('、') + ' 未分配到任何档口') +
                '</span>　' + T('cashier.stall.unassignedHint', null,
                    '未分配 = 下单后不会打印到厨房，需要人工传菜；调料碟、餐具包等通常刻意保持未分配。');
        } else {
            tip.innerHTML = '<span class="ok-text">' + T('cashier.stall.allAssigned', null, '全部分类已分配 ✓') + '</span>';
        }
    }

    window.markDirty = function () { state.mapDirty = true; };

    window.recommend = function () {
        App.post({ action: 'stallRecommend' });
    };

    window.saveMap = function () {
        var m = state.map;
        if (!m) return;
        var map = {};
        document.querySelectorAll('.map-check:checked').forEach(function (cb) {
            var cat = cb.getAttribute('data-cat');
            (map[cat] = map[cat] || []).push(parseInt(cb.getAttribute('data-stall'), 10));
        });
        App.post({ action: 'stallMapSave', data: opData({ map: map }) });
    };
    function onMapSave(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.stall.saveFailed', null, '保存失败'), 'error'); return; }
        App.toast(d.message || T('cashier.stall.mapSaved', null, '分配已保存，下单即生效'), 'success');
        state.map = d.data || state.map;
        state.mapDirty = false;
        renderMap();
        renderSummary();
        load();  // 卡片上的菜品数随映射变化
        loadItemMap();  // 分类默认变了 → 单品例外的对比基准跟着变
    }

    // ===================== 菜品单品 → 档口（单品例外） =====================
    function loadItemMap() { App.post({ action: 'loadItemMap' }); }

    function onItemMap(d, fromSave) {
        if (!d || !d.success) {
            $('itemTip').textContent = T('cashier.stall.loadFailed', { message: (d && d.message) || '' },
                '加载失败：' + ((d && d.message) || ''));
            return;
        }
        state.item = d.data || {};
        state.itemDirty = false;
        renderItemMap();
    }

    function renderItemMap() {
        var m = state.item;
        if (!m) return;
        var stalls = m.stalls || [];
        var prods = m.products || [];
        var thead = '<thead><tr><th class="cat-col">' + T('cashier.stall.productHeader', null, '菜品') +
            '</th><th>' + T('cashier.stall.category', null, '分类') + '</th>' +
            stalls.map(function (s) { return '<th>' + esc(s.name) + '</th>'; }).join('') +
            '<th>' + T('cashier.stall.itemStatus', null, '状态') + '</th></tr></thead>';

        var tbody = '<tbody>' + prods.map(function (p) {
            var eff = {};
            (p.stallIds || []).forEach(function (x) { eff[x] = true; });
            var ov = p.overrides || {};
            var ovN = Object.keys(ov).length;
            var cells = stalls.map(function (s) {
                var cls = '';
                if (ov[s.id] === 'add') cls = ' cell-add';
                else if (ov[s.id] === 'exclude') cls = ' cell-ex';
                return '<td class="item-cell' + cls + '"><input type="checkbox" class="item-check" data-pid="' + p.id +
                    '" data-stall="' + s.id + '"' + (eff[s.id] ? ' checked' : '') + ' onchange="markItemDirty()"></td>';
            }).join('');
            var tag = ovN
                ? '<span class="ov-tag">' + T('cashier.stall.overrideCount', { count: ovN }, '已改 ' + ovN) + '</span>'
                : '<span class="ov-none">' + T('cashier.stall.followCategory', null, '跟随分类') + '</span>';
            return '<tr class="item-row" data-name="' + esc(p.name) + '" data-cat="' + esc(p.category) + '">' +
                '<td class="cat-name">' + esc(p.name) + '</td>' +
                '<td class="cat-count">' + esc(p.category) + '</td>' +
                cells +
                '<td class="item-state">' + tag + '</td>' +
                '</tr>';
        }).join('') + '</tbody>';

        if (!prods.length) {
            $('itemTable').innerHTML = '';
            $('itemTip').innerHTML = '<span class="warn-text">' +
                T('cashier.stall.noProducts', null, '本店还没有菜品') + '</span>';
            return;
        }
        $('itemTable').innerHTML = thead + tbody;
        filterItems(state.itemFilter);
        var o = (m.summary || {}).overrides || 0;
        $('itemTip').innerHTML = o
            ? T('cashier.stall.itemSummary', { count: '<b>' + o + '</b>' },
                '已有 ' + o + ' 个菜品设了例外；保存后下单即生效。')
            : T('cashier.stall.noOverrides', null, '当前全部菜品都跟随分类分配，没有单品例外。');
    }

    window.markItemDirty = function () { state.itemDirty = true; };

    window.filterItems = function (q) {
        state.itemFilter = String(q || '').replace(/^\s+|\s+$/g, '');
        var kw = state.itemFilter.toLowerCase();
        Array.prototype.forEach.call(document.querySelectorAll('#itemTable .item-row'), function (tr) {
            var hit = !kw || (tr.getAttribute('data-name') || '').toLowerCase().indexOf(kw) >= 0
                || (tr.getAttribute('data-cat') || '').toLowerCase().indexOf(kw) >= 0;
            tr.style.display = hit ? '' : 'none';
        });
    };

    /** 把界面上的勾选状态读成 {productId: [stallId...]}（含被搜索隐藏的行） */
    function collectItemRows() {
        var rows = {};
        Array.prototype.forEach.call(document.querySelectorAll('#itemTable .item-check'), function (cb) {
            if (!cb.checked) return;
            var pid = cb.getAttribute('data-pid');
            (rows[pid] = rows[pid] || []).push(parseInt(cb.getAttribute('data-stall'), 10));
        });
        return rows;
    }

    window.saveItemMap = function () {
        if (!state.item) return;
        App.post({ action: 'itemMapSave', data: opData({ rows: collectItemRows() }) });
    };
    function onItemMapSave(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.stall.saveFailed', null, '保存失败'), 'error'); return; }
        App.toast(T('cashier.stall.itemMapSaved', null, '单品例外已保存，下单即生效'), 'success');
        onItemMap(d, true);
        load();   // 档口卡片的菜品数可能变化
    }

    window.resetItemMap = function () {
        if (!state.item) return;
        if (!App.confirm(T('cashier.stall.resetConfirm', null, '清除全部单品例外？所有菜品将恢复为跟随分类分配。'))) return;
        var m = state.item;
        Array.prototype.forEach.call(document.querySelectorAll('#itemTable .item-check'), function (cb) {
            var pid = parseInt(cb.getAttribute('data-pid'), 10);
            var sid = parseInt(cb.getAttribute('data-stall'), 10);
            var p = null;
            for (var i = 0; i < m.products.length; i++) if (m.products[i].id === pid) { p = m.products[i]; break; }
            cb.checked = !!(p && (p.defaultStallIds || []).indexOf(sid) >= 0);
        });
        state.itemDirty = true;
        App.toast(T('cashier.stall.resetDone', null, '已恢复为分类默认，记得点「保存单品例外」'));
    };

    window.openTpl = function () { location.href = 'tpl.html'; };

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event.data || {};
        switch (msg.action) {
            case 'renderStalls': onList(msg.data); break;
            case 'stallSaveResult': onSave(msg.data); break;
            case 'stallAutoResult': onAuto(msg.data); break;
            case 'stallStatusResult': onStatus(msg.data); break;
            case 'stallReconnectResult': onReconnect(msg.data); break;
            case 'renderStallMap': onMap(msg.data); break;
            case 'stallMapSaveResult': onMapSave(msg.data); break;
            case 'renderItemMap': onItemMap(msg.data); break;
            case 'itemMapSaveResult': onItemMapSave(msg.data); break;
            case 'renderPrinters':
                // 打印机测试回执（复用 printTest）→ 只取 message toast
                var pd = msg.data || {};
                if (pd.message) App.toast(pd.message, pd.ok === false ? 'error' : 'success');
                break;
        }
    });

    window.goBack = function () { App.back(); };
    window.addEventListener('DOMContentLoaded', function () {
        load();
        loadMap();
        loadItemMap();
    });
})();
