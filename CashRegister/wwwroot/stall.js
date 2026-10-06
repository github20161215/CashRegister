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
        map: null,          // 矩阵当前（可编辑）状态
        mapDirty: false,
        editId: 0,
        busy: false
    };

    function $(id) { return document.getElementById(id); }
    function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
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
            $('stallGrid').innerHTML = '<div class="empty-tip">加载失败：' + esc(d && d.message) + '</div>';
            return;
        }
        var r = d.data || {};
        state.list = r.list || [];
        state.summary = r.summary || {};
        state.printers = r.printers || [];
        renderSummary();
        renderCards();
    }

    function renderSummary() {
        var s = state.summary;
        var html = '档口 <b>' + (s.total || 0) + '</b> 个';
        if ((s.bound || 0) > 0) html += ' · 已绑定厨打机 <b>' + s.bound + '</b> 台';
        if ((s.unmapped || 0) > 0) html += ' · <span class="warn-text">未分配的分类 ' + s.unmapped + ' 个</span>';
        $('subInfo').innerHTML = html;
    }

    function renderCards() {
        var grid = $('stallGrid');
        if (!state.list.length) {
            grid.innerHTML = '<div class="empty-tip" style="grid-column:1/-1;padding:60px 0;">还没有档口，点右上角「新增档口」</div>';
            return;
        }
        grid.innerHTML = state.list.map(function (s) {
            var open = s.status === '营业中';
            var cardCls = !open ? ' offline' : (s.printerStatus === '离线' ? ' warning' : '');
            var tag = open ? '<span class="status-tag open">营业中</span>' : '<span class="status-tag closed">已停业</span>';

            // 厨打机状态列
            var printerHtml;
            if (!s.printerId) printerHtml = '<span class="stat-value gray">—</span>';
            else if (s.printerStatus === '在线') printerHtml = '<span class="stat-value green">在线</span>';
            else if (s.printerStatus === '离线') printerHtml = '<span class="stat-value red">离线 ' + (s.offlineMinutes || 0) + ' 分钟</span>';
            else printerHtml = '<span class="stat-value gray">' + esc(s.printerStatus) + '</span>';

            // 出单打印开关行
            var autoText = s.autoPrint
                ? '已开启 · 下单后自动出厨房单'
                : '已关闭 · 该档口不打印厨房单';
            var autoRight = s.autoPrint ? '<span class="auto-on">打印</span>' : '<span class="auto-off">不打印</span>';

            // 操作按钮
            var actions;
            if (open) {
                actions =
                    '<button class="btn-action" onclick="printTest(' + s.id + ')">打印测试</button>' +
                    '<button class="btn-action" onclick="openEdit(' + s.id + ')">设置</button>' +
                    '<button class="btn-action danger" onclick="setStatus(' + s.id + ',\'已停业\')">停业</button>';
            } else {
                actions =
                    '<button class="btn-action" onclick="openEdit(' + s.id + ')">' + (s.printerId ? '设置' : '绑定设备') + '</button>' +
                    '<button class="btn-action primary" onclick="setStatus(' + s.id + ',\'营业中\')">恢复营业</button>';
            }

            var sub = '档口 ' + esc(s.code || '-') + ' · ' + (s.printerId ? esc(s.printerName) : '未绑定设备');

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
                        '<div class="stat-item"><div class="stat-label">今日营业额</div><div class="stat-value">' + money(s.todayRevenue) + '</div></div>' +
                        '<div class="stat-item"><div class="stat-label">订单数</div><div class="stat-value">' + (s.todayOrders || 0) + '</div></div>' +
                        '<div class="stat-item"><div class="stat-label">厨打机</div>' + printerHtml + '</div>' +
                    '</div>' +
                    '<div class="auto-row">' +
                        '<label class="switch"><input type="checkbox"' + (s.autoPrint ? ' checked' : '') +
                            ' onchange="toggleAuto(' + s.id + ', this.checked)"><span class="slider"></span></label>' +
                        '<span class="auto-text"><b>档口出单打印</b> ' + autoText + '</span>' +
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
        if (!d || !d.success) { App.toast((d && d.message) || '操作失败', 'error'); load(); return; }
        App.toast(d.message || '已更新', 'success');
        applyList(d);
    }

    window.setStatus = function (id, status) {
        if (status === '已停业' && !App.confirm('确定停业「' + (find(id) || {}).name + '」吗？停业后该档口不再出单。')) return;
        App.post({ action: 'stallStatus', data: opData({ id: id, status: status }) });
    };
    function onStatus(d) {
        if (!d || !d.success) { App.toast((d && d.message) || '操作失败', 'error'); load(); return; }
        App.toast(d.message || '已更新', 'success');
        applyList(d);
    }

    function applyList(d) {
        var r = d.data || {};
        state.list = r.list || state.list;
        state.summary = r.summary || state.summary;
        state.printers = r.printers || state.printers;
        renderSummary();
        renderCards();
    }

    window.reconnectAll = function () {
        if (state.busy) return;
        state.busy = true;
        App.toast('正在探测厨打机…');
        App.post({ action: 'stallReconnect' });
    };
    function onReconnect(d) {
        state.busy = false;
        if (!d || !d.success) { App.toast((d && d.message) || '重连失败', 'error'); return; }
        var s = d.data && d.data.summary || {};
        App.toast('重连完成：已绑定 ' + (s.bound || 0) + ' 台', 'success');
        applyList(d);
    }

    // ===================== 打印测试（复用打印机管理 printTest） =====================
    window.printTest = function (id) {
        var s = find(id);
        if (!s) return;
        if (!s.printerId) { App.toast('该档口未绑定厨打机，请先在「设置」里绑定', 'warn'); return; }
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
        App.toast('测试页已发送…');
    };

    // ===================== 新增 / 设置弹窗 =====================
    window.openEdit = function (id) {
        state.editId = id;
        var s = id > 0 ? find(id) : null;
        $('editTitle').textContent = s ? '设置档口 · ' + s.name : '新增档口';
        $('fName').value = s ? s.name : '';
        $('fCode').value = s ? s.code : '';
        $('fAuto').checked = s ? !!s.autoPrint : true;
        var sel = $('fPrinter');
        sel.innerHTML = '<option value="0">不绑定（仅登记档口）</option>' + state.printers.map(function (p) {
            return '<option value="' + p.id + '">' + esc(p.name) + '（' + esc(p.connection) +
                (p.address ? ' ' + esc(p.address) : '') + ' · ' + esc(p.status) + '）</option>';
        }).join('');
        sel.value = s && s.printerId ? String(s.printerId) : '0';
        $('editMask').hidden = false;
        setTimeout(function () { $('fName').focus(); }, 50);
    };
    window.closeEdit = function () { $('editMask').hidden = true; };
    window.saveStall = function () {
        var name = $('fName').value.trim();
        if (!name) { App.toast('请填写档口名称', 'warn'); return; }
        App.post({
            action: 'stallSave',
            data: opData({
                id: state.editId,
                name: name,
                code: $('fCode').value.trim(),
                printerId: parseInt($('fPrinter').value, 10) || 0,
                autoPrint: $('fAuto').checked ? 1 : 0
            })
        });
    };
    function onSave(d) {
        if (!d || !d.success) { App.toast((d && d.message) || '保存失败', 'error'); return; }
        App.toast(d.message || '已保存', 'success');
        $('editMask').hidden = true;
        applyList(d);
        refreshMapKeep();
    }

    // ===================== 分类 → 档口 分配矩阵 =====================
    function loadMap() { App.post({ action: 'loadStallMap' }); }
    function refreshMapKeep() { loadMap(); }   // 保存档口后刷新矩阵（列可能增减）

    function onMap(d, fromSave) {
        if (!d || !d.success) { App.toast((d && d.message) || '加载失败', 'error'); return; }
        if (!fromSave) state.map = d.data || {};
        state.mapDirty = false;
        renderMap();
    }

    function renderMap() {
        var m = state.map;
        if (!m) return;
        var stalls = m.stalls || [];
        var cats = m.categories || [];
        var thead = '<thead><tr><th class="cat-col">菜品分类</th><th>菜品数</th>' +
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
            tip.innerHTML = '<span class="warn-text">' + names.join('、') + ' 未分配到任何档口</span>　未分配 = 下单后不会打印到厨房，需要人工传菜；调料碟、餐具包等通常刻意保持未分配。';
        } else {
            tip.innerHTML = '<span class="ok-text">全部分类已分配 ✓</span>';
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
        if (!d || !d.success) { App.toast((d && d.message) || '保存失败', 'error'); return; }
        App.toast(d.message || '分配已保存，下单即生效', 'success');
        state.map = d.data || state.map;
        state.mapDirty = false;
        renderMap();
        renderSummary();
        load();  // 卡片上的菜品数随映射变化
    }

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
    });
})();
