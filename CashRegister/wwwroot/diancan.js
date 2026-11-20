/**
 * diancan.js — 收银端「桌台点餐（点菜 / 加菜续点）」
 * 数据来自 C#：
 *   {action:'renderPosMenu',  data:[{id,name,category,price,stockQty,sales,soldout}]}
 *   {action:'renderTableOrder', data:{success,message,data:{order,table,shopName,items}}}
 * 写操作：App.post({action:'submitTableOrder', data:{orderId, items, remark, operatorNo, device}})
 *         C# 回执 {action:'tableActionResult', data:{success,message,code,httpStatus,networkError,actionKind}}，
 *         成功后自动重推 renderTableOrder
 */
(function () {
    // 本页客显由购物车内容接管（合计/件数，空单回时钟），不用 common.js 的闲置时钟
    window.CD_NO_IDLE = true;

    // 客户端动作幂等键（C33-01）：ID 绑定「用户动作」而不是「每次 HTTP 调用」。
    // 动作发起时生成一次并挂在对应动作槽上，期间网络失败/超时重试原样复用；
    // 收到明确响应（成功或 4xx 业务错误）后清空，下一次动作换新 ID。
    // 端前缀域分离（C33-08）：本页固定 pos_。
    // C40-06：按动作拆槽——order（下单/加菜/仅备注）与 rush（催菜）各自独立，
    // 互不复用：催菜在途未回执时，下单必须用全新 ID，不得复用催菜键
    //（否则两动作互相顶键，一方超时重试会带着另一方的载荷 400 E_ACTION_CONFLICT）。
    // C41-01/C41-04：槽管理与保键判定收敛到四端共用的 IdempotencyCore 纯函数，
    // 清槽依据「回执自带 actionKind」而不是全局 lastAction，响应乱序不会清错槽。
    var slots = window.IdempotencyCore.createPendingActionSlots(['order', 'rush', 'cancel']);

    function newClientActionId() {
        try {
            var a = new Uint8Array(16);
            (window.crypto || window.msCrypto).getRandomValues(a);
            a[6] = (a[6] & 0x0f) | 0x40; a[8] = (a[8] & 0x3f) | 0x80;
            return 'pos_' + Array.prototype.map.call(a, function (b, i) {
                var hex = (b + 0x100).toString(16).slice(1);
                return (i === 3 || i === 5 || i === 7 || i === 9) ? hex + '-' : hex;
            }).join('');
        } catch (e) {
            return 'pos_' + Date.now().toString(16) + '-' + Math.random().toString(16).slice(2, 10) + '-' + Math.random().toString(16).slice(2, 10);
        }
    }

    /** 取本次动作的幂等键（kind: 'order'|'rush'）：该槽已在途就复用同一个，否则生成新的 */
    function takeClientActionId(kind) { return slots.take(kind, newClientActionId); }

    // ===================== 页面状态 =====================
    var state = {
        table: null,        // sessionStorage.currentTable
        menu: [],           // 菜单（tbl_products）
        categories: [],
        order: null,        // 进行中订单信息
        ordered: [],        // 已下单（只读）
        cart: [],           // 新加待下单 [{productId,name,price,qty,spec}]
        remark: '',         // 整单备注
        activeCat: '全部',
        activeTag: '全部',
        pendingSubmit: false,   // 本次回执是否来自「下单」按钮（成功后清空购物车）
        // 统一「规格 / 加料 / 做法」弹窗：{ mode:'add'|'edit', product, item, sel, addonSel }
        specPick: null,
        specEditKey: null,      // 编辑模式下正在改的购物车项 key
        specTags: [],
        combos: [],             // 在店在售套餐（随 loadPosMenu 一起下发）
        comboPick: null,        // 正在选菜的套餐 { combo, sel: { 组id: [套餐项id...] } }
        gifts: [],              // 买赠应赠清单（服务端算）
        hints: [],              // 不减免本单的活动提示（买赠/储值赠送）
        giftAck: {},            // 收银员手动删掉的赠品（promoId|productId|应赠数 → true）
        promoSeq: 0,            // 活动匹配请求序号（丢弃过期回包）
        promoLoading: false,
        hardBlock: false,       // 门店设置：库存不足是否禁止下单（由 stockSettings 拉取）
        printSilent: false,     // 本次客单打印是否静默（下单后自动出单时不抢提示）
        printDocType: 'guest',  // 本次打印的单据类型，回执诊断与「门店未开启」提示使用
        printAfterReload: false, // 下单成功后：明细刷新完成即自动打一张客单
        pendingPay: false,      // 点「去结账」时购物车还有菜 → 先下单，成功后再进结账页
        payAfterReload: false,  // 明细刷新完成即跳结账页（配合 pendingPay）
        selected: {},           // 已下单区勾选的明细行 itemId → 1
        rushBatch: null,        // 一次催菜动作的 kds / print-event 两个独立分区
        orderFingerprint: '',   // 下单幂等键对应的载荷指纹；购物车变化时必须换新 ID
        returnActionIds: {},    // 收银端退菜：orderId:itemId:qty → 稳定 clientActionId（网络重试复用）
        cancelRequirePassword: true, // 门店设置：撤台/撤单是否要求密码（缺省开启）
        cancelBusy: false,           // 撤单提交中，防抖
        tables: [],             // 桌台列表（转台/并台选目标用）
        pickMode: '',           // '' | move | merge
        lastAction: '',         // 最近一次桌台类写操作，用于回执后决定去留
        display: {              // 点单显示（服务端 pos_settings.display）
            cardLayout: 'imgTop', perRow: 4, cardSize: '中', fontSize: '中',
            showMonthSales: true, showStock: true
        }
    };
    var SPEC_QUICK = ['微辣', '免葱', '少辣', '不要香菜', '加急'];
    var COMBO_CAT = '套餐';     // 虚拟分类：套餐专区（不是 tbl_product_categories 里的分类）
    var PALETTE = ['#10b981', '#0ea5e9', '#f97316', '#3b82f6', '#8b5cf6', '#14b8a6', '#f59e0b', '#ec4899', '#22c55e', '#6366f1'];
    var CAT_ICONS = { '热菜': '🔥', '烧烤': '🍢', '面食': '🍜', '主食': '🍚', '汤类': '🍲', '凉菜': '🥗', '酒水': '🍺', '甜点': '🍰', '饮品': '🥤' };

    function $(id) { return document.getElementById(id); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function money(n) { return '¥' + (Math.round(n * 100) / 100).toFixed(2); }
    function isQuickMode() {
        return !!(state.table && (state.table.orderMode === 'quick'
            || !state.table.tableNo || state.table.tableNo === '0000'));
    }

    // ===================== 初始化 =====================
    function boot() {
        try {
            state.table = JSON.parse(sessionStorage.getItem('currentTable') || 'null');
        } catch (e) { state.table = null; }
        if (state.table && (state.table.orderMode === 'quick' || state.table.tableNo === '0000')) {
            state.table.orderMode = 'quick';
            state.table.tableNo = '';
            state.table.tableId = 0;
            state.table.area = state.table.area || '收银点餐';
        }

        // 已下单区：点行即勾选/取消（事件委托，列表重绘后依然有效）
        var ol = $('orderedList');
        if (ol) {
            ol.addEventListener('click', function (e) {
                var row = e.target.closest ? e.target.closest('.ordered-item') : null;
                if (row) toggleSelect(row);
            });
        }
        // 转台/并台：点目标桌台直接执行
        var pl = $('pickList');
        if (pl) {
            pl.addEventListener('click', function (e) {
                var it = e.target.closest ? e.target.closest('.pick-item') : null;
                if (it) chooseTable(Number(it.getAttribute('data-id')));
            });
        }
        // 退菜密码：外接键盘回车即确认
        var pi = $('pwdInput');
        if (pi) {
            pi.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); submitReturnPwd(); }
            });
        }
        var cp = $('cancelPwd');
        if (cp) {
            cp.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); submitCancelOrder(); }
            });
        }

        App.onMessage(function (event) {
            var msg = event.data || {};
            if (msg.action === 'renderPosMenu') {
                state.menu = msg.data || [];
                state.combos = msg.combos || [];
                buildCategories(msg.categories || []);
                renderCategories();
                renderProducts();
            } else if (msg.action === 'renderTableOrder') {
                applyOrder(msg.data || {});
            } else if (msg.action === 'settingsGetResult') {
                var sd = msg.data || {};
                if (sd.success !== false && sd.data && sd.data.pos) {
                    if (sd.data.pos.display) {
                        applyDisplaySettings(sd.data.pos.display);
                        try { localStorage.setItem('posDisplay', JSON.stringify(state.display)); } catch (e) { /* 忽略 */ }
                    }
                    var pc = sd.data.pos.cashier || {};
                    if (typeof pc.cancelRequirePassword === 'boolean') {
                        state.cancelRequirePassword = pc.cancelRequirePassword;
                    }
                }
            } else if (msg.action === 'defaultTableResult') {
                // 旧版宿主兼容：收银点餐只接收快餐上下文，不再使用默认桌台。
                var dt = msg.data || {};
                if (!dt.success) {
                    $('tableInfo').textContent = T('cashier.dining.currentTable', {
                        table: '—（' + (dt.message || T('cashier.dining.defaultTableFailed', null, '获取默认桌台失败')) + '）'
                    }, '当前桌台 —（' + (dt.message || '获取默认桌台失败') + '）');
                    App.toast(dt.message || T('cashier.dining.defaultTableFailed', null, '获取默认桌台失败'), 'error');
                    return;
                }
                var tt = dt.data || {};
                state.table = {
                    orderMode: 'quick', pickupNo: tt.pickupNo || '',
                    tableId: 0, tableNo: '', area: tt.area || '收银点餐',
                    people: 0, waiter: tt.waiter || '',
                    orderId: tt.orderId || 0, state: tt.state || 'new'
                };
                try { sessionStorage.setItem('currentTable', JSON.stringify(state.table)); } catch (e) { /* 忽略 */ }
                startWithTable();
            } else if (msg.action === 'posPromoMatchResult') {
                applyGiftMatch(msg.data || {});
            } else if (msg.action === 'stockSettingsResult') {
                // 门店设置：库存不足是否禁止下单
                if (msg.data && msg.data.success && msg.data.data) {
                    state.hardBlock = !!msg.data.data.hardBlock;
                }
            } else if (msg.action === 'renderTables') {
                // 转台/并台选目标用；只有弹窗打开时才重绘列表
                state.tables = (msg.data && msg.data.list) || [];
                renderPickList();
            } else if (msg.action === 'tableActionResult') {
                var d = msg.data || {};
                if (d.actionKind === 'rush-kds' || d.actionKind === 'rush-event') {
                    handleRushPartitionResult(d, d.actionKind === 'rush-kds' ? 'kds' : 'evt');
                    return;
                }
                // 幂等键保留条件（C40-03，四端统一）：清键仅当 明确成功，或确定不可重试的失败
                //（HTTP 4xx 且 ≠409、非网络异常；含 HTTP 200 + success:false 的业务失败）。
                // 保留键、重试原样复用同一 ID：
                //   ① 网络异常合成的回执（networkError=true，请求未到达/未确认）；
                //   ② HTTP 5xx（服务端临时故障，同 ID 原样重发）；
                //   ③ 409 E_ACTION_IN_FLIGHT（并发在途，退避重试）。
                // C41-01：按回执自带 actionKind 精确清槽（rush=催菜、order=下单/加菜/备注、cancel=撤单），
                // 不再用全局 lastAction 推断——两个请求响应乱序到达时各清各的槽。
                // C# 与本页同包发布（wwwroot 随 exe 升级），不存在 actionKind 缺失的版本差；
                // 无 actionKind 的回执（转台/并台/退菜等不持幂等键的操作）不做任何清槽。
                var kind = (d.actionKind === 'rush' || d.actionKind === 'order' || d.actionKind === 'cancel')
                    ? d.actionKind : '';
                if (kind) {
                    // 撤单密码校验失败发生在任何撤单写入之前：保留幂等键，用户改正密码后
                    // 重试仍复用同一 clientActionId，不因一次密码错误误清槽。
                    var keepCancelKey = kind === 'cancel' && !d.success
                        && String(d.code || '').indexOf('E_CANCEL_PASSWORD_') === 0;
                    if (!keepCancelKey) slots.resolve(kind, d);
                    if (kind === 'order' && slots.peek('order') === '') state.orderFingerprint = '';
                }
                // 首次下单由服务端建单（快捷单延迟建单）：把新 orderId 写回上下文，后续明细/结账/打印都要用
                if (d.success && d.data && state.table) {
                    if (Number(d.data.orderId) > 0) state.table.orderId = Number(d.data.orderId);
                    if (d.data.orderMode) state.table.orderMode = String(d.data.orderMode);
                    if (d.data.pickupNo) state.table.pickupNo = String(d.data.pickupNo);
                    try { sessionStorage.setItem('currentTable', JSON.stringify(state.table)); } catch (e) { /* 忽略 */ }
                }
                App.toast(d.message || (d.success
                    ? T('cashier.dining.operationSuccess', null, '操作成功')
                    : T('cashier.dining.operationFailed', null, '操作失败')),
                    d.success ? 'success' : 'error');
                // 库存提醒（服务端回执）：售罄自动估清 / 低于预警值
                if (d.success && d.stockTip) {
                    setTimeout(function () {
                        App.toast(T('cashier.dining.stockTip', { message: d.stockTip }, '库存提醒：' + d.stockTip), 'warn');
                    }, 900);
                }
                // 退菜要重算金额；催菜只刷标记
                if (d.success && state.lastAction === 'orderItemReturn') {
                    state.lastAction = '';
                    // 服务端返回本次退菜明细：成功后释放对应幂等键；失败/超时保留供原样重试。
                    if (d.data && Array.isArray(d.data.items)) {
                        d.data.items.forEach(function (row) {
                            var itemId = String(row.itemId || row.item_id || '');
                            Object.keys(state.returnActionIds).forEach(function (key) {
                                var parts = key.split(':');
                                if (parts.length === 3 && parts[1] === itemId) delete state.returnActionIds[key];
                            });
                        });
                    }
                    reloadOrderDetail();
                } else if (d.success && state.lastAction === 'kdsFlag') {
                    state.lastAction = '';
                    reloadOrderDetail();
                } else if (d.success && state.lastAction === 'cancelTableOrder') {
                    state.cancelBusy = false;
                    $('cancelSubmit').disabled = false;
                    $('cancelMask').hidden = true;
                    $('cancelPwd').value = '';
                    state.lastAction = '';
                    App.navTo(isQuickMode() ? 'main' : 'tables');
                    return;
                } else if (d.success && (state.lastAction === 'moveTable' || state.lastAction === 'mergeTable')) {
                    state.lastAction = '';
                    App.navTo(isQuickMode() ? 'main' : 'tables');
                    return;
                } else if (!d.success && state.lastAction === 'cancelTableOrder') {
                    // 撤单失败（密码错/原因非法/审计回滚等）：保留弹窗供修正，
                    // 后端 message 原样展示，不统一吞成「网络异常」。
                    state.cancelBusy = false;
                    $('cancelSubmit').disabled = false;
                    showCancelErr(d.message || T('cashier.orders.cancelFailed', null, '撤单失败'));
                    state.lastAction = '';
                }
                if (d.success && state.pendingSubmit) {
                    state.cart = [];
                    state.pendingSubmit = false;
                    state.giftAck = {};   // 赠品已随单落库，重置「不要赠品」标记
                    renderCart();
                    // 「去结账」触发的补下单：等明细刷新完成后跳结账页
                    if (state.pendingPay) {
                        state.pendingPay = false;
                        state.payAfterReload = true;
                    }
                    // 下单成功：刷新明细（含本次新加）后自动出一张客单 —— 客单要打全单，
                    // 而 state.ordered 此刻还是旧的，必须等 renderTableOrder 回来再打。
                    // 但「去结账」补下单这条路径不打：顾客还没付钱，先打客单会多一张纸，
                    // 且顺序反了（结账单由 pay.js 在收款成功后出）。
                    if (!state.payAfterReload) state.printAfterReload = true;
                    reloadOrderDetail();
                } else if (!d.success) {
                    // 失败：清掉待办动作，避免下一次成功回执被误判成这次的操作
                    state.lastAction = '';
                    // 下单失败：清掉待办标记，避免下一次成功回执误清购物车/误跳结账
                    state.pendingSubmit = false;
                    state.pendingPay = false;
                }
                // 下单已扣减库存 → 重新拉菜单，售罄卡片立即置灰、剩余数刷新
                if (d.success) App.post({ action: 'loadPosMenu' });
            } else if (msg.action === 'printReceiptResult') {
                var pr = msg.data || {};
                // 门店在前台单据开关里关闭了该单据：这是配置导致的预期跳过，
                // 自动出单不弹红色错误；手动点击时给出明确但不误导的提示。
                var docDisabled = pr.code === 'E_FRONT_DOC_DISABLED';
                if (docDisabled) {
                    console.info('[print] 前台单据未开启，已按门店配置跳过',
                        'code=' + pr.code, 'docType=' + (state.printDocType || 'guest'));
                    if (!state.printSilent) {
                        var msgKey = state.printDocType === 'prebill'
                            ? 'cashier.dining.prebillDocDisabled'
                            : 'cashier.dining.frontDocDisabled';
                        App.toast(T(msgKey, null, state.printDocType === 'prebill'
                            ? '门店未开启预结单，本次未打印'
                            : '门店未开启客单，本次未打印'), 'warn', 3000);
                    }
                } else if (!pr.success) {
                    // 打印机离线、驱动/网络异常、模板损坏等真实失败仍必须提示
                    App.toast(pr.message || T('cashier.dining.printFailed', null, '客单打印失败'), 'error');
                } else if (!state.printSilent) {
                    App.toast(T('cashier.dining.printSent', { printer: pr.printer ? '：' + pr.printer : '' },
                        '客单已发送到打印机' + (pr.printer ? '：' + pr.printer : '')), 'success', 2500);
                }
                state.printSilent = false;
                state.printDocType = 'guest';
            }
        });

        // 页签
        $('tagTabs').querySelectorAll('.tab').forEach(function (b) {
            b.onclick = function () {
                state.activeTag = b.dataset.tag;
                $('tagTabs').querySelectorAll('.tab').forEach(function (x) { x.classList.remove('on'); });
                b.classList.add('on');
                renderProducts();
            };
        });
        $('searchInput').addEventListener('input', renderProducts);
        // 遮罩点击关闭
        ['specMask', 'remarkMask', 'comboMask'].forEach(function (id) {
            $(id).addEventListener('click', function (e) {
                if (e.target === this) closeModal(id);
            });
        });

        if (!state.table || (!state.table.orderId && !state.table.tableId)) {
            state.table = {
                orderMode: 'quick', pickupNo: '',
                tableId: 0, tableNo: '', area: '收银点餐', people: 0,
                waiter: '', orderId: 0, state: 'new'
            };
            try { sessionStorage.setItem('currentTable', JSON.stringify(state.table)); } catch (e) { /* 忽略 */ }
        }
        loadDisplaySettings();
        startWithTable();
    }

    /** 桌台上下文就绪后：渲染桌台信息 + 拉菜单 / 订单明细 / 库存设置 */
    function startWithTable() {
        syncModeUi();
        renderTableBase();
        App.post({ action: 'loadPosMenu' });
        App.post({ action: 'stockSettings' });
        reloadOrderDetail();
    }

    /** 拉取当前桌台订单明细（下单成功后也会调用，用于刷新「已下单」区与打印客单） */
    function reloadOrderDetail() {
        if (!state.table) return;
        if (!(state.table.orderId > 0) && !(state.table.tableId > 0)) {
            // 尚未产生订单（没点过菜）：不请求，清空「已下单」区
            state.order = null;
            state.ordered = [];
            renderOrderHead();
            renderOrderedList();
            renderCart();
            return;
        }
        App.post({
            action: 'loadTableOrder',
            data: {
                orderId: state.table.orderId || 0,
                tableId: state.table.tableId || 0
            }
        });
    }

    // ===================== 桌台信息（先渲染，明细回来后补充） =====================
    function renderTableBase() {
        var t = state.table;
        if (isQuickMode()) {
            $('pageTitle').textContent = T('cashier.dining.cashierOrder', null, '收银点餐') + ' · ' + T('cashier.dining.orderDish', null, '点菜');
            $('ohTableNo').textContent = t.pickupNo || T('cashier.dining.cashier', null, '收银');
            $('tableInfo').textContent = T('cashier.dining.quickNoTable', null, '快餐 · 不关联桌台') +
                (t.pickupNo ? ' · ' + T('cashier.dining.pickupPrefix', { number: t.pickupNo }, '取餐号 ' + t.pickupNo) : '');
            $('ohLine1').textContent = T('cashier.dining.quickPickup', null, '收银点餐 · 快餐自取');
            return;
        }
        $('ohTableNo').textContent = t.tableNo || '—';
        $('tableInfo').textContent = T('cashier.dining.currentTable', { table: t.tableNo || '—' }, '当前桌台 ' + (t.tableNo || '—')) +
            (t.area ? ' · ' + t.area : '') +
            T('cashier.dining.peopleDot', { count: t.people || 0 }, ' · ' + (t.people || 0) + ' 人') +
            (t.waiter ? ' · ' + T('cashier.dining.serviceWaiter', { name: t.waiter }, '服务员 ' + t.waiter) : '');
        $('ohLine1').textContent = T('cashier.dining.dineInPick', { count: t.people || 0 }, '堂食 · ' + (t.people || 0) + ' 人 · 点菜');
    }

    function syncModeUi() {
        var quick = isQuickMode();
        ['btnMoveTable', 'btnMergeTable'].forEach(function (id) {
            var b = $(id);
            if (b) b.hidden = quick;
        });
        var cancel = $('btnCancelOrder');
        if (cancel) cancel.textContent = quick
            ? T('cashier.dining.cancelQuick', null, '取消订单（整单作废）')
            : T('cashier.dining.cancelTable', null, '撤台（整单作废）');
    }

    // ===================== 订单明细 =====================
    function applyOrder(res) {
        if (!res.success) {
            state.printAfterReload = false;   // 明细没刷新成功就不打客单，避免打出旧单
            state.payAfterReload = false;     // 明细没刷新成功就不进结账页
            App.toast(res.message || T('cashier.dining.loadOrderFailed', null, '加载订单明细失败'), 'error');
            $('orderedSection').hidden = true;
            renderCart();
            return;
        }
        var d = res.data || {};
        state.order = d.order || null;
        state.ordered = d.items || [];
        if (state.order && state.order.orderMode) state.table.orderMode = state.order.orderMode;
        if (state.order && state.order.pickupNo) state.table.pickupNo = state.order.pickupNo;
        if (state.table && isQuickMode()) state.table.tableNo = '';
        if (d.order && d.order.remark) state.remark = d.order.remark;
        if (d.table) {
            state.table.tableNo = d.table.tableNo;
            state.table.area = d.table.area;
            state.table.people = d.table.people;
            state.table.waiter = d.table.waiter;
            renderTableBase();
        }
        renderOrderHead();
        renderOrderedList();
        renderCart();
        requestGiftMatch();
        // 下单成功后置的标记：明细已是最新，出一张客单
        if (state.printAfterReload) {
            state.printAfterReload = false;
            printReceipt(true);
        }
        // 点「去结账」时补的下单已完成：明细已落库（后厨单/客单已出），进结账页
        if (state.payAfterReload) {
            state.payAfterReload = false;
            openPayPage();
        }
    }

    function renderOrderHead() {
        var o = state.order;
        if (!o) return;
        var isAdd = (o.dishCount || 0) > 0;
        var quick = isQuickMode() || o.orderMode === 'quick';
        var mode = quick ? T('cashier.dining.cashierOrder', null, '收银点餐') : T('cashier.dining.tableOrder', null, '桌台点餐');
        var action = isAdd ? T('cashier.dining.addDish', null, '加菜') : T('cashier.dining.orderDish', null, '点菜');
        $('pageTitle').textContent = mode + ' · ' + action;
        $('ohLine1').textContent = quick
            ? T('cashier.dining.quickPickup', null, '收银点餐 · 快餐自取') + ' · ' + action
            : T('cashier.dining.dineInPick', { count: o.people || 0 }, '堂食 · ' + (o.people || 0) + ' 人 · 点菜').replace(T('cashier.dining.orderDish', null, '点菜'), action);
        $('ohTableNo').textContent = quick ? (o.pickupNo || state.table.pickupNo || T('cashier.dining.cashier', null, '收银')) : (state.table.tableNo || '—');
        var badge = $('ohBadge');
        if (isAdd) {
            badge.textContent = T('cashier.dining.orderedBadge', { count: o.dishCount }, '已下单 ' + o.dishCount + ' 道 · 已送后厨');
            badge.hidden = false;
        } else {
            badge.hidden = true;
        }
        var line2;
        if (quick) {
            line2 = T('cashier.dining.orderNo', { number: o.orderNo || o.id }, '单号 #' + (o.orderNo || o.id)) +
                T('cashier.dining.orderedAt', { time: o.openTime || '' }, ' · ' + (o.openTime || '') + ' 下单');
            if (o.pickupNo) line2 += ' · ' + T('cashier.dining.pickupPrefix', { number: o.pickupNo }, '取餐号 ' + o.pickupNo);
        } else {
            var dur = o.durationMin || 0;
            var durText = dur < 60
                ? T('cashier.dining.minutes', { count: dur }, dur + ' 分钟')
                : T('cashier.dining.hoursMinutes', { hours: Math.floor(dur / 60), minutes: dur % 60 },
                    Math.floor(dur / 60) + ' 小时 ' + (dur % 60) + ' 分钟');
            line2 = T('cashier.dining.orderNo', { number: o.orderNo || o.id }, '单号 #' + (o.orderNo || o.id)) +
                T('cashier.dining.openedAt', { time: o.openTime || '', duration: durText }, ' · ' + (o.openTime || '') + ' 开台 · 已用餐 ' + durText);
        }
        // 并台组：提示整组桌号，结账按组合计收
        if (o.isMergeGroup && (o.mergeTables || []).length) {
            line2 += T('cashier.dining.mergeGroup', { tables: o.mergeTables.join('+') },
                ' · ⇄ 并台 ' + o.mergeTables.join('+') + '（统一结账）');
        }
        $('ohLine2').textContent = line2;
    }

    /** 可退份数只包含尚未上桌的部分（后端同样禁止退已上桌份数）。 */
    function returnableQty(it) {
        var eff = Number(it && it.effQty);
        var served = Number(it && it.servedQty);
        if (!isFinite(eff) || eff < 0) eff = 0;
        if (!isFinite(served) || served < 0) served = 0;
        return Math.max(0, eff - served);
    }

    function renderOrderedList() {
        var box = $('orderedList');
        var has = state.ordered.length > 0;
        $('orderedSection').hidden = !has;
        if (!has) {
            state.selected = {};
            box.innerHTML = '';
            updateOrderedTools();
            return;
        }
        var grouped = !!(state.order && state.order.isMergeGroup);
        // 明细刷新后清掉已退完/已全部上桌/已不存在的勾选；仍可退的行保留，
        // 退失败（如密码错）时用户可以直接再点退菜重试。
        var usable = {};
        state.ordered.forEach(function (it) {
            if (returnableQty(it) > 0) usable[it.id] = 1;
        });
        Object.keys(state.selected).forEach(function (k) {
            if (!usable[k]) delete state.selected[k];
        });
        box.innerHTML = state.ordered.map(function (it) {
            var sub = [];
            if (it.spec) sub.push(esc(it.spec));
            sub.push('×' + it.qty + ' · ' + (it.servedQty > 0
                ? T('cashier.dining.servedCount', { count: it.servedQty }, '已上 ' + it.servedQty + ' 份')
                : T('cashier.dining.waitingServe', null, '待上')));
            var canReturn = returnableQty(it);
            if (canReturn > 0 && it.servedQty > 0) sub.push(T('cashier.dining.canReturn', { count: canReturn }, '可退 ' + canReturn + ' 份'));
            if (canReturn <= 0 && (Number(it.effQty) || 0) > 0) sub.push(T('cashier.dining.cannotReturn', null, '已上桌，不可退'));
            if (it.rushed) sub.push('<span class="tag-rush">' + T('cashier.dining.rushed', null, '已催菜') + '</span>');
            if (grouped && it.tableNo) sub.push(esc(it.tableNo));   // 并台后标明菜品来自哪张桌
            var on = !!state.selected[it.id];
            var off = canReturn <= 0;                               // 已全退或已全部上桌的行不可再操作
            return '<div class="ordered-item' + (on ? ' checked' : '') + (off ? ' is-off' : '') +
                    '" data-item="' + it.id + '">' +
                '<span class="ck">✓</span>' +
                '<div class="oi-main">' +
                    '<div class="row1"><span>' + esc(it.name) + '</span>' +
                    '<span class="price">' + money(it.amount != null ? it.amount : it.price * it.qty) + '</span></div>' +
                    '<div class="row2">' + sub.join(' · ') + '</div>' +
                '</div>' +
            '</div>';
        }).join('');
        updateOrderedTools();
    }

    // ===================== 已下单：勾选 / 催菜 / 退菜 =====================
    function selectedItems() {
        return state.ordered.filter(function (it) { return state.selected[it.id]; });
    }

    function updateOrderedTools() {
        var n = selectedItems().length;
        var btnRush = $('btnRush');
        var btnReturn = $('btnReturn');
        if (btnRush) btnRush.disabled = n === 0;
        if (btnReturn) btnReturn.disabled = n === 0;
        var t = document.querySelector('#orderedSection .section-title');
        if (t) t.textContent = n > 0
            ? T('cashier.dining.orderedSelected', { count: n }, '已下单（已选 ' + n + ' 道）')
            : T('cashier.dining.orderedSection', null, '已下单（勾选可催菜 / 退菜）');
    }

    function toggleSelect(el) {
        var id = Number(el.getAttribute('data-item'));
        if (!id || el.classList.contains('is-off')) return;
        if (state.rushBatch) {
            App.toast(T('cashier.dining.cannotChangeSelection', null, '催菜正在处理，请等待当前批次完成后再改勾选'), 'warn');
            return;
        }
        if (state.selected[id]) delete state.selected[id];
        else state.selected[id] = 1;
        el.classList.toggle('checked');
        updateOrderedTools();
    }

    /**
     * 催菜分区（WP-09 R-9.1~R-9.5）：
     * ticketId>0 → kds-flag；无票行 → print-event。两路共享同一基础动作 ID，
     * 实际幂等域分别为基础 ID（服务端拼 #kds）和基础 ID + '#evt'。
     */
    function rushSelected() {
        var list = selectedItems();
        if (!list.length) return;

        var batch = state.rushBatch;
        if (!batch) {
            var orderIds = {};
            list.forEach(function (it) {
                if (Number(it.orderId) > 0) orderIds[Number(it.orderId)] = 1;
            });
            if (Object.keys(orderIds).length > 1) {
                App.toast(T('cashier.dining.crossOrderRush', null, '一次催菜只能选择同一订单的菜品，请分开操作'), 'warn');
                return;
            }
            var orderId = Number(Object.keys(orderIds)[0] || 0)
                || (state.order ? Number(state.order.id) : Number(state.table.orderId || 0));
            if (orderId <= 0) {
                App.toast(T('cashier.dining.orderNotLoaded', null, '订单信息未加载完成，请稍后重试'), 'warn');
                return;
            }
            var split = window.IdempotencyCore.partitionRushSelection(list);
            var baseId = takeClientActionId('rush');
            batch = state.rushBatch = {
                baseId: baseId,
                orderId: orderId,
                kds: {
                    ticketIds: split.withTicket.map(function (x) { return x.ticketId; }),
                    pending: split.withTicket.length > 0,
                    inflight: false,
                    status: split.withTicket.length ? 'pending' : 'skipped'
                },
                evt: {
                    lineIds: split.withoutTicket.map(function (x) { return x.lineId; }),
                    pending: split.withoutTicket.length > 0,
                    inflight: false,
                    status: split.withoutTicket.length ? 'pending' : 'skipped',
                    // 创建批次即冻结载荷；重试原样发送，不受页面上下文变化影响。
                    payload: {
                        eventType: 'rush',
                        requestId: baseId + '#evt',
                        bizRef: {
                            bizType: 'order', bizNo: '',
                            orderId: orderId,
                            tableNo: state.table ? (state.table.tableNo || '') : ''
                        },
                        lines: split.withoutTicket.map(function (x) {
                            return { lineId: Number(x.lineId) };
                        }),
                        operatorNo: App.operatorNo(),
                        device: App.deviceName()
                    }
                }
            };
        }

        var sent = false;
        if (batch.kds.pending && !batch.kds.inflight) {
            sent = true;
            batch.kds.inflight = true;
            try {
                App.post({
                    action: 'kdsFlag',
                    data: {
                        flag: 'rush', on: 1,
                        items: batch.kds.ticketIds.map(function (id) { return { id: Number(id) }; }),
                        // 服务端在落库时拼 #kds；客户端仅发送基础动作 ID。
                        clientActionId: batch.baseId
                    }
                });
            } catch (e) {
                batch.kds.inflight = false;
            }
        }
        if (batch.evt.pending && !batch.evt.inflight) {
            sent = true;
            batch.evt.inflight = true;
            try {
                App.post({ action: 'printEvent', data: batch.evt.payload });
            } catch (e) {
                batch.evt.inflight = false;
            }
        }
        if (!sent && !batch.kds.pending && !batch.evt.pending) finishRushBatch();
    }

    /** 合并两个分区结果；重试只发送仍 pending 的分区，基础 ID 保持不变。 */
    function handleRushPartitionResult(d, partition) {
        var batch = state.rushBatch;
        if (!batch || !batch[partition] || !batch[partition].inflight) return;
        var p = batch[partition];
        p.inflight = false;

        if (d.success) {
            p.pending = false;
            p.status = 'success';
        } else {
            var retry = window.IdempotencyCore.shouldKeepClientActionId(
                Number(d.httpStatus) || 0, d.code || '', !!d.networkError);
            if (!retry) {
                p.pending = false;
                p.status = 'failed';
            }
        }

        if (batch.kds.inflight || batch.evt.inflight) return;
        if (batch.kds.pending || batch.evt.pending) {
            App.toast(T('cashier.dining.rushRetry', { message: d.message || T('cashier.dining.rushFailed', null, '催菜失败') },
                (d.message || '催菜提交失败') + '，可重试失败分区'), 'warn');
            return;
        }
        finishRushBatch();
    }

    function finishRushBatch() {
        var batch = state.rushBatch;
        if (!batch) return;
        slots.clear('rush');
        state.rushBatch = null;
        state.selected = {};
        renderOrderedList();
        var ok = (batch.kds.status === 'success' ? 1 : 0) + (batch.evt.status === 'success' ? 1 : 0);
        var total = (batch.kds.status !== 'skipped' ? 1 : 0) + (batch.evt.status !== 'skipped' ? 1 : 0);
        if (ok === total && total > 0) {
            App.toast(T('cashier.dining.rushSuccess', null, '催菜成功'), 'success');
        } else if (ok > 0) {
            App.toast(T('cashier.dining.rushPartial', null, '部分催菜成功，失败分区请重新操作'), 'warn');
        } else {
            App.toast(T('cashier.dining.rushFailed', null, '催菜失败'), 'error');
        }
        if (ok > 0) reloadOrderDetail();
    }

    /** 退菜：退掉该行尚未上桌的剩余份数（已在确认框写明数量）
     *  店长/管理员 → 确认后直接退；其余角色 → 先输本人退菜密码（店长端员工账号里设置） */
    function returnSelected() {
        var list = selectedItems();
        if (!list.length) return;
        if (state.rushBatch) {
            App.toast(T('cashier.dining.rushBlocksReturn', null, '催菜正在处理，请等待当前批次完成后再退菜'), 'warn');
            return;
        }
        var total = 0;
        list.forEach(function (it) { total += returnableQty(it); });
        if (total <= 0) { App.toast(T('cashier.dining.allReturned', null, '选中的菜品已全部退完或已上桌，不能退菜'), 'warn'); return; }
        var names = returnSummary(list);
        if (!noReturnPwdNeeded()) {
            askReturnPwd(T('cashier.dining.returnPrompt', { items: names }, '将退掉：' + names + '\n请输入退菜密码授权'), '', function (pwd) {
                doReturnItems(list, pwd);
            });
            return;
        }
        askConfirm(T('cashier.dining.confirmReturn', null, '确认退菜'),
            T('cashier.dining.returnWarning', { items: names },
                '将退掉：' + names + '\n退菜会冲减订单金额与后厨票，操作不可撤销。'),
            function () { doReturnItems(list, ''); });
    }

    /** 逐行提交退菜（多行时串行，避免并发改金额打架）；pwd 为空表示免密 */
    function doReturnItems(list, pwd) {
        var seq = list.slice();
        var i = 0;
        (function next() {
            if (i >= seq.length) return; // 每笔退菜成功后已各自刷新明细，不再补发空请求（空 data 必报「桌台尚未开台」）
            var it = seq[i++];
            var returnQty = returnableQty(it);
            var returnOrderId = (state.order && state.order.id) || 0;
            var actionKey = returnOrderId + ':' + Number(it.id) + ':' + returnQty;
            if (!state.returnActionIds[actionKey]) state.returnActionIds[actionKey] = newClientActionId();
            var payload = {
                orderId: returnOrderId,
                itemId: Number(it.id),
                qty: returnQty,
                reason: '点餐页手动退菜',
                operatorNo: App.operatorNo ? App.operatorNo() : '',
                device: '收银机',
                // 稳定幂等键：同一订单行/数量网络重试复用；服务端同事务写快照
                clientActionId: state.returnActionIds[actionKey]
            };
            if (pwd) payload.returnPassword = pwd;   // 只在内存里带到本次请求，不落 localStorage
            state.lastAction = 'orderItemReturn';
            App.post({ action: 'orderItemReturn', data: payload });
            setTimeout(next, 350);
        })();
    }

    // ===================== 更多操作：转台 / 并台 / 撤台 / 预结单 =====================
    function toggleMore() {
        var m = $('moreMenu');
        if (!m) return;
        m.hidden = !m.hidden;
    }

    function pickTable(mode) {
        $('moreMenu').hidden = true;
        state.pickMode = mode;
        $('pickTitle').textContent = mode === 'move'
            ? T('cashier.dining.moveTitle', null, '转台：选择目标空闲桌台')
            : T('cashier.dining.mergeTitle', null, '并台：选择要并入的桌台（用餐中）');
        $('pickList').innerHTML = '<div class="pick-empty">' + T('cashier.dining.loadingTables', null, '正在读取桌台…') + '</div>';
        $('pickMask').hidden = false;
        App.post({ action: 'loadTables' });
    }

    function renderPickList() {
        if (!state.pickMode || $('pickMask').hidden) return;
        var cur = (state.table && state.table.tableId) || 0;
        var want = state.pickMode === 'move' ? 'idle' : 'dining';
        var rows = (state.tables || []).filter(function (t) {
            return Number(t.id) !== Number(cur) && t.state === want && !(t.mergeTo > 0);
        });
        $('pickList').innerHTML = rows.length
            ? rows.map(function (t) {
                return '<div class="pick-item" data-id="' + t.id + '">' +
                    esc(t.tableNo) + (t.area ? '<br><span class="pick-sub">' + esc(t.area) + '</span>' : '') +
                '</div>';
            }).join('')
            : '<div class="pick-empty">' + (state.pickMode === 'move'
                ? T('cashier.dining.noIdleTables', null, '没有空闲桌台')
                : T('cashier.dining.noDiningTables', null, '没有可并入的用餐中桌台')) + '</div>';
    }

    function chooseTable(toId) {
        var fromId = (state.table && state.table.tableId) || 0;
        if (!fromId || !toId) return;
        $('pickMask').hidden = true;
        var isMove = state.pickMode === 'move';
        state.pickMode = '';
        state.lastAction = isMove ? 'moveTable' : 'mergeTable';
        App.post({
            action: isMove ? 'moveTable' : 'mergeTable',
            data: { fromId: fromId, toId: toId, operatorNo: App.operatorNo ? App.operatorNo() : '', device: '收银机' }
        });
        App.toast(isMove ? T('cashier.dining.moving', null, '正在转台…') : T('cashier.dining.merging', null, '正在并台…'), 'info', 1200);
    }

    // ===================== 撤单/撤台（原因必填 + 条件密码） =====================
    function cancelReasonOptions() {
        return [
            { key: 'cashier.orders.customerCancelled', text: '顾客取消' },
            { key: 'cashier.orders.cancelReasonWrongTable', text: '开错台/点错单' },
            { key: 'cashier.orders.cancelReasonMoveTable', text: '客人换桌' },
            { key: 'cashier.orders.cancelReasonDuplicate', text: '重复开单' },
            { key: 'cashier.orders.other', text: '其他' }
        ];
    }

    function needsCancelPassword() {
        // 2026-11-20 客户要求：门店开启撤单密码后，店长/管理员/老板/收银员
        // 等所有角色撤单/撤台都必须输入本人密码；后端 table-order-cancel 独立校验。
        return state.cancelRequirePassword !== false;
    }

    function cancelItemsSummary() {
        var rows = (state.ordered || []).filter(function (it) { return (Number(it.effQty) || Number(it.qty) || 0) > 0; });
        if (!rows.length) return T('cashier.orders.cancelNoItems', null, '无有效菜品');
        var parts = rows.slice(0, 8).map(function (it) {
            return (it.name || '') + ' ×' + (Number(it.effQty) || Number(it.qty) || 1);
        });
        if (rows.length > 8) parts.push('…');
        return parts.join('、');
    }

    function renderCancelReasons() {
        var box = $('cancelReasons');
        if (!box) return;
        box.innerHTML = cancelReasonOptions().map(function (r) {
            return '<button type="button" class="spec-tag" data-reason="' + esc(T(r.key, null, r.text)) + '">' +
                esc(T(r.key, null, r.text)) + '</button>';
        }).join('');
        box.querySelectorAll('[data-reason]').forEach(function (btn) {
            btn.onclick = function () {
                var val = btn.getAttribute('data-reason') || '';
                box.querySelectorAll('.spec-tag').forEach(function (x) { x.classList.remove('on'); });
                btn.classList.add('on');
                var other = T('cashier.orders.other', null, '其他');
                var inp = $('cancelReason');
                if (val === other) {
                    inp.value = '';
                    inp.focus();
                } else {
                    inp.value = val;
                }
            };
        });
    }

    function showCancelErr(msg) {
        var el = $('cancelErr');
        if (!el) return;
        el.textContent = msg || '';
        el.hidden = !msg;
    }

    function cancelOrder() {
        $('moreMenu').hidden = true;
        if (!state.order || !state.order.id) {
            App.toast(T('cashier.dining.noActiveOrder', null, '没有进行中的订单'), 'warn');
            return;
        }
        var quick = isQuickMode() || state.order.orderMode === 'quick';
        var no = state.order.orderNo || state.order.id;
        var tableNo = (state.table && state.table.tableNo) || '';
        $('cancelTitle').textContent = quick
            ? T('cashier.dining.cancelOrderTitle', null, '确认取消订单')
            : T('cashier.dining.cancelTableTitle', null, '确认撤台');
        $('cancelInfo').innerHTML =
            '<div>' + esc(T('cashier.orders.orderNo', null, '订单号')) + '：<b>#' + esc(no) + '</b></div>' +
            '<div>' + esc(T('cashier.orders.orderMode', null, '订单模式')) + '：<b>' +
                esc(quick ? T('cashier.orders.auditModeQuick', null, '直接点餐') : T('cashier.orders.auditModeTable', null, '桌台')) + '</b>' +
                (quick ? '' : ' · ' + esc(T('cashier.orders.table', null, '桌台')) + '：<b>' + esc(tableNo || '—') + '</b>') + '</div>' +
            '<div>' + esc(T('cashier.orders.dishes', null, '菜品')) + '：' + esc(cancelItemsSummary()) + '</div>' +
            '<div>' + esc(T('cashier.orders.amount', null, '金额')) + '：<b>' + money(orderedAmount()) + '</b></div>';
        renderCancelReasons();
        $('cancelReason').value = '';
        showCancelErr('');
        var needPwd = needsCancelPassword();
        $('cancelPwdWrap').hidden = !needPwd;
        $('cancelPwd').value = '';
        var cu = App.getUser ? App.getUser() : null;
        $('cancelPwdTip').textContent = needPwd
            ? (cu && cu.hasReturnPwd === false
                ? T('cashier.orders.cancelPasswordNotSet', null, '该账号尚未设置退菜/撤单密码，请联系店长设置')
                : T('cashier.orders.cancelPasswordHint', null, '门店已开启撤单密码，请输入本人退菜/撤单密码'))
            : '';
        $('cancelSubmit').disabled = false;
        state.cancelBusy = false;
        $('cancelMask').hidden = false;
        setTimeout(function () { try { (needPwd ? $('cancelPwd') : $('cancelReason')).focus(); } catch (e) { /* 触摸屏 */ } }, 80);
    }

    function closeCancelModal() {
        if (state.cancelBusy) return;
        $('cancelMask').hidden = true;
        $('cancelPwd').value = '';
        $('cancelReason').value = '';
        showCancelErr('');
    }

    function submitCancelOrder() {
        if (state.cancelBusy) return;
        var reason = ($('cancelReason').value || '').trim();
        if (reason.length < 2 || reason.length > 100) {
            showCancelErr(T('cashier.orders.cancelReasonRequired', null, '请填写 2-100 字的撤单原因'));
            return;
        }
        var needPwd = needsCancelPassword();
        var pwd = needPwd ? ($('cancelPwd').value || '').trim() : '';
        if (needPwd && !/^\d{4,8}$/.test(pwd)) {
            showCancelErr(T('cashier.orders.cancelPasswordInvalid', null, '请输入 4-8 位数字撤单密码'));
            return;
        }
        state.cancelBusy = true;
        $('cancelSubmit').disabled = true;
        showCancelErr('');
        state.lastAction = 'cancelTableOrder';
        var payload = {
            orderId: Number(state.order.id),
            tableId: (state.table && state.table.tableId) || 0,
            reason: reason,
            operatorNo: App.operatorNo ? App.operatorNo() : '',
            device: '收银机',
            // 网络重试复用同一动作 ID，服务端同事务写幂等快照
            clientActionId: takeClientActionId('cancel')
        };
        if (needPwd) payload.cancelPassword = pwd;   // 仅本次请求内存携带，不落任何存储
        App.post({ action: 'cancelTableOrder', data: payload });
    }

    /** 预结单：不打收款明细，只给顾客核对金额 */
    function printPrebill() {
        $('moreMenu').hidden = true;
        var r = buildGuestReceipt();
        if (!r.items.length) { App.toast(T('cashier.dining.noPrebillItems', null, '还没有已下单的菜品，无法打印预结单'), 'warn'); return; }
        r.docType = 'prebill';
        r.title = T('cashier.dining.prebillTitle', null, '预结单');
        r.settled = false;
        state.printSilent = false;
        state.printDocType = 'prebill';
        App.post({ action: 'printReceipt', data: r });
    }

    // 通用确认框
    var confirmCb = null;
    function askConfirm(title, text, cb) {
        confirmCb = cb;
        $('confirmTitle').textContent = title;
        $('confirmText').textContent = text;
        $('confirmMask').hidden = false;
    }
    function confirmYes() {
        $('confirmMask').hidden = true;
        var cb = confirmCb;
        confirmCb = null;
        if (typeof cb === 'function') cb();
    }

    // ===================== 退菜授权（退菜密码） =====================
    /** 店长/管理员/老板免密，与后端 checkReturnPassword 的放行规则保持一致 */
    function noReturnPwdNeeded() {
        var u = App.getUser ? App.getUser() : null;
        var role = (u && u.role) ? String(u.role) : '';
        return role === '店长' || role === '管理员' || role === '老板';
    }

    function returnSummary(list) {
        return list.map(function (it) {
            return '「' + it.name + '」×' + returnableQty(it);
        }).join('、');
    }

    var pwdCb = null;
    function askReturnPwd(text, err, cb) {
        pwdCb = cb;
        $('pwdTip').textContent = text;
        var errEl = $('pwdErr');
        errEl.textContent = err || '';
        errEl.hidden = !err;
        var inp = $('pwdInput');
        inp.value = '';
        $('pwdMask').hidden = false;
        setTimeout(function () { try { inp.focus(); } catch (e) { /* 触摸屏无焦点也能输 */ } }, 80);
    }

    function closePwdModal() {
        $('pwdMask').hidden = true;
        $('pwdInput').value = '';
        pwdCb = null;
    }

    function submitReturnPwd() {
        var pwd = ($('pwdInput').value || '').trim();
        if (!/^\d{4,8}$/.test(pwd)) {
            var errEl = $('pwdErr');
            errEl.textContent = T('cashier.dining.invalidReturnPassword', null, '请输入 4-8 位数字退菜密码');
            errEl.hidden = false;
            return;
        }
        var cb = pwdCb;
        closePwdModal();
        if (typeof cb === 'function') cb(pwd);
    }


    // ===================== 买赠 · 赠品（点餐页自动加赠品行） =====================
    /** 参与活动匹配的菜品：已下单 + 本次新加，赠品行不参与（避免赠品叠加买赠） */
    function matchItems() {
        var catOf = function (pid) {
            var p = state.menu.filter(function (m) { return m.id === Number(pid); })[0];
            return p ? (p.category || '') : '';
        };
        var out = [];
        state.ordered.forEach(function (it) {
            if ((Number(it.price) || 0) <= 0) return;   // 赠品行
            out.push({
                productId: Number(it.productId) || 0, category: catOf(it.productId),
                name: it.name, price: Number(it.price) || 0, qty: Number(it.qty) || 0
            });
        });
        state.cart.forEach(function (c) {
            if (c.isGift) return;
            out.push({
                productId: Number(c.productId) || 0, category: catOf(c.productId),
                name: c.name, price: Number(c.price) || 0, qty: Number(c.qty) || 0
            });
        });
        return out;
    }

    function requestGiftMatch() {
        var items = matchItems();
        if (!items.length) {
            state.gifts = [];
            state.hints = [];
            applyGiftRows();
            return;
        }
        state.promoLoading = true;
        state.promoSeq++;
        App.post({
            action: 'posPromoMatch',
            data: { items: items, memberId: 0, seq: state.promoSeq }
        });
    }

    function applyGiftMatch(res) {
        if (!res || res.success === false || !res.data) return;
        var d = res.data;
        if (Number(d.seq) > 0 && Number(d.seq) !== state.promoSeq) return;   // 过期回包
        state.promoLoading = false;
        state.gifts = d.gifts || [];
        state.hints = d.hints || [];
        applyGiftRows();
    }

    /** 已下单里已有的赠品份数（价格 0 = 赠品） */
    function orderedGiftQty(pid) {
        return state.ordered.reduce(function (s, it) {
            if (Number(it.productId) !== Number(pid)) return s;
            if ((Number(it.price) || 0) > 0) return s;
            return s + (Number(it.qty) || 0);
        }, 0);
    }

    /** 按服务端应赠清单重建购物车里的赠品行（收银员手动删过的不再加回） */
    function applyGiftRows() {
        state.cart = state.cart.filter(function (c) { return !c.isGift; });
        state.gifts.forEach(function (g) {
            var want = (Number(g.giftQty) || 0) - orderedGiftQty(g.productId);
            if (want <= 0) return;
            var key = g.promoId + '|' + g.productId + '|' + g.giftQty;
            if (state.giftAck[key]) return;
            state.cart.push({
                productId: Number(g.productId) || 0,
                name: g.productName || '',
                price: 0,
                qty: want,
                spec: '赠品',
                isGift: true,
                giftKey: key,
                giftPromo: g.promoName || '',
                giftRule: g.ruleText || ''
            });
        });
        renderCart();
    }

    function renderGiftBar() {
        var bar = $('giftBar');
        var lines = [];
        state.gifts.forEach(function (g) {
            var qty = state.cart.filter(function (c) { return c.isGift && c.productId === g.productId; })
                .reduce(function (s, c) { return s + c.qty; }, 0);
            lines.push('<div class="gift-line"><span class="g-ic">🎁</span>' +
                '<span><b>' + esc(g.promoName) + '</b> ' + esc(g.ruleText) +
                ' · ' + esc(g.productName) + ' ×' + g.paidQty + '</span>' +
                '<span class="g-tag">' + T('cashier.dining.giftedCount', { count: qty }, '已赠 ' + qty + ' 份') + '</span></div>');
        });
        state.hints.forEach(function (h) {
            if (h.ptype !== '储值赠送') return;
            lines.push('<div class="gift-line deposit clickable" title="点击前往会员管理储值" ' +
                'onclick="goMemberRecharge()"><span class="g-ic">💳</span>' +
                '<span><b>' + esc(h.name) + '</b> ' + esc(h.ruleText) + '</span>' +
                '<span class="g-tag">' + T('cashier.dining.goStoredValue', null, '去储值 ›') + '</span></div>');
        });
        if (!lines.length) { bar.hidden = true; bar.innerHTML = ''; return; }
        bar.hidden = false;
        bar.innerHTML = lines.join('');
    }

    // ===================== 菜单 =====================
    function buildCategories(ordered) {
        var cats = [];
        // 后端分类顺序优先（含空分类）；旧后端没有 categories 字段时回退按菜品去重
        (ordered || []).forEach(function (c) {
            if (c && cats.indexOf(c) < 0) cats.push(c);
        });
        state.menu.forEach(function (p) {
            if (p.category && cats.indexOf(p.category) < 0) cats.push(p.category);
        });
        state.categories = cats;
    }

    function renderCategories() {
        // 有在售套餐时，列表最前面挂一个「套餐」专区（数据源与菜品不同，不是真实分类）
        var tabs = (state.combos.length ? [COMBO_CAT] : []).concat(['全部'], state.categories);
        var nav = $('categoryNav');
        nav.innerHTML = tabs.map(function (c) {
            return '<div class="cat-item' + (c === state.activeCat ? ' on' : '') + '" data-cat="' + esc(c) + '">' +
                '<span class="ci">' + (c === COMBO_CAT ? '🍱' : (CAT_ICONS[c] || '🍽️')) + '</span><span>' + esc(c) + '</span></div>';
        }).join('');
        nav.querySelectorAll('.cat-item').forEach(function (el) {
            el.onclick = function () {
                state.activeCat = el.dataset.cat;
                renderCategories();
                renderProducts();
            };
        });
    }

    function visibleProducts() {
        var kw = $('searchInput').value.trim().toLowerCase();
        var list = state.menu.filter(function (p) {
            var okCat = state.activeCat === '全部' || p.category === state.activeCat;
            var okKw = !kw || p.name.toLowerCase().indexOf(kw) >= 0;
            return okCat && okKw;
        });
        if (state.activeTag === '招牌') {
            list = list.filter(function (p) { return p.sales > 0; })
                       .sort(function (a, b) { return b.sales - a.sales; }).slice(0, 6);
        } else if (state.activeTag === '新品') {
            list = list.slice().sort(function (a, b) { return b.id - a.id; }).slice(0, 6);
        }
        return list;
    }

    function loadDisplaySettings() {
        try {
            var local = JSON.parse(localStorage.getItem('posDisplay') || 'null');
            if (local) applyDisplaySettings(local);
        } catch (e) { /* 忽略损坏缓存 */ }
        // 服务端配置为最终口径，便于多台收银机保持一致
        App.post({ action: 'loadAllSettings', data: {} });
    }

    function applyDisplaySettings(raw) {
        var d = raw || {};
        var layout = ['imgTop', 'imgLeft', 'textOnly'].indexOf(d.cardLayout) >= 0 ? d.cardLayout : 'imgTop';
        var perRow = Math.max(3, Math.min(6, parseInt(d.perRow, 10) || 4));
        var cardSize = ['大', '中', '小'].indexOf(d.cardSize) >= 0 ? d.cardSize : '中';
        var fontSize = ['大', '中', '小'].indexOf(d.fontSize) >= 0 ? d.fontSize : '中';
        state.display = {
            cardLayout: layout,
            perRow: perRow,
            cardSize: cardSize,
            fontSize: fontSize,
            showMonthSales: d.showMonthSales !== false,
            showStock: d.showStock !== false
        };
        var grid = $('productGrid');
        if (!grid) return;
        var cardScale = { '大': 1.18, '中': 1, '小': 0.82 }[cardSize];
        var fontScale = { '大': 1.16, '中': 1, '小': 0.86 }[fontSize];
        grid.style.gridTemplateColumns = 'repeat(' + perRow + ', minmax(0, 1fr))';
        grid.dataset.layout = layout;
        grid.dataset.cardSize = cardSize;
        grid.dataset.fontSize = fontSize;
        grid.style.setProperty('--card-img-h', Math.round(104 * cardScale) + 'px');
        grid.style.setProperty('--card-img-w', Math.round(92 * cardScale) + 'px');
        grid.style.setProperty('--card-pad', Math.round(10 * cardScale) + 'px');
        grid.style.setProperty('--card-name-size', Math.round(14 * fontScale * 10) / 10 + 'px');
        grid.style.setProperty('--card-price-size', Math.round(16 * fontScale * 10) / 10 + 'px');
        grid.style.setProperty('--card-desc-size', Math.round(11 * fontScale * 10) / 10 + 'px');
        grid.style.setProperty('--card-sales-size', Math.round(11 * fontScale * 10) / 10 + 'px');
        if (state.menu.length || state.combos.length) renderProducts();
    }

    function renderProducts() {
        var grid = $('productGrid');
        if (state.activeCat === COMBO_CAT) { renderCombos(); return; }
        var list = visibleProducts();
        if (!list.length) {
            grid.innerHTML = '<div class="empty-tip">🍽️ ' + T('cashier.dining.emptyCategory', null, '该分类暂无菜品') + '</div>';
            return;
        }
        grid.innerHTML = list.map(function (p, i) {
            var badge = '';
            if (p.soldout) {
                // 启用库存管控且库存耗尽 → 已售罄；人工沽清 → 已估清
                badge = '<span class="badge">' + (p.useStock && Number(p.stockQty) <= 0
                    ? T('cashier.dining.soldout', null, '已售罄')
                    : T('cashier.dining.soldoutManual', null, '已估清')) + '</span>';
            } else if (inCart(p.id)) {
                badge = '<span class="badge new">' + T('cashier.dining.newBadge', null, '新加') + '</span>';
            } else if (state.display.showStock && p.useStock && p.stockQty > 0 && (p.stockQty <= 20 || state.hardBlock)) {
                // 开启「库存不足禁止下单」时，剩余数即下单上限 → 明确标注「限购」
                badge = '<span class="badge">' + (state.hardBlock
                    ? T('cashier.dining.limit', { count: p.stockQty }, '限购 ' + p.stockQty)
                    : T('cashier.dining.remaining', { count: p.stockQty }, '剩 ' + p.stockQty)) + '</span>';
            }
            var desc = T('cashier.dining.freshMade', { category: esc(p.category) }, esc(p.category) + ' · 现做');
            var mTag = (p.memberPrice != null && Number(p.memberPrice) > 0 && Number(p.memberPrice) < Number(p.price))
                ? '<span class="m-price">' + T('cashier.dining.memberPrice', { price: p.memberPrice }, '会员 ¥' + p.memberPrice) + '</span>' : '';
            var imgHtml = '<span class="pemoji">' + emojiOf(p.name) + '</span>';
            if (p.image) {
                // 后端已把历史绝对地址收敛为 uploads/... 相对路径，统一由 App.imgUrl 补当前后端基址。
                imgHtml += '<img class="pimg" src="' + esc(App.imgUrl(p.image)) +
                    '" alt="" loading="lazy" onerror="this.remove()">';
            }
            return '<div class="pcard' + (p.soldout ? ' soldout' : '') + '" data-id="' + p.id + '">' +
                '<div class="img" style="background:' + PALETTE[i % PALETTE.length] + '">' +
                    imgHtml + badge + '</div>' +
                '<div class="info">' +
                    '<div class="name">' + esc(p.name) + '</div>' +
                    '<div class="desc">' + desc + '</div>' +
                    '<div class="bottom"><span class="price">' + p.price + '</span>' + mTag +
                    (state.display.showMonthSales ? '<span class="sales">' +
                        T('cashier.dining.monthSales', { count: p.sales || 0 }, '月售 ' + (p.sales || 0)) + '</span>' : '') + '</div>' +
                '</div>' +
            '</div>';
        }).join('');
        grid.querySelectorAll('.pcard').forEach(function (card) {
            card.onclick = function () {
                var p = state.menu.filter(function (x) { return x.id === Number(card.dataset.id); })[0];
                if (!p) return;
                if (p.soldout) {
                    App.toast(p.useStock && Number(p.stockQty) <= 0
                        ? T('cashier.dining.soldoutRestock', { name: p.name }, '「' + p.name + '」库存已售罄，请先补货')
                        : T('cashier.dining.soldoutBlocked', { name: p.name }, '「' + p.name + '」已估清，暂时不能下单'), 'warn');
                    return;
                }
                // 带规格 / 加料的菜品先弹「规格做法」窗，价格与加价随所选项走（服务端重算为准）
                if (hasSpecPick(p)) { openSpecPick(p, 'add'); return; }
                addToCart(p);
            };
        });
    }

    /** 套餐专区：卡片点开选菜弹窗（按分组 N 选 M） */
    function renderCombos() {
        var grid = $('productGrid');
        var kw = $('searchInput').value.trim().toLowerCase();
        var list = state.combos.filter(function (c) {
            return !kw || c.name.toLowerCase().indexOf(kw) >= 0;
        });
        if (!list.length) {
            grid.innerHTML = '<div class="empty-tip">🍱 ' + T('cashier.dining.emptyCombo', null, '暂无在售套餐') + '</div>';
            return;
        }
        grid.innerHTML = list.map(function (c, i) {
            var dishCount = 0;
            c.groups.forEach(function (g) { dishCount += g.items.length; });
            var badge = c.available
                ? '<span class="badge combo">' + T('cashier.dining.comboGroups', { groups: c.groups.length }, c.groups.length + ' 组可选') + '</span>'
                : '<span class="badge">' + T('cashier.dining.comboUnavailable', null, '暂不可点') + '</span>';
            var save = c.origTotal > c.price
                ? T('cashier.dining.comboSave', { amount: (Math.round((c.origTotal - c.price) * 100) / 100) },
                    '省 ¥' + (Math.round((c.origTotal - c.price) * 100) / 100)) : '';
            return '<div class="pcard' + (c.available ? ' combo' : ' soldout') + '" data-combo="' + c.id + '">' +
                '<div class="img" style="background:' + PALETTE[i % PALETTE.length] + '">🍱' + badge + '</div>' +
                '<div class="info">' +
                    '<div class="name">' + esc(c.name) + '</div>' +
                    '<div class="desc">' + T('cashier.dining.comboInfo', { groups: c.groups.length, count: dishCount },
                        c.groups.length + ' 组 · ' + dishCount + ' 道候选') + '</div>' +
                    '<div class="bottom"><span class="price">' + c.price + '</span>' +
                        (save ? '<span class="sales">' + save + '</span>' : '') +
                    '</div>' +
                '</div>' +
            '</div>';
        }).join('');
        grid.querySelectorAll('.pcard').forEach(function (card) {
            card.onclick = function () {
                var c = state.combos.filter(function (x) { return x.id === Number(card.dataset.combo); })[0];
                if (!c) return;
                if (!c.available) { App.toast(T('cashier.dining.comboInsufficient', { name: c.name },
                    '「' + c.name + '」的在售菜品不足，暂时不能点'), 'warn'); return; }
                openComboPick(c);
            };
        });
    }

    function emojiOf(name) {
        var map = { '鱼': '🐟', '虾': '🦐', '牛': '🥩', '羊': '🍖', '鸡': '🍗', '汤': '🍲', '饭': '🍚', '面': '🍜', '包': '🥟', '汁': '🧃', '茶': '🍵', '酒': '🍺', '豆腐': '🥘', '菜': '🥬' };
        for (var k in map) { if (name.indexOf(k) >= 0) return map[k]; }
        return '🍽️';
    }

    // ===================== 购物车（新加待下单） =====================
    /**
     * 购物车分组键：同一「菜品 + SKU 组合 + 规格项 + 加料项 + 做法备注」才合并成一行。
     * 以前只按「菜品 + 规格文字」合并，导致「大份」和「大份+加蛋」写法相近就会串成一行，
     * 加料和不同规格组合都被吃掉。现在一律按 ID 组合判断，与服务端计价口径一致。
     */
    // 购物车键由三端共用模块给出，保证「哪些选择算同一行」在收银端 / H5 / 点餐宝口径一致
    function cartKey(c) { return SpecSkuCore.buildCartKey(c); }
    function inCart(pid) {
        return state.cart.some(function (c) { return c.productId === pid; });
    }

    /** 取菜单中的商品（含 useStock / stockQty） */
    function menuOf(pid) {
        for (var i = 0; i < state.menu.length; i++) {
            if (state.menu[i].id === pid) return state.menu[i];
        }
        return null;
    }

    /**
     * 加入购物车
     * @param {object} p    菜品（menu 里的对象）
     * @param {object} pick 统一弹窗结果，缺省={}：
     *   { spec, specSize, specExtra, extra, specItemIds, addonItemIds, skuId, skuName }
     */
    function addToCart(p, pick) {
        pick = pick || {};
        var extra = Math.round((Number(pick.extra) || 0) * 100) / 100;
        var row = {
            productId: p.id, name: p.name,
            price: Math.round(((Number(pick.unitPrice != null ? pick.unitPrice : p.price) || 0) + extra) * 100) / 100,
            qty: 1,
            spec: pick.spec || '',
            specSize: pick.specSize || '',
            specExtra: pick.specExtra || '',
            // 规格 / 加料分开留底：预结单与结账单要把加料单独一行打出来
            specText: pick.specText || '',
            addonText: pick.addonText || '',
            specItemIds: pick.specItemIds || [],
            addonItemIds: pick.addonItemIds || [],
            skuId: pick.skuId || 0,
            skuName: pick.skuName || '',
            taxRate: p.taxRate, taxType: p.taxType
        };
        var key = cartKey(row);
        var exist = state.cart.filter(function (c) { return cartKey(c) === key; })[0];
        // 启用库存管控：超出剩余库存时，按门店开关决定「拦截」还是「仅提示」
        // 按 SKU 定价时看 SKU 自己的库存，否则看菜品级库存
        var stockOn = p.useStock, stockLeft = Number(p.stockQty);
        var sku = pick.skuId ? skuOf(p, pick.skuId) : null;
        if (sku && sku.useStock) { stockOn = true; stockLeft = Number(sku.stockQty); }
        if (stockOn) {
            var wantQty = (exist ? exist.qty : 0) + 1;
            if (wantQty > stockLeft) {
                var label = '「' + p.name + (sku && sku.name ? '（' + sku.name + '）' : '') + '」';
                if (state.hardBlock) {
                    App.toast(T('cashier.dining.stockRemainingBlocked', { name: label, count: stockLeft },
                        label + '仅剩 ' + stockLeft + ' 份，库存不足禁止下单'), 'error');
                    return;
                }
                App.toast(T('cashier.dining.stockRemainingWarn', { name: label, count: stockLeft },
                    label + '库存只剩 ' + stockLeft + ' 份，继续下单会超卖'), 'warn');
            }
        }
        if (exist) exist.qty++;
        else state.cart.push(row);
        renderCart();
        renderProducts();
        requestGiftMatch();
    }

    function changeQty(key, delta) {
        var idx = -1;
        for (var i = 0; i < state.cart.length; i++) {
            if (cartKey(state.cart[i]) === key) { idx = i; break; }
        }
        if (idx < 0) return;
        var item = state.cart[idx];
        // 加量时同样受库存约束（赠品行不占库存）
        if (delta > 0 && !item.isGift) {
            // SKU 管库存的行看 SKU 库存，其余看菜品级库存
            var mp = menuOf(item.productId);
            var sk = (mp && item.skuId) ? skuOf(mp, item.skuId) : null;
            var on = mp && (sk ? sk.useStock : mp.useStock);
            var left = sk ? Number(sk.stockQty) : (mp ? Number(mp.stockQty) : 0);
            if (on && (item.qty + delta) > left) {
                var label = '「' + item.name + (sk && sk.name ? '（' + sk.name + '）' : '') + '」';
                if (state.hardBlock) {
                    App.toast(T('cashier.dining.stockRemainingBlocked', { name: label, count: left },
                        label + '仅剩 ' + left + ' 份，库存不足禁止下单'), 'error');
                    return;
                }
                App.toast(T('cashier.dining.stockRemainingWarn', { name: label, count: left },
                    label + '库存只剩 ' + left + ' 份，继续下单会超卖'), 'warn');
            }
        }
        state.cart[idx].qty += delta;
        if (state.cart[idx].qty <= 0) state.cart.splice(idx, 1);
        renderCart();
        renderProducts();
        requestGiftMatch();
    }

    function removeItem(key) {
        state.cart.forEach(function (c) {
            if (cartKey(c) === key && c.isGift && c.giftKey) {
                state.giftAck[c.giftKey] = true;   // 收银员不要这份赠品 → 本单不再自动加回
            }
        });
        state.cart = state.cart.filter(function (c) { return cartKey(c) !== key; });
        renderCart();
        renderProducts();
        requestGiftMatch();
    }

    /** 付费件数（不含赠品） */
    function newQtyCount() {
        return state.cart.reduce(function (s, c) { return s + (c.isGift ? 0 : c.qty); }, 0);
    }
    function newGiftCount() {
        return state.cart.reduce(function (s, c) { return s + (c.isGift ? c.qty : 0); }, 0);
    }
    function newItemCount() {
        return state.cart.filter(function (c) { return !c.isGift; }).length;
    }

    function newAmount() {
        return state.cart.reduce(function (s, c) { return s + c.price * c.qty; }, 0);
    }
    function orderedAmount() {
        var o = state.order;
        if (o && o.orderedAmount != null) return o.orderedAmount;
        return state.ordered.reduce(function (s, it) { return s + it.price * it.qty; }, 0);
    }

    function renderCart() {
        var list = $('cartList');
        var isAdd = state.ordered.length > 0;
        $('newSectionTitle').hidden = false;
        $('newSectionTitle').textContent = isAdd
            ? T('cashier.dining.newAdded', null, '新加 · 待下单（可增减 / 删除）')
            : T('cashier.dining.startOrder', null, '本次点菜（点击左侧菜品加入）');

        if (!state.cart.length) {
            list.innerHTML = '<div style="text-align:center;color:#9ca3af;padding:34px 0;font-size:13px;">' +
                (isAdd
                    ? T('cashier.dining.noNewDishes', null, '还没有新加菜品，点击左侧菜品加菜')
                    : T('cashier.dining.clickToStart', null, '点击左侧菜品开始点菜')) + '</div>';
        } else {
            list.innerHTML = state.cart.map(function (c) {
                var key = cartKey(c);
                if (c.isGift) {
                    return '<div class="cart-item gift">' +
                        '<div class="row1"><span class="dot"></span><span>' + esc(c.name) + '</span>' +
                            '<span class="gift-badge">' + T('cashier.dining.gift', null, '赠') + '</span>' +
                            '<span class="price">' + money(0) + '</span>' +
                            '<button class="del" data-key="' + esc(key) + '" title="' +
                            T('cashier.dining.dontWantGift', null, '不要这份赠品') + '">🗑</button></div>' +
                        '<div class="gift-note">' + esc(c.giftPromo || T('cashier.dining.giftFallback', null, '赠品')) + ' · ' +
                            esc(c.giftRule || '') + ' · ×' + c.qty + '</div>' +
                    '</div>';
                }
                return '<div class="cart-item">' +
                    '<div class="row1"><span class="dot"></span><span>' + esc(c.name) + '</span>' +
                        '<span class="price">' + money(c.price * c.qty) + '</span>' +
                        '<button class="del" data-key="' + esc(key) + '" title="' +
                        T('cashier.dining.delete', null, '删除') + '">🗑</button></div>' +
                    '<div class="row2"><span>' + esc(c.spec || T('cashier.dining.standard', null, '标准做法')) + '</span>' +
                        (c.comboId
                            ? '<span class="combo-tag">' + T('cashier.dining.combo', null, '套餐') + '</span>'
                            : '<span class="spec-chip" data-key="' + esc(key) + '">' +
                                T('cashier.dining.taste', null, '做法') + '</span>') + '</div>' +
                    '<div class="qty-control">' +
                        '<button class="qty-btn minus" data-key="' + esc(key) + '">−</button>' +
                        '<span class="qty-num">' + c.qty + '</span>' +
                        '<button class="qty-btn plus" data-key="' + esc(key) + '">+</button>' +
                    '</div>' +
                '</div>';
            }).join('');

            list.querySelectorAll('.qty-btn').forEach(function (b) {
                b.onclick = function () { changeQty(b.dataset.key, b.classList.contains('plus') ? 1 : -1); };
            });
            list.querySelectorAll('.del').forEach(function (b) {
                b.onclick = function () { removeItem(b.dataset.key); };
            });
            list.querySelectorAll('.spec-chip').forEach(function (b) {
                b.onclick = function () { openSpecEdit(b.dataset.key); };
            });
        }

        renderGiftBar();

        // 合计区（赠品不计入「项 / 件」，单列一行提示）
        var oAmt = orderedAmount(), nAmt = newAmount(), nQty = newQtyCount(), nGift = newGiftCount();
        var hasPay = newItemCount() > 0;
        $('orderedAmount').textContent = money(oAmt);
        var orderLabel = T('cashier.dining.currentOrder', {
            items: newItemCount(), qty: nQty
        }, '本次点菜（' + newItemCount() + ' 项 / ' + nQty + ' 件）');
        if (nGift > 0) orderLabel += T('cashier.dining.giftSuffix', { count: nGift }, ' + 赠 ' + nGift + ' 份');
        $('newLabel').textContent = orderLabel;
        $('newAmount').textContent = money(nAmt);
        $('totalAmount').textContent = money(oAmt + nAmt);
        $('btnCheckout').textContent = T('cashier.dining.checkout', { amount: money(oAmt + nAmt) },
            '去结账 · ' + money(oAmt + nAmt));
        $('btnSubmit').textContent = T('cashier.dining.submit', { amount: money(nAmt) },
            '下单 · ' + money(nAmt));
        $('btnSubmit').disabled = !hasPay;
        $('btnSubmit').style.opacity = hasPay ? 1 : .6;

        // 客显：有单显示实时合计/件数，空单回时钟画面
        if (App.cdShow) {
            if (state.cart.length) {
                var cdQty = 0;
                state.cart.forEach(function (c) { if (!c.isGift) cdQty += c.qty; });
                App.cdShow('TOTAL ' + money(oAmt + nAmt), cdQty + ' PCS');
            } else {
                App.cdClock();
            }
        }
    }

    // ===================== 统一「规格 / 加料 / 做法」弹窗 =====================
    /** 菜品是否需要弹窗：有规格组或有加料组都要弹（加料以前收银端根本选不到） */
    function hasSpecPick(p) {
        return !!(p && ((p.specGroups && p.specGroups.length) || (p.addonGroups && p.addonGroups.length)));
    }

    /** 明细显示文本：规格 + 加料 + 做法，如「大份·加蛋·免葱」 */
    function composeSpec(size, extra) {
        return [size, extra].filter(function (x) { return x; }).join('·').slice(0, 100);
    }

    /** 按 id 取菜品下的 SKU */
    function skuOf(p, skuId) {
        var list = p.skus || [];
        for (var i = 0; i < list.length; i++) if (list[i].id === skuId) return list[i];
        return null;
    }

    /** 已选的「参与 SKU」规格项 → comboKey 命中组合；统一价模式返回 null */
    function skuOfSelection(p, sel) { return SpecSkuCore.findSelectedSku(p, sel); }

    /** 按 SKU 定价时：某规格项对应的所有组合都售罄 → 该项置灰，避免选了才发现没货 */
    function soldoutSpecItems(p) { return SpecSkuCore.skuSoldoutMap(p); }

    /** 打开弹窗：mode='add' 菜品入车；mode='edit' 改购物车已有行 */
    function openSpecPick(p, mode, item) {
        var sel = {}, addonSel = {};
        (p.specGroups || []).forEach(function (g) {
            if (g.multi) { sel[g.id] = []; return; }
            // 单选组默认落在「默认项」，其次「不加价」那一档（如 标准），都没有就留空由收银员选
            var def = g.items.filter(function (it) { return it.isDefault; })[0];
            var zero = g.items.filter(function (it) { return Math.abs(Number(it.priceDiff) || 0) < 0.005; })[0];
            sel[g.id] = (def || zero) ? (def || zero).id : 0;
        });
        (p.addonGroups || []).forEach(function (g) { addonSel[g.id] = g.multi ? [] : 0; });

        var tags = [];
        if (mode === 'edit' && item) {
            // 编辑：把购物车行已选的规格 / 加料 / 做法回填，免得收银员重选一遍
            (p.specGroups || []).forEach(function (g) {
                var ids = item.specItemIds || [];
                if (g.multi) {
                    sel[g.id] = g.items.filter(function (it) { return ids.indexOf(it.id) >= 0; })
                        .map(function (it) { return it.id; });
                } else {
                    var hit = g.items.filter(function (it) { return ids.indexOf(it.id) >= 0; })[0];
                    sel[g.id] = hit ? hit.id : 0;
                }
            });
            (p.addonGroups || []).forEach(function (g) {
                var ids = item.addonItemIds || [];
                if (g.multi) {
                    addonSel[g.id] = g.items.filter(function (it) { return ids.indexOf(it.id) >= 0; })
                        .map(function (it) { return it.id; });
                } else {
                    var hit2 = g.items.filter(function (it) { return ids.indexOf(it.id) >= 0; })[0];
                    addonSel[g.id] = hit2 ? hit2.id : 0;
                }
            });
            tags = item.specExtra ? item.specExtra.split('·').filter(Boolean) : [];
        }

        state.specPick = { mode: mode || 'add', product: p, item: item || null, sel: sel, addonSel: addonSel };
        state.specTags = tags.slice();
        state.specEditKey = (mode === 'edit' && item) ? cartKey(item) : null;
        $('specItemName').textContent = p.name;
        $('specInput').value = '';
        $('specOkBtn').textContent = mode === 'edit'
            ? T('cashier.dining.saveChanges', null, '保存修改')
            : T('cashier.dining.add', null, '加入待下单');
        renderSpecPick();
        $('specMask').hidden = false;
    }

    /** 购物车「做法」按钮 → 打开弹窗改这一行 */
    function openSpecEdit(key) {
        for (var i = 0; i < state.cart.length; i++) {
            if (cartKey(state.cart[i]) !== key) continue;
            var p = menuOf(state.cart[i].productId);
            if (!p) { App.toast(T('cashier.dining.dishUnavailable', null, '菜品已下架，无法修改做法'), 'warn'); return; }
            openSpecPick(p, 'edit', state.cart[i]);
            return;
        }
    }

    /** 一组选项的 HTML：规格组 / 加料组共用 */
    function pickGroupHtml(g, kind, selMap, soldout) {
        var sel = selMap[g.id];
        var opts = g.items.map(function (it) {
            var on = g.multi ? (sel || []).indexOf(it.id) >= 0 : sel === it.id;
            var d = Number(kind === 'spec' ? it.priceDiff : it.price) || 0;
            var cls = 'size-opt' + (on ? ' on' : '') + (soldout && soldout[it.id] ? ' off' : '');
            return '<button class="' + cls + '" data-kind="' + kind + '" data-g="' + g.id + '" data-i="' + it.id + '">' +
                esc(it.name) + (d ? (d > 0 ? ' +' + d : ' ' + d) : '') + '</button>';
        }).join('');
        var tag = g.multi ? T('cashier.dining.multiSelect', null, '可多选')
            : (g.required ? T('cashier.dining.required', null, '必选') : T('cashier.dining.optional', null, '可选'));
        if (g.minSel || g.maxSel) tag += '（' + (g.minSel || 0) + '~' +
            (g.maxSel || T('cashier.dining.unlimited', null, '不限')) + '）';
        if (kind === 'spec' && g.inSku) tag += ' · ' + T('cashier.dining.priceDetermining', null, '决定价格');
        return '<div class="size-group' + (kind === 'addon' ? ' addon' : '') + '"><div class="size-gname">' +
            esc(g.name) + '<span class="size-req">' + tag + '</span></div>' +
            '<div class="size-opts">' + opts + '</div></div>';
    }

    function renderSpecPick() {
        var sp = state.specPick, p = sp.product;
        var soldout = p.skuMode ? soldoutSpecItems(p) : {};
        var html = '';
        (p.specGroups || []).forEach(function (g) { html += pickGroupHtml(g, 'spec', sp.sel, soldout); });
        (p.addonGroups || []).forEach(function (g) { html += pickGroupHtml(g, 'addon', sp.addonSel, null); });
        $('specPickGroups').innerHTML = html;
        $('specPickGroups').querySelectorAll('.size-opt').forEach(function (b) {
            b.onclick = function () { toggleSpecOpt(b.dataset.kind, b.dataset.g, b.dataset.i); };
        });
        renderSpecTags();
        updateSpecSummary();
    }

    function toggleSpecOpt(kind, gid, iid) {
        var sp = state.specPick, p = sp.product;
        var list = kind === 'spec' ? (p.specGroups || []) : (p.addonGroups || []);
        var g = list.filter(function (x) { return x.id === Number(gid); })[0];
        if (!g) return;
        var map = kind === 'spec' ? sp.sel : sp.addonSel;
        var gidN = Number(gid), iidN = Number(iid);
        if (g.multi) {
            var arr = map[gidN] || [];
            var i = arr.indexOf(iidN);
            if (i >= 0) arr.splice(i, 1); else arr.push(iidN);
            map[gidN] = arr;
        } else {
            map[gidN] = map[gidN] === iidN ? 0 : iidN;   // 再点一下取消
        }
        renderSpecPick();
    }

    function renderSpecTags() {
        $('specTags').innerHTML = SPEC_QUICK.map(function (t) {
            return '<button class="spec-tag' + (state.specTags.indexOf(t) >= 0 ? ' on' : '') +
                '" data-tag="' + t + '">' + t + '</button>';
        }).join('');
        $('specTags').querySelectorAll('.spec-tag').forEach(function (b) {
            b.onclick = function () {
                var t = b.dataset.tag;
                var i = state.specTags.indexOf(t);
                if (i >= 0) state.specTags.splice(i, 1); else state.specTags.push(t);
                renderSpecTags();
                updateSpecSummary();
            };
        });
    }

    /** 已选 → { extra, specNames, addonNames, specItemIds, addonItemIds, skuId, skuName, unitPrice, total } */
    function specPickResult() {
        var sp = state.specPick, p = sp.product;
        // 三重算法全部走共用模块：ID 收集、SKU 命中、单价累加（组合价里不再重复加规格差价）
        var ctx = SpecSkuCore.buildContext(p, sp.sel, sp.addonSel);
        var got = SpecSkuCore.collectSelectionIds(ctx.groups, ctx.selection);
        // 收银端只展示会员价标签，实收由服务端重算，所以这里不传会员标识
        var price = SpecSkuCore.calculateDisplayPrice(ctx, false);
        var sku = skuOfSelection(p, sp.sel);
        return {
            extra: price.extra,
            specNames: got.specNames,
            addonNames: got.addonNames,
            specItemIds: got.specItemIds,
            addonItemIds: got.addonItemIds,
            skuId: price.skuId,
            skuName: price.skuName,
            unitPrice: price.base,
            total: price.unitPrice,
            sku: sku
        };
    }

    function updateSpecSummary() {
        var sp = state.specPick, r = specPickResult();
        var txt = T('cashier.dining.unitPrice', { amount: money(r.total) }, '单价 ' + money(r.total));
        if (r.sku) {
            txt += '（' + esc(r.sku.name) + '）';
            if (r.sku.useStock) txt += ' · ' + T('cashier.dining.stockCount', { count: r.sku.stockQty }, '库存 ' + r.sku.stockQty);
        } else if (sp.product.skuMode) {
            txt += '（' + T('cashier.dining.comboPriceUnmatched', null, '未匹配到组合价，暂按菜品价') + '）';
        }
        if (r.extra) txt += '（' + T('cashier.dining.includedExtra', {
            amount: (r.extra > 0 ? '+' : '') + money(r.extra)
        }, '含加价 ' + (r.extra > 0 ? '+' : '') + money(r.extra)) + '）';
        var all = r.specNames.concat(r.addonNames).concat(state.specTags);
        if (all.length) txt += ' · ' + esc(all.join('·'));
        $('specSummary').innerHTML = txt;
    }

    /** 必选 / 单选 / 上下限 / 归属前置校验（服务端还会再拦一遍，这里只做即时提示） */
    function specPickMiss() {
        var sp = state.specPick, p = sp.product;
        // 与 H5、点餐宝同一份校验（以前这里自己手写过一份，漏了选项归属、单选组多值、
        // SKU 未命中组合三种情况，会把服务端最终要拒绝的东西先放过去）
        var ctx = SpecSkuCore.buildContext(p, sp.sel, sp.addonSel);
        var v = SpecSkuCore.validateSelections(ctx.groups, ctx.selection, {
            skuMode: SpecSkuCore.isSkuMode(p),
            sku: SpecSkuCore.findSelectedSku(p, ctx.selection)
        });
        return v.ok ? '' : v.message;
    }

    function confirmSpecPick() {
        var sp = state.specPick;
        if (!sp) { closeModal('specMask'); return; }
        var miss = specPickMiss();
        if (miss) { App.toast(miss, 'warn'); return; }

        var r = specPickResult();
        var typed = $('specInput').value.trim();
        var tags = state.specTags.slice();
        if (typed) tags.push(typed);
        var specExtra = tags.join('·').slice(0, 100);
        var spec = composeSpec(r.specNames.concat(r.addonNames).join('·'), specExtra);

        if (sp.mode === 'edit' && sp.item) {
            saveSpecPickTo(sp.item, r, spec, specExtra);
        } else {
            addToCart(sp.product, {
                spec: spec, specSize: r.specNames.join('·'), specExtra: specExtra,
                specText: r.specNames.join('·'), addonText: r.addonNames.join('·'),
                extra: r.extra, specItemIds: r.specItemIds, addonItemIds: r.addonItemIds,
                skuId: r.skuId, skuName: r.skuName, unitPrice: r.unitPrice
            });
        }
        closeModal('specMask');
    }

    /** 编辑模式落车：改完可能和另一行重合（如去掉了加料），重合就合并数量 */
    function saveSpecPickTo(item, r, spec, specExtra) {
        var idx = state.cart.indexOf(item);
        if (idx < 0) return;
        var row = {
            productId: item.productId, name: item.name,
            price: Math.round((r.unitPrice + r.extra) * 100) / 100,
            qty: item.qty, spec: spec, specSize: r.specNames.join('·'), specExtra: specExtra,
            specText: r.specNames.join('·'), addonText: r.addonNames.join('·'),
            specItemIds: r.specItemIds, addonItemIds: r.addonItemIds,
            skuId: r.skuId, skuName: r.skuName,
            taxRate: item.taxRate, taxType: item.taxType
        };
        var key = cartKey(row), dup = null, dupIdx = -1;
        for (var j = 0; j < state.cart.length; j++) {
            if (j !== idx && cartKey(state.cart[j]) === key) { dup = state.cart[j]; dupIdx = j; break; }
        }
        if (dup) {
            dup.qty += row.qty;
            state.cart.splice(idx, 1);
        } else {
            state.cart[idx] = row;
        }
        renderCart();
        renderProducts();
    }

    // ===================== 套餐选菜（分组 N 选 M） =====================
    /** 已选套餐项 → 加价合计 / 菜品名 / 套餐项 id（下单只上送 id，金额由服务端重算） */
    function comboPickResult() {
        var c = state.comboPick.combo, extra = 0, names = [], itemIds = [];
        c.groups.forEach(function (g) {
            var sel = state.comboPick.sel[g.id] || [];
            g.items.forEach(function (it) {
                if (sel.indexOf(it.id) < 0) return;
                extra += Number(it.extraPrice) || 0;
                names.push(it.name);
                itemIds.push(it.id);
            });
        });
        return {
            extra: Math.round(extra * 100) / 100,
            names: names,
            itemIds: itemIds,
            total: Math.round(((Number(c.price) || 0) + extra) * 100) / 100
        };
    }

    function openComboPick(c) {
        var sel = {};
        c.groups.forEach(function (g) { sel[g.id] = []; });
        state.comboPick = { combo: c, sel: sel };
        $('comboItemName').textContent = c.name;
        renderComboPick();
        $('comboMask').hidden = false;
    }

    function renderComboPick() {
        var c = state.comboPick.combo;
        $('comboGroups').innerHTML = c.groups.map(function (g) {
            var sel = state.comboPick.sel[g.id] || [];
            var opts = g.items.map(function (it) {
                var on = sel.indexOf(it.id) >= 0;
                var ep = Number(it.extraPrice) || 0;
                return '<button class="size-opt' + (on ? ' on' : '') + (it.soldout ? ' off' : '') +
                    '" data-g="' + g.id + '" data-i="' + it.id + '"' + (it.soldout ? ' disabled' : '') + '>' +
                    esc(it.name) + (ep ? (ep > 0 ? ' +' + ep : ' ' + ep) : '') +
                    (it.soldout ? '（' + T('cashier.dining.soldoutManual', null, '估清') + '）' : '') + '</button>';
            }).join('');
            var tag = (g.required
                ? T('cashier.dining.requiredCount', { count: g.pickCount }, '必选 ' + g.pickCount + ' 样')
                : T('cashier.dining.upTo', { count: g.pickCount }, '最多 ' + g.pickCount + ' 样')) +
                ' · ' + T('cashier.dining.selectedCount', { count: sel.length }, '已选 ' + sel.length);
            return '<div class="size-group"><div class="size-gname">' + esc(g.name) +
                '<span class="size-req">' + tag + '</span></div><div class="size-opts">' + opts + '</div></div>';
        }).join('');
        $('comboGroups').querySelectorAll('.size-opt').forEach(function (b) {
            b.onclick = function () { toggleComboPick(Number(b.dataset.g), Number(b.dataset.i)); };
        });
        updateComboSummary();
    }

    function toggleComboPick(gid, iid) {
        var c = state.comboPick.combo;
        var g = c.groups.filter(function (x) { return x.id === gid; })[0];
        if (!g) return;
        var sel = state.comboPick.sel[gid] || [];
        var i = sel.indexOf(iid);
        if (i >= 0) sel.splice(i, 1);
        else {
            if (sel.length >= g.pickCount) { App.toast(T('cashier.dining.upTo', { count: g.pickCount }, '最多选 ' + g.pickCount + ' 样'), 'warn'); return; }
            sel.push(iid);
        }
        state.comboPick.sel[gid] = sel;
        renderComboPick();
    }

    function updateComboSummary() {
        var r = comboPickResult();
        $('comboSummary').innerHTML = T('cashier.dining.unitPrice', { amount: money(r.total) }, '单价 ' + money(r.total)) +
            (r.extra ? '（' + T('cashier.dining.includedExtra', {
                amount: (r.extra > 0 ? '+' : '') + money(r.extra)
            }, '含换购加价 ' + (r.extra > 0 ? '+' : '') + money(r.extra)) + '）' : '') +
            (r.names.length ? ' · ' + esc(r.names.join('、')) : '');
    }

    function confirmComboPick() {
        var c = state.comboPick.combo;
        var miss = c.groups.filter(function (g) { return g.required && (state.comboPick.sel[g.id] || []).length !== g.pickCount; });
        if (miss.length) {
            App.toast(T('cashier.dining.mustSelectCount', { name: miss[0].name, count: miss[0].pickCount },
                '「' + miss[0].name + '」要选 ' + miss[0].pickCount + ' 样'), 'warn');
            return;
        }
        var r = comboPickResult();
        if (!r.itemIds.length) { App.toast(T('cashier.dining.pleaseSelectDish', null, '请先选菜'), 'warn'); return; }
        addComboToCart(c, r);
        closeModal('comboMask');
    }

    /** 套餐入购物车：明细上只留「套餐」一行，价格=套餐价+换购加价，选菜清单进 spec 便于核对 */
    function addComboToCart(c, r) {
        var spec = T('cashier.dining.comboIncluded', { items: r.names.join('/') }, '含：' + r.names.join('/'));
        var key = cartKey({ comboId: c.id, spec: spec });
        var exist = state.cart.filter(function (x) { return cartKey(x) === key; })[0];
        if (exist) exist.qty++;
        else state.cart.push({
            productId: 0, comboId: c.id, name: T('cashier.dining.combo', null, '套餐') + '·' + c.name,
            price: r.total, qty: 1, spec: spec, comboPicks: r.itemIds,
            taxRate: 0, taxType: ''
        });
        renderCart();
        renderProducts();
        // 套餐里的菜也算门店活动覆盖的菜品：赠品匹配按整单重算
        requestGiftMatch();
    }

    // ===================== 整单备注 =====================
    function openRemark() {
        $('remarkInput').value = state.remark || '';
        $('remarkMask').hidden = false;
    }

    function saveRemark() {
        var text = $('remarkInput').value.trim().slice(0, 200);
        state.remark = text;
        closeModal('remarkMask');
        if (!state.order) { App.toast(T('cashier.dining.remarkSaved', null, '备注将在下单时一并保存'), 'success'); return; }
        // 备注立即提交（items 为空 = 仅保存整单备注）
        submitToServer([], text);
    }

    // ===================== 下单 / 结账 =====================
    function submitOrder() {
        if (!newItemCount()) { App.toast(T('cashier.dining.selectDish', null, '请先选择菜品'), 'warn'); return; }
        var items = state.cart.map(function (c) {
            if (c.comboId) {   // 套餐行：只上送「选了哪些套餐项」，套餐价与加价由服务端重算
                return { comboId: c.comboId, qty: c.qty, picks: c.comboPicks || [] };
            }
            return {
                productId: c.productId, qty: c.qty, spec: c.spec, isGift: !!c.isGift,
                // 只上送 ID，价格与加价一律由服务端按 SKU / 规格项 / 加料项重算
                specItemIds: c.specItemIds || [],
                addonItemIds: c.addonItemIds || [],
                skuId: c.skuId || 0
            };
        });
        state.pendingSubmit = true;
        submitToServer(items, state.remark);
    }

    function submitToServer(items, remark) {
        var payload = {
            orderId: state.order ? state.order.id : (state.table.orderId || 0),
            orderMode: isQuickMode() ? 'quick' : 'table',
            items: items,
            remark: remark || '',
            operatorNo: App.operatorNo(),
            device: App.deviceName()
        };
        var fingerprint = JSON.stringify(payload);
        if (state.orderFingerprint && state.orderFingerprint !== fingerprint) {
            // 用户改动购物车/备注 = 新业务动作；旧 ID 只能重发旧载荷。
            slots.clear('order');
        }
        state.orderFingerprint = fingerprint;
        App.post({
            action: 'submitTableOrder',
            data: {
                orderId: payload.orderId,
                orderMode: payload.orderMode,
                items: payload.items,
                remark: payload.remark,
                operatorNo: payload.operatorNo,
                device: payload.device,
                // 业务幂等键（C33-01/C40-06）：同一次下单动作（含网络失败重试）原样复用，
                // 收到回执才换新；走 order 独立槽，催菜在途时也不会复用催菜的 ID
                clientActionId: takeClientActionId('order')
            }
        });
    }

    /**
     * 直接收款（不点菜）：保留原「收银点单」的快捷收款能力。
     * 写 orderMode=quick 的空上下文跳结账页，输金额即收；不创建桌台和取餐号。
     * 本单已有菜品时不提供该入口，避免与当前单混在一起。
     */
    function goQuickPay() {
        if (orderedAmount() + newAmount() > 0) {
            App.toast(T('cashier.dining.alreadyHasDishes', null, '本单已有菜品，请用「去结账」按菜品结算'), 'warn');
            return;
        }
        try {
            sessionStorage.setItem('checkoutData', JSON.stringify({
                items: [], totalAmount: 0,
                orderId: 0, orderNo: '',
                orderMode: 'quick', pickupNo: '',
                tableNo: '', area: '收银点餐',
                people: 0, waiter: '',
                openTime: '', durationMin: 0, remark: '', dishCount: 0
            }));
        } catch (e) { /* 忽略 */ }
        App.post({ action: 'navigate', page: 'pay' });
    }

    function goPay() {
        var oAmt = orderedAmount(), nAmt = newAmount();
        if (oAmt + nAmt <= 0) { App.toast(T('cashier.dining.nothingToPay', null, '还没有可结算的菜品'), 'warn'); return; }
        // 购物车里还有没下单的菜：先落库下单（否则后厨单/客单不出、结账金额也对不上），
        // 下单成功、明细刷新完成后再进结账页（见 tableActionResult / applyOrder）
        if (state.cart.length) {
            state.pendingPay = true;
            submitOrder();
            return;
        }
        openPayPage();
    }

    /** 组装结账页入参并跳转（goPay 在必要时会先补下单，再走到这里） */
    function openPayPage() {
        var oAmt = orderedAmount(), nAmt = newAmount();
        if (oAmt + nAmt <= 0) { App.toast(T('cashier.dining.nothingToPay', null, '还没有可结算的菜品'), 'warn'); return; }
        // 带上菜品 id 与分类 → 结账页据此匹配优惠活动范围；会员价/折扣开关 → 结账页按等级重算
        var metaOf = function (pid) {
            var p = state.menu.filter(function (m) { return m.id === Number(pid); })[0];
            return p || {};
        };
        // 规格 / 加料 / 做法随结账数据一起带过去：以前这里只传了 name/price/qty，
        // 导致结账单与预结单上的菜品行完全没有规格，顾客核对不了、后厨也追溯不到。
        var all = state.ordered.map(function (it) {
            var meta = metaOf(it.productId);
            return {
                productId: Number(it.productId) || 0, category: meta.category || '',
                name: it.name, price: it.price, qty: it.qty, taxRate: it.taxRate, taxType: it.taxType,
                spec: it.specText || it.spec || '',
                addon: it.addonText || '', taste: it.tasteText || '', skuName: it.skuName || '',
                memberPrice: meta.memberPrice != null ? Number(meta.memberPrice) : null,
                memberDiscount: meta.memberDiscount !== false,
                promoDiscount: meta.promoDiscount !== false
            };
        }).concat(state.cart.map(function (c) {
            var meta = metaOf(c.productId);
            return {
                productId: Number(c.productId) || 0, category: meta.category || '',
                name: c.name, price: c.price, qty: c.qty, taxRate: c.taxRate, taxType: c.taxType,
                spec: c.specText || c.spec || '',
                addon: c.addonText || '', taste: c.specExtra || '', skuName: c.skuName || '',
                memberPrice: c.isGift ? 0 : (meta.memberPrice != null ? Number(meta.memberPrice) : null),
                memberDiscount: c.isGift ? false : meta.memberDiscount !== false,
                promoDiscount: c.isGift ? false : meta.promoDiscount !== false
            };
        }));
        var o = state.order || {};
        try {
            sessionStorage.setItem('checkoutData', JSON.stringify({
                items: all,
                totalAmount: Math.round((oAmt + nAmt) * 100) / 100,
                // 并台组：收款一律记到主单（组内任意一桌发起结账都收整组）
                orderId: o.mergeRoot || o.id || state.table.orderId || 0,
                mergeRoot: o.mergeRoot || 0,
                mergeTables: o.mergeTables || [],
                isMergeGroup: !!o.isMergeGroup,
                orderNo: o.orderNo || '',
                orderMode: isQuickMode() ? 'quick' : 'table',
                pickupNo: o.pickupNo || state.table.pickupNo || '',
                tableNo: isQuickMode() ? '' : (state.table.tableNo || o.tableNo || ''),
                area: isQuickMode() ? '收银点餐' : (state.table.area || ''),
                people: o.people || state.table.people || 0,
                waiter: o.waiter || state.table.waiter || '',
                openTime: o.orderTime || o.openTime || '',
                durationMin: o.durationMin || 0,
                remark: o.remark || state.remark || '',
                dishCount: o.dishCount || state.ordered.length
            }));
        } catch (e) { /* 忽略 */ }
        App.post({ action: 'navigate', page: 'pay' });
    }

    // ===================== 顶栏工具 =====================
    function openMember() { App.toast('会员功能即将上线，敬请期待'); }
    function goMemberRecharge() { App.navTo('member'); }   // 储值引导 → 会员管理页充值
    function closeModal(id) { $(id).hidden = true; }
    function goBack() {
        App.navTo(isQuickMode() ? 'main' : 'tables');
    }

    // ===================== 客单（点餐单）打印 =====================
    /** 门店信息（登录后缓存，与小票页同源） */
    function shopMeta() {
        try { return JSON.parse(localStorage.getItem('shopInfo') || '{}') || {}; }
        catch (e) { return {}; }
    }

    /**
     * 组装客单内容：整单 = 已下单明细（state.ordered）。
     * docType='guest' 让宿主跳过「收款明细 / 实收找零 / 结清状态」——
     * 客单是给顾客核对菜品的，不是结账凭证。
     */
    function buildGuestReceipt() {
        var t = state.table || {};
        var o = state.order || {};
        var shop = shopMeta();
        // 规格 / 加料 / 做法分开给宿主，客单上顾客能逐项核对（加料不再埋在规格括号里）
        var items = (state.ordered || []).map(function (it) {
            return {
                name: it.name || '',
                spec: it.specText || it.spec || '',
                addon: it.addonText || '',
                taste: it.tasteText || '',
                skuName: it.skuName || '',
                price: Number(it.price) || 0,
                qty: Number(it.qty) || 0
            };
        });
        var total = 0;
        items.forEach(function (x) { total += x.price * x.qty; });
        var opName = App.operatorName ? App.operatorName() : '';
        var opNo = App.operatorNo ? App.operatorNo() : '';
        return {
            docType: 'guest',
            title: '客单',
            shopName: shop.shopName || '',
            address: shop.address || '',
            phone: shop.phone || '',
            orderNo: String(o.orderNo || ''),
            pickupNo: String(o.pickupNo || t.pickupNo || ''),
            tableNo: isQuickMode() ? '' : String(t.tableNo || ''),
            area: isQuickMode() ? '收银点餐' : (t.area || ''),
            people: isQuickMode() ? 0 : (Number(o.people || t.people) || 0),
            waiter: o.waiter || t.waiter || '',
            operator: opName ? (opName + (opNo ? '（' + opNo + '）' : '')) : opNo,
            openTime: o.orderTime || o.openTime || '',
            remark: state.remark || '',
            items: items,
            payments: [],
            totalAmount: Math.round(total * 100) / 100,
            settled: false
        };
    }

    /** silent=true：下单后自动出单，成功不弹提示（失败仍提示） */
    function printReceipt(silent) {
        var r = buildGuestReceipt();
        if (!r.items.length) {
            if (!silent) App.toast('还没有已下单的菜品，无法打印客单', 'warn');
            return;
        }
        state.printSilent = !!silent;
        state.printDocType = r.docType || 'guest';
        App.post({ action: 'printReceipt', data: r });
    }

    window.goBack = goBack;
    window.openMember = openMember;
    window.goMemberRecharge = goMemberRecharge;
    window.openRemark = openRemark;
    window.printReceipt = printReceipt;
    window.submitOrder = submitOrder;
    window.goPay = goPay;
    window.goQuickPay = goQuickPay;
    window.confirmSpecPick = confirmSpecPick;
    window.confirmComboPick = confirmComboPick;
    window.saveRemark = saveRemark;
    window.closeModal = closeModal;
    window.rushSelected = rushSelected;
    window.returnSelected = returnSelected;
    window.toggleMore = toggleMore;
    window.pickTable = pickTable;
    window.cancelOrder = cancelOrder;
    window.closeCancelModal = closeCancelModal;
    window.submitCancelOrder = submitCancelOrder;
    window.printPrebill = printPrebill;
    window.confirmYes = confirmYes;
    window.closePwdModal = closePwdModal;
    window.submitReturnPwd = submitReturnPwd;

    window.addEventListener('DOMContentLoaded', boot);
})();
