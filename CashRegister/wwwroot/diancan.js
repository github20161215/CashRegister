/**
 * diancan.js — 收银端「桌台点餐（点菜 / 加菜续点）」
 * 数据来自 C#：
 *   {action:'renderPosMenu',  data:[{id,name,category,price,stockQty,sales,soldout}]}
 *   {action:'renderTableOrder', data:{success,message,data:{order,table,shopName,items}}}
 * 写操作：App.post({action:'submitTableOrder', data:{orderId, items, remark, operatorNo, device}})
 *         C# 回执 {action:'tableActionResult', data:{success,message}}，成功后自动重推 renderTableOrder
 */
(function () {
    // 本页客显由购物车内容接管（合计/件数，空单回时钟），不用 common.js 的闲置时钟
    window.CD_NO_IDLE = true;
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
        specEditKey: null,      // 正在编辑做法的购物车项 key
        specTags: [],
        sizePick: null,         // 正在选规格的菜品 { product, sel: { 组id: 规格项id | 规格项id[] } }
        combos: [],             // 在店在售套餐（随 loadPosMenu 一起下发）
        comboPick: null,        // 正在选菜的套餐 { combo, sel: { 组id: [套餐项id...] } }
        gifts: [],              // 买赠应赠清单（服务端算）
        hints: [],              // 不减免本单的活动提示（买赠/储值赠送）
        giftAck: {},            // 收银员手动删掉的赠品（promoId|productId|应赠数 → true）
        promoSeq: 0,            // 活动匹配请求序号（丢弃过期回包）
        promoLoading: false,
        hardBlock: false,       // 门店设置：库存不足是否禁止下单（由 stockSettings 拉取）
        printSilent: false,     // 本次客单打印是否静默（下单后自动出单时不抢提示）
        printAfterReload: false, // 下单成功后：明细刷新完成即自动打一张客单
        pendingPay: false,      // 点「去结账」时购物车还有菜 → 先下单，成功后再进结账页
        payAfterReload: false,  // 明细刷新完成即跳结账页（配合 pendingPay）
        selected: {},           // 已下单区勾选的明细行 itemId → 1
        tables: [],             // 桌台列表（转台/并台选目标用）
        pickMode: '',           // '' | move | merge
        lastAction: ''          // 最近一次桌台类写操作，用于回执后决定去留
    };
    var SPEC_QUICK = ['微辣', '免葱', '少辣', '不要香菜', '加急'];
    var COMBO_CAT = '套餐';     // 虚拟分类：套餐专区（不是 tbl_product_categories 里的分类）
    var PALETTE = ['#10b981', '#0ea5e9', '#f97316', '#3b82f6', '#8b5cf6', '#14b8a6', '#f59e0b', '#ec4899', '#22c55e', '#6366f1'];
    var CAT_ICONS = { '热菜': '🔥', '烧烤': '🍢', '面食': '🍜', '主食': '🍚', '汤类': '🍲', '凉菜': '🥗', '酒水': '🍺', '甜点': '🍰', '饮品': '🥤' };

    function $(id) { return document.getElementById(id); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function money(n) { return '¥' + (Math.round(n * 100) / 100).toFixed(2); }

    // ===================== 初始化 =====================
    function boot() {
        try {
            state.table = JSON.parse(sessionStorage.getItem('currentTable') || 'null');
        } catch (e) { state.table = null; }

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

        App.onMessage(function (event) {
            var msg = event.data || {};
            if (msg.action === 'renderPosMenu') {
                state.menu = msg.data || [];
                state.combos = msg.combos || [];
                buildCategories();
                renderCategories();
                renderProducts();
            } else if (msg.action === 'renderTableOrder') {
                applyOrder(msg.data || {});
            } else if (msg.action === 'defaultTableResult') {
                // 默认桌台 0000 回执（首页「收银点单」直连 / 本页兜底）
                var dt = msg.data || {};
                if (!dt.success) {
                    $('tableInfo').textContent = '当前桌台 —（' + (dt.message || '获取默认桌台失败') + '）';
                    App.toast(dt.message || '获取默认桌台失败', 'error');
                    return;
                }
                var tt = dt.data || {};
                state.table = {
                    tableId: tt.tableId || 0, tableNo: tt.tableNo || '0000', area: tt.area || '',
                    people: tt.people || 1, waiter: tt.waiter || '',
                    orderId: tt.orderId || 0, state: tt.state || 'dining'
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
                // 首次下单由服务端建单（快捷单延迟建单）：把新 orderId 写回上下文，后续明细/结账/打印都要用
                if (d.success && d.data && Number(d.data.orderId) > 0 &&
                    state.table && !(Number(state.table.orderId) > 0)) {
                    state.table.orderId = Number(d.data.orderId);
                    try { sessionStorage.setItem('currentTable', JSON.stringify(state.table)); } catch (e) { /* 忽略 */ }
                }
                App.toast(d.message || (d.success ? '操作成功' : '操作失败'),
                    d.success ? 'success' : 'error');
                // 库存提醒（服务端回执）：售罄自动估清 / 低于预警值
                if (d.success && d.stockTip) {
                    setTimeout(function () { App.toast('库存提醒：' + d.stockTip, 'warn'); }, 900);
                }
                // 退菜要重算金额；催菜只刷标记
                if (d.success && state.lastAction === 'orderItemReturn') {
                    state.lastAction = '';
                    reloadOrderDetail();
                } else if (d.success && state.lastAction === 'kdsFlag') {
                    state.lastAction = '';
                    reloadOrderDetail();
                } else if (d.success && (state.lastAction === 'cancelTableOrder'
                           || state.lastAction === 'moveTable' || state.lastAction === 'mergeTable')) {
                    // 桌台关系已变：回桌台图看结果，避免停在一张已不存在的单上
                    state.lastAction = '';
                    App.navTo('tables');
                    return;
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
                if (!pr.success) App.toast(pr.message || '客单打印失败', 'error');
                else if (!state.printSilent) {
                    App.toast('客单已发送到打印机' + (pr.printer ? '：' + pr.printer : ''), 'success', 2500);
                }
                state.printSilent = false;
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
        ['specMask', 'remarkMask', 'sizeMask', 'comboMask'].forEach(function (id) {
            $(id).addEventListener('click', function (e) {
                if (e.target === this) closeModal(id);
            });
        });

        if (!state.table || (!state.table.orderId && !state.table.tableId)) {
            // 收银点单直连 / 无桌台上下文：2026.10.21.5 起不再预建 0000 空单，
            // 本地直接进入「未点单」状态，第一次提交菜品时才由服务端建单（不点菜退出 = 不产生订单）
            state.table = {
                tableId: 0, tableNo: '0000', area: '默认', people: 1,
                waiter: '', orderId: 0, state: 'new'
            };
            try { sessionStorage.setItem('currentTable', JSON.stringify(state.table)); } catch (e) { /* 忽略 */ }
        }
        startWithTable();
    }

    /** 桌台上下文就绪后：渲染桌台信息 + 拉菜单 / 订单明细 / 库存设置 */
    function startWithTable() {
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
        $('ohTableNo').textContent = t.tableNo || '—';
        $('tableInfo').textContent = '当前桌台 ' + (t.tableNo || '—') +
            (t.area ? ' · ' + t.area : '') +
            ' · ' + (t.people || 0) + '人' +
            (t.waiter ? ' · 服务员 ' + t.waiter : '');
        $('ohLine1').textContent = '堂食 · ' + (t.people || 0) + ' 人 · 点菜';
    }

    // ===================== 订单明细 =====================
    function applyOrder(res) {
        if (!res.success) {
            state.printAfterReload = false;   // 明细没刷新成功就不打客单，避免打出旧单
            state.payAfterReload = false;     // 明细没刷新成功就不进结账页
            App.toast(res.message || '加载订单明细失败', 'error');
            $('orderedSection').hidden = true;
            renderCart();
            return;
        }
        var d = res.data || {};
        state.order = d.order || null;
        state.ordered = d.items || [];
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
        $('pageTitle').textContent = '桌台点餐 · ' + (isAdd ? '加菜' : '点菜');
        $('ohLine1').textContent = '堂食 · ' + (o.people || 0) + ' 人 · ' + (isAdd ? '加菜' : '点菜');
        var badge = $('ohBadge');
        if (isAdd) {
            badge.textContent = '已下单 ' + o.dishCount + ' 道 · 已送后厨';
            badge.hidden = false;
        } else {
            badge.hidden = true;
        }
        var dur = o.durationMin || 0;
        var durText = dur < 60 ? dur + ' 分钟' : Math.floor(dur / 60) + ' 小时 ' + (dur % 60) + ' 分钟';
        var line2 = '单号 #' + (o.orderNo || o.id) +
            ' · ' + (o.openTime || '') + ' 开台 · 已用餐 ' + durText;
        // 并台组：提示整组桌号，结账按组合计收
        if (o.isMergeGroup && (o.mergeTables || []).length) {
            line2 += ' · ⇄ 并台 ' + o.mergeTables.join('+') + '（统一结账）';
        }
        $('ohLine2').textContent = line2;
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
        // 明细刷新后清掉已退完/已不存在的勾选：退成功的行 effQty 归零自动取消勾选，
        // 退失败（如密码错）的行 effQty 不变 → 勾选保留，用户直接再点退菜即可重试
        var usable = {};
        state.ordered.forEach(function (it) {
            if ((Number(it.effQty) || 0) > 0) usable[it.id] = 1;
        });
        Object.keys(state.selected).forEach(function (k) {
            if (!usable[k]) delete state.selected[k];
        });
        box.innerHTML = state.ordered.map(function (it) {
            var sub = [];
            if (it.spec) sub.push(esc(it.spec));
            sub.push('×' + it.qty + (it.servedQty > 0 ? ' · 已上 ' + it.servedQty + ' 份' : ' · 待上'));
            if (it.rushed) sub.push('<span class="tag-rush">已催菜</span>');
            if (grouped && it.tableNo) sub.push(esc(it.tableNo));   // 并台后标明菜品来自哪张桌
            var on = !!state.selected[it.id];
            var off = (Number(it.effQty) || 0) <= 0;                // 已全退的行不可再操作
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
        if (t) t.textContent = n > 0 ? ('已下单（已选 ' + n + ' 道）') : '已下单（勾选可催菜 / 退菜）';
    }

    function toggleSelect(el) {
        var id = Number(el.getAttribute('data-item'));
        if (!id || el.classList.contains('is-off')) return;
        if (state.selected[id]) delete state.selected[id];
        else state.selected[id] = 1;
        el.classList.toggle('checked');
        updateOrderedTools();
    }

    /** 催菜：按勾选行的后厨票号标记（拿不到票号就跳过，说明后厨还没建票） */
    function rushSelected() {
        var list = selectedItems();
        if (!list.length) return;
        var items = [];
        list.forEach(function (it) { if (it.ticketId > 0) items.push({ id: Number(it.ticketId) }); });
        if (!items.length) {
            App.toast('这些菜还没进后厨（未生成票），暂时不能催菜', 'warn');
            return;
        }
        state.lastAction = 'kdsFlag';
        App.post({ action: 'kdsFlag', data: { flag: 'rush', on: 1, items: items } });
        state.selected = {};
        renderOrderedList();
    }

    /** 退菜：整行剩余份数退掉（份数 >1 时在确认框里写明）
     *  店长/管理员 → 确认后直接退；其余角色 → 先输本人退菜密码（店长端员工账号里设置） */
    function returnSelected() {
        var list = selectedItems();
        if (!list.length) return;
        var total = 0;
        list.forEach(function (it) { total += Number(it.effQty) || 0; });
        if (total <= 0) { App.toast('选中的菜品已全部退完', 'warn'); return; }
        var names = returnSummary(list);
        if (!noReturnPwdNeeded()) {
            askReturnPwd('将退掉：' + names + '\n请输入退菜密码授权', '', function (pwd) {
                doReturnItems(list, pwd);
            });
            return;
        }
        askConfirm('确认退菜',
            '将退掉：' + names + '\n退菜会冲减订单金额与后厨票，操作不可撤销。',
            function () { doReturnItems(list, ''); });
    }

    /** 逐行提交退菜（多行时串行，避免并发改金额打架）；pwd 为空表示免密 */
    function doReturnItems(list, pwd) {
        var seq = list.slice();
        var i = 0;
        (function next() {
            if (i >= seq.length) return; // 每笔退菜成功后已各自刷新明细，不再补发空请求（空 data 必报「桌台尚未开台」）
            var it = seq[i++];
            var payload = {
                orderId: (state.order && state.order.id) || 0,
                itemId: Number(it.id),
                qty: Number(it.effQty) || 0,
                reason: '点餐页手动退菜',
                operatorNo: App.operatorNo ? App.operatorNo() : '',
                device: '收银机'
            };
            if (pwd) payload.returnPassword = pwd;   // 只在内存里带到本次请求，不落 localStorage
            state.lastAction = 'orderItemReturn';
            App.post({ action: 'orderItemReturn', data: payload });
            setTimeout(next, 350);
        })();
    }

    // ===================== 更多操作：加菜 / 转台 / 并台 / 撤台 / 预结单 =====================
    function toggleMore() {
        var m = $('moreMenu');
        if (!m) return;
        m.hidden = !m.hidden;
    }

    /** 加菜：回到左侧菜单，直接选菜后点「下单」即可（本页就是点餐页） */
    function focusMenu() {
        $('moreMenu').hidden = true;
        var grid = $('productGrid');
        if (grid) grid.closest('.main').scrollTop = 0;
        var kw = $('searchInput');
        if (kw) { try { kw.focus(); } catch (e) {} }
        App.toast('在左侧选菜，选完点「下单」即为加菜', 'info', 2200);
    }

    function pickTable(mode) {
        $('moreMenu').hidden = true;
        state.pickMode = mode;
        $('pickTitle').textContent = mode === 'move' ? '转台：选择目标空闲桌台' : '并台：选择要并入的桌台（用餐中）';
        $('pickList').innerHTML = '<div class="pick-empty">正在读取桌台…</div>';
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
            : '<div class="pick-empty">' + (state.pickMode === 'move' ? '没有空闲桌台' : '没有可并入的用餐中桌台') + '</div>';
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
        App.toast(isMove ? '正在转台…' : '正在并台…', 'info', 1200);
    }

    function cancelOrder() {
        $('moreMenu').hidden = true;
        var no = (state.order && state.order.orderNo) || '';
        if (!state.order || !state.order.id) { App.toast('没有进行中的订单', 'warn'); return; }
        askConfirm('确认撤台',
            '订单 #' + no + ' 将整单作废，菜品与后厨票一并撤销，桌台释放为空闲。\n撤台不可撤销。',
            function () {
                state.lastAction = 'cancelTableOrder';
                App.post({
                    action: 'cancelTableOrder',
                    data: {
                        orderId: Number(state.order.id),
                        tableId: (state.table && state.table.tableId) || 0,
                        reason: '点餐页手动撤台'
                    }
                });
            });
    }

    /** 预结单：不打收款明细，只给顾客核对金额 */
    function printPrebill() {
        $('moreMenu').hidden = true;
        var r = buildGuestReceipt();
        if (!r.items.length) { App.toast('还没有已下单的菜品，无法打印预结单', 'warn'); return; }
        r.docType = 'prebill';
        r.title = '预结单';
        r.settled = false;
        state.printSilent = false;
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
            return '「' + it.name + '」×' + (Number(it.effQty) || 0);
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
            errEl.textContent = '请输入 4-8 位数字退菜密码';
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
                '<span class="g-tag">已赠 ' + qty + ' 份</span></div>');
        });
        state.hints.forEach(function (h) {
            if (h.ptype !== '储值赠送') return;
            lines.push('<div class="gift-line deposit clickable" title="点击前往会员管理储值" ' +
                'onclick="goMemberRecharge()"><span class="g-ic">💳</span>' +
                '<span><b>' + esc(h.name) + '</b> ' + esc(h.ruleText) + '</span>' +
                '<span class="g-tag">去储值 ›</span></div>');
        });
        if (!lines.length) { bar.hidden = true; bar.innerHTML = ''; return; }
        bar.hidden = false;
        bar.innerHTML = lines.join('');
    }

    // ===================== 菜单 =====================
    function buildCategories() {
        var cats = [];
        state.menu.forEach(function (p) {
            if (cats.indexOf(p.category) < 0) cats.push(p.category);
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

    function renderProducts() {
        var grid = $('productGrid');
        if (state.activeCat === COMBO_CAT) { renderCombos(); return; }
        var list = visibleProducts();
        if (!list.length) {
            grid.innerHTML = '<div class="empty-tip">🍽️ 该分类暂无菜品</div>';
            return;
        }
        grid.innerHTML = list.map(function (p, i) {
            var badge = '';
            if (p.soldout) {
                // 启用库存管控且库存耗尽 → 已售罄；人工沽清 → 已估清
                badge = '<span class="badge">' + (p.useStock && Number(p.stockQty) <= 0 ? '已售罄' : '已估清') + '</span>';
            } else if (inCart(p.id)) {
                badge = '<span class="badge new">新加</span>';
            } else if (p.useStock && p.stockQty > 0 && (p.stockQty <= 20 || state.hardBlock)) {
                // 开启「库存不足禁止下单」时，剩余数即下单上限 → 明确标注「限购」
                badge = '<span class="badge">' + (state.hardBlock ? '限购 ' + p.stockQty : '剩 ' + p.stockQty) + '</span>';
            }
            var desc = esc(p.category) + ' · 现做';
            var mTag = (p.memberPrice != null && Number(p.memberPrice) > 0 && Number(p.memberPrice) < Number(p.price))
                ? '<span class="m-price">会员 ¥' + p.memberPrice + '</span>' : '';
            return '<div class="pcard' + (p.soldout ? ' soldout' : '') + '" data-id="' + p.id + '">' +
                '<div class="img" style="background:' + PALETTE[i % PALETTE.length] + '">' +
                    emojiOf(p.name) + badge + '</div>' +
                '<div class="info">' +
                    '<div class="name">' + esc(p.name) + '</div>' +
                    '<div class="desc">' + desc + '</div>' +
                    '<div class="bottom"><span class="price">' + p.price + '</span>' + mTag +
                    '<span class="sales">月售 ' + (p.sales || 0) + '</span></div>' +
                '</div>' +
            '</div>';
        }).join('');
        grid.querySelectorAll('.pcard').forEach(function (card) {
            card.onclick = function () {
                var p = state.menu.filter(function (x) { return x.id === Number(card.dataset.id); })[0];
                if (!p) return;
                if (p.soldout) {
                    App.toast(p.useStock && Number(p.stockQty) <= 0
                        ? '「' + p.name + '」库存已售罄，请先补货'
                        : '「' + p.name + '」已估清，暂时不能下单', 'warn');
                    return;
                }
                // 带规格的菜品（大/中/小份、辣度…）先选规格再入单，加价随规格项走
                if (hasSizeSpec(p)) { openSizePick(p); return; }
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
            grid.innerHTML = '<div class="empty-tip">🍱 暂无在售套餐</div>';
            return;
        }
        grid.innerHTML = list.map(function (c, i) {
            var dishCount = 0;
            c.groups.forEach(function (g) { dishCount += g.items.length; });
            var badge = c.available
                ? '<span class="badge combo">' + c.groups.length + ' 组可选</span>'
                : '<span class="badge">暂不可点</span>';
            var save = c.origTotal > c.price ? '省 ¥' + (Math.round((c.origTotal - c.price) * 100) / 100) : '';
            return '<div class="pcard' + (c.available ? ' combo' : ' soldout') + '" data-combo="' + c.id + '">' +
                '<div class="img" style="background:' + PALETTE[i % PALETTE.length] + '">🍱' + badge + '</div>' +
                '<div class="info">' +
                    '<div class="name">' + esc(c.name) + '</div>' +
                    '<div class="desc">' + c.groups.length + ' 组 · ' + dishCount + ' 道候选</div>' +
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
                if (!c.available) { App.toast('「' + c.name + '」的在售菜品不足，暂时不能点', 'warn'); return; }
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
    function cartKey(pid, spec) { return pid + '|' + (spec || ''); }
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

    function addToCart(p, size, extra, itemIds) {
        size = size || '';
        extra = Math.round((Number(extra) || 0) * 100) / 100;
        var key = cartKey(p.id, size);
        var exist = state.cart.filter(function (c) { return cartKey(c.productId, c.spec) === key; })[0];
        // 启用库存管控：超出剩余库存时，按门店开关决定「拦截」还是「仅提示」
        if (p.useStock) {
            var wantQty = (exist ? exist.qty : 0) + 1;
            if (wantQty > Number(p.stockQty)) {
                if (state.hardBlock) {
                    App.toast('「' + p.name + '」仅剩 ' + p.stockQty + ' 份，库存不足禁止下单', 'error');
                    return;
                }
                App.toast('「' + p.name + '」库存只剩 ' + p.stockQty + ' 份，继续下单会超卖', 'warn');
            }
        }
        if (exist) exist.qty++;
        else state.cart.push({
            productId: p.id, name: p.name, price: Math.round(((Number(p.price) || 0) + extra) * 100) / 100,
            qty: 1, spec: size, specSize: size, specItemIds: itemIds || [],
            taxRate: p.taxRate, taxType: p.taxType
        });
        renderCart();
        renderProducts();
        requestGiftMatch();
    }

    function changeQty(key, delta) {
        var idx = -1;
        for (var i = 0; i < state.cart.length; i++) {
            if (cartKey(state.cart[i].productId, state.cart[i].spec) === key) { idx = i; break; }
        }
        if (idx < 0) return;
        var item = state.cart[idx];
        // 加量时同样受库存约束（赠品行不占库存）
        if (delta > 0 && !item.isGift) {
            var mp = menuOf(item.productId);
            if (mp && mp.useStock && (item.qty + delta) > Number(mp.stockQty)) {
                if (state.hardBlock) {
                    App.toast('「' + item.name + '」仅剩 ' + mp.stockQty + ' 份，库存不足禁止下单', 'error');
                    return;
                }
                App.toast('「' + item.name + '」库存只剩 ' + mp.stockQty + ' 份，继续下单会超卖', 'warn');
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
            if (cartKey(c.productId, c.spec) === key && c.isGift && c.giftKey) {
                state.giftAck[c.giftKey] = true;   // 收银员不要这份赠品 → 本单不再自动加回
            }
        });
        state.cart = state.cart.filter(function (c) { return cartKey(c.productId, c.spec) !== key; });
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
        $('newSectionTitle').textContent = (isAdd ? '新加 · 待下单（可增减 / 删除）' : '本次点菜（点击左侧菜品加入）');

        if (!state.cart.length) {
            list.innerHTML = '<div style="text-align:center;color:#9ca3af;padding:34px 0;font-size:13px;">' +
                (isAdd ? '还没有新加菜品，点击左侧菜品加菜' : '点击左侧菜品开始点菜') + '</div>';
        } else {
            list.innerHTML = state.cart.map(function (c) {
                var key = cartKey(c.productId, c.spec);
                if (c.isGift) {
                    return '<div class="cart-item gift">' +
                        '<div class="row1"><span class="dot"></span><span>' + esc(c.name) + '</span>' +
                            '<span class="gift-badge">赠</span>' +
                            '<span class="price">' + money(0) + '</span>' +
                            '<button class="del" data-key="' + esc(key) + '" title="不要这份赠品">🗑</button></div>' +
                        '<div class="gift-note">' + esc(c.giftPromo || '赠品') + ' · ' +
                            esc(c.giftRule || '') + ' · ×' + c.qty + '</div>' +
                    '</div>';
                }
                return '<div class="cart-item">' +
                    '<div class="row1"><span class="dot"></span><span>' + esc(c.name) + '</span>' +
                        '<span class="price">' + money(c.price * c.qty) + '</span>' +
                        '<button class="del" data-key="' + esc(key) + '" title="删除">🗑</button></div>' +
                    '<div class="row2"><span>' + esc(c.spec || '标准做法') + '</span>' +
                        (c.comboId
                            ? '<span class="combo-tag">套餐</span>'
                            : '<span class="spec-chip" data-key="' + esc(key) + '">做法</span>') + '</div>' +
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
                b.onclick = function () { openSpec(b.dataset.key); };
            });
        }

        renderGiftBar();

        // 合计区（赠品不计入「项 / 件」，单列一行提示）
        var oAmt = orderedAmount(), nAmt = newAmount(), nQty = newQtyCount(), nGift = newGiftCount();
        var hasPay = newItemCount() > 0;
        $('orderedAmount').textContent = money(oAmt);
        $('newLabel').textContent = (isAdd ? '本次加菜' : '本次点菜') +
            '（' + newItemCount() + ' 项 / ' + nQty + ' 件' + (nGift > 0 ? ' + 赠 ' + nGift + ' 份' : '') + '）';
        $('newAmount').textContent = money(nAmt);
        $('totalAmount').textContent = money(oAmt + nAmt);
        $('btnCheckout').textContent = '去结账 · ' + money(oAmt + nAmt);
        $('btnSubmit').textContent = '下单 · ' + money(nAmt);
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

    // ===================== 单品做法 =====================
    function openSpec(key) {
        var item = null;
        for (var i = 0; i < state.cart.length; i++) {
            if (cartKey(state.cart[i].productId, state.cart[i].spec) === key) { item = state.cart[i]; break; }
        }
        if (!item) return;
        state.specEditKey = key;
        // 只编辑「做法/口味」，规格（份量等）留在 item.specSize 里不被冲掉
        state.specTags = item.specExtra ? item.specExtra.split('·') : [];
        $('specItemName').textContent = item.name;
        $('specInput').value = '';
        renderSpecTags();
        $('specMask').hidden = false;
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
            };
        });
    }

    function saveSpec() {
        var item = null, idx = -1;
        for (var i = 0; i < state.cart.length; i++) {
            if (cartKey(state.cart[i].productId, state.cart[i].spec) === state.specEditKey) { item = state.cart[i]; idx = i; break; }
        }
        if (!item) { closeModal('specMask'); return; }
        var extra = $('specInput').value.trim();
        var spec = state.specTags.slice();
        if (extra) spec.push(extra);
        var specExtra = spec.join('·').slice(0, 100);
        var newSpec = composeSpec(item.specSize, specExtra);

        var oldQty = item.qty;
        state.cart.splice(idx, 1);
        var dup = null;
        for (var j = 0; j < state.cart.length; j++) {
            if (cartKey(state.cart[j].productId, state.cart[j].spec) === cartKey(item.productId, newSpec)) { dup = state.cart[j]; break; }
        }
        if (dup) { dup.qty += oldQty; }
        else {
            state.cart.splice(idx, 0, {
                productId: item.productId, name: item.name, price: item.price, qty: oldQty,
                spec: newSpec, specSize: item.specSize, specExtra: specExtra,
                specItemIds: item.specItemIds || [], taxRate: item.taxRate, taxType: item.taxType
            });
        }
        closeModal('specMask');
        renderCart();
        renderProducts();
    }

    // ===================== 规格选择（份量/辣度等，带加价） =====================
    /** 菜品是否配了规格组（后端 pos-menu 按菜品 spec 关联出 specGroups） */
    function hasSizeSpec(p) { return !!(p && p.specGroups && p.specGroups.length); }

    /** 明细显示文本：规格 + 做法，如「大份·特辣·免葱」 */
    function composeSpec(size, extra) {
        return [size, extra].filter(function (x) { return x; }).join('·').slice(0, 100);
    }

    function openSizePick(p) {
        var sel = {};
        p.specGroups.forEach(function (g) {
            if (g.multi) { sel[g.id] = []; return; }
            // 单选组默认落在「不加价」那一档（如 标准）；没有就先留空，由收银员选
            var zero = g.items.filter(function (it) { return Math.abs(Number(it.priceDiff) || 0) < 0.005; })[0];
            sel[g.id] = zero ? zero.id : 0;
        });
        state.sizePick = { product: p, sel: sel };
        $('sizeItemName').textContent = p.name;
        renderSizePick();
        $('sizeMask').hidden = false;
    }

    function renderSizePick() {
        var p = state.sizePick.product;
        $('sizeGroups').innerHTML = p.specGroups.map(function (g) {
            var sel = state.sizePick.sel[g.id];
            var opts = g.items.map(function (it) {
                var on = g.multi ? (sel || []).indexOf(it.id) >= 0 : sel === it.id;
                var d = Number(it.priceDiff) || 0;
                return '<button class="size-opt' + (on ? ' on' : '') + '" data-g="' + g.id + '" data-i="' + it.id + '">' +
                    esc(it.name) + (d ? (d > 0 ? ' +' + d : ' ' + d) : '') + '</button>';
            }).join('');
            var tag = g.multi ? '可多选' : (g.required ? '必选' : '可选');
            return '<div class="size-group"><div class="size-gname">' + esc(g.name) +
                '<span class="size-req">' + tag + '</span></div><div class="size-opts">' + opts + '</div></div>';
        }).join('');
        $('sizeGroups').querySelectorAll('.size-opt').forEach(function (b) {
            b.onclick = function () { toggleSizeOpt(b.dataset.g, b.dataset.i); };
        });
        updateSizeSummary();
    }

    function toggleSizeOpt(gid, iid) {
        var gidN = Number(gid), iidN = Number(iid);
        var g = state.sizePick.product.specGroups.filter(function (x) { return x.id === gidN; })[0];
        if (!g) return;
        if (g.multi) {
            var arr = state.sizePick.sel[gidN] || [];
            var i = arr.indexOf(iidN);
            if (i >= 0) arr.splice(i, 1); else arr.push(iidN);
            state.sizePick.sel[gidN] = arr;
        } else {
            state.sizePick.sel[gidN] = state.sizePick.sel[gidN] === iidN ? 0 : iidN;   // 再点一下取消
        }
        renderSizePick();
    }

    /** 已选规格 → 加价合计 / 规格名 / 规格项 id（下单时随明细上送，金额以服务端为准） */
    function sizePickResult() {
        var p = state.sizePick.product, extra = 0, names = [], itemIds = [];
        p.specGroups.forEach(function (g) {
            var sel = state.sizePick.sel[g.id];
            var ids = g.multi ? (sel || []) : (sel ? [sel] : []);
            g.items.forEach(function (it) {
                if (ids.indexOf(it.id) < 0) return;
                extra += Number(it.priceDiff) || 0;
                names.push(it.name);
                itemIds.push(it.id);
            });
        });
        return {
            extra: Math.round(extra * 100) / 100,
            names: names,
            itemIds: itemIds,
            total: Math.round(((Number(p.price) || 0) + extra) * 100) / 100
        };
    }

    function updateSizeSummary() {
        var r = sizePickResult();
        $('sizeSummary').innerHTML = '单价 ' + money(r.total) +
            (r.extra ? '（含规格加价 ' + (r.extra > 0 ? '+' : '') + money(r.extra) + '）' : '（无加价）') +
            (r.names.length ? ' · ' + esc(r.names.join('·')) : '');
    }

    function confirmSizePick() {
        var p = state.sizePick.product;
        var miss = p.specGroups.filter(function (g) {
            var sel = state.sizePick.sel[g.id];
            return g.required && (g.multi ? !(sel || []).length : !sel);
        });
        if (miss.length) { App.toast('请先选择「' + miss[0].name + '」', 'warn'); return; }
        var r = sizePickResult();
        addToCart(p, r.names.join('·'), r.extra, r.itemIds);
        closeModal('sizeMask');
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
                    esc(it.name) + (ep ? (ep > 0 ? ' +' + ep : ' ' + ep) : '') + (it.soldout ? '（估清）' : '') + '</button>';
            }).join('');
            var tag = (g.required ? '必选 ' + g.pickCount + ' 样' : '最多 ' + g.pickCount + ' 样') + ' · 已选 ' + sel.length;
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
            if (sel.length >= g.pickCount) { App.toast('「' + g.name + '」最多选 ' + g.pickCount + ' 样', 'warn'); return; }
            sel.push(iid);
        }
        state.comboPick.sel[gid] = sel;
        renderComboPick();
    }

    function updateComboSummary() {
        var r = comboPickResult();
        $('comboSummary').innerHTML = '单价 ' + money(r.total) +
            (r.extra ? '（含换购加价 ' + (r.extra > 0 ? '+' : '') + money(r.extra) + '）' : '') +
            (r.names.length ? ' · ' + esc(r.names.join('、')) : '');
    }

    function confirmComboPick() {
        var c = state.comboPick.combo;
        var miss = c.groups.filter(function (g) { return g.required && (state.comboPick.sel[g.id] || []).length !== g.pickCount; });
        if (miss.length) {
            App.toast('「' + miss[0].name + '」要选 ' + miss[0].pickCount + ' 样', 'warn');
            return;
        }
        var r = comboPickResult();
        if (!r.itemIds.length) { App.toast('请先选菜', 'warn'); return; }
        addComboToCart(c, r);
        closeModal('comboMask');
    }

    /** 套餐入购物车：明细上只留「套餐」一行，价格=套餐价+换购加价，选菜清单进 spec 便于核对 */
    function addComboToCart(c, r) {
        var spec = '含：' + r.names.join('/');
        var key = cartKey(0, spec);
        var exist = state.cart.filter(function (x) { return cartKey(x.productId, x.spec) === key; })[0];
        if (exist) exist.qty++;
        else state.cart.push({
            productId: 0, comboId: c.id, name: '套餐·' + c.name,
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
        if (!state.order) { App.toast('备注将在下单时一并保存', 'success'); return; }
        // 备注立即提交（items 为空 = 仅保存整单备注）
        submitToServer([], text);
    }

    // ===================== 下单 / 结账 =====================
    function submitOrder() {
        if (!newItemCount()) { App.toast('请先选择菜品', 'warn'); return; }
        var items = state.cart.map(function (c) {
            if (c.comboId) {   // 套餐行：只上送「选了哪些套餐项」，套餐价与加价由服务端重算
                return { comboId: c.comboId, qty: c.qty, picks: c.comboPicks || [] };
            }
            return {
                productId: c.productId, qty: c.qty, spec: c.spec, isGift: !!c.isGift,
                specItemIds: c.specItemIds || []   // 规格加价由服务端按规格项重算
            };
        });
        state.pendingSubmit = true;
        submitToServer(items, state.remark);
    }

    function submitToServer(items, remark) {
        App.post({
            action: 'submitTableOrder',
            data: {
                orderId: state.order ? state.order.id : (state.table.orderId || 0),
                // 快捷单（0000）尚未建单时由服务端在首次提交处建单（2026.10.21.5）
                quickTable: (state.table && state.table.tableNo === '0000') ? '0000' : '',
                items: items,
                remark: remark || '',
                operatorNo: App.operatorNo(),
                device: App.deviceName()
            }
        });
    }

    /**
     * 直接收款（不点菜）：保留原「收银点单」的快捷收款能力。
     * 写空上下文跳结账页 → pay.js 判为快捷模式（0000 + 无菜品 + 无金额），输金额即收。
     * 本单已有菜品时不提供该入口，避免与当前单混在一起。
     */
    function goQuickPay() {
        if (orderedAmount() + newAmount() > 0) {
            App.toast('本单已有菜品，请用「去结账」按菜品结算', 'warn');
            return;
        }
        try {
            sessionStorage.setItem('checkoutData', JSON.stringify({
                items: [], totalAmount: 0,
                orderId: 0, orderNo: '',
                tableNo: '0000', area: '默认',
                people: 1, waiter: '',
                openTime: '', durationMin: 0, remark: '', dishCount: 0
            }));
        } catch (e) { /* 忽略 */ }
        App.post({ action: 'navigate', page: 'pay' });
    }

    function goPay() {
        var oAmt = orderedAmount(), nAmt = newAmount();
        if (oAmt + nAmt <= 0) { App.toast('还没有可结算的菜品', 'warn'); return; }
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
        if (oAmt + nAmt <= 0) { App.toast('还没有可结算的菜品', 'warn'); return; }
        // 带上菜品 id 与分类 → 结账页据此匹配优惠活动范围；会员价/折扣开关 → 结账页按等级重算
        var metaOf = function (pid) {
            var p = state.menu.filter(function (m) { return m.id === Number(pid); })[0];
            return p || {};
        };
        var all = state.ordered.map(function (it) {
            var meta = metaOf(it.productId);
            return {
                productId: Number(it.productId) || 0, category: meta.category || '',
                name: it.name, price: it.price, qty: it.qty, taxRate: it.taxRate, taxType: it.taxType,
                memberPrice: meta.memberPrice != null ? Number(meta.memberPrice) : null,
                memberDiscount: meta.memberDiscount !== false,
                promoDiscount: meta.promoDiscount !== false
            };
        }).concat(state.cart.map(function (c) {
            var meta = metaOf(c.productId);
            return {
                productId: Number(c.productId) || 0, category: meta.category || '',
                name: c.name, price: c.price, qty: c.qty, taxRate: c.taxRate, taxType: c.taxType,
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
                tableNo: state.table.tableNo || o.tableNo || '',
                area: state.table.area || '',
                people: o.people || state.table.people || 0,
                waiter: o.waiter || state.table.waiter || '',
                openTime: o.openTime || '',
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
    function goBack() { App.back(); }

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
        var items = (state.ordered || []).map(function (it) {
            return {
                name: it.name || '',
                spec: it.spec || '',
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
            tableNo: String(t.tableNo || ''),
            area: t.area || '',
            people: Number(o.people || t.people) || 0,
            waiter: o.waiter || t.waiter || '',
            operator: opName ? (opName + (opNo ? '（' + opNo + '）' : '')) : opNo,
            openTime: o.openTime || '',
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
    window.saveSpec = saveSpec;
    window.confirmSizePick = confirmSizePick;
    window.confirmComboPick = confirmComboPick;
    window.saveRemark = saveRemark;
    window.closeModal = closeModal;
    window.rushSelected = rushSelected;
    window.returnSelected = returnSelected;
    window.focusMenu = focusMenu;
    window.toggleMore = toggleMore;
    window.pickTable = pickTable;
    window.cancelOrder = cancelOrder;
    window.printPrebill = printPrebill;
    window.confirmYes = confirmYes;
    window.closePwdModal = closePwdModal;
    window.submitReturnPwd = submitReturnPwd;

    window.addEventListener('DOMContentLoaded', boot);
})();
