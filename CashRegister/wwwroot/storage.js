/**
 * storage.js — 收银端「商品存取」（设计稿 15 + 57）
 *
 * 数据通道（C# 透传 storage-*）：
 *   列表   App.post({action:'loadStorages', data:{page,pageSize,keyword,status}}) → storageListResult
 *          data:{list:[...],total,page,pageSize,pages,summary:{stored,todayIn,todayOut},counts:{all,stored,picked}}
 *   存入   App.post({action:'saveStorage', data:{mode,memberId,name,phone,location,remark,expectedPickup,items:[{name,spec,qty,unit}],operatorNo,operatorName,device}})
 *          → storageSaveResult  data:{items:[{voucherNo,productName,qty}],name,phone,location,remark,storedAt}
 *   取出   App.post({action:'pickStorage', data:{id|voucherNo,operatorNo,operatorName,device}}) → storagePickResult
 *   柜位   App.post({action:'storageLocations', data:{locations?}}) → storageLocationsResult
 *   会员   App.post({action:'memberLookup', data:{phone}}) → memberLookupResult（公共通道）
 *   凭证打印：复用 printReceipt（ReceiptDto → 小票机），回执 printReceiptResult
 */
(function () {
    'use strict';

    var state = {
        mode: 'member',          // 左侧表单：member | manual
        regMode: 'member',       // 登记弹窗：member | manual
        member: null,            // {id,name,phone,level}
        regMember: null,
        locations: [],
        list: [], page: 1, pages: 1, total: 0,
        counts: { all: 0, stored: 0, picked: 0 },
        summary: { stored: 0, todayIn: 0, todayOut: 0 },
        filter: '', keyword: '',
        regLines: [],            // 弹窗商品行 {name,spec,qty,unit}
        voucher: null,           // 当前查看的凭证记录
        searchTimer: null,
        suggestTimer: null,
        products: null,          // 商品库建议（懒加载）
        printSilent: false       // 存入后自动打印凭证：成功/配置跳过不弹提示
    };

    function $(id) { return document.getElementById(id); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function operatorNo() { return App.operatorNo ? App.operatorNo() : ''; }
    function operatorName() { return App.operatorName ? App.operatorName() : ''; }
    function deviceName() { return App.deviceName ? App.deviceName() : ''; }
    function unitLabel(value) {
        var keys = {
            '瓶': 'bottle', '罐': 'can', '盒': 'box', '件': 'piece',
            '个': 'item', '箱': 'case'
        };
        return keys[value] ? T('cashier.storage.' + keys[value], null, value) : value;
    }

    // ===================== 启动 =====================
    window.addEventListener('DOMContentLoaded', function () {
        load();
        App.post({ action: 'storageLocations' });
        bindTabs();
        bindSearch();
    });

    function load() {
        App.post({
            action: 'loadStorages',
            data: { page: state.page, pageSize: 15, keyword: state.keyword, status: state.filter }
        });
    }

    // ===================== 列表 =====================
    function onListResult(d) {
        if (!d || !d.success) {
            $('recordList').innerHTML = '<div class="empty-tip">' +
                esc(T('cashier.storage.loadFailed', { message: (d && d.message) || '' },
                    '加载失败：' + ((d && d.message) || ''))) + '</div>';
            return;
        }
        var r = d.data || {};
        state.list = r.list || [];
        state.total = r.total || 0;
        state.pages = r.pages || 1;
        state.counts = r.counts || state.counts;
        state.summary = r.summary || state.summary;

        $('sumStored').textContent = state.summary.stored;
        $('sumTodayIn').textContent = state.summary.todayIn;
        $('sumTodayOut').textContent = state.summary.todayOut;
        $('storageSummary').innerHTML = T('cashier.storage.summary', {
            stored: '<b id="sumStored">' + (state.summary.stored || 0) + '</b>',
            todayIn: '<b id="sumTodayIn">' + (state.summary.todayIn || 0) + '</b>',
            todayOut: '<b id="sumTodayOut">' + (state.summary.todayOut || 0) + '</b>'
        }, '在存 ' + state.summary.stored + ' 件 · 今日新存 ' + state.summary.todayIn + ' 件 · 今日取出 ' + state.summary.todayOut + ' 件');
        $('countAll').textContent = state.counts.all;
        $('countStored').textContent = state.counts.stored;
        $('countPicked').textContent = state.counts.picked;

        renderList();
        renderPager();
    }

    function renderList() {
        var box = $('recordList');
        if (!state.list.length) {
            box.innerHTML = '<div class="empty-tip" style="padding:60px 0;">' +
                (state.keyword ? T('cashier.storage.noMatch', null, '没有匹配的存取记录')
                    : T('cashier.storage.noRecords', null, '暂无存取记录，从左侧登记第一单寄存')) + '</div>';
            return;
        }
        box.innerHTML = state.list.map(function (r) {
            var stored = r.status === '在存';
            var time = T('cashier.storage.storedTime', { time: esc(r.storedAt) }, esc(r.storedAt) + ' 存入') +
                (r.pickedAt ? T('cashier.storage.pickedTime', { time: esc(r.pickedAt) }, ' · ' + esc(r.pickedAt) + ' 取出') : '');
            var action = stored
                ? '<button class="btn-pick" onclick="pickItem(' + r.id + ')">' + T('cashier.storage.pick', null, '取出') + '</button>'
                : '<button class="btn-voucher" onclick="viewVoucher(' + r.id + ')">' + T('cashier.storage.voucher', null, '凭证') + '</button>';
            return '<div class="record-item' + (stored ? '' : ' done') + '">' +
                '<div class="record-icon ' + (stored ? 'stored' : 'picked') + '">' + (stored ? '📦' : '✓') + '</div>' +
                '<div class="record-info">' +
                    '<div class="record-name-row"><span class="record-name">' + esc(r.productName) +
                        (r.spec ? ' <small>' + esc(r.spec) + '</small>' : '') + ' x' + r.quantity + '</span>' +
                        '<span class="record-tag ' + (stored ? 'stored' : 'picked') + '">' + r.status + '</span></div>' +
                    '<div class="record-meta">' + esc(r.memberName) + ' · ' +
                        esc(r.memberPhone || T('cashier.storage.noPhone', null, '未留手机')) + ' · ' +
                        T('cashier.storage.voucherNo', { number: esc(r.voucherNo) }, '凭证 ' + esc(r.voucherNo)) + '</div>' +
                '</div>' +
                '<div class="record-right">' +
                    '<div class="record-location"><div class="location-name">' + esc(r.location) + '</div>' +
                    '<div class="location-time">' + time + '</div></div>' + action +
                '</div></div>';
        }).join('');
    }

    function renderPager() {
        var p = $('pager');
        if (state.pages <= 1) { p.hidden = true; return; }
        p.hidden = false;
        $('pgInfo').textContent = T('cashier.storage.pageInfo', {
            total: state.total,
            page: state.page,
            pages: state.pages
        }, '共 ' + state.total + ' 条 · ' + state.page + ' / ' + state.pages);
        $('pgPrev').disabled = state.page <= 1;
        $('pgNext').disabled = state.page >= state.pages;
    }

    function turnPage(delta) {
        var next = state.page + delta;
        if (next < 1 || next > state.pages) return;
        state.page = next;
        load();
    }

    function bindTabs() {
        var tabs = document.querySelectorAll('#filterTabs .tab');
        tabs.forEach(function (tab) {
            tab.onclick = function () {
                tabs.forEach(function (t) { t.classList.remove('active'); });
                tab.classList.add('active');
                state.filter = tab.dataset.filter || '';
                state.page = 1;
                load();
            };
        });
    }

    function bindSearch() {
        $('searchInput').addEventListener('input', function () {
            clearTimeout(state.searchTimer);
            state.searchTimer = setTimeout(function () {
                state.keyword = $('searchInput').value.trim();
                state.page = 1;
                load();
            }, 300);
        });
    }

    // ===================== 左侧表单 =====================
    function setMode(m) {
        state.mode = m;
        $('segMember').classList.toggle('active', m === 'member');
        $('segManual').classList.toggle('active', m === 'manual');
        $('memberBox').hidden = m !== 'member';
        $('manualBox').hidden = m !== 'manual';
    }

    function fillMemberCard(prefix, m) {
        $(prefix + 'Avatar').textContent = (m.name || '客').charAt(0);
        $(prefix + 'Name').textContent = m.name || '';
        $(prefix + 'Phone').textContent = m.phone || '';
        var lv = $(prefix + 'Level');
        if (m.level) { lv.hidden = false; lv.textContent = m.level; } else { lv.hidden = true; }
    }

    function submitStorage() {
        var items = [{
            name: $('fProduct').value.trim(),
            spec: $('fSpec').value.trim(),
            qty: Math.max(1, parseInt($('fQty').value, 10) || 1),
            unit: $('fUnit').value
        }];
        doSave(buildSavePayload(state.mode, state.member, items, $('fLocation').value, $('fRemark').value.trim(), ''));
    }

    function buildSavePayload(mode, member, items, location, remark, expected) {
        var p = {
            mode: mode,
            location: location,
            remark: remark,
            expectedPickup: expected,
            items: items,
            operatorNo: operatorNo(),
            operatorName: operatorName(),
            device: deviceName()
        };
        if (mode === 'member') {
            p.memberId = member ? member.id : 0;
        } else {
            p.name = $('fName') ? $('fName').value.trim() : '';
            p.phone = $('fPhone') ? $('fPhone').value.trim() : '';
        }
        return p;
    }

    function doSave(payload) {
        if (payload.mode === 'member' && !payload.memberId) {
            App.toast(T('cashier.storage.selectMemberFirst', null, '请先选择会员，或切换为手动登记'), 'warn'); return;
        }
        if (payload.mode === 'manual' && !payload.name) {
            App.toast(T('cashier.storage.nameRequiredToast', null, '姓名必填：无姓名的寄存无法核销'), 'warn'); return;
        }
        if (!payload.location) { App.toast(T('cashier.storage.locationRequired', null, '请选择存放位置'), 'warn'); return; }
        var empty = payload.items.filter(function (i) { return !i.name; });
        if (empty.length || !payload.items.length) { App.toast(T('cashier.storage.itemRequired', null, '请填写商品名称'), 'warn'); return; }
        App.post({ action: 'saveStorage', data: payload });
    }

    function onSaveResult(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.storage.saveFailed', null, '存入失败'), 'error'); return; }
        var r = d.data || {};
        var first = (r.items && r.items[0]) || {};
        App.toast(T('cashier.storage.saved', {
            count: (r.items || []).length,
            voucher: first.voucherNo || ''
        }, '已存入 ' + (r.items || []).length + ' 件 · 凭证 ' + (first.voucherNo || '')), 'success');
        // 清空左侧表单
        $('fProduct').value = ''; $('fSpec').value = ''; $('fQty').value = 1; $('fRemark').value = '';
        // 打印凭证（一张，列出全部商品与凭证号）；存入后的自动打印不抢提示
        printVoucherReceipt(r, true);
        load();
    }

    // ===================== 登记弹窗（设计稿 57） =====================
    function openRegister() {
        state.regLines = [];
        regAddLine($('fProduct').value.trim(), $('fSpec').value.trim(), $('fQty').value || 1, $('fUnit').value);
        // 与左侧表单同步存入人与柜位
        regSetMode(state.mode);
        if (state.member) { state.regMember = state.member; fillMemberCard('r', state.member); }
        $('regModal').hidden = false;
        renderRegLines();
        setTimeout(function () { $('regSearch').focus(); }, 50);
    }

    function regSetMode(m) {
        state.regMode = m;
        $('rSegMember').classList.toggle('active', m === 'member');
        $('rSegManual').classList.toggle('active', m === 'manual');
        $('rMemberBox').hidden = m !== 'member';
        $('rManualBox').hidden = m !== 'manual';
    }

    function regAddLine(name, spec, qty, unit) {
        state.regLines.push({ name: name || '', spec: spec || '', qty: Math.max(1, parseInt(qty, 10) || 1), unit: unit || '件' });
        renderRegLines();
    }

    function regAddFromSearch() {
        var v = $('regSearch').value.trim();
        if (!v) return;
        regAddLine(v, '', 1, '件');
        $('regSearch').value = '';
        $('prodSuggest').hidden = true;
    }

    function regDelLine(i) {
        state.regLines.splice(i, 1);
        renderRegLines();
    }

    function regQty(i, delta) {
        var l = state.regLines[i];
        l.qty = Math.max(1, (parseInt(l.qty, 10) || 1) + delta);
        renderRegLines();
    }

    function renderRegLines() {
        var box = $('regLines');
        if (!state.regLines.length) {
            box.innerHTML = '<div class="empty-tip">' +
                T('cashier.storage.emptyLines', null, '暂无商品，搜索品名回车或点「＋ 手填」') + '</div>';
            return;
        }
        box.innerHTML = state.regLines.map(function (l, i) {
            return '<div class="prod-line">' +
                '<div class="prod-line-main">' +
                    '<input type="text" class="pl-name" value="' + esc(l.name) + '" placeholder="' + T('cashier.storage.itemName', null, '商品名称') + '" oninput="regEdit(' + i + ',\'name\',this.value)">' +
                    '<input type="text" class="pl-spec" value="' + esc(l.spec) + '" placeholder="' + T('cashier.storage.specOptional', null, '规格（选填）') + '" oninput="regEdit(' + i + ',\'spec\',this.value)">' +
                '</div>' +
                '<div class="prod-line-qty">' +
                    '<button onclick="regQty(' + i + ',-1)">−</button>' +
                    '<b>' + l.qty + '</b>' +
                    '<button onclick="regQty(' + i + ',1)">＋</button>' +
                    '<select onchange="regEdit(' + i + ',\'unit\',this.value)">' +
                        ['瓶', '罐', '盒', '件', '个', '箱'].map(function (u) {
                            return '<option value="' + u + '"' + (u === l.unit ? ' selected' : '') + '>' + unitLabel(u) + '</option>';
                        }).join('') +
                    '</select>' +
                    '<button class="pl-del" onclick="regDelLine(' + i + ')">✕</button>' +
                '</div></div>';
        }).join('');
    }

    function regEdit(i, key, val) {
        if (state.regLines[i]) state.regLines[i][key] = val;
    }

    function submitRegister() {
        var payload = buildSavePayload(state.regMode, state.regMember, state.regLines,
            $('rLocation').value, '', $('rExpected').value);
        if (state.regMode === 'manual') {
            payload.name = $('rFName').value.trim();
            payload.phone = $('rFPhone').value.trim();
        }
        payload._fromModal = true;
        state._savingFromModal = true;
        doSave(payload);
    }

    function onSaveFromModal(d) {
        state._savingFromModal = false;
        closeModal('regModal');
        onSaveResult(d);
    }

    // ===================== 取出 =====================
    function pickItem(id) {
        var rec = state.list.filter(function (r) { return r.id === id; })[0];
        if (!rec) return;
        if (!App.confirm(T('cashier.storage.confirmPickNamed', {
            name: rec.productName,
            qty: rec.quantity
        }, '确认取出「' + rec.productName + ' x' + rec.quantity + '」？'))) return;
        App.post({
            action: 'pickStorage',
            data: { id: id, operatorNo: operatorNo(), operatorName: operatorName(), device: deviceName() }
        });
    }

    function onPickResult(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.storage.pickFailed', null, '取出失败'), 'error'); return; }
        var r = d.data || {};
        App.toast(T('cashier.storage.pickedSuccess', {
            name: r.productName || '',
            qty: r.quantity || 1,
            voucher: r.voucherNo || ''
        }, '已取出：' + (r.productName || '') + ' x' + (r.quantity || 1) + '（' + (r.voucherNo || '') + '）'), 'success');
        closeModal('scanModal');
        load();
    }

    function openScanPick() {
        $('scanCode').value = '';
        $('scanModal').hidden = false;
        setTimeout(function () { $('scanCode').focus(); }, 50);
    }

    function submitScan() {
        var v = $('scanCode').value.trim();
        if (!v) { App.toast(T('cashier.storage.scanRequired', null, '请输入或扫描凭证号'), 'warn'); return; }
        App.post({
            action: 'pickStorage',
            data: { voucherNo: v, operatorNo: operatorNo(), operatorName: operatorName(), device: deviceName() }
        });
    }

    // ===================== 凭证 =====================
    function viewVoucher(id) {
        var rec = state.list.filter(function (r) { return r.id === id; })[0];
        if (!rec) return;
        state.voucher = rec;
        $('voucherBody').innerHTML =
            '<div class="vch-row"><span>' + T('cashier.storage.voucherNoLabel', null, '凭证号') + '</span><b>' + esc(rec.voucherNo) + '</b></div>' +
            '<div class="vch-row"><span>' + T('cashier.storage.depositorLabel', null, '存入人') + '</span><b>' + esc(rec.memberName) + (rec.memberPhone ? ' · ' + esc(rec.memberPhone) : '') + '</b></div>' +
            '<div class="vch-row"><span>' + T('cashier.storage.productLabel', null, '商品') + '</span><b>' + esc(rec.productName) + (rec.spec ? '（' + esc(rec.spec) + '）' : '') + ' x' + rec.quantity + unitLabel(rec.unit) + '</b></div>' +
            '<div class="vch-row"><span>' + T('cashier.storage.locationLabel', null, '存放位置') + '</span><b>' + esc(rec.location) + '</b></div>' +
            (rec.expectedPickup ? '<div class="vch-row"><span>' + T('cashier.storage.pickupLabel', null, '预计取走') + '</span><b>' + esc(rec.expectedPickup) + '</b></div>' : '') +
            '<div class="vch-row"><span>' + T('cashier.storage.storedAt', null, '存入时间') + '</span><b>' + esc(rec.storedAtFull) + '</b></div>' +
            (rec.pickedAtFull ? '<div class="vch-row"><span>' + T('cashier.storage.pickedAt', null, '取出时间') + '</span><b>' + esc(rec.pickedAtFull) + '</b></div>'
                : '<div class="vch-row"><span>' + T('cashier.storage.status', null, '状态') + '</span><b style="color:#2563eb;">' + T('cashier.storage.stored', null, '在存') + '</b></div>') +
            (rec.remark ? '<div class="vch-row"><span>' + T('cashier.storage.remarkLabel', null, '备注') + '</span><b>' + esc(rec.remark) + '</b></div>' : '');
        $('voucherModal').hidden = false;
    }

    function printVoucher() {
        var rec = state.voucher;
        if (!rec) return;
        printVoucherReceipt({
            items: [{ voucherNo: rec.voucherNo, productName: rec.productName + (rec.spec ? '（' + rec.spec + '）' : ''), qty: rec.quantity }],
            name: rec.memberName, phone: rec.memberPhone,
            location: rec.location, remark: rec.remark,
            storedAt: rec.storedAtFull,
            pickedAt: rec.pickedAtFull
        });
    }

    // 组装寄存凭证小票并送小票机（复用 printReceipt 通道）
    // 注意：C# JsonOpts 是 CamelCase 命名策略，字段必须小写驼峰（与 pay.js buildReceipt 一致），
    // 大写（ShopName/Name…）绑不上会打出空白小票。
    function printVoucherReceipt(r, silent) {
        state.printSilent = !!silent;
        var shop = {};
        try { shop = JSON.parse(localStorage.getItem('shopInfo') || '{}'); } catch (e) { }
        var items = (r.items || []).map(function (it) {
            return { name: it.productName || it.name || '', spec: it.spec || '', price: 0, qty: Number(it.qty) || 1 };
        });
        var voucherNos = (r.items || []).map(function (it) { return it.voucherNo; }).join(' / ');
        var remark = T('cashier.storage.receiptRemark', {
            location: r.location || '',
            picked: r.pickedAt ? T('cashier.storage.receiptPicked', { time: r.pickedAt }, ' · 取出时间：' + r.pickedAt) : '',
            remark: r.remark ? T('cashier.storage.receiptNote', { remark: r.remark }, ' · 备注：' + r.remark) : ''
        }, '存放位置：' + (r.location || '') + ' · 取件请出示凭证号');
        var receipt = {
            docType: 'storage',   // 前台单据开关：寄存单（订金收据同样归入此项）
            shopName: shop.shopName || shop.name || '',
            title: T('cashier.storage.receiptTitle', null, '商品寄存凭证'),
            orderNo: voucherNos,
            memberName: r.name || '',
            memberPhone: r.phone || '',
            operator: operatorName(),
            openTime: r.storedAt || '',
            remark: remark,
            items: items,
            totalAmount: 0
        };
        App.post({ action: 'printReceipt', data: receipt });
    }

    function onPrintReceiptResult(d) {
        d = d || {};
        var silent = state.printSilent;
        state.printSilent = false;
        if (d.code === 'E_FRONT_DOC_DISABLED') {
            // 门店关闭寄存单属于配置跳过：自动打印不弹错误；手动打印给明确提示。
            console.info('[print] 前台单据未开启，已按门店配置跳过', 'code=' + d.code, 'docType=storage');
            if (!silent) App.toast(T('cashier.storage.frontDocDisabled', null, '门店未开启寄存单，本次未打印'), 'warn', 3500);
        } else if (d.success) {
            if (!silent) App.toast(T('cashier.storage.printSent', {
                printer: d.printer ? T('cashier.storage.printPrinter', { printer: d.printer }, '（' + d.printer + '）') : ''
            }, '凭证已发送到打印机' + (d.printer ? '（' + d.printer + '）' : '')), 'success');
        } else {
            App.toast(T('cashier.storage.printFailed', {
                message: d.message || T('cashier.storage.unknownError', null, '未知错误')
            }, '凭证打印失败：' + (d.message || '未知错误')), 'error', 3500);
        }
    }

    // ===================== 会员选择 =====================
    function openMemberPicker() {
        $('memberKeyword').value = '';
        $('memberResults').innerHTML = '<div class="empty-tip">' +
            T('cashier.storage.memberSearchHint', null, '输入手机号后查询本店会员') + '</div>';
        $('memberModal').hidden = false;
        setTimeout(function () { $('memberKeyword').focus(); }, 50);
        state.pickingFor = document.getElementById('regModal').hidden === false ? 'reg' : 'form';
    }

    function lookupMember() {
        var kw = $('memberKeyword').value.trim();
        if (!kw) { App.toast(T('cashier.storage.phoneRequired', null, '请输入手机号'), 'warn'); return; }
        $('memberResults').innerHTML = '<div class="empty-tip">' + T('cashier.storage.searching', null, '查询中…') + '</div>';
        App.post({ action: 'memberLookup', data: { phone: kw } });
    }

    function onMemberLookup(d) {
        var box = $('memberResults');
        var members = (d && d.members) || [];
        if (!members.length) {
            box.innerHTML = '<div class="empty-tip">' +
                T('cashier.storage.memberNotFound', null, '未找到会员，可切换「手动登记」') + '</div>';
            return;
        }
        box.innerHTML = members.map(function (m, i) {
            return '<div class="member-row" onclick="chooseMember(' + i + ')">' +
                '<div class="avatar">' + esc((m.name || '客').charAt(0)) + '</div>' +
                '<div class="member-info"><div class="member-name">' + esc(m.name) + '</div>' +
                '<div class="member-phone">' + esc(m.phone) + ' · ' + esc(m.cardNo || '') + '</div></div>' +
                '<div class="member-level">' + esc(m.level || '') + '</div></div>';
        }).join('');
        state.lookupResult = members;
    }

    function chooseMember(i) {
        var m = (state.lookupResult || [])[i];
        if (!m) return;
        var member = { id: m.id, name: m.name, phone: m.phone, level: m.level };
        if (state.pickingFor === 'reg') {
            state.regMember = member;
            fillMemberCard('r', member);
        } else {
            state.member = member;
            fillMemberCard('m', member);
        }
        closeModal('memberModal');
    }

    // ===================== 柜位 / 设置 =====================
    function onLocationsResult(d) {
        if (!d || !d.success) return;
        state.locations = (d.data && d.data.locations) || [];
        fillLocationSelect('fLocation');
        fillLocationSelect('rLocation');
    }

    function fillLocationSelect(id) {
        var sel = $(id);
        var cur = sel.value;
        sel.innerHTML = state.locations.map(function (l) {
            return '<option value="' + esc(l) + '">' + esc(l) + '</option>';
        }).join('');
        if (cur && state.locations.indexOf(cur) > -1) sel.value = cur;
    }

    function openSettings() {
        $('locText').value = state.locations.join('\n');
        $('settingsModal').hidden = false;
    }

    function saveLocations() {
        var locs = $('locText').value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
        if (!locs.length) { App.toast(T('cashier.storage.locationRequiredSetting', null, '请至少保留一个存放位置'), 'warn'); return; }
        App.post({
            action: 'storageLocations',
            data: { locations: locs, operatorNo: operatorNo(), device: deviceName() }
        });
    }

    function onLocationsSaved(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.settings.saveFailed', null, '保存失败'), 'error'); return; }
        state.locations = (d.data && d.data.locations) || [];
        fillLocationSelect('fLocation');
        fillLocationSelect('rLocation');
        closeModal('settingsModal');
        App.toast(T('cashier.storage.settingsSaved', null, '柜位设置已保存'), 'success');
    }

    // ===================== 公共 =====================
    function closeModal(id) { $(id).hidden = true; }
    function maskClose(e, id) { if (e.target.classList.contains('modal-mask')) closeModal(id); }
    function goBack() { App.back(); }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data;
        if (!msg || !msg.action) return;
        if (msg.action === 'storageListResult') onListResult(msg.data || {});
        else if (msg.action === 'storageSaveResult') {
            if (state._savingFromModal) onSaveFromModal(msg.data || {});
            else onSaveResult(msg.data || {});
        }
        else if (msg.action === 'storagePickResult') onPickResult(msg.data || {});
        else if (msg.action === 'stockProductsResult') onStockProducts(msg.data || {});
        else if (msg.action === 'storageLocationsResult') {
            // 保存与读取共用回执：带 locations 入参的保存请求由 saveLocations 发起，
            // 这里按弹窗开合区分——弹窗开着即保存回执
            if (!$('settingsModal').hidden) onLocationsSaved(msg.data || {});
            else onLocationsResult(msg.data || {});
        }
        else if (msg.action === 'memberLookupResult') onMemberLookup(msg.data || {});
        else if (msg.action === 'printReceiptResult') onPrintReceiptResult(msg.data || {});
    });

    // 商品库建议（登记弹窗搜索）
    $('regSearch').addEventListener('input', function () {
        clearTimeout(state.suggestTimer);
        var kw = this.value.trim();
        if (!kw) { $('prodSuggest').hidden = true; return; }
        state.suggestTimer = setTimeout(function () { loadProducts(kw); }, 250);
    });

    function loadProducts(kw) {
        if (state.products) { renderSuggest(kw); return; }
        App.post({ action: 'stockProducts', data: {} });
        state._pendingKw = kw;
    }

    function onStockProducts(d) {
        if (state.products) return;   // 只装一次
        var list = (d && d.data && (d.data.list || d.data.products)) || (d && d.data) || [];
        if (!Array.isArray(list)) list = [];
        state.products = list.map(function (p) { return { name: p.name || p.Name || '', unit: p.unit || p.Unit || '件' }; });
        if (state._pendingKw) { renderSuggest(state._pendingKw); state._pendingKw = null; }
    }

    function renderSuggest(kw) {
        var box = $('prodSuggest');
        var hits = state.products.filter(function (p) { return p.name.indexOf(kw) > -1; }).slice(0, 6);
        if (!hits.length) { box.hidden = true; return; }
        box.innerHTML = hits.map(function (p) {
            return '<div class="suggest-item" onclick="regAddSuggest(\'' + esc(p.name).replace(/'/g, "\\'") + '\',\'' + esc(p.unit) + '\')">' +
                esc(p.name) + '</div>';
        }).join('');
        box.hidden = false;
    }

    function regAddSuggest(name, unit) {
        regAddLine(name, '', 1, unit || '件');
        $('regSearch').value = '';
        $('prodSuggest').hidden = true;
    }

    window.setMode = setMode;
    window.openMemberPicker = openMemberPicker;
    window.lookupMember = lookupMember;
    window.chooseMember = chooseMember;
    window.openRegister = openRegister;
    window.regSetMode = regSetMode;
    window.regAddLine = regAddLine;
    window.regAddFromSearch = regAddFromSearch;
    window.regAddSuggest = regAddSuggest;
    window.regDelLine = regDelLine;
    window.regQty = regQty;
    window.regEdit = regEdit;
    window.submitRegister = submitRegister;
    window.submitStorage = submitStorage;
    window.pickItem = pickItem;
    window.viewVoucher = viewVoucher;
    window.printVoucher = printVoucher;
    window.openScanPick = openScanPick;
    window.submitScan = submitScan;
    window.openSettings = openSettings;
    window.saveLocations = saveLocations;
    window.turnPage = turnPage;
    window.closeModal = closeModal;
    window.maskClose = maskClose;
    window.goBack = goBack;
})();
