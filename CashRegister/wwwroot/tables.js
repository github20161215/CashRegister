/**
 * tables.js — 收银端「桌台点餐（桌台图）」
 * 数据来自 C#：{action:'renderTables', data:{areas,list,summary,staff}}
 * 写操作：App.post({action:'openTable'|'saveTable'|'cleanTable'|'reserveTable'|'moveTable'|'mergeTable', data:{...}})
 *         C# 回执 {action:'tableActionResult', data:{success,message}} 并自动重推 renderTables
 */
(function () {
    // ===================== 页面状态 =====================
    var state = {
        areas: [],
        list: [],
        summary: { idle: 0, dining: 0, reserved: 0, cleaning: 0, disabled: 0 },
        staff: [],
        activeArea: '全部',
        mode: '',            // '' | merge-src | merge-dst | move-src | move-dst | reserve
        picked: null,        // 并台/换台的源桌
        resvChoice: null,    // 预约桌三选一当前桌
        addArea: '',
        addType: '方桌',
        ping: ''             // 桌台变更指纹（table-ping 返回，变化才拉全量）
    };
    var TABLE_TYPES = ['方桌', '圆桌', '卡座', '包间'];
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function typeName(type) {
        var keys = { '方桌': 'square', '圆桌': 'round', '卡座': 'booth', '包间': 'room' };
        return keys[type] ? T('cashier.tables.' + keys[type], null, type) : type;
    }

    // ===================== 初始化 =====================
    function boot() {
        bindEvents();
        App.post({ action: 'loadTables' });
        startAutoSync();
        if (App.onNetwork) {
            App.onNetwork(function (st, info) {
                var el = document.querySelector('.network-status');
                if (el && App.renderNetworkStatus) App.renderNetworkStatus(el, st, info);
            });
        }
    }

    /** 自动同步：顾客扫码下单 / 其它端开台清台后，桌台图无需手动刷新即可看到。
     *  1.5 秒轻量轮询 table-ping（只返回变更指纹，约 100 字节）；指纹变化才拉全量
     *  loadTables。弹窗打开中或并台/换台/预订选择模式下跳过，避免打断收银员操作。 */
    function startAutoSync() {
        if (!App.isWebView) return;
        setInterval(function () {
            if (document.hidden || state.mode) return;
            var ids = ['openMask', 'reserveMask', 'addMask'];
            for (var i = 0; i < ids.length; i++) {
                var m = document.getElementById(ids[i]);
                if (m && !m.hidden) return;
            }
            App.post({ action: 'tablePing' });
        }, 1500);
    }

    function bindEvents() {
        App.onMessage(function (event) {
            var msg = event.data || {};
            if (msg.action === 'renderTables') {
                state.ping = '';    // 全量已到手，等下一次 ping 重新记录指纹（防重复拉取）
                applyData(msg.data || {});
            } else if (msg.action === 'tablePingResult') {
                var fp = (msg.data && msg.data.success && msg.data.data && msg.data.data.fingerprint) || '';
                if (fp && state.ping && state.ping !== fp) {
                    App.post({ action: 'loadTables' });
                }
                if (fp) state.ping = fp;
            } else if (msg.action === 'tableActionResult') {
                var d = msg.data || {};
                App.toast(d.message || (d.success ? T('cashier.tables.operationSuccess', null, '操作成功')
                    : T('cashier.tables.operationFailed', null, '操作失败')),
                    d.success ? 'success' : 'error');
                // 开台成功 → 直接进点餐页（10 秒内有效，避免回执丢失后误判后续其它操作）
                var po = pendingOpen;
                pendingOpen = null;
                if (d.success && po && (Date.now() - po.at) < 10000) {
                    var pt = findTable(po.tableId);
                    if (pt) enterDiancan(pt, po.people);
                }
            } else if (msg.action === 'ordersResumeResult') {
                // 挂单取回成功 → 刷新桌台图（后端已把桌台恢复就餐中）
                var rd = msg.data || {};
                App.toast(rd.message || (rd.success ? T('cashier.tables.resumeSuccess', null, '已取回挂单')
                    : T('cashier.tables.resumeFailed', null, '取回失败')),
                    rd.success ? 'success' : 'error');
                if (rd.success) App.post({ action: 'loadTables', data: {} });
            }
        });

        // 添加桌台的区域/桌型选择
        document.getElementById('addAreaSeg').addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            state.addArea = b.dataset.area;
            renderAddSegs();
        });
        document.getElementById('addTypeSeg').addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            state.addType = b.dataset.type;
            renderAddSegs();
        });
        // 点击遮罩关闭
        ['openMask', 'reserveMask', 'addMask', 'resvChoiceMask'].forEach(function (id) {
            document.getElementById(id).addEventListener('click', function (e) {
                if (e.target === this) closeModal(id);
            });
        });
    }

    // ===================== 数据 =====================
    function applyData(data) {
        state.areas = data.areas || [];
        state.list = data.list || [];
        state.summary = data.summary || state.summary;
        state.staff = data.staff || [];
        announceZombie(data.zombie);
        if (state.activeArea !== '全部' && state.areas.indexOf(state.activeArea) < 0) {
            state.activeArea = '全部';
        }
        renderHead();
        renderAreas();
        renderGrid();
    }

    /** 废弃桌台（T-01）服务端提示：40 分钟零菜品自动释放、20 分钟零菜品提醒。
     *  按内容去重：同一条提示只弹一次，防止 1.5 秒轮询反复打扰收银员。 */
    function announceZombie(z) {
        if (!z) return;
        var rel = z.released || [], warn = z.warn || [];
        var sig = rel.map(function (r) { return r.tableNo + '@' + r.minutes; }).join(',') +
                  '|' + warn.map(function (w) { return w.tableNo + '@' + w.minutes; }).join(',');
        if (sig === state.zombieSig) return;
        var first = state.zombieSig === undefined;
        state.zombieSig = sig;
        if (first) return;   // 首次进页面不翻旧账，只提示「本次会话里新发生」的变化
        rel.forEach(function (r) {
            App.toast(T('cashier.tables.zombieReleased', { table: App.escapeHtml(r.tableNo), minutes: r.minutes },
                App.escapeHtml(r.tableNo) + ' 空台已自动释放'), 'warn');
        });
        warn.forEach(function (w) {
            App.toast(T('cashier.tables.zombieWarn', { table: App.escapeHtml(w.tableNo), minutes: w.minutes },
                App.escapeHtml(w.tableNo) + ' 已开台 ' + w.minutes + ' 分钟未点单，请确认'), 'warn');
        });
    }

    function visibleList() {
        // 已停用桌台全端隐藏
        var list = state.list.filter(function (t) { return t.state !== 'disabled'; });
        if (state.activeArea === '全部') return list;
        return list.filter(function (t) { return t.area === state.activeArea; });
    }

    function renderHead() {
        var s = state.summary;
        document.getElementById('cIdle').textContent = s.idle || 0;
        document.getElementById('cDining').textContent = s.dining || 0;
        document.getElementById('cReserved').textContent = s.reserved || 0;
        document.getElementById('cCleaning').textContent = s.cleaning || 0;
        var cHold = document.getElementById('cHold');
        if (cHold) cHold.textContent = s.hold || 0;
        document.getElementById('totalCount').textContent =
            state.list.filter(function (t) { return t.state !== 'disabled'; }).length;

        // 挂单提醒：到时间的挂单在页头闪烁提示
        var due = state.list.filter(function (t) {
            return t.state === 'hold' && t.holdDue;
        });
        var sub = document.getElementById('pageSub');
        if (due.length) {
            sub.innerHTML = '⏰ <b style="color:#d97706">' +
                T('cashier.tables.dueHolds', { count: due.length }, due.length + ' 张挂单到时提醒') + '</b>（' +
                due.map(function (t) { return App.escapeHtml(t.tableNo) + ' ' + App.escapeHtml(t.holdReason || ''); }).join('、') + '）';
        } else {
            sub.innerHTML = T('cashier.tables.subtitle', {
                count: state.list.filter(function (t) { return t.state !== 'disabled'; }).length
            }, '桌台图 · 共 ' + state.list.filter(function (t) { return t.state !== 'disabled'; }).length + ' 桌');
        }
    }

    function renderAreas() {
        var tabs = ['全部'].concat(state.areas);
        var html = tabs.map(function (a) {
            return '<button class="area-tab' + (a === state.activeArea ? ' on' : '') +
                '" data-area="' + App.escapeHtml(a) + '">' + (a === '全部'
                    ? T('cashier.tables.all', null, '全部') : App.escapeHtml(a)) + '</button>';
        }).join('');
        var box = document.getElementById('areaTabs');
        box.innerHTML = html;
        box.querySelectorAll('.area-tab').forEach(function (b) {
            b.onclick = function () {
                state.activeArea = b.dataset.area;
                renderAreas();
                renderGrid();
            };
        });
    }

    function renderGrid() {
        var grid = document.getElementById('tableGrid');
        var list = visibleList();
        if (!list.length) {
            grid.innerHTML = '<div class="empty"><div class="big">🪑</div>' +
                T('cashier.tables.emptyArea', null, '该区域暂无桌台') +
                '<div style="margin-top:6px;font-size:12px">' + T('cashier.tables.emptyAdd', null, '点击上方添加桌台创建') + '</div></div>';
            return;
        }
        grid.innerHTML = list.map(cardHtml).join('');
        grid.querySelectorAll('.tcard').forEach(function (el) {
            el.onclick = function () { onCardClick(el.dataset.id); };
        });
    }

    function cardHtml(t) {
        var cls = ['tcard', t.state];
        if (state.picked && state.picked.id === t.id) cls.push('selected');
        if (state.mode) {
            // 选择模式下：可选的高亮，不可选的置灰
            cls.push(pickable(t) ? 'pickable' : 'dimmed');
        }

        var mid = '', foot = '';
        if (t.state === 'dining') {
            var pct = t.orderedCount > 0 ? Math.round(t.servedCount / t.orderedCount * 100) : 0;
            mid = '<div class="progress-bar"><div class="progress-inner" style="width:' + pct + '%"></div></div>' +
                '<div class="progress-text">' + T('cashier.tables.orderedServed', {
                    ordered: t.orderedCount, served: t.servedCount
                }, '已点 ' + t.orderedCount + ' 道 · 已上 ' + t.servedCount + ' 道') + '</div>';
            // 并台：从桌标「已并入 X」；主桌标「合并 N 桌 · 合计」（结账在组内任意一桌发起都收整组）
            if (t.mergeTo > 0) {
                mid += '<div class="merge-badge slave">⇄ ' + T('cashier.tables.mergedInto', {
                    table: App.escapeHtml(t.mergeTableNo || T('cashier.tables.mainTable', null, '主桌'))
                }, '已并入 ' + App.escapeHtml(t.mergeTableNo || '主桌') + ' · 结账统一收') + '</div>';
            } else if (t.mergeCount > 0) {
                mid += '<div class="merge-badge master">⇄ ' + T('cashier.tables.mergedCount', {
                    count: t.mergeCount, amount: '¥' + (t.mergeAmount || 0)
                }, '合并 ' + t.mergeCount + ' 桌 · 合计 ¥' + (t.mergeAmount || 0)) + '</div>';
            }
            foot = '<div class="tc-amount">¥' + (t.amount || 0) + '</div>' +
                '<div class="tc-time">' + T('cashier.tables.minutes', { count: t.duration || 0 }, (t.duration || 0) + ' 分钟') + '</div>';
        } else if (t.state === 'reserved') {
            mid = '<div class="reserved-info">' + App.escapeHtml(t.customerName || T('cashier.tables.reservedCustomer', null, '预订客户')) +
                ' · ' + App.escapeHtml(t.reservedTime || '') + '</div>' +
                '<div class="reserved-time">' + T('cashier.tables.deposit', { amount: '¥' + (t.deposit || 0) },
                    '预订金 ¥' + (t.deposit || 0)) +
                ' · ' + (t.depositPaid ? T('cashier.tables.paid', null, '已付') : T('cashier.tables.unpaid', null, '未付')) + '</div>';
            foot = '<div class="tc-amount small">' + T('cashier.tables.remaining', {
                time: App.escapeHtml(t.remainingTime || '—')
            }, '还有 ' + App.escapeHtml(t.remainingTime || '—')) + '</div>';
        } else if (t.state === 'cleaning') {
            mid = '<div class="progress-text">' + T('cashier.tables.settledCleaning', null, '已结账 · 待清台') + '</div>';
            foot = '<div class="tc-amount">¥' + (t.amount || 0) + '</div>' +
                '<div class="tc-time">' + T('cashier.tables.justSettled', null, '刚结账') + '</div>';
        } else if (t.state === 'hold') {
            mid = '<div class="progress-text hold-text">🕐 ' + T('cashier.tables.holdNo', {
                number: App.escapeHtml(t.holdNo || '')
            }, '挂单 ' + App.escapeHtml(t.holdNo || '')) + ' · ' +
                App.escapeHtml(t.holdReason || T('cashier.tables.holdReason', null, '挂单中')) + '</div>' +
                (t.holdNote ? '<div class="progress-text">' + App.escapeHtml(t.holdNote) + '</div>' : '') +
                (t.holdDue ? '<div class="progress-text hold-due">⏰ ' + T('cashier.tables.holdDue', null, '提醒时间已到') + '</div>' : '');
            foot = '<div class="tc-amount small">' + T('cashier.tables.holdReason', null, '挂单中') + '</div>' +
                '<div class="tc-time">' + T('cashier.tables.retrieveHold', null, '点击取回') + '</div>';
        } else {
            mid = '<div class="progress-text">' + (t.bookable
                ? T('cashier.tables.bookableIdle', null, '可开台 · 空闲中')
                : T('cashier.tables.notBookable', null, '可开台 · 不可预订')) + '</div>';
            foot = '<div class="tc-amount small">' + T('cashier.tables.idle', null, '空闲') + '</div>' +
                '<div class="tc-time">' + typeName(t.tableType || '方桌') + '</div>';
        }

        var tag = t.state === 'idle' && !t.bookable
            ? '<span class="tag">' + T('cashier.tables.notBookableShort', null, '不可预订') + '</span>'
            : '<span class="tc-dur">' + App.escapeHtml(t.state === 'dining'
                ? T('cashier.tables.legendDining', null, '用餐中')
                : t.state === 'reserved' ? T('cashier.tables.legendReserved', null, '已预订')
                : t.state === 'cleaning' ? T('cashier.tables.legendCleaning', null, '待清台')
                : t.state === 'hold' ? T('cashier.tables.hold', null, '挂单')
                : T('cashier.tables.idle', null, '空闲')) + '</span>';

        return '<div class="' + cls.join(' ') + '" data-id="' + t.id + '">' +
            '<div>' +
                '<div class="tc-top"><span class="tc-no">' + App.escapeHtml(t.tableNo) + '</span>' + tag + '</div>' +
                '<div class="tc-meta">' + T('cashier.tables.peopleTable', { count: t.people }, t.people + ' 人桌') +
                    (t.waiter ? ' · ' + App.escapeHtml(t.waiter) : '') +
                    ' · ' + App.escapeHtml(t.area) + '</div>' +
                mid +
            '</div>' +
            '<div class="tc-footer">' + foot + '</div>' +
        '</div>';
    }

    // ===================== 选择模式 =====================
    /** 当前模式下该桌是否可选 */
    function pickable(t) {
        if (state.mode === 'merge-src') {
            // 源桌：用餐中、未并台、且不是并台主桌（保持单层组）
            return t.state === 'dining' && !(t.mergeTo > 0) && !(t.mergeCount > 0);
        }
        if (state.mode === 'merge-dst') return t.state === 'dining' && !(t.mergeTo > 0);
        if (state.mode === 'move-src') return t.state === 'dining';
        if (state.mode === 'move-dst') return t.state === 'idle';
        if (state.mode === 'reserve') return t.state === 'idle' && t.bookable !== false;
        return false;
    }

    var MODE_TIP = {
        'merge-src': 'cashier.tables.modeMergeSrc',
        'merge-dst': 'cashier.tables.modeMergeDst',
        'move-src': 'cashier.tables.modeMoveSrc',
        'move-dst': 'cashier.tables.modeMoveDst',
        'reserve': 'cashier.tables.modeReserve'
    };

    function setMode(mode) {
        state.mode = mode;
        state.picked = null;
        var tip = document.getElementById('modeTip');
        if (!mode) {
            tip.hidden = true;
            ['btnMerge', 'btnMove', 'btnReserve'].forEach(function (id) {
                document.getElementById(id).classList.remove('on');
            });
        } else {
            document.getElementById('modeTipText').textContent = MODE_TIP[mode]
                ? T(MODE_TIP[mode], null, '') : '';
            tip.hidden = false;
            document.getElementById('btnMerge').classList.toggle('on', mode.indexOf('merge') === 0);
            document.getElementById('btnMove').classList.toggle('on', mode.indexOf('move') === 0);
            document.getElementById('btnReserve').classList.toggle('on', mode === 'reserve');
        }
        renderGrid();
    }

    function cancelMode() { setMode(''); }

    function startMerge() { setMode(state.mode.indexOf('merge') === 0 ? '' : 'merge-src'); }
    function startMove() { setMode(state.mode.indexOf('move') === 0 ? '' : 'move-src'); }
    function startReserve() { setMode(state.mode === 'reserve' ? '' : 'reserve'); }

    // ===================== 卡片点击 =====================
    function onCardClick(id) {
        var t = findTable(Number(id));
        if (!t) return;

        if (state.mode) { onPick(t); return; }

        if (t.state === 'idle') {
            openOpenModal(t);
        } else if (t.state === 'dining') {
            enterDiancan(t, t.people);
        } else if (t.state === 'cleaning') {
            if (App.confirm(T('cashier.tables.cleanConfirm', { table: t.tableNo },
                '确认 ' + t.tableNo + ' 已清台？清台后恢复为空闲。'))) {
                App.post({ action: 'cleanTable', data: writeData({ tableId: t.id }) });
            }
        } else if (t.state === 'hold') {
            if (App.confirm(T('cashier.tables.holdConfirm', {
                table: t.tableNo, number: t.holdNo ? '（' + t.holdNo + '）' : ''
            }, '取回 ' + t.tableNo + ' 的挂单' + (t.holdNo ? '（' + t.holdNo + '）' : '') + '？'))) {
                App.post({ action: 'ordersResume', data: writeData({ orderId: t.orderId }) });
            }
        } else if (t.state === 'reserved') {
            openReservationChoice(t);
        }
    }

    function onPick(t) {
        if (!pickable(t)) {
            var whyKey = state.mode === 'move-dst' ? 'needIdleMove' :
                state.mode === 'merge-src' ? 'needMergeSrc' :
                state.mode === 'merge-dst' ? 'needMergeDst' :
                state.mode === 'reserve' ? 'needBookable' : 'needMatching';
            var why = T('cashier.tables.' + whyKey, null, '');
            App.toast(why, 'warn');
            return;
        }
        if (state.mode === 'reserve') {
            openReserveModal(t);
            return;
        }
        if (!state.picked) {
            state.picked = t;
            setMode(state.mode === 'merge-src' ? 'merge-dst' : 'move-dst');
            return;
        }
        doMergeOrMove(state.picked, t);
    }

    function doMergeOrMove(from, to) {
        if (from.id === to.id) {
            App.toast(T('cashier.tables.sameTable', null, '不能选择同一张桌'), 'warn');
            return;
        }
        var isMerge = state.mode === 'merge-dst';
        var tip = isMerge
            ? T('cashier.tables.mergeConfirm', { from: from.tableNo, amount: '¥' + from.amount, to: to.tableNo },
                '并台：把「' + from.tableNo + '」（¥' + from.amount + '）并入「' + to.tableNo + '」作为统一结账主单。')
            : T('cashier.tables.moveConfirm', { from: from.tableNo, to: to.tableNo },
                '换台：把「' + from.tableNo + '」的整单换到「' + to.tableNo + '」？');
        if (!App.confirm(tip)) return;
        App.post({
            action: isMerge ? 'mergeTable' : 'moveTable',
            data: writeData({ fromId: from.id, toId: to.id })
        });
        setMode('');
    }

    // ===================== 开台 =====================
    // 开台成功后要「直接进点餐页」（客户反馈：不该再点一次桌台）。
    // 结果回执里分不清是哪个动作，故用 pendingOpen 标记本次提交的是开台。
    var pendingOpen = null;

    /** 进入点餐页（带上桌台信息，供点餐页使用） */
    function enterDiancan(t, people) {
        try {
            sessionStorage.setItem('currentTable', JSON.stringify({
                tableId: t.id, tableNo: t.tableNo, area: t.area, people: people || t.people,
                waiter: t.waiter, orderId: t.orderId || 0, state: 'dining'
            }));
        } catch (e) { /* 忽略 */ }
        App.navTo('diancan');
    }

    function openReservationChoice(t) {
        state.resvChoice = t;
        document.getElementById('resvChoiceSub').textContent =
            t.area + ' · ' + t.tableNo + ' · ' + (t.customerName || T('cashier.tables.reservedCustomer', null, '预订客户')) +
            ' · ' + (t.reservedTime || '');
        document.getElementById('resvChoiceMask').hidden = false;
    }

    function chooseReservationGuest() {
        var t = state.resvChoice;
        closeModal('resvChoiceMask');
        if (!t) return;
        var guests = t.reservation && t.reservation.guestCount ? t.reservation.guestCount : t.people;
        openOpenModal(t, 'reservation', guests);
    }

    function chooseWalkIn() {
        var t = state.resvChoice;
        closeModal('resvChoiceMask');
        if (!t) return;
        openOpenModal(t, 'walkin', t.people);
    }

    function chooseCancelReservation() {
        var t = state.resvChoice;
        closeModal('resvChoiceMask');
        if (!t) return;
        var dest = '';
        if (reservationDepositOf(t) > 0) {
            dest = window.prompt(
                T('cashier.tables.depositDestPrompt', null, '请输入定金去向：原路退回 / 转门店储值 / 违约金没收'),
                '原路退回'
            ) || '';
            if (!dest) return;
            if (['原路退回', '转门店储值', '违约金没收'].indexOf(dest) < 0) {
                App.toast(T('cashier.tables.depositDestInvalid', null, '定金去向不正确'), 'warn');
                return;
            }
        }
        if (!App.confirm(T('cashier.tables.cancelReserveConfirm', {
            name: t.customerName || '', table: t.tableNo
        }, '取消「' + (t.customerName || '') + '」对 ' + t.tableNo + ' 的预订？'))) return;
        App.post({
            action: 'cleanTable',
            data: writeData({ tableId: t.id, cancelReason: '到店取消', depositDest: dest })
        });
    }

    /** 散客占用时预约的订金金额（预约明细优先，桌台订金兜底）。 */
    function reservationDepositOf(t) {
        var dep = t && t.reservation ? Number(t.reservation.depositAmount || 0) : 0;
        if (!(dep > 0)) dep = Number((t && t.deposit) || 0);
        return dep > 0 ? dep : 0;
    }

    function openOpenModal(t, mode, people) {
        mode = mode || '';
        document.getElementById('openSub').textContent =
            t.area + ' · ' + t.tableNo + ' · ' + T('cashier.tables.peopleTable', { count: t.people }, t.people + ' 人桌') +
            ' · ' + typeName(t.tableType || '方桌');
        document.getElementById('openPeople').value = people || t.people || 4;
        var deposit = mode === 'walkin' ? reservationDepositOf(t) : 0;
        var depRow = document.getElementById('openDepositRow');
        var depSel = document.getElementById('openDepositDest');
        if (depRow) depRow.hidden = !(deposit > 0);
        if (depSel) depSel.value = '';
        var hint = document.getElementById('openModeHint');
        hint.hidden = !mode;
        hint.textContent = mode === 'reservation'
            ? T('cashier.tables.reservationGuestHint', null, '将继承预约人姓名、电话、订金和人数，并关联原预约')
            : (mode === 'walkin'
                ? (deposit > 0
                    ? T('cashier.tables.walkInDepositHint', { amount: '¥' + deposit },
                        '该预约已收订金 ¥' + deposit + '，散客占用前必须选择订金去向')
                    : T('cashier.tables.walkInHint', null, '散客占用会先取消原预约，取消后才能开台'))
                : '');
        document.getElementById('openMask').hidden = false;
        document.getElementById('openMask').dataset.id = t.id;
        document.getElementById('openMask').dataset.mode = mode;
        document.getElementById('openMask').dataset.deposit = String(deposit);
    }

    function submitOpen() {
        var mask = document.getElementById('openMask');
        var id = Number(mask.dataset.id);
        var mode = mask.dataset.mode || '';
        var deposit = Number(mask.dataset.deposit || 0);
        var people = parseInt(document.getElementById('openPeople').value, 10);
        if (!(people >= 1 && people <= 99)) { App.toast(T('cashier.tables.peopleRange', null, '就餐人数需为 1-99'), 'warn'); return; }
        var depositDest = '';
        if (mode === 'walkin' && deposit > 0) {
            var sel = document.getElementById('openDepositDest');
            depositDest = sel ? String(sel.value || '').trim() : '';
            if (['原路退回', '转门店储值', '违约金没收'].indexOf(depositDest) < 0) {
                App.toast(T('cashier.tables.depositDestInvalid', null, '定金去向不正确'), 'warn');
                return;
            }
        }
        pendingOpen = { tableId: id, people: people, at: Date.now() };
        var data = writeData({ tableId: id, people: people });
        if (mode) data.mode = mode;
        if (depositDest) data.depositDest = depositDest;
        App.post({ action: 'openTable', data: data });
        closeModal('openMask');
    }

    // ===================== 预订 =====================
    function openReserveModal(t) {
        document.getElementById('reserveSub').textContent =
            t.area + ' · ' + t.tableNo + ' · ' + T('cashier.tables.peopleTable', { count: t.people }, t.people + ' 人桌');
        document.getElementById('resCustomer').value = '';
        document.getElementById('resPhone').value = '';
        var now = new Date();
        var pad = function (n) { return n < 10 ? '0' + n : '' + n; };
        document.getElementById('resDate').value = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
        document.getElementById('resTime').value = '18:30';
        document.getElementById('resEnd').value = '20:30';
        document.getElementById('resDeposit').value = 0;
        document.getElementById('resPaid').checked = false;
        document.getElementById('reserveMask').hidden = false;
        document.getElementById('reserveMask').dataset.id = t.id;
    }

    function submitReserve() {
        var id = Number(document.getElementById('reserveMask').dataset.id);
        var name = document.getElementById('resCustomer').value.trim();
        var phone = document.getElementById('resPhone').value.trim();
        var bookDate = document.getElementById('resDate').value;
        var time = document.getElementById('resTime').value;
        var endTime = document.getElementById('resEnd').value;
        var deposit = parseFloat(document.getElementById('resDeposit').value) || 0;
        var paid = document.getElementById('resPaid').checked;
        if (!name) { App.toast(T('cashier.tables.customerRequired', null, '请填写预订人'), 'warn'); return; }
        if (!bookDate) { App.toast(T('cashier.tables.dateRequired', null, '请选择预约日期'), 'warn'); return; }
        if (!time) { App.toast(T('cashier.tables.timeRequired', null, '请选择到店时间'), 'warn'); return; }
        if (!endTime || endTime <= time) { App.toast(T('cashier.tables.endTimeInvalid', null, '结束时间必须晚于开始时间'), 'warn'); return; }
        App.post({
            action: 'reserveTable',
            data: writeData({
                tableId: id, customerName: name, phone: phone,
                bookDate: bookDate, reservedTime: time, endTime: endTime,
                deposit: deposit, depositPaid: paid
            })
        });
        closeModal('reserveMask');
        setMode('');
    }

    // ===================== 添加桌台 =====================
    function startAdd() {
        state.addArea = state.activeArea !== '全部' ? state.activeArea : (state.areas[0] || T('cashier.tables.defaultHall', null, '大厅'));
        state.addType = '方桌';
        document.getElementById('addTableNo').value = '';
        document.getElementById('addPeople').value = 4;
        renderAddSegs();
        document.getElementById('addMask').hidden = false;
    }

    function renderAddSegs() {
        document.getElementById('addAreaSeg').innerHTML = state.areas.map(function (a) {
            return '<button class="' + (a === state.addArea ? 'on' : '') + '" data-area="' +
                App.escapeHtml(a) + '">' + App.escapeHtml(a) + '</button>';
        }).join('');
        document.getElementById('addTypeSeg').innerHTML = TABLE_TYPES.map(function (tp) {
            return '<button class="' + (tp === state.addType ? 'on' : '') + '" data-type="' +
                tp + '">' + typeName(tp) + '</button>';
        }).join('');
    }

    function submitAdd() {
        var tableNo = document.getElementById('addTableNo').value.trim();
        var people = parseInt(document.getElementById('addPeople').value, 10);
        if (!state.addArea) { App.toast(T('cashier.tables.areaRequired', null, '请选择所属区域'), 'warn'); return; }
        if (!tableNo) { App.toast(T('cashier.tables.tableNoRequired', null, '请填写桌号/台号'), 'warn'); return; }
        if (!(people >= 1 && people <= 99)) { App.toast(T('cashier.tables.capacityRange', null, '容纳人数需为 1-99'), 'warn'); return; }
        App.post({
            action: 'saveTable',
            data: writeData({
                id: 0, tableNo: tableNo, area: state.addArea, people: people,
                tableType: state.addType, bookable: 1, enabled: 1, waiterNo: ''
            })
        });
        closeModal('addMask');
    }

    // ===================== 工具 =====================
    function findTable(id) {
        for (var i = 0; i < state.list.length; i++) {
            if (state.list[i].id === id) return state.list[i];
        }
        return null;
    }

    /** 写操作统一带上操作人与设备（服务端据此记操作日志） */
    function writeData(data) {
        var d = data || {};
        d.operatorNo = App.operatorNo();
        d.device = App.deviceName();
        return d;
    }

    function closeModal(id) { document.getElementById(id).hidden = true; }

    function refresh() {
        cancelMode();
        App.post({ action: 'loadTables' });
    }

    function goManage() { App.navTo('tables-manage'); }
    function goBack() {
        // 收款成功后同样只会进入本页；固定回工作台，避免回放已完成的结账/点餐页。
        App.navTo('main');
    }

    // 暴露给 onclick
    window.goBack = goBack;
    window.goManage = goManage;
    window.refresh = refresh;
    window.startAdd = startAdd;
    window.startMerge = startMerge;
    window.startMove = startMove;
    window.startReserve = startReserve;
    window.cancelMode = cancelMode;
    window.submitOpen = submitOpen;
    window.submitReserve = submitReserve;
    window.submitAdd = submitAdd;
    window.chooseReservationGuest = chooseReservationGuest;
    window.chooseWalkIn = chooseWalkIn;
    window.chooseCancelReservation = chooseCancelReservation;
    window.closeModal = closeModal;

    window.addEventListener('DOMContentLoaded', boot);
})();
