/* 打印机管理 —— 真实数据对接
 * 列表 = 数据库登记设备（tbl_printers） + 本机系统打印机（Windows 打印队列实时枚举），
 * 状态全部来自真实探测：网口 → 服务端 TCP 9100 连通性；本机 → 打印队列状态位。
 */
(function () {
    'use strict';

    var TYPES = ['全部', '小票机', '厨打机', '标签机', '本机设备'];

    var state = {
        list: [],          // 合并后的设备列表
        pcNames: [],       // 本机系统打印机名（表单下拉用）
        receiptSaved: '',  // 手动指定的收银机小票机（'' = 自动挑选）
        receiptEffective: '',// 实际会用于结账小票 / 钱箱的本机打印机名
        printMode: 'direct',
        checkedAt: '',
        loaded: false,
        detecting: false,
        typeFilter: '全部',
        keyword: '',
        showVirtual: false,
        testingKey: '',
        editKey: '',       // 正在编辑的设备 key（'' = 新增）
        pendingPcForNew: '',// 从「添加为设备」进来的本机打印机名
        stalls: [],        // 本店档口（关联档口多选的数据源）
        formPrinterId: 0   // 表单当前编辑的设备 id（0=新增，用于回填已关联档口）
    };

    function $(id) { return document.getElementById(id); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function opNo() { return App.operatorNo(); }
    function opName() { return App.operatorName(); }
    function shopMeta() {
        try { return JSON.parse(localStorage.getItem('shopInfo') || '{}') || {}; }
        catch (e) { return {}; }
    }

    // ===================== 数据加载 =====================

    window.addEventListener('DOMContentLoaded', function () {
        App.post({ action: 'loadPrinters' });
        App.post({ action: 'loadStalls' });           // 关联档口多选的数据源
        App.post({ action: 'customerDisplayConfigGet' });
    });

    App.onMessage(function (event) {
        var msg = event.data;
        if (!msg) return;
        if (msg.action === 'renderPrinters') onRender(msg.data || {});
        else if (msg.action === 'renderStalls') onStalls(msg.data || {});
        else if (msg.action === 'customerDisplayConfigResult') onCdConfig(msg.data || {});
        else if (msg.action === 'customerDisplaySaveResult') onCdSaveResult(msg.data || {});
    });

    /** 档口列表（供「关联打印档口」多选） */
    function onStalls(d) {
        state.stalls = (d && d.list) || [];
        var overlay = $('formOverlay');
        if (overlay && !overlay.hidden) renderStallPicker(state.formPrinterId);
    }

    /** 某设备当前已关联的档口 id（档口侧 printer_id ↔ 设备 id） */
    function boundStallIds(printerId) {
        var pid = Number(printerId) || 0;
        if (!pid) return [];
        return state.stalls
            .filter(function (s) { return Number(s.printerId) === pid; })
            .map(function (s) { return Number(s.id); });
    }

    function renderStallPicker(printerId) {
        var box = $('formStalls');
        if (!box) return;
        if (!state.stalls.length) {
            box.innerHTML = '<span class="stall-none">暂无档口，可先到「档口管理」新增</span>';
            return;
        }
        var on = boundStallIds(printerId);
        box.innerHTML = state.stalls.map(function (s) {
            var checked = on.indexOf(Number(s.id)) >= 0 ? ' checked' : '';
            var busy = (s.printerId && Number(s.printerId) !== Number(printerId))
                ? '<i>（现绑 ' + esc(s.printerName || '其它设备') + '）</i>' : '';
            return '<label class="stall-chk"><input type="checkbox" value="' + s.id + '"' + checked + '>'
                + esc(s.name) + busy + '</label>';
        }).join('');
    }

    function pickedStallIds() {
        var box = $('formStalls');
        if (!box) return [];
        var out = [];
        Array.prototype.forEach.call(box.querySelectorAll('input[type="checkbox"]'), function (c) {
            if (c.checked) out.push(Number(c.value));
        });
        return out;
    }

    function onRender(d) {
        state.detecting = false;
        state.testingKey = '';
        state.loaded = true;

        if (typeof d.list !== 'undefined') state.list = d.list || [];
        if (d.pcNames) state.pcNames = d.pcNames || [];
        if (typeof d.receiptSaved !== 'undefined') state.receiptSaved = d.receiptSaved || '';
        if (typeof d.receiptEffective !== 'undefined') state.receiptEffective = d.receiptEffective || '';
        if (typeof d.printMode !== 'undefined') state.printMode = d.printMode === 'cloud' ? 'cloud' : 'direct';
        if (d.checkedAt) state.checkedAt = d.checkedAt;

        renderStats();
        renderTabs();
        renderReceiptBar();
        renderPrintModeBar();
        renderList();
        updateDetectBtn();

        if (d.message) App.toast(d.message, d.ok === false ? 'error' : 'success');
    }

    /** 可见（真实）设备：虚拟设备默认折叠 */
    function realList() {
        return state.list.filter(function (p) { return state.showVirtual || !p.isVirtual; });
    }

    function filtered() {
        return realList().filter(function (p) {
            if (state.typeFilter === '本机设备') { if (p.source !== 'pc') return false; }
            else if (state.typeFilter !== '全部') { if (p.type !== state.typeFilter) return false; }

            if (state.keyword) {
                var hay = [p.name, p.address, p.pcName, p.portName, p.extra, p.type].join(' ').toLowerCase();
                if (hay.indexOf(state.keyword.toLowerCase()) < 0) return false;
            }
            return true;
        });
    }

    // ===================== 统计 =====================

    function renderStats() {
        var all = realList();
        var total = all.length;
        var online = all.filter(function (p) { return p.enabled && p.status === '在线'; }).length;
        var bad = all.filter(function (p) {
            return p.enabled && (p.status === '离线' || p.status === '异常' || p.status === '未知');
        });
        var prints = all.reduce(function (s, p) { return s + (Number(p.todayPrints) || 0); }, 0);

        var cReceipt = all.filter(function (p) { return p.type === '小票机'; }).length;
        var cKitchen = all.filter(function (p) { return p.type === '厨打机'; }).length;
        var cLabel = all.filter(function (p) { return p.type === '标签机'; }).length;

        setText('summary', '设备 ' + total + ' 台 · 在线 ' + online + ' 台'
            + (bad.length ? ' · 离线/异常 ' + bad.length + ' 台' : '') + ' · 今日打印 ' + prints + ' 张');
        setText('statTotal', total);
        setText('statOnline', online);
        setText('statOffline', bad.length);
        setText('statPrints', prints);
        setText('statTypeSub', '小票机 ' + cReceipt + ' · 厨打机 ' + cKitchen + ' · 标签机 ' + cLabel);
        setText('statOnlineRate', total ? Math.round(online / total * 100) + '%' : '—');

        if (bad.length) {
            var p0 = bad[0];
            setText('offlineDetail', p0.name + ' · ' + (p0.statusDetail || p0.status)
                + (p0.offlineMinutes > 0 ? '（' + p0.offlineMinutes + ' 分钟）' : '')
                + (bad.length > 1 ? ' 等 ' + bad.length + ' 台' : ''));
        } else {
            setText('offlineDetail', total ? '所有设备状态正常' : '暂无设备');
        }

        setText('checkAtSub', state.checkedAt
            ? '检测时间 ' + state.checkedAt.substring(11)
            : '尚未检测，点右上角「全部检测」');

        setText('listSub', '共 ' + filtered().length + ' 台'
            + (state.showVirtual ? '' : '（已隐藏虚拟设备）')
            + (state.detecting ? ' · 检测中…' : ''));
    }

    function setText(id, t) { var el = $(id); if (el) el.textContent = t; }

    // ===================== 筛选 =====================

    function renderTabs() {
        var all = realList();
        var html = TYPES.map(function (t) {
            var n = t === '全部' ? all.length
                : t === '本机设备' ? all.filter(function (p) { return p.source === 'pc'; }).length
                    : all.filter(function (p) { return p.type === t; }).length;
            var on = state.typeFilter === t ? ' active' : '';
            return '<button class="tab' + on + '" data-t="' + esc(t) + '">' + esc(t) + ' ' + n + '</button>';
        }).join('');
        $('tabs').innerHTML = html;
        Array.prototype.forEach.call($('tabs').querySelectorAll('.tab'), function (b) {
            b.onclick = function () { state.typeFilter = b.dataset.t; renderStats(); renderTabs(); renderList(); };
        });
    }

    window.toggleVirtual = function () {
        state.showVirtual = $('showVirtual').checked;
        renderStats(); renderTabs(); renderList();
    };

    // ===================== 收银机小票机（结账小票 + 钱箱共用） =====================

    /** 这台设备是否是「收银机小票机」（按系统打印机名比对，比较时忽略大小写） */
    function isReceipt(p) {
        var eff = state.receiptEffective || '';
        return !!(p.pcName && eff && p.pcName.toLowerCase() === eff.toLowerCase());
    }

    function renderReceiptBar() {
        var eff = state.receiptEffective || '';
        var manual = !!state.receiptSaved;
        var box = $('receiptBar');
        var txt = $('receiptText');
        var btn = $('receiptClearBtn');
        if (!box || !txt) return;

        box.hidden = false;
        box.className = 'receipt-bar' + (eff ? '' : ' warn');

        if (eff) {
            var conflict = manual && state.receiptSaved.toLowerCase() !== eff.toLowerCase();
            txt.innerHTML = '收银机小票 / 钱箱使用：<b>' + esc(eff) + '</b>'
                + '<span class="rb-mode">' + (manual ? '手动指定' : '自动挑选') + '</span>'
                + (conflict ? '<span class="rb-warn">（指定的 ' + esc(state.receiptSaved) + ' 已不在本机，暂时回退）</span>' : '');
        } else {
            txt.innerHTML = '本机没有可用的小票打印机，结账小票与钱箱将无法使用';
        }

        if (btn) btn.hidden = !manual;
    }

    function renderPrintModeBar() {
        var box = $('printModeBar');
        var txt = $('printModeText');
        if (!box || !txt) return;
        box.hidden = false;
        var cloud = state.printMode === 'cloud';
        txt.innerHTML = '打印链路：<b>' + (cloud ? 'PrintAgent 云打印' : '后端直连打印机') + '</b>'
            + '<span class="rb-mode">' + (cloud ? '适用于在线后端 + 门店内网打印机' : '要求后端能直接访问打印机 IP') + '</span>';
        var directBtn = $('modeDirectBtn');
        var cloudBtn = $('modeCloudBtn');
        if (directBtn) directBtn.className = 'rb-btn' + (!cloud ? ' primary' : '');
        if (cloudBtn) cloudBtn.className = 'rb-btn' + (cloud ? ' primary' : '');
    }

    window.setPrintMode = function (mode) {
        if (mode !== 'direct' && mode !== 'cloud') return;
        if (mode === state.printMode) return;
        var message = mode === 'cloud'
            ? '切换为 PrintAgent 云打印？\n\n在线部署且打印机位于门店局域网时必须使用此模式。收银端必须保持运行并已绑定设备。'
            : '切换为后端直连打印？\n\n只有后端服务器能直接访问打印机 IP:9100 时才可使用；云服务器通常无法访问门店内网。';
        if (!App.confirm(message)) return;
        App.post({ action: 'printerModeSave', data: { mode: mode, operatorNo: opNo() } });
    };

    window.clearReceipt = function () {
        if (App.confirm('恢复为自动挑选小票打印机？\n\n之后会按「POS / 热敏 / 汉印」等关键词自动选择。')) {
            App.post({ action: 'printerUseAsReceipt', data: { pcName: '', operatorNo: opNo() } });
        }
    };

    // ===================== 顾客显示屏（收银机背面 LED 客显，串口） =====================

    var cdCfg = null;
    var cdPorts = [];

    function onCdConfig(d) {
        if (d.success === false) { if (d.message) App.toast(d.message, 'error'); return; }
        cdCfg = d.cfg || { enabled: false, port: '', baud: 2400, protocol: 'escpos' };
        cdPorts = d.ports || [];
        renderCdBar();
    }

    function onCdSaveResult(d) {
        App.toast(d.message || (d.success === false ? '保存失败' : '已保存'), d.success === false ? 'error' : 'success');
        if (d.success !== false) {
            $('cdTip').textContent = '';
            App.post({ action: 'customerDisplayConfigGet' });
        } else {
            setText('cdTip', d.message || '');
        }
    }

    function renderCdBar() {
        var bar = $('cdBar'), txt = $('cdText');
        if (!bar || !txt) return;
        if (!cdCfg) { bar.hidden = true; return; }   // 没收到回执（旧宿主/浏览器调试）就整条隐藏
        bar.hidden = false;
        if (!cdCfg.enabled) {
            txt.innerHTML = '顾客显示屏：<b>未启用</b>，结账金额不会展示给顾客';
        } else {
            txt.innerHTML = '顾客显示屏：<b>' + esc(cdCfg.port || '未配置') + '</b> · ' + cdCfg.baud + ' 波特率 · '
                + (cdCfg.protocol === 'plain' ? '纯文本协议' : 'ESC/POS 客显协议')
                + (cdPorts.indexOf(cdCfg.port) < 0 && cdCfg.port ? '<span class="rb-warn">（该串口本机未检测到）</span>' : '');
        }
    }

    window.cdOpen = function () {
        if (!cdCfg) return;
        $('cdEnabled').checked = !!cdCfg.enabled;
        var sel = $('cdPort');
        sel.innerHTML = (cdPorts.length ? cdPorts : [cdCfg.port || 'COM1'])
            .map(function (p) { return '<option value="' + esc(p) + '">' + esc(p) + '</option>'; }).join('');
        if (cdCfg.port) sel.value = cdCfg.port;
        $('cdBaud').value = String(cdCfg.baud || 2400);
        $('cdProto').value = cdCfg.protocol || 'escpos';
        setText('cdTip', '');
        $('cdOverlay').hidden = false;
    };

    window.cdSave = function () {
        App.post({
            action: 'customerDisplayConfigSave',
            data: {
                enabled: $('cdEnabled').checked,
                port: $('cdPort').value,
                baud: parseInt($('cdBaud').value, 10) || 2400,
                protocol: $('cdProto').value
            }
        });
    };

    window.cdTest = function () {
        App.post({ action: 'customerDisplayTest', data: {} });
    };

    // ===================== 列表渲染 =====================

    function statusTag(p) {
        if (!p.enabled) return '<span class="tag tag-disabled">停用</span>';
        var map = { '在线': 'tag-online', '离线': 'tag-offline', '异常': 'tag-error', '未知': 'tag-unknown' };
        return '<span class="tag ' + (map[p.status] || 'tag-unknown') + '">' + esc(p.status || '未知') + '</span>';
    }

    function metaLine(p) {
        var parts = [];
        parts.push(esc(p.connection || '—'));
        if (p.pcName) parts.push('本机驱动 ' + esc(p.pcName));
        else if (p.address) parts.push(esc(p.address));
        if (p.portName && p.portName !== p.pcName) parts.push('端口 ' + esc(p.portName));
        if (p.paperSpec) parts.push(esc(p.paperSpec));
        if (p.extra) parts.push(esc(p.extra));

        var html = parts.join('<span class="sep">·</span>');

        var extra = [];
        extra.push('今日打印 ' + (Number(p.todayPrints) || 0) + ' 张');
        if (p.enabled && (p.status === '离线' || p.status === '异常')) {
            if (p.statusDetail) extra.push('<span class="warn">' + esc(p.statusDetail) + '</span>');
            if (p.offlineMinutes > 0) extra.push('<span class="warn">断连 ' + p.offlineMinutes + ' 分钟</span>');
        }
        if (p.jobCount > 0) extra.push('队列 ' + p.jobCount + ' 个作业');
        if (p.lastCheckAt) extra.push('检测于 ' + esc(String(p.lastCheckAt).substring(11)));

        return html + '<br>' + extra.join('<span class="sep">·</span>');
    }

    function buttonsFor(p) {
        var b = [];
        var testing = state.testingKey === p.key;
        var canTest = p.enabled && (p.pcName || (p.source === 'db' && p.address));
        var canSetReceipt = p.enabled && !!p.pcName && !isReceipt(p);

        if (canTest) {
            b.push({ act: 'test', label: testing ? '打印中…' : '打印测试', cls: '', dis: testing || !!state.testingKey });
        }
        if (p.enabled && (p.status === '离线' || p.status === '异常' || p.status === '未知') && p.source === 'db') {
            b.push({ act: 'check', label: '重新检测', cls: '', dis: state.detecting });
        }
        if (canSetReceipt) {
            b.push({ act: 'useAsReceipt', label: '设为收银小票机', cls: '' });
        }
        if (p.source === 'db') {
            if (!p.enabled) {
                b.push({ act: 'enable', label: '启用', cls: 'primary' });
            } else {
                if (!p.isDefault) b.push({ act: 'default', label: '设为默认', cls: '' });
                b.push({ act: 'disable', label: '停用', cls: '' });
            }
            b.push({ act: 'edit', label: '设置', cls: '' });
            b.push({ act: 'delete', label: '删除', cls: 'danger' });
        } else {
            b.push({ act: 'bind', label: '添加为设备', cls: 'primary' });
        }
        return b;
    }

    function renderList() {
        var box = $('printerList');
        var items = filtered();
        if (!items.length) {
            box.innerHTML = '<div class="empty-tip">'
                + (state.loaded ? '没有符合条件的设备' : '读取设备列表…') + '</div>';
            return;
        }

        box.innerHTML = items.map(function (p) {
            var cls = '';
            if (!p.enabled) cls = 'disabled';
            else if (p.status === '异常') cls = 'error';
            else if (p.status === '离线') cls = 'offline';
            if (p.source === 'pc' && !p.bound) cls += ' unbound';

            var tags = statusTag(p);
            if (isReceipt(p)) tags += '<span class="tag tag-receipt">收银小票机</span>';
            if (p.isDefault) tags += '<span class="tag tag-default">默认设备</span>';
            var boundN = boundStallIds(p.id).length;
            if (boundN) tags += '<span class="tag tag-stall">关联 ' + boundN + ' 档口</span>';
            if (p.source === 'pc') tags += '<span class="tag tag-pc">本机</span>';
            if (p.isVirtual) tags += '<span class="tag tag-virtual">虚拟</span>';
            if (p.source === 'pc' && !p.bound) tags += '<span class="tag tag-unbound">未接入</span>';

            var icon = p.isVirtual ? '📄' : (p.type === '标签机' ? '🏷️' : (p.type === '厨打机' ? '🍳' : '🖨️'));

            var btns = buttonsFor(p).map(function (x) {
                return '<button class="btn-action ' + x.cls + '"'
                    + (x.dis ? ' disabled' : '')
                    + ' data-act="' + x.act + '" data-key="' + esc(p.key) + '">' + x.label + '</button>';
            }).join('');

            return '<div class="printer-item ' + cls + '">'
                + '<div class="printer-icon">' + icon + '</div>'
                + '<div class="printer-info">'
                + '<div class="printer-name-row"><span class="printer-name">' + esc(p.name) + '</span>' + tags + '</div>'
                + '<div class="printer-meta">' + metaLine(p) + '</div>'
                + '</div>'
                + '<div class="printer-actions">' + btns + '</div>'
                + '</div>';
        }).join('');

        Array.prototype.forEach.call(box.querySelectorAll('.btn-action'), function (btn) {
            btn.onclick = function () { onAction(btn.dataset.act, btn.dataset.key); };
        });
    }

    // ===================== 操作分发 =====================

    function byKey(key) {
        for (var i = 0; i < state.list.length; i++) if (state.list[i].key === key) return state.list[i];
        return null;
    }

    function onAction(act, key) {
        var p = byKey(key);
        if (!p) return;

        if (act === 'test') doTest(p);
        else if (act === 'check') detectOne(p);
        else if (act === 'edit') openForm(key);
        else if (act === 'bind') openForm('', p.pcName || p.name);
        else if (act === 'useAsReceipt') {
            if (App.confirm('把「' + (p.pcName || p.name) + '」设为收银机小票机？\n\n'
                + '收银机的结账小票与钱箱都将使用这台打印机（需要本机已装好该打印机驱动）。')) {
                App.post({ action: 'printerUseAsReceipt', data: { pcName: p.pcName || '', operatorNo: opNo() } });
            }
        } else if (act === 'default') {
            if (App.confirm('把「' + p.name + '」设为默认设备？\n'
                + '默认设备用于远程打印（老板助手日志、网口设备测试页）的自动选择。\n'
                + '注意：收银机结账小票 / 钱箱用哪台，请用「设为收银小票机」。')) {
                App.post({ action: 'printerSetDefault', data: { id: p.id, operatorNo: opNo() } });
            }
        } else if (act === 'disable') {
            if (App.confirm('确定停用「' + p.name + '」？\n停用后该设备不再参与打印与检测。')) {
                App.post({ action: 'printerToggle', data: { id: p.id, enabled: false, operatorNo: opNo() } });
            }
        } else if (act === 'enable') {
            App.post({ action: 'printerToggle', data: { id: p.id, enabled: true, operatorNo: opNo() } });
        } else if (act === 'delete') {
            if (App.confirm('确定删除「' + p.name + '」？\n该操作不可撤销，删除后需重新添加。')) {
                App.post({ action: 'printerDelete', data: { id: p.id, operatorNo: opNo() } });
            }
        }
    }

    /** 打印测试：本机设备走系统驱动，网口设备走服务端 9100 直发 */
    function doTest(p) {
        if (state.testingKey) return;
        state.testingKey = p.key;
        renderList();

        App.post({
            action: 'printTest',
            data: {
                pcName: p.pcName || '',
                dbId: p.id || 0,
                name: p.name,
                type: p.type || '',
                connection: p.connection || '',
                address: p.address || '',
                paperSpec: p.paperSpec || '',
                shopName: shopMeta().shopName || '',
                operatorName: opName()
            }
        });
    }

    /** 单台重新检测（只对网口设备有意义） */
    function detectOne(p) {
        if (state.detecting) return;
        state.detecting = true;
        updateDetectBtn();
        renderList();
        App.post({ action: 'detectAllPrinters', data: { ids: p.id ? [p.id] : [] } });
    }

    /** 全部检测 */
    window.detectAll = function () {
        if (state.detecting) return;
        state.detecting = true;
        updateDetectBtn();
        renderStats();
        renderList();
        App.post({ action: 'detectAllPrinters', data: { ids: [] } });
    };

    function updateDetectBtn() {
        var b = $('detectBtn');
        if (!b) return;
        b.disabled = state.detecting;
        b.textContent = state.detecting ? '检测中…' : '↻ 全部检测';
    }

    // ===================== 表单（新增 / 编辑） =====================

    window.openForm = function (key, presetPc) {
        state.editKey = key || '';
        state.pendingPcForNew = presetPc || '';

        var p = key ? byKey(key) : null;

        $('formTitle').textContent = p ? '设置设备' : '添加设备';
        $('formName').value = p ? (p.name || '') : (presetPc || '');
        $('formType').value = p && TYPES.indexOf(p.type) > 0 ? p.type : '小票机';
        $('formConn').value = p ? (p.connection === '网口' ? '网口' : (p.connection === '蓝牙' ? '蓝牙' : 'USB')) : 'USB';
        $('formAddress').value = p ? (p.address || '') : '';
        $('formPaper').value = p ? (p.paperSpec || '') : '80mm 热敏';
        $('formExtra').value = p ? (p.extra || '') : '';
        $('formDefault').checked = p ? !!p.isDefault : false;
        $('formEnabled').checked = p ? !!p.enabled : true;
        $('formTip').textContent = '';
        $('formTip').className = 'form-tip';

        fillLocalOptions(p ? (p.localName || p.pcName || '') : (state.pendingPcForNew || ''));
        onConnChange();
        // 关联档口：新增时无已绑档口；编辑时按档口侧 printer_id 回填勾选
        state.formPrinterId = p ? (Number(p.id) || 0) : 0;
        renderStallPicker(state.formPrinterId);
        $('formOverlay').hidden = false;
    };

    function fillLocalOptions(selected) {
        var sel = $('formLocal');
        var names = state.pcNames || [];
        if (!names.length) {
            sel.innerHTML = '<option value="">（未检测到本机打印机）</option>';
            return;
        }
        sel.innerHTML = names.map(function (n) {
            var s = n === selected ? ' selected' : '';
            return '<option value="' + esc(n) + '"' + s + '>' + esc(n) + '</option>';
        }).join('');
        if (selected && names.indexOf(selected) < 0) {
            sel.innerHTML += '<option value="' + esc(selected) + '" selected>' + esc(selected) + '（已不在本机）</option>';
        }
    }

    window.onConnChange = function () {
        var conn = $('formConn').value;
        $('grpLocal').hidden = conn !== 'USB';
        $('grpNet').hidden = conn === 'USB';
        if (conn === '网口') {
            $('formAddress').placeholder = '如 192.168.1.143:9100（不填端口默认 9100）';
        } else if (conn === '蓝牙') {
            $('formAddress').placeholder = '如 MAC 3C:2E:FF:1A';
        }
    };

    window.closeModal = function (id) {
        var el = $(id);
        if (el) el.hidden = true;
    };

    window.saveForm = function () {
        var conn = $('formConn').value;
        var dto = {
            id: state.editKey ? (byKey(state.editKey) || {}).id || 0 : 0,
            name: $('formName').value.trim(),
            type: $('formType').value,
            connection: conn,
            address: $('formAddress').value.trim(),
            localName: conn === 'USB' ? $('formLocal').value : '',
            paperSpec: $('formPaper').value.trim(),
            extra: $('formExtra').value.trim(),
            isDefault: $('formDefault').checked,
            enabled: $('formEnabled').checked,
            stallIds: pickedStallIds(),   // 关联档口（服务端按此整体重绑该设备负责的档口）
            operatorNo: opNo()
        };

        var err = '';
        if (!dto.name) err = '请填写设备名称';
        else if (conn === 'USB' && !dto.localName) err = '请选择该设备对应的本机打印机';
        else if (conn === '网口' && !/^\d{1,3}(\.\d{1,3}){3}(:\d+)?$/.test(dto.address)) err = '请填写合法的 IP 或 IP:端口';
        else if (conn === '蓝牙' && !dto.address) err = '请填写蓝牙设备地址';

        if (err) {
            $('formTip').textContent = err;
            $('formTip').className = 'form-tip err';
            return;
        }
        if (conn === '网口' && dto.address.indexOf(':') < 0) dto.address += ':9100';
        if (!dto.enabled) dto.isDefault = false;

        $('formSaveBtn').disabled = true;
        App.post({ action: 'printerSave', data: dto });
        App.post({ action: 'loadStalls' });   // 保存后刷新档口绑定（列表「关联 N 档口」标签）
        setTimeout(function () { $('formSaveBtn').disabled = false; }, 1200);
        window.closeModal('formOverlay');
    };

    // ===================== 其他 =====================

    window.goBack = function () { App.post({ action: 'goBack' }); };

    document.addEventListener('DOMContentLoaded', function () {
        var si = $('searchInput');
        if (si) {
            si.addEventListener('input', function () {
                state.keyword = si.value.trim();
                renderStats(); renderList();
            });
        }
    });
})();
