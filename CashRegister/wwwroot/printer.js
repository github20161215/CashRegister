/* 打印机管理 —— 真实数据对接
 * 列表 = 数据库登记设备（tbl_printers） + 本机系统打印机（Windows 打印队列实时枚举），
 * 状态全部来自真实探测：网口 → 服务端 TCP 9100 连通性；本机 → 打印队列状态位。
 */
(function () {
    'use strict';

    var TYPES = ['全部', '小票机', '厨打机', '标签机', '本机设备'];

    // 前台小票机单据白名单（与后端 app\print\FrontDocTypes::ALL 一致）
    var FRONT_DOCS = [
        { key: 'settle', i18n: 'frontDocSettle', fallback: '结账单' },
        { key: 'guest', i18n: 'frontDocGuest', fallback: '客单' },
        { key: 'recharge', i18n: 'frontDocRecharge', fallback: '充值单' },
        { key: 'refund_cancel', i18n: 'frontDocRefundCancel', fallback: '退菜 / 撤台单' },
        { key: 'storage', i18n: 'frontDocStorage', fallback: '寄存单' },
        { key: 'shift', i18n: 'frontDocShift', fallback: '交班单' }
    ];

    function frontDocLabel(key) {
        for (var i = 0; i < FRONT_DOCS.length; i++) {
            if (FRONT_DOCS[i].key === key) {
                return T('cashier.printer.' + FRONT_DOCS[i].i18n, null, FRONT_DOCS[i].fallback);
            }
        }
        return key;
    }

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
        savingForm: false, // 保存请求在途：失败时保留弹窗并显示服务端错误
        stalls: [],        // 本店档口（关联档口多选的数据源）
        formPrinterId: 0   // 表单当前编辑的设备 id（0=新增，用于回填已关联档口）
    };

    function $(id) { return document.getElementById(id); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function typeLabel(type) {
        var keys = { '小票机': 'receipt', '厨打机': 'kitchen', '标签机': 'label', '本机设备': 'pcDevice', '全部': 'all' };
        return keys[type] ? T('cashier.printer.' + keys[type], null, type) : type;
    }
    function statusLabel(status) {
        var keys = { '在线': 'statusOnline', '离线': 'statusOffline', '异常': 'statusError', '未知': 'statusUnknown' };
        return keys[status] ? T('cashier.printer.' + keys[status], null, status) : status;
    }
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

    /** 档口列表（供「关联打印档口」多选）
     *  收银端所有接口都经 Form1.RelayPosApi 包装成 {success,message,data}，
     *  data 里才是 stall-list 的 {list,...}；这里必须读 d.data.list。 */
    function onStalls(d) {
        var payload = (d && d.data) || {};
        state.stalls = payload.list || [];
        var overlay = $('formOverlay');
        if (overlay && !overlay.hidden) renderStallPicker(state.formPrinterId);
    }

    /** 档口当前关联的全部打印机 id（printerIds 权威，printerId 为旧数据兼容） */
    function stallPrinterIds(s) {
        if (!s) return [];
        if (s.printerIds && s.printerIds.length) return s.printerIds.map(Number);
        return s.printerId ? [Number(s.printerId)] : [];
    }

    /** 某设备当前已关联的档口 id（多对多） */
    function boundStallIds(printerId) {
        var pid = Number(printerId) || 0;
        if (!pid) return [];
        return state.stalls
            .filter(function (s) { return stallPrinterIds(s).indexOf(pid) >= 0; })
            .map(function (s) { return Number(s.id); });
    }

    function renderStallPicker(printerId) {
        var box = $('formStalls');
        if (!box) return;
        if (!state.stalls.length) {
            box.innerHTML = '<span class="stall-none">' +
                T('cashier.printer.noStalls', null, '暂无档口，可先到「档口管理」新增') +
                ' <button type="button" class="link-btn" onclick="App.navTo(\'stall\')">' +
                T('cashier.printer.goAddStall', null, '去新增档口') + '</button></span>';
            return;
        }
        var on = boundStallIds(printerId);
        box.innerHTML = state.stalls.map(function (s) {
            var checked = on.indexOf(Number(s.id)) >= 0 ? ' checked' : '';
            var others = stallPrinterIds(s).filter(function (x) { return x !== Number(printerId); });
            var busy = others.length
                ? '<i>' + T('cashier.printer.boundOther', { name: esc(s.printerName || T('cashier.printer.deviceList', null, '设备')) },
                    '（另绑 ' + esc(s.printerName || '其它设备') + '）') + '</i>' : '';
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

    /** 前台单据多选：仅小票机显示；未勾选允许保存（= 不出任何前台纸） */
    function renderFrontDocPicker(selected) {
        var box = $('formFrontDocs');
        if (!box) return;
        var on = (selected || []).map(String);
        box.innerHTML = FRONT_DOCS.map(function (d) {
            var checked = on.indexOf(d.key) >= 0 ? ' checked' : '';
            return '<label class="stall-chk"><input type="checkbox" value="' + d.key + '"' + checked + '>'
                + esc(frontDocLabel(d.key)) + '</label>';
        }).join('');
    }

    function pickedFrontDocTypes() {
        var box = $('formFrontDocs');
        if (!box) return [];
        var out = [];
        Array.prototype.forEach.call(box.querySelectorAll('input[type="checkbox"]'), function (c) {
            if (c.checked) out.push(c.value);
        });
        return out;
    }

    function frontDocSummary(p) {
        var types = (p && p.frontDocTypes) || [];
        if (!types.length) return '';
        return types.map(frontDocLabel).join('、');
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

        // 保存回执：失败不关闭弹窗，服务端错误显示在表单内。
        if (state.savingForm) {
            state.savingForm = false;
            var btn = $('formSaveBtn');
            if (btn) btn.disabled = false;
            if (d.ok === false) {
                var tip = $('formTip');
                if (tip) {
                    tip.textContent = d.message || T('cashier.printer.saveFailed', null, '保存失败');
                    tip.className = 'form-tip err';
                }
                $('formOverlay').hidden = false;
            } else {
                closeModal('formOverlay');
            }
        }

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

        setText('summary', T('cashier.printer.deviceSummary', {
            total: total,
            online: online,
            offline: bad.length ? T('cashier.printer.offlineSuffix', { count: bad.length }, ' · 离线/异常 ' + bad.length + ' 台') : '',
            prints: prints
        }, '设备 ' + total + ' 台 · 在线 ' + online + ' 台 · 今日打印 ' + prints + ' 张'));
        setText('statTotal', total);
        setText('statOnline', online);
        setText('statOffline', bad.length);
        setText('statPrints', prints);
        setText('statTypeSub', T('cashier.printer.typeSummary', {
            receipt: cReceipt,
            kitchen: cKitchen,
            label: cLabel
        }, '小票机 ' + cReceipt + ' · 厨打机 ' + cKitchen + ' · 标签机 ' + cLabel));
        setText('statOnlineRate', total ? Math.round(online / total * 100) + '%' : '—');

        if (bad.length) {
            var p0 = bad[0];
            setText('offlineDetail', T('cashier.printer.offlineDevice', {
                name: p0.name,
                detail: p0.statusDetail || statusLabel(p0.status),
                minutes: p0.offlineMinutes > 0
                    ? T('cashier.printer.offlineMinutes', { count: p0.offlineMinutes }, '（' + p0.offlineMinutes + ' 分钟）') : '',
                more: bad.length > 1
                    ? T('cashier.printer.offlineMore', { count: bad.length }, ' 等 ' + bad.length + ' 台') : ''
            }, p0.name + ' · ' + (p0.statusDetail || statusLabel(p0.status))));
        } else {
            setText('offlineDetail', total
                ? T('cashier.printer.allNormal', null, '所有设备状态正常')
                : T('cashier.printer.noDevices', null, '暂无设备'));
        }

        setText('checkAtSub', state.checkedAt
            ? T('cashier.printer.checkedAt', { time: state.checkedAt.substring(11) }, '检测时间 ' + state.checkedAt.substring(11))
            : T('cashier.printer.notCheckedHint', null, '尚未检测，点右上角「全部检测」'));

        setText('listSub', T('cashier.printer.listSummary', {
            count: filtered().length,
            virtual: state.showVirtual ? '' : T('cashier.printer.hiddenVirtual', null, '（已隐藏虚拟设备）'),
            detecting: state.detecting ? T('cashier.printer.detectingSuffix', null, ' · 检测中…') : ''
        }, '共 ' + filtered().length + ' 台'));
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
            return '<button class="tab' + on + '" data-t="' + esc(t) + '">' + esc(typeLabel(t)) + ' ' + n + '</button>';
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
            txt.innerHTML = T('cashier.printer.receiptUse', {
                name: '<b>' + esc(eff) + '</b>'
            }, '收银机小票 / 钱箱使用：<b>' + esc(eff) + '</b>')
                + '<span class="rb-mode">' + (manual
                    ? T('cashier.printer.manual', null, '手动指定')
                    : T('cashier.printer.auto', null, '自动挑选')) + '</span>'
                + (conflict ? '<span class="rb-warn">' +
                    T('cashier.printer.receiptFallback', { name: esc(state.receiptSaved) },
                        '（指定的 ' + esc(state.receiptSaved) + ' 已不在本机，暂时回退）') + '</span>' : '');
        } else {
            txt.innerHTML = T('cashier.printer.noReceipt', null, '本机没有可用的小票打印机，结账小票与钱箱将无法使用');
        }

        if (btn) btn.hidden = !manual;
    }

    function renderPrintModeBar() {
        var box = $('printModeBar');
        var txt = $('printModeText');
        if (!box || !txt) return;
        box.hidden = false;
        var cloud = state.printMode === 'cloud';
        txt.innerHTML = T('cashier.printer.printRoute', {
            mode: '<b>' + (cloud
                ? T('cashier.printer.cloudMode', null, 'PrintAgent 云打印')
                : T('cashier.printer.directMode', null, '后端直连打印机')) + '</b>'
        }, '打印链路') + '<span class="rb-mode">' + (cloud
            ? T('cashier.printer.cloudRouteHint', null, '适用于在线后端 + 门店内网打印机')
            : T('cashier.printer.directRouteHint', null, '要求后端能直接访问打印机 IP')) + '</span>';
        var directBtn = $('modeDirectBtn');
        var cloudBtn = $('modeCloudBtn');
        if (directBtn) directBtn.className = 'rb-btn' + (!cloud ? ' primary' : '');
        if (cloudBtn) cloudBtn.className = 'rb-btn' + (cloud ? ' primary' : '');
    }

    window.setPrintMode = function (mode) {
        if (mode !== 'direct' && mode !== 'cloud') return;
        if (mode === state.printMode) return;
        var message = mode === 'cloud'
            ? T('cashier.printer.switchCloud', null, '切换为 PrintAgent 云打印？')
            : T('cashier.printer.switchDirect', null, '切换为后端直连打印？');
        if (!App.confirm(message)) return;
        App.post({ action: 'printerModeSave', data: { mode: mode, operatorNo: opNo() } });
    };

    window.clearReceipt = function () {
        if (App.confirm(T('cashier.printer.clearReceiptConfirm', null, '恢复为自动挑选小票打印机？'))) {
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
        App.toast(d.message || (d.success === false
            ? T('cashier.printer.saveFailed', null, '保存失败')
            : T('cashier.printer.saved', null, '已保存')), d.success === false ? 'error' : 'success');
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
            txt.innerHTML = T('cashier.printer.noDisplay', null, '顾客显示屏：未启用，结账金额不会展示给顾客');
        } else {
            txt.innerHTML = T('cashier.printer.displayConfigured', {
                port: '<b>' + esc(cdCfg.port || T('cashier.printer.notConfigured', null, '未配置')) + '</b>',
                baud: cdCfg.baud,
                protocol: cdCfg.protocol === 'plain'
                    ? T('cashier.printer.plainProtocol', null, '纯文本协议')
                    : T('cashier.printer.escposProtocol', null, 'ESC/POS 客显协议')
            }, '顾客显示屏') +
                (cdPorts.indexOf(cdCfg.port) < 0 && cdCfg.port
                    ? '<span class="rb-warn">' + T('cashier.printer.portMissing', null, '（该串口本机未检测到）') + '</span>'
                    : '');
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
        if (!p.enabled) return '<span class="tag tag-disabled">' + T('cashier.printer.statusDisabled', null, '停用') + '</span>';
        var map = { '在线': 'tag-online', '离线': 'tag-offline', '异常': 'tag-error', '未知': 'tag-unknown' };
        return '<span class="tag ' + (map[p.status] || 'tag-unknown') + '">' + esc(statusLabel(p.status || '未知')) + '</span>';
    }

    function metaLine(p) {
        var parts = [];
        parts.push(esc(p.connection || '—'));
        if (p.pcName) parts.push(T('cashier.printer.localDriver', { name: esc(p.pcName) }, '本机驱动 ' + esc(p.pcName)));
        else if (p.address) parts.push(esc(p.address));
        if (p.portName && p.portName !== p.pcName) parts.push(T('cashier.printer.port', { name: esc(p.portName) }, '端口 ' + esc(p.portName)));
        if (p.paperSpec) parts.push(esc(p.paperSpec));
        if (p.extra) parts.push(esc(p.extra));

        var html = parts.join('<span class="sep">·</span>');

        var extra = [];
        extra.push(T('cashier.printer.todayPrintsValue', { count: Number(p.todayPrints) || 0 },
            '今日打印 ' + (Number(p.todayPrints) || 0) + ' 张'));
        if (p.enabled && (p.status === '离线' || p.status === '异常')) {
            if (p.statusDetail) extra.push('<span class="warn">' + esc(p.statusDetail) + '</span>');
            if (p.offlineMinutes > 0) extra.push('<span class="warn">' +
                T('cashier.printer.disconnected', { count: p.offlineMinutes }, '断连 ' + p.offlineMinutes + ' 分钟') + '</span>');
        }
        if (p.jobCount > 0) extra.push(T('cashier.printer.queueJobs', { count: p.jobCount }, '队列 ' + p.jobCount + ' 个作业'));
        if (p.lastCheckAt) extra.push(T('cashier.printer.checkedTime', { time: esc(String(p.lastCheckAt).substring(11)) },
            '检测于 ' + esc(String(p.lastCheckAt).substring(11))));

        return html + '<br>' + extra.join('<span class="sep">·</span>');
    }

    function buttonsFor(p) {
        var b = [];
        var testing = state.testingKey === p.key;
        var canTest = p.enabled && (p.pcName || (p.source === 'db' && p.address));
        var canSetReceipt = p.enabled && !!p.pcName && !isReceipt(p);

        if (canTest) {
            b.push({ act: 'test', label: testing ? T('cashier.printer.printing', null, '打印中…') : T('cashier.printer.printTest', null, '打印测试'), cls: '', dis: testing || !!state.testingKey });
        }
        if (p.enabled && (p.status === '离线' || p.status === '异常' || p.status === '未知') && p.source === 'db') {
            b.push({ act: 'check', label: T('cashier.printer.recheck', null, '重新检测'), cls: '', dis: state.detecting });
        }
        if (canSetReceipt) {
            b.push({ act: 'useAsReceipt', label: T('cashier.printer.useAsReceipt', null, '设为收银小票机'), cls: '' });
        }
        if (p.source === 'db') {
            if (!p.enabled) {
                b.push({ act: 'enable', label: T('cashier.printer.enable', null, '启用'), cls: 'primary' });
            } else {
                if (!p.isDefault) b.push({ act: 'default', label: T('cashier.printer.setAsDefault', null, '设为默认'), cls: '' });
                b.push({ act: 'disable', label: T('cashier.printer.disable', null, '停用'), cls: '' });
            }
            b.push({ act: 'edit', label: T('cashier.printer.settings', null, '设置'), cls: '' });
            b.push({ act: 'delete', label: T('cashier.printer.delete', null, '删除'), cls: 'danger' });
        } else {
            b.push({ act: 'bind', label: T('cashier.printer.bindDevice', null, '添加为设备'), cls: 'primary' });
        }
        return b;
    }

    function renderList() {
        var box = $('printerList');
        var items = filtered();
        if (!items.length) {
            box.innerHTML = '<div class="empty-tip">'
                + (state.loaded ? T('cashier.printer.noMatch', null, '没有符合条件的设备')
                    : T('cashier.printer.loadingDevices', null, '读取设备列表…')) + '</div>';
            return;
        }

        box.innerHTML = items.map(function (p) {
            var cls = '';
            if (!p.enabled) cls = 'disabled';
            else if (p.status === '异常') cls = 'error';
            else if (p.status === '离线') cls = 'offline';
            if (p.source === 'pc' && !p.bound) cls += ' unbound';

            var tags = statusTag(p);
            if (isReceipt(p)) tags += '<span class="tag tag-receipt">' + T('cashier.printer.receiptBadge', null, '收银小票机') + '</span>';
            if (p.type === '小票机') {
                var fds = frontDocSummary(p);
                tags += '<span class="tag tag-frontdocs' + (fds ? '' : ' off') + '" title="'
                    + esc(T('cashier.printer.frontDocs', null, '前台打印单据')) + '">'
                    + esc(fds || T('cashier.printer.frontDocsNone', null, '未勾选前台单据')) + '</span>';
            }
            if (p.isDefault) tags += '<span class="tag tag-default">' + T('cashier.printer.defaultBadge', null, '默认设备') + '</span>';
            var boundN = boundStallIds(p.id).length;
            if (boundN) tags += '<span class="tag tag-stall">' + T('cashier.printer.stallBadge', { count: boundN }, '关联 ' + boundN + ' 档口') + '</span>';
            if (p.source === 'pc') tags += '<span class="tag tag-pc">' + T('cashier.printer.pcBadge', null, '本机') + '</span>';
            if (p.isVirtual) tags += '<span class="tag tag-virtual">' + T('cashier.printer.virtualBadge', null, '虚拟') + '</span>';
            if (p.source === 'pc' && !p.bound) tags += '<span class="tag tag-unbound">' + T('cashier.printer.unboundBadge', null, '未接入') + '</span>';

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
            if (App.confirm(T('cashier.printer.setReceiptConfirm', { name: p.pcName || p.name },
                '把「' + (p.pcName || p.name) + '」设为收银机小票机？'))) {
                App.post({ action: 'printerUseAsReceipt', data: { pcName: p.pcName || '', operatorNo: opNo() } });
            }
        } else if (act === 'default') {
            if (App.confirm(T('cashier.printer.setDefaultConfirm', { name: p.name },
                '把「' + p.name + '」设为默认设备？'))) {
                App.post({ action: 'printerSetDefault', data: { id: p.id, operatorNo: opNo() } });
            }
        } else if (act === 'disable') {
            if (App.confirm(T('cashier.printer.disableConfirm', { name: p.name },
                '确定停用「' + p.name + '」？'))) {
                App.post({ action: 'printerToggle', data: { id: p.id, enabled: false, operatorNo: opNo() } });
            }
        } else if (act === 'enable') {
            App.post({ action: 'printerToggle', data: { id: p.id, enabled: true, operatorNo: opNo() } });
        } else if (act === 'delete') {
            if (App.confirm(T('cashier.printer.deleteConfirm', { name: p.name },
                '确定删除「' + p.name + '」？'))) {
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
        b.textContent = state.detecting
            ? T('cashier.printer.detecting', null, '检测中…')
            : '↻ ' + T('cashier.printer.detectAll', null, '全部检测');
    }

    // ===================== 表单（新增 / 编辑） =====================

    window.openForm = function (key, presetPc) {
        state.editKey = key || '';
        state.pendingPcForNew = presetPc || '';

        var p = key ? byKey(key) : null;

        $('formTitle').textContent = p
            ? T('cashier.printer.editDevice', null, '设置设备')
            : T('cashier.printer.addDevice', null, '添加设备');
        $('formName').value = p ? (p.name || '') : (presetPc || '');
        $('formType').value = p && TYPES.indexOf(p.type) > 0 ? p.type : '小票机';
        $('formConn').value = p ? (p.connection === '网口' ? '网口' : (p.connection === '蓝牙' ? '蓝牙' : 'USB')) : 'USB';
        $('formAddress').value = p ? (p.address || '') : '';
        $('formBoundMachine').value = p ? (p.boundMachineCode || '') : '';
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
        renderFrontDocPicker(p ? (p.frontDocTypes || []) : []);
        onTypeChange();
        $('formOverlay').hidden = false;
    };

    /** 设备类型切换：小票机显示「前台打印单据」，厨打机/标签机隐藏 */
    window.onTypeChange = function () {
        var grp = $('grpFrontDocs');
        if (grp) grp.hidden = $('formType').value !== '小票机';
    };

    function fillLocalOptions(selected) {
        var sel = $('formLocal');
        var names = state.pcNames || [];
        if (!names.length) {
            sel.innerHTML = '<option value="">' +
                T('cashier.printer.localEmpty', null, '（未检测到本机打印机）') + '</option>';
            return;
        }
        sel.innerHTML = names.map(function (n) {
            var s = n === selected ? ' selected' : '';
            return '<option value="' + esc(n) + '"' + s + '>' + esc(n) + '</option>';
        }).join('');
        if (selected && names.indexOf(selected) < 0) {
            sel.innerHTML += '<option value="' + esc(selected) + '" selected>' + esc(selected) +
                T('cashier.printer.noLongerLocal', null, '（已不在本机）') + '</option>';
        }
    }

    window.onConnChange = function () {
        var conn = $('formConn').value;
        $('grpLocal').hidden = conn !== 'USB';
        $('grpBound').hidden = conn !== 'USB';
        $('grpNet').hidden = conn === 'USB';
        if (conn === '网口') {
            $('formAddress').placeholder = T('cashier.printer.addressPlaceholder', null, '如 192.168.1.143:9100（不填端口默认 9100）');
        } else if (conn === '蓝牙') {
            $('formAddress').placeholder = 'MAC: 3C:2E:FF:1A';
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
            boundMachineCode: conn === 'USB' ? $('formBoundMachine').value.trim() : '',
            paperSpec: $('formPaper').value.trim(),
            extra: $('formExtra').value.trim(),
            isDefault: $('formDefault').checked,
            enabled: $('formEnabled').checked,
            stallIds: pickedStallIds(),   // 关联档口（服务端按此整体重绑该设备负责的档口）
            // 前台单据仅小票机提交；厨打机/标签机传空数组，服务端也会强制清空。
            frontDocTypes: $('formType').value === '小票机' ? pickedFrontDocTypes() : [],
            operatorNo: opNo()
        };

        var err = '';
        if (!dto.name) err = T('cashier.printer.deviceNameRequired', null, '请填写设备名称');
        else if (conn === 'USB' && !dto.localName) err = T('cashier.printer.localRequired', null, '请选择该设备对应的本机打印机');
        else if (conn === '网口' && !/^\d{1,3}(\.\d{1,3}){3}(:\d+)?$/.test(dto.address)) err = T('cashier.printer.ipInvalid', null, '请填写合法的 IP 或 IP:端口');
        else if (conn === '蓝牙' && !dto.address) err = T('cashier.printer.bluetoothRequired', null, '请填写蓝牙设备地址');

        if (err) {
            $('formTip').textContent = err;
            $('formTip').className = 'form-tip err';
            return;
        }
        if (conn === '网口' && dto.address.indexOf(':') < 0) dto.address += ':9100';
        if (!dto.enabled) dto.isDefault = false;

        state.savingForm = true;
        $('formSaveBtn').disabled = true;
        App.post({ action: 'printerSave', data: dto });
        App.post({ action: 'loadStalls' });   // 保存后刷新档口绑定（列表「关联 N 档口」标签）
        // 兜底解锁：宿主异常时不让保存按钮永久禁用（正常回执会立即解锁）。
        setTimeout(function () {
            if (!state.savingForm) return;
            state.savingForm = false;
            $('formSaveBtn').disabled = false;
        }, 10000);
        // 不立即关闭弹窗：等 renderPrinters 回执，失败时保留并显示服务端错误。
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
