/**
 * call.js — 收银端「叫号取餐」（设计稿 17）
 *
 * 数据通道（C# 透传 pickup-*，回执 data = {success,message,data}）：
 *   列表   App.post({action:'loadPickups', data:{page,pageSize}}) → pickupListResult
 *          data:{calling:{...}|null,
 *                queue:{list,total,page,pageSize,pages},
 *                summary:{servedCount,waitingCount,avgWaitSec,callingNotTaken,businessHours},
 *                recent:[...]}
 *   出餐   App.post({action:'pickupCook',   data:{id,...}}) → pickupCookResult
 *   叫号   App.post({action:'pickupCall',   data:{id,...}}) → pickupCallResult（data=更新后的行）
 *   取餐   App.post({action:'pickupServe',  data:{id,...}}) → pickupServeResult
 *   播报   App.post({action:'pickupSpeak',  data:{text}})   （C# 本地 SAPI 语音，无回执）
 *
 * 业务规则：只有收银点餐（快餐自取）进入叫号队列，使用 B 号段；桌台点餐不进入叫号。
 * 队列每页 10 条分页；状态流转 制作中 →(出餐)→ 待叫号 →(叫号)→ 已叫号 →(取餐)→ 已取餐。
 */
(function () {
    'use strict';

    var state = {
        calling: null,
        queue: [], page: 1, pages: 1, total: 0,
        summary: {}, recent: []
    };

    function $(id) { return document.getElementById(id); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function operatorNo() { return App.operatorNo ? App.operatorNo() : ''; }
    function operatorName() { return App.operatorName ? App.operatorName() : ''; }
    function deviceName() { return App.deviceName ? App.deviceName() : ''; }

    function fmtWait(sec) {
        sec = Math.max(0, Number(sec) || 0);
        if (sec < 60) return T('cashier.call.seconds', { count: sec }, sec + ' 秒');
        var m = Math.floor(sec / 60), s = sec % 60;
        if (m < 60) return T('cashier.call.minutes', { count: m }, m + ' 分') + (s > 0
            ? ' ' + T('cashier.call.seconds', { count: s }, s + ' 秒') : '');
        return T('cashier.call.hoursMinutes', { hours: Math.floor(m / 60), minutes: m % 60 },
            Math.floor(m / 60) + ' 小时 ' + (m % 60) + ' 分');
    }
    function fmtAvg(sec) {
        sec = Math.round(Number(sec) || 0);
        if (sec <= 0) return '—';
        var n = (sec / 60).toFixed(1).replace(/\.0$/, '');
        return T('cashier.call.minuteShort', { count: n }, n + ' 分钟');
    }

    // ===================== 启动 =====================
    window.addEventListener('DOMContentLoaded', function () {
        renderVoiceBtn();
        load();
        // 队列自动刷新：30 秒一轮（等待时长在涨，需要重算）
        setInterval(function () { if (!$('settingsModal').hidden) return; load(true); }, 30000);
    });

    function load(keepPage) {
        if (!keepPage) state.page = 1;
        App.post({
            action: 'loadPickups',
            data: { page: state.page, pageSize: 10, operatorNo: operatorNo(), operatorName: operatorName(), device: deviceName() }
        });
    }

    // ===================== 渲染 =====================
    function onData(d) {
        if (!d || !d.success) {
            $('queueGrid').innerHTML = '<div class="empty-tip">' +
                T('cashier.call.loadFailed', { message: esc(d && d.message) }, '加载失败：' + (d && d.message || '')) + '</div>';
            return;
        }
        var r = d.data || {};
        state.calling = r.calling || null;
        state.queue = (r.queue && r.queue.list) || [];
        state.total = (r.queue && r.queue.total) || 0;
        state.pages = (r.queue && r.queue.pages) || 1;
        if (r.queue && r.queue.page) state.page = Number(r.queue.page) || 1;
        state.summary = r.summary || {};
        state.recent = r.recent || [];
        renderCalling();
        renderQueue();
        renderPager();
        renderSide();
    }

    function srcLine(q) {
        return esc(q.source) + ' · ' + esc(q.tableDisp);
    }

    function renderCalling() {
        var c = state.calling;
        var card = $('callingCard');
        if (!c) {
            card.classList.add('idle');
            $('callLabel').textContent = T('cashier.call.noCalling', null, '暂无叫号');
            $('callingNo').textContent = '—';
            $('callingMeta').textContent = T('cashier.call.idleHint', null, '队列空闲 · 点击下方队列卡片开始叫号');
            $('callingActions').hidden = true;
            return;
        }
        card.classList.remove('idle');
        $('callLabel').textContent = T('cashier.call.calling', null, '正在叫号') +
            (c.callCount > 1 ? ' · ' + T('cashier.call.calledTimes', { count: c.callCount - 1 },
                '已重复 ' + (c.callCount - 1) + ' 次') : '');
        $('callingNo').textContent = c.pickupNo;
        $('callingMeta').textContent = srcLine(c) +
            (c.cookedAt ? ' · ' + T('cashier.call.cookedAt', { time: c.cookedAt }, '出餐于 ' + c.cookedAt) : '') +
            ' · ' + T('cashier.call.waited', { time: fmtWait(c.waitSec) }, '已等待 ' + fmtWait(c.waitSec));
        $('callingActions').hidden = false;
    }

    function renderQueue() {
        var grid = $('queueGrid');
        if (!state.queue.length) {
            grid.innerHTML = '<div class="empty-tip" style="grid-column:1/-1;">' +
                T('cashier.call.noOrders', null, '暂无待取餐订单') + '</div>';
            return;
        }
        grid.innerHTML = state.queue.map(function (q) {
            var cls = q.status === '已叫号' ? 'called' : (q.status === '待叫号' ? 'ready' : 'making');
            var tag, wait = '';
            if (q.status === '已叫号') {
                tag = T('cashier.call.statusCalled', null, '已叫号') +
                    (q.callCount > 1 ? ' ' + T('cashier.call.statusCalledCount', { count: q.callCount }, q.callCount + ' 次') : '') +
                    ' · ' + T('cashier.call.statusWaitingPickup', null, '待取餐');
                wait = '<div class="queue-wait">' + T('cashier.call.waited', { time: fmtWait(q.waitSec) },
                    '已等待 ' + fmtWait(q.waitSec)) + '</div>';
            } else if (q.status === '待叫号') {
                tag = T('cashier.call.statusReady', null, '已出餐 · 待叫号');
            } else {
                tag = T('cashier.call.statusMaking', null, '后厨制作中');
            }
            return '<div class="queue-card ' + cls + ' clickable" onclick="onCardClick(' + q.id + ')">' +
                '<div class="queue-no">' + esc(q.pickupNo) + '</div>' +
                '<div class="queue-meta">' + srcLine(q) + '</div>' +
                '<span class="queue-tag ' + cls + '">' + tag + '</span>' + wait + '</div>';
        }).join('');
        $('qBadge').textContent = T('cashier.call.orderCount', { count: state.total }, state.total + ' 单');
    }

    function pageNumbers(pages, cur) {
        var nums = [], i;
        if (pages <= 7) {
            for (i = 1; i <= pages; i++) nums.push(i);
        } else {
            nums.push(1);
            var start = Math.max(2, cur - 2), end = Math.min(pages - 1, cur + 2);
            if (start > 2) nums.push('...');
            for (i = start; i <= end; i++) nums.push(i);
            if (end < pages - 1) nums.push('...');
            nums.push(pages);
        }
        return nums.map(function (n) {
            if (n === '...') return '<span class="pg-dots">···</span>';
            return '<button class="pg-num' + (n === cur ? ' active' : '') + '" onclick="goPage(' + n + ')">' + n + '</button>';
        }).join('');
    }

    function renderPager() {
        var p = $('pager');
        if (state.pages <= 1) { p.hidden = true; return; }
        p.hidden = false;
        $('pgInfo').textContent = T('cashier.call.pageInfo', {
            total: state.total, page: state.page, pages: state.pages
        }, '共 ' + state.total + ' 条 · 每页 10 条 · ' + state.page + ' / ' + state.pages);
        $('pgPrev').disabled = state.page <= 1;
        $('pgNext').disabled = state.page >= state.pages;
        $('pgNums').innerHTML = pageNumbers(state.pages, state.page);
    }

    function renderSide() {
        var s = state.summary;
        $('sumWaiting').textContent = s.waitingCount || 0;
        $('sumAvg').textContent = fmtAvg(s.avgWaitSec);
        $('bizHours').textContent = T('cashier.call.businessHours', { hours: s.businessHours || '—' },
            '营业时间 ' + (s.businessHours || '—'));
        var countText = function (n) { return T('cashier.call.orderCount', { count: n || 0 }, (n || 0) + ' 单'); };
        $('todayPicked').textContent = countText(s.servedCount);
        $('todayWaiting').textContent = countText(s.waitingCount);
        $('todayAvg').textContent = fmtAvg(s.avgWaitSec);
        $('todayCalling').textContent = countText(s.callingNotTaken);

        $('recentList').innerHTML = (state.recent.length)
            ? state.recent.map(function (q) {
                return '<div class="recent-item">' +
                    '<div class="recent-no">' + esc(q.pickupNo) + '</div>' +
                    '<div class="recent-info"><div class="recent-title">' + srcLine(q) + '</div>' +
                    '<div class="recent-meta">' + esc(q.servedAt) + ' · ' +
                    T('cashier.call.waited', { time: fmtWait(q.waitSec) }, '已等待 ' + fmtWait(q.waitSec)) + '</div></div></div>';
            }).join('')
            : '<div class="recent-meta">' + T('cashier.call.noRecent', null, '今天还没有取餐记录') + '</div>';
    }

    // ===================== 操作 =====================
    window.onCardClick = function (id) {
        var q = state.queue.filter(function (x) { return x.id === id; })[0];
        if (!q) return;
        if (q.status === '制作中') {
            if (App.confirm(T('cashier.call.confirmCook', {
                number: q.pickupNo, source: q.source, table: q.tableDisp
            }, q.pickupNo + '（' + q.source + ' · ' + q.tableDisp + '）已做好，标记出餐？'))) doCook(id);
        } else if (q.status === '待叫号') {
            doCall(id);
        } else if (q.status === '已叫号') {
            doCall(id);   // 重复叫号
        }
    };

    function doCook(id) {
        App.post({ action: 'pickupCook', data: { id: id, operatorNo: operatorNo(), operatorName: operatorName(), device: deviceName() } });
    }

    function doCall(id) {
        App.post({ action: 'pickupCall', data: { id: id, operatorNo: operatorNo(), operatorName: operatorName(), device: deviceName() } });
    }

    window.recallCurrent = function () {
        if (state.calling) doCall(state.calling.id);
    };

    window.serveCurrent = function () {
        if (state.calling) {
            App.post({ action: 'pickupServe', data: { id: state.calling.id, operatorNo: operatorNo(), operatorName: operatorName(), device: deviceName() } });
        }
    };

    // ===================== 分页 =====================
    window.goPage = function (n) {
        n = Number(n) || 1;
        if (n < 1 || n > state.pages || n === state.page) return;
        state.page = n;
        App.post({ action: 'loadPickups', data: { page: state.page, pageSize: 10 } });
    };

    window.turnPage = function (delta) {
        var next = state.page + delta;
        if (next < 1 || next > state.pages) return;
        goPage(next);
    };

    // ===================== 语音播报 =====================
    function voiceOn() {
        try { return localStorage.getItem('callVoice') !== '0'; } catch (e) { return true; }
    }

    function renderVoiceBtn() {
        var b = $('voiceBtn');
        if (voiceOn()) {
            b.innerHTML = '🔊 ' + T('cashier.call.voiceOn', null, '语音播报 已开启');
            b.style.color = '#1677ff';
            b.style.borderColor = '#91caff';
            b.style.background = '#e6f0ff';
        } else {
            b.innerHTML = '🔇 ' + T('cashier.call.voiceOff', null, '语音播报 已关闭');
            b.style.color = '#999';
            b.style.borderColor = '#d9d9d9';
            b.style.background = 'white';
        }
    }

    window.toggleVoice = function () {
        try { localStorage.setItem('callVoice', voiceOn() ? '0' : '1'); } catch (e) { }
        renderVoiceBtn();
        App.toast(voiceOn()
            ? T('cashier.call.voiceEnabled', null, '语音播报已开启')
            : T('cashier.call.voiceDisabled', null, '语音播报已关闭'), 'info');
    };

    function speak(q) {
        if (!voiceOn() || !q) return;
        // A-018 → 「请A018号顾客到取餐口取餐」
        var no = String(q.pickupNo || '').replace('-', '');
        App.post({ action: 'pickupSpeak', data: {
            text: T('cashier.call.announcement', { number: no }, '请' + no + '号顾客到取餐口取餐')
        } });
    }

    window.testVoice = function () {
        App.post({ action: 'pickupSpeak', data: {
            text: T('cashier.call.announcement', { number: 'A018' }, '请A018号顾客到取餐口取餐')
        } });
        App.toast(T('cashier.call.testingSpeech', null, '正在试听播报'), 'info');
    };

    // ===================== 设置弹窗 =====================
    window.openSettings = function () {
        $('voiceSwitch').checked = voiceOn();
        $('setHours').textContent = T('cashier.call.businessHours', { hours: state.summary.businessHours || '—' },
            '营业时间 ' + (state.summary.businessHours || '—'));
        $('settingsModal').hidden = false;
    };

    window.onVoiceSwitch = function (checked) {
        try { localStorage.setItem('callVoice', checked ? '1' : '0'); } catch (e) { }
        renderVoiceBtn();
    };

    // ===================== 公共 =====================
    function closeModal(id) { $(id).hidden = true; }
    window.closeModal = closeModal;
    function maskClose(e, id) { if (e.target.classList.contains('modal-mask')) closeModal(id); }
    window.maskClose = maskClose;
    function goBack() { App.back(); }
    window.goBack = goBack;

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event && event.data;
        if (!msg || !msg.action) return;
        if (msg.action === 'pickupListResult') {
            onData(msg.data || {});
        } else if (msg.action === 'pickupCookResult') {
            var c = msg.data || {};
            if (c.success) { App.toast(T('cashier.call.cookSuccess', null, '已出餐，等待叫号'), 'success'); load(true); }
            else App.toast(c.message || T('cashier.call.cookFailed', null, '出餐失败'), 'error');
        } else if (msg.action === 'pickupCallResult') {
            var k = msg.data || {};
            if (k.success) {
                App.toast(T('cashier.call.callSuccess', { number: k.data && k.data.pickupNo || '' },
                    '已叫号 ' + (k.data && k.data.pickupNo || '')), 'success');
                speak(k.data);
                load(true);
            } else App.toast(k.message || T('cashier.call.callFailed', null, '叫号失败'), 'error');
        } else if (msg.action === 'pickupServeResult') {
            var s = msg.data || {};
            if (s.success) { App.toast(T('cashier.call.serveSuccess', null, '顾客已取餐，辛苦了～'), 'success'); load(true); }
            else App.toast(s.message || T('cashier.call.operationFailed', null, '操作失败'), 'error');
        }
    });
})();
