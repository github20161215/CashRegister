/**
 * reserve.js — 收银端「桌台预订 · 付定金」（设计稿 46）
 *
 * 数据通道（C# 透传 reservation-*）：
 *   桌台   App.post({action:'loadReserveTables', data:{date,meal}}) → reserveTablesResult
 *          data:{date,meal,dateCounts:{'YYYY-MM-DD':n},areas:[{area,tables:[{id,tableNo,area,people,tableType,
 *                bookable,status(可订|已预订|用餐中),customerName,bookTime,depositNo,depositAmount,guestCount}]}]}
 *   保存   App.post({action:'saveReservation', data:{...}}) → reservationSaveResult（data 含 depositNo）
 *   定金收据：复用 printReceipt（字段必须小写驼峰，见 ReceiptDto / pay.js buildReceipt）
 */
(function () {
    'use strict';

    var MEAL_TIMES = {
        '午餐': ['11:00', '11:30', '12:00', '12:30', '13:00', '13:30', '14:00'],
        '晚餐': ['17:00', '17:30', '18:00', '18:30', '19:00', '19:30', '20:00', '20:30', '21:00']
    };

    var state = {
        date: today(),
        meal: '晚餐',
        time: '18:30',
        areas: [],
        area: '',            // 当前区域筛选（''=全部）
        selected: null,      // 选中的桌台 card
        amount: 200,
        keep: '30分钟',
        pay: '扫码支付',
        dates: []            // 日期卡片 [dateStr, label, weekday, count]
    };

    function $(id) { return document.getElementById(id); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function fmtMoney(n) { return '¥' + (Number(n) || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function operatorNo() { return App.operatorNo ? App.operatorNo() : ''; }
    function operatorName() { return App.operatorName ? App.operatorName() : ''; }
    function deviceName() { return App.deviceName ? App.deviceName() : ''; }
    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }
    function pad(n) { return n < 10 ? '0' + n : '' + n; }
    function addDays(dateStr, n) {
        var d = new Date(dateStr + 'T00:00:00');
        d.setDate(d.getDate() + n);
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }
    var WEEK = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'];

    // ===================== 启动 =====================
    window.addEventListener('DOMContentLoaded', function () {
        buildDates();
        renderDateCards();
        bindMealTabs();
        bindChips('keepChips', function (v) { state.keep = v; });
        bindChips('amtChips', function (v) { state.amount = Number(v); syncDepositBtn(); });
        bindChips('payChips', function (v) { state.pay = v; });
        $('rAmtCustom').addEventListener('input', function () {
            var v = Math.max(0, Number(this.value) || 0);
            state.amount = v;
            setActiveChip('amtChips', v === 0 ? '0' : '');
            syncDepositBtn();
        });
        $('timeGrid').addEventListener('click', function (e) {
            var btn = e.target.closest('.time-chip');
            if (!btn) return;
            state.time = btn.dataset.t;
            document.querySelectorAll('#timeGrid .time-chip').forEach(function (b) {
                b.classList.toggle('active', b === btn);
            });
            syncWhen();
        });
        loadTables();
    });

    function buildDates() {
        var base = today();
        state.dates = [0, 1, 2].map(function (i) {
            var d = addDays(base, i);
            var dt = new Date(d + 'T00:00:00');
            var label = T(i === 0 ? 'cashier.reserve.today' : i === 1 ? 'cashier.reserve.tomorrow' : 'cashier.reserve.dayAfter',
                null, i === 0 ? '今天' : i === 1 ? '明天' : '后天');
            return { date: d, prefix: label, rest: d.slice(5).replace('-', '-') + ' ' + WEEK[dt.getDay()], count: -1 };
        });
    }

    function loadTables() {
        App.post({ action: 'loadReserveTables', data: { date: state.date, meal: state.meal } });
    }

    // ===================== ① 日期 / 餐段 / 时间 =====================
    function renderDateCards() {
        $('dateList').innerHTML = state.dates.map(function (d, i) {
            var active = d.date === state.date;
            var badge = d.count < 0 ? '' : T('cashier.reserve.bookedCount', { count: d.count }, '已订 ' + d.count + ' 桌');
            return '<div class="date-card' + (active ? ' active' : '') + '" onclick="pickDay(' + i + ')">' +
                '<span class="d-main">' + esc(d.prefix) + '<small>' + d.rest + '</small></span>' +
                '<span class="d-badge' + (d.count > 0 ? ' has' : '') + '">' + badge + '</span></div>';
        }).join('');
    }

    window.pickDay = function (i) {
        var d = state.dates[i];
        if (!d || d.date === state.date) return;
        state.date = d.date;
        state.selected = null;
        renderDateCards();
        syncWhen();
        loadTables();
    };

    window.pickDate = function () {
        var ip = $('datePicker');
        ip.hidden = !ip.hidden;
        ip.value = state.date;
        if (!ip.hidden) ip.focus();
    };

    window.onPickDate = function (v) {
        if (!v) return;
        state.date = v;
        state.selected = null;
        // 自定义日期替换「后天」卡片
        var dt = new Date(v + 'T00:00:00');
        var base = today();
        var idx = v === addDays(base, 0) ? 0 : v === addDays(base, 1) ? 1 : v === addDays(base, 2) ? 2 : -1;
        if (idx === -1) {
            var dt = new Date(v + 'T00:00:00');
            state.dates[2] = { date: v, prefix: v.slice(5).replace('-', '-'), rest: WEEK[dt.getDay()], count: -1 };
        }
        renderDateCards();
        syncWhen();
        loadTables();
        $('datePicker').hidden = true;
    };

    function bindMealTabs() {
        document.querySelectorAll('#mealTabs .meal-tab').forEach(function (tab) {
            tab.onclick = function () {
                document.querySelectorAll('#mealTabs .meal-tab').forEach(function (t) { t.classList.remove('active'); });
                tab.classList.add('active');
                state.meal = tab.dataset.meal;
                var times = MEAL_TIMES[state.meal];
                if (times.indexOf(state.time) < 0) state.time = state.meal === '午餐' ? '12:00' : '18:30';
                state.selected = null;
                renderTimes();
                syncWhen();
                loadTables();
            };
        });
        renderTimes();
    }

    function renderTimes() {
        $('timeGrid').innerHTML = MEAL_TIMES[state.meal].map(function (t) {
            return '<button class="time-chip' + (t === state.time ? ' active' : '') + '" data-t="' + t + '">' + t + '</button>';
        }).join('');
    }

    function bindChips(boxId, cb) {
        var box = $(boxId);
        box.addEventListener('click', function (e) {
            var btn = e.target.closest('.chip');
            if (!btn) return;
            setActiveChip(boxId, btn.dataset.v);
            cb(btn.dataset.v);
        });
    }

    function setActiveChip(boxId, v) {
        document.querySelectorAll('#' + boxId + ' .chip').forEach(function (b) {
            b.classList.toggle('active', b.dataset.v === v);
        });
    }

    function syncWhen() {
        $('rWhen').textContent = T('cashier.reserve.when', {
            date: state.date,
            weekday: WEEK[new Date(state.date + 'T00:00:00').getDay()],
            time: state.time,
            meal: state.meal === '午餐' ? T('cashier.reserve.lunch', null, '午餐 11-14')
                : T('cashier.reserve.dinner', null, '晚餐 17-21')
        }, state.date + '（' + WEEK[new Date(state.date + 'T00:00:00').getDay()] + '）' + state.time + ' · ' + state.meal);
    }

    function syncDepositBtn() {
        var btn = $('btnDeposit');
        btn.textContent = state.amount > 0
            ? '💳 ' + T('cashier.reserve.collectDeposit', { amount: fmtMoney(state.amount) },
                '收定金 ' + fmtMoney(state.amount) + ' 并锁台')
            : '💳 ' + T('cashier.reserve.registerLock', null, '登记并锁台（未收定金）');
    }

    // ===================== ② 桌台 =====================
    function onTablesResult(d) {
        if (!d || !d.success) {
            $('tableGrid').innerHTML = '<div class="col-sub">' +
                T('cashier.reserve.loadFailed', { message: esc(d && d.message) }, '加载失败：' + (d && d.message || '')) + '</div>';
            return;
        }
        var r = d.data || {};
        state.areas = r.areas || [];
        var dc = r.dateCounts || {};
        state.dates.forEach(function (dt) {
            if (dt.date === state.date) dt.count = dc[state.date] || 0;
            else if (dc[dt.date] !== undefined) dt.count = dc[dt.date];
        });
        renderDateCards();

        // 今日收取订金（顶栏）：暂以预订列表页为准，这里展示今日在订桌数
        var todayCount = dc[today()] || 0;
        $('sumBooked').textContent = todayCount;

        // 区域 tabs
        var areas = state.areas.map(function (a) { return a.area; });
        if (areas.indexOf(state.area) < 0) state.area = areas[0] || '';
        $('areaTabs').innerHTML = areas.map(function (a) {
            return '<button class="area-tab' + (a === state.area ? ' active' : '') + '" onclick="pickArea(\'' + esc(a) + '\')">' + esc(a) + '</button>';
        }).join('');

        renderTables();
        if (state.selected) {
            // 保存后刷新，重新指向同 id 桌台
            var all = [];
            state.areas.forEach(function (a) { all = all.concat(a.tables); });
            state.selected = all.filter(function (t) { return t.id === state.selected.id; })[0] || null;
            renderTables();
        }
    }

    window.pickArea = function (a) {
        state.area = a;
        document.querySelectorAll('#areaTabs .area-tab').forEach(function (b) {
            b.classList.toggle('active', b.dataset.a === a);
        });
        renderTables();
    };

    function renderTables() {
        var area = state.areas.filter(function (a) { return a.area === state.area; })[0];
        var tables = area ? area.tables : [];
        $('tableHint').textContent = T('cashier.reserve.tableHint', {
            date: state.date,
            meal: state.meal === '午餐' ? T('cashier.reserve.lunch', null, '午餐')
                : T('cashier.reserve.dinner', null, '晚餐')
        }, state.date + ' · ' + state.meal + ' · 黄 = 已预订 · 蓝 = 用餐中 · 灰 = 可订');
        $('tableGrid').innerHTML = tables.map(function (t) {
            var cls = 'tcard';
            var stateTxt = '';
            var line = '';
            if (t.status === '已预订') {
                cls += ' reserved disabled';
                stateTxt = '<div class="t-state reserved">' + T('cashier.reserve.reservedLocked', null, '已预订 · 不可订') + '</div>';
                line = '<div class="t-line">' + esc(t.customerName) + ' · ' + esc(t.bookTime) +
                    (t.depositAmount > 0 ? ' · ' + T('cashier.reserve.depositAmount', null, '定金') + ' ' + fmtMoney(t.depositAmount) : '') + '</div>';
            } else if (t.status === '用餐中') {
                cls += ' busy disabled';
                stateTxt = '<div class="t-state busy">' + T('cashier.reserve.busyLocked', null, '用餐中 · 不可订') + '</div>';
                line = '<div class="t-line">' + T('cashier.reserve.busyHint', null, '用餐中 · 结束后可订其它时段') + '</div>';
            } else {
                var sel = state.selected && state.selected.id === t.id;
                if (sel) cls += ' selected';
                stateTxt = '<div class="t-state">' + (t.bookable
                    ? (sel ? T('cashier.reserve.selectedAvailable', null, '已选中 · 该时段可订')
                        : T('cashier.reserve.available', null, '该时段可订'))
                    : T('cashier.reserve.notBookable', null, '该桌不开放预订')) + '</div>';
                line = sel ? '<div class="t-line">' + esc(state.selected.customerName || '—') + '</div>' : '<div class="t-line">—</div>';
            }
            var cap = T('cashier.reserve.peopleType', { count: t.people, type: t.tableType || '' }, t.people + '人 ' + (t.tableType || ''));
            return '<div class="' + cls + '" onclick="pickTable(' + t.id + ')">' +
                '<div class="t-no">' + esc(t.tableNo) + '</div>' +
                '<div class="t-cap">' + esc(cap) + '</div>' +
                stateTxt + line + '</div>';
        }).join('');
    }

    window.pickTable = function (id) {
        var all = [];
        state.areas.forEach(function (a) { all = all.concat(a.tables); });
        var t = all.filter(function (x) { return x.id === id; })[0];
        if (!t) return;
        if (t.status !== '可订') {
            App.toast(t.status === '已预订'
                ? T('cashier.reserve.alreadyReserved', { name: t.customerName }, '该时段已被「' + t.customerName + '」预订')
                : T('cashier.reserve.diningNow', null, '该桌正在用餐中'), 'warn');
            return;
        }
        if (!t.bookable) { App.toast(T('cashier.reserve.notBookable', null, '该桌不开放预订'), 'warn'); return; }
        state.selected = t;
        renderTables();
        setTimeout(function () { $('rName').focus(); }, 30);
    };

    // ===================== ③ 提交 =====================
    window.submitReserve = function (onlyRegister) {
        var t = state.selected;
        if (!t) { App.toast(T('cashier.reserve.chooseTable', null, '请先在中间选择可订的桌台'), 'warn'); return; }
        var name = $('rName').value.trim();
        var phone = $('rPhone').value.trim();
        if (!name) { App.toast(T('cashier.reserve.nameRequired', null, '请填写客户姓名'), 'warn'); return; }
        if (!phone) { App.toast(T('cashier.reserve.phoneRequired', null, '请填写联系电话'), 'warn'); return; }

        var amount = onlyRegister ? 0 : Math.max(0, Number($('rAmtCustom').value) || state.amount || 0);
        if (onlyRegister) amount = 0;
        if (!onlyRegister && amount <= 0) {
            // 「仅登记」chip 或金额 0 → 同仅登记
            amount = 0;
        }

        var payload = {
            customerName: name,
            phone: phone,
            eventType: $('rEvent').value.trim(),
            tableId: t.id,
            tableNo: t.tableNo,
            guestCount: Math.max(0, parseInt($('rGuests').value, 10) || 0),
            bookDate: state.date,
            bookTime: state.time,
            meal: state.meal,
            keepMode: state.keep,
            depositAmount: amount,
            payMethod: amount > 0 ? state.pay : '',
            remark: $('rRemark').value.trim(),
            operatorNo: operatorNo(),
            operatorName: operatorName(),
            device: deviceName()
        };
        state._depositing = !onlyRegister && amount > 0;
        App.post({ action: 'saveReservation', data: payload });
    };

    function onSaveResult(d) {
        if (!d || !d.success) { App.toast((d && d.message) || T('cashier.reserve.reserveFailed', null, '预订失败'), 'error'); return; }
        var r = d.data || {};
        var amt = Number(r.depositAmount) || 0;
        App.toast(amt > 0
            ? T('cashier.reserve.depositSuccess', { amount: fmtMoney(amt), table: r.tableNo, number: r.depositNo },
                '已收定金 ' + fmtMoney(amt) + ' · ' + r.tableNo + ' 锁台，单号 ' + r.depositNo)
            : T('cashier.reserve.registeredSuccess', { table: r.tableNo, number: r.depositNo },
                '已登记 · ' + r.tableNo + ' 锁台，单号 ' + r.depositNo), 'success');

        if (state._depositing && amt > 0) printDepositReceipt(r);
        state._depositing = false;

        // 重置表单 + 刷新桌台
        $('rName').value = ''; $('rPhone').value = ''; $('rEvent').value = '';
        $('rGuests').value = ''; $('rRemark').value = ''; $('rAmtCustom').value = '';
        state.amount = 200; state.selected = null;
        setActiveChip('amtChips', '200');
        syncDepositBtn();
        loadTables();
    }

    // 定金收据（字段小写驼峰，与 pay.js buildReceipt 对齐）
    function printDepositReceipt(r) {
        var shop = {};
        try { shop = JSON.parse(localStorage.getItem('shopInfo') || '{}'); } catch (e) { }
        var when = (r.bookDate || '').slice(5).replace('-', '/') + ' ' + (r.bookTime || '');
        var receipt = {
            // 订金收据归入「寄存单」前台开关（需求未单列订金选项）。
            docType: 'deposit',
            shopName: shop.shopName || shop.name || '',
            title: T('cashier.reserve.receiptTitle', null, '订金收据'),
            orderNo: r.depositNo || '',
            memberName: r.customerName || '',
            memberPhone: r.phone || '',
            operator: operatorName(),
            openTime: r.bookDate || '',
            remark: T('cashier.reserve.receiptRemark', {
                table: r.tableNo || '', when: when, meal: r.meal || '', count: r.guestCount || 0
            }, '预订 ' + (r.tableNo || '') + ' · ' + when + ' · ' + (r.meal || '') + ' · ' + (r.guestCount || 0) + ' 人'),
            items: [{ name: T('cashier.reserve.receiptItem', { table: r.tableNo || '', when: when },
                '预订定金（' + (r.tableNo || '') + ' · ' + when + '）'), spec: '', price: Number(r.depositAmount) || 0, qty: 1 }],
            totalAmount: Number(r.depositAmount) || 0,
            payMethod: r.payMethod || ''
        };
        App.post({ action: 'printReceipt', data: receipt });
    }

    function onPrintReceiptResult(d) {
        d = d || {};
        if (d.code === 'E_FRONT_DOC_DISABLED') {
            // 预订成功后自动打印定金收据：门店关闭寄存单/定金收据属于配置跳过
            console.info('[print] 前台单据未开启，已按门店配置跳过', 'code=' + d.code, 'docType=deposit');
        } else if (d.success) {
            App.toast(T('cashier.reserve.receiptSent', null, '定金收据已发送到小票机'), 'success');
        } else {
            App.toast(d.message || T('cashier.reserve.receiptFailed', null, '定金收据打印失败'), 'error');
        }
    }

    window.goDeposit = function () { App.navTo ? App.navTo('deposit') : App.post({ action: 'navigate', page: 'deposit' }); };
    function goBack() { App.back(); }
    window.goBack = goBack;

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data;
        if (!msg || !msg.action) return;
        if (msg.action === 'reserveTablesResult') onTablesResult(msg.data || {});
        else if (msg.action === 'reservationSaveResult') onSaveResult(msg.data || {});
        else if (msg.action === 'printReceiptResult') onPrintReceiptResult(msg.data || {});
    });
})();
