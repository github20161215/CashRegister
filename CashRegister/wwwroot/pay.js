/**
 * pay.js — 收银端「结账收银」+「AA 分账」
 *
 * 数据来源 sessionStorage.checkoutData：
 *   桌台链路（diancan）：{items, totalAmount, orderId, orderNo, tableNo, area, people, waiter,
 *                        openTime, durationMin, remark, dishCount}
 *   遗留链路（orders 页）：{items, totalAmount, orderNo, tableNo}
 *
 * 收款模型（累加式，一笔订单可以收多笔）：
 *   本单应收 total
 *   已收 paidTotal = 服务端分笔收款累计（实收 + 会员余额抵扣），来自 pos-order-pay-info
 *   待收 pending   = total - paidTotal
 *   本次余额抵扣 used = min(会员余额, pending)（勾选「使用会员余额」时）
 *   本次还需现金/扫码 paid = 收银员输入，>= (pending - used) 即可确认
 *
 * 写操作：
 *   记一笔收款 → App.post({action:'orderPay', data:{orderId, method, amount, balanceUsed, memberId,
 *                  changeAmount, payerSeq, payerName, shareAmount, operatorNo, device}})
 *               回执 {action:'orderPayResult', data:{success,message,data{received,remain,settled,...}}}
 *   收款进度   → App.post({action:'loadOrderPayInfo', data:{orderId}})
 *               回执 {action:'renderOrderPayInfo', data:{Success,Data{payments[],...}}}
 *   遗留单（无 orderId）→ App.post({action:'checkout', ...})
 * 会员查询：App.post({action:'memberLookup', data:{phone}}) → 回执 memberLookupResult
 *
 * AA 分账：
 *   一单拆成 N 笔收款（tbl_order_payment）。现金「收到多少算多少」，剩余尾款用扫码支付/银行卡一次结清；
 *   累计收齐后服务端自动把订单置「已结账」、桌台置「待清台」。
 */
(function () {
    // 本页客显由金额内容接管（应收/待收/找零），不用 common.js 的闲置时钟
    window.CD_NO_IDLE = true;
    var METHODS = [
        { key: '扫码支付', nameKey: 'payScan', descKey: 'scanDesc', icon: '📱', color: '#2563eb' },
        { key: '银行卡',   nameKey: 'payCard', descKey: 'cardDesc', icon: '💳', color: '#10b981' }
    ];
    // 结账方式配置（老板端「结账方式设置」：启用/顺序/自定义显示名）
    var payCfg = { loaded: false };

    // AA 单笔收款的可用方式
    var AA_METHODS = [
        { key: '现金',     icon: '💵', color: '#16a34a' },
        { key: '扫码支付', icon: '📱', color: '#2563eb' },
        { key: '银行卡',   icon: '💳', color: '#10b981' },
        { key: '会员余额', icon: '🎫', color: '#f59e0b' }
    ];

    var AA_SPLIT_KEY = 'aaSplit';   // AA 分摊设置的 sessionStorage 键

    // 服务费（店铺级配置 + 本单调整）与税额拆分
    //   total = 菜品小计 + 服务费 + 价外加税税费
    //   taxIncluded = 价内含税菜品的税额拆分 + 服务费按 6% 拆分（只展示，不加钱）
    var svc = {
        cfg: null,        // 店铺配置 {mode,ratePercent,perPerson,fixedAmount,minConsume,autoEnabled}
        auto: 0,          // 按配置算出的默认服务费
        fee: 0,           // 当前生效服务费（可能被收银员调整/免收）
        manual: false,    // 收银员是否手动调整过
        locked: false,    // 订单行已落服务费（已有收款/再次进入）→ 以服务端为准
        mode: '',         // 比例/人头/固定（空 = 不收）
        rate: 0,          // 费率% 或 人头单价
        draft: ''         // 弹窗输入草稿
    };

    // 优惠活动（进结账页自动匹配本店活动，默认选用让利最多的一条）
    //   total = 菜品小计 − 活动让利 + 服务费 + 价外加税
    //   收银员可在弹窗里切换其他活动或放弃优惠；随首笔收款落库后锁定
    var promo = {
        matched: [],      // 命中活动 [{id,name,ptype,amount,condition,scopeDesc}]
        skipped: [],      // 未命中 [{id,name,reason}]（展示原因，方便收银员向顾客解释）
        hints: [],        // 不减免本单的活动（买赠 / 储值赠送）→ 只作收银员引导提示
        pickId: 0,        // 0 = 自动最优；-1 = 本单不用；>0 = 指定活动 id
        amount: 0,        // 已落库的让利额（locked 时生效）
        name: '',         // 已落库的活动名
        checkedAt: '',    // 匹配时刻
        loading: false,
        locked: false
    };

    var state = {
        data: null,          // checkoutData
        subtotal: 0,         // 菜品小计
        total: 0,            // 本单应收
        memberDisc: 0,       // 会员折扣让利额（本地算或服务端已落库值）
        memberDiscLocked: 0, // 服务端已落库的会员折扣（>0 = 以服务端为准，不再变）
        coupons: [],         // 当前会员的持券列表 [{id,title,amount,minConsume,status,expireAt}]
        couponId: 0,         // 本单选用的券（0 = 不用券）
        couponLocked: 0,     // 服务端已落库的券抵扣额（>0 = 以服务端为准）
        input: '',           // 现金实收输入（数字字符串）
        payMethod: '扫码支付',
        done: false,         // 已提交，防重复
        paying: false,       // 收款请求进行中
        drawerBusy: false,   // 开钱箱请求进行中（防连点）
        printing: false,     // 打印小票请求进行中（防连点）
        printSilent: false,  // 本次打印是否静默（结账后自动打印时不抢提示）
        printDocType: 'settle', // 本次打印的单据类型，回执诊断使用
        lastEarnPoints: 0,   // 最近一笔收款获得积分（V2 结账单 earnPoints 字段）
        replaceNext: false,  // true = 下一次数字键整体覆盖（点过快捷键之后）
        member: null,        // 选中的会员 {id,name,level,phone,balance}
        useBalance: false,   // 是否使用会员余额抵扣
        payActionIds: {},    // 收款幂等键：按收款场景缓存，失败重试复用
        candidates: [],      // 多条匹配结果
        lookupFor: 'main',   // 会员查询来源：main（主面板）/ sheet（AA 收款弹窗）
        successMsg: '',      // 成功提示
        aa: {
            open: false,
            total: 0, received: 0, receivedBalance: 0, remain: 0, settled: false,
            orderNo: '', tableNo: '', payments: [],
            people: 2, mode: '平均', shares: [], tailMethod: '扫码支付',
            manualSplit: false, // 收银员已在本店手动生成/调整过分摊 → 视为已启用 AA 分账
            fromAa: false,   // 上一笔收款是否来自 AA 位（用于结账文案）
            sheet: null      // 单笔收款弹窗状态
        }
    };

    function $(id) { return document.getElementById(id); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function payActionId(scope) {
        scope = scope || 'main';
        if (!state.payActionIds[scope]) {
            state.payActionIds[scope] = 'pay-' + scope + '-' + Date.now().toString(36) +
                '-' + Math.random().toString(36).slice(2, 10);
        }
        return state.payActionIds[scope];
    }
    function clearPayActionId(id) {
        if (!id) return;
        Object.keys(state.payActionIds).forEach(function (k) {
            if (state.payActionIds[k] === id) delete state.payActionIds[k];
        });
    }
    function money(n) { return '¥' + (Math.round(n * 100) / 100).toFixed(2); }
    function round2(n) { return Math.round(n * 100) / 100; }
    function esc(s) { return (App.escapeHtml ? App.escapeHtml(String(s)) : String(s)); }

    // ===================== 金额计算（主面板） =====================
    function aaPaidTotal() { return round2(state.aa.received + state.aa.receivedBalance); }
    function pendingRemain() { return round2(Math.max(0, state.total - aaPaidTotal())); }
    function balanceUsed() {
        if (!state.useBalance || !state.member) return 0;
        return round2(Math.max(0, Math.min(Number(state.member.balance) || 0, pendingRemain())));
    }
    function remain() { return round2(Math.max(0, pendingRemain() - balanceUsed())); }
    function paidAmount() { return round2(parseFloat(state.input) || 0); }
    function changeAmount() { return round2(Math.max(0, paidAmount() - remain())); }

    // ===================== 服务费与税额 =====================
    /** 菜品行的税率（checkoutData.items 带不出来时按默认 6% 价内含税） */
    function itemTaxRate(it) {
        var r = Number(it.taxRate);
        return (isNaN(r) || r < 0) ? 6 : r;
    }
    function itemTaxType(it) { return it.taxType || '价内含税'; }

    /** 价外加税：这些菜品真正加钱（进应收） */
    function extraTaxAmount() {
        return round2((state.data && state.data.items || []).reduce(function (s, it) {
            if (itemTaxType(it) !== '价外加税') return s;
            return s + (Number(it.price) || 0) * (Number(it.qty) || 0) * itemTaxRate(it) / 100;
        }, 0));
    }

    /** 价内拆分税额（展示用）：价内含税菜品 + 服务费（餐饮服务 6%） */
    function includedTaxAmount() {
        var dishTax = (state.data && state.data.items || []).reduce(function (s, it) {
            if (itemTaxType(it) === '价外加税') return s;
            var amt = (Number(it.price) || 0) * (Number(it.qty) || 0);
            var r = itemTaxRate(it);
            return r > 0 ? s + (amt - amt / (1 + r / 100)) : s;
        }, 0);
        var feeTax = svc.fee > 0 ? (svc.fee - svc.fee / 1.06) : 0;   // 服务费按餐饮服务 6% 拆分
        return round2(dishTax + feeTax);
    }

    // ===================== 优惠活动 =====================
    /** 当前选用的活动（未锁定时按 pickId 解析，默认让利最大的一条） */
    function activePromo() {
        if (!promo.matched.length) return null;
        if (promo.pickId === -1) return null;
        if (promo.pickId > 0) {
            var hit = promo.matched.filter(function (m) { return m.id === promo.pickId; })[0];
            if (hit) return hit;
        }
        return promo.matched[0];   // matched 已按让利额降序
    }
    function promoAmount() {
        if (promo.locked) return round2(promo.amount);
        var a = activePromo();
        return a ? round2(a.amount) : 0;
    }
    function promoName() {
        if (promo.locked) return promo.name;
        var a = activePromo();
        return a ? a.name : '';
    }
    /** 服务费计费基数 = 菜品小计 − 会员折扣 − 活动让利 */
    function chargeBase() { return round2(Math.max(0, (state.subtotal || 0) - memberDiscountAmount() - promoAmount())); }

    /**
     * 会员折扣（设计稿 47 定稿的优先级）：
     *   菜品填了会员价 → 按会员价；没填 → 按等级折扣率算；
     *   菜品勾了「固定价不参与折扣」（memberDiscount=false）→ 任何等级都不打折。
     */
    function memberRate() { return state.member ? (Number(state.member.levelRate) || 1) : 1; }
    function effPriceOf(it) {
        var price = round2(Number(it.price) || 0);
        var rate = memberRate();
        if (rate >= 0.9999) return price;
        var mp = it.memberPrice;
        if (mp != null && Number(mp) > 0 && Number(mp) < price) return round2(Number(mp));
        if (it.memberDiscount === false) return price;
        return round2(price * rate);
    }
    function memberDiscountAmount() {
        if (state.memberDiscLocked > 0.001) return state.memberDiscLocked;   // 服务端已落库 → 以服务端为准
        if (!state.member || memberRate() >= 0.9999) return 0;
        var items = (state.data && state.data.items) || [];
        var disc = 0;
        items.forEach(function (it) {
            var q = Number(it.qty) || 0;
            if (q <= 0) return;
            disc += (round2(Number(it.price) || 0) - effPriceOf(it)) * q;
        });
        return round2(Math.max(0, disc));
    }
    /** 收款上报字段（服务端会按会员等级重算，前端值仅作展示/兜底） */
    function memberPayload() {
        return {
            memberDiscount: state.memberDisc > 0.001 ? state.memberDisc : 0,
            memberLevel: state.memberDisc > 0.001 && state.member ? (state.member.level || '') : ''
        };
    }

    // ===================== 会员券（首笔收款生效，服务端权威校验） =====================
    function couponPick() {
        if (state.couponId <= 0) return null;
        return (state.coupons || []).filter(function (c) { return c.id === state.couponId; })[0] || null;
    }
    /** 本单可用的待用券（门槛按菜品小计；券随首笔收款核销，AA 进行中/已开始收款后不可再用） */
    function usableCoupons() {
        if (!state.member || state.aa.open || aaPaidTotal() > 0.001) return [];
        return (state.coupons || []).filter(function (c) {
            return c.status === '待用' && (Number(c.minConsume) || 0) <= (state.subtotal || 0) + 0.001;
        });
    }
    /** 券抵扣额：服务端已落库 → 以服务端为准；否则按所选券面额封顶（小计 − 会员折扣 − 活动让利） */
    function couponDiscountAmount() {
        if (state.couponLocked > 0.001) return state.couponLocked;
        if (state.aa.open || aaPaidTotal() > 0.001) return 0;
        var c = couponPick();
        if (!c) return 0;
        return round2(Math.min(Number(c.amount) || 0,
            Math.max(0, (state.subtotal || 0) - memberDiscountAmount() - promoAmount())));
    }
    function couponNameText() {
        if (state.couponLocked > 0.001) {
            var used = (state.coupons || []).filter(function (c) { return c.id === state.couponId; })[0];
            return used ? used.title : '优惠券';
        }
        var c = couponPick();
        return c ? c.title : '';
    }
    /** 收款上报字段（券 id；服务端校验归属/状态/门槛并按券面额落库） */
    function couponPayload() {
        var c = couponPick();
        return { couponId: c ? c.id : 0 };
    }

    /** 收款上报字段（已随首笔落库则不再上报，服务端有同样的护栏） */
    function promoPayload() {
        if (promo.locked || promoAmount() <= 0.001) return { promoId: 0, promoName: '', promoAmount: 0 };
        var a = activePromo();
        return { promoId: a ? a.id : 0, promoName: promoName(), promoAmount: promoAmount() };
    }

    /** 重新按店铺配置算默认服务费（优惠变化 → 计费基数变化） */
    function refreshFee() {
        if (svc.locked || svc.manual) return;
        svc.auto = calcAutoFee(svc.cfg);
        svc.fee = svc.auto;
    }

    /** 请求活动匹配（进入结账页 / 选择或清除会员后） */
    function requestPromoMatch() {
        if (!state.data || promo.locked) return;
        var items = state.data.items || [];
        if (!items.length) return;
        promo.loading = true;
        App.post({
            action: 'posPromoMatch',
            data: {
                items: items.map(function (it) {
                    return {
                        productId: Number(it.productId) || 0,
                        category: it.category || '',
                        name: it.name || '',
                        price: effPriceOf(it),   // 会员折扣后的单价 → 满减门槛按折后金额算
                        qty: Number(it.qty) || 0,
                        promoDiscount: it.promoDiscount !== false
                    };
                }),
                memberId: state.member ? (Number(state.member.id) || 0) : 0
            }
        });
    }

    function onPromoMatch(res) {
        promo.loading = false;
        if (!res || res.success === false || !res.data) return;   // 拉不到按「本单无活动」处理
        if (promo.locked) return;
        var d = res.data;
        promo.matched = d.matched || [];
        promo.skipped = d.skipped || [];
        promo.hints = d.hints || [];
        promo.checkedAt = d.checkedAt || '';
        // 之前手动指定的活动已不在命中列表 → 回到自动最优
        if (promo.pickId > 0 && !promo.matched.filter(function (m) { return m.id === promo.pickId; }).length) {
            promo.pickId = 0;
        }
        refreshFee();
        recomputeTotals();
        afterSvcRender();
        renderDepositTip();
        if (!$('promoMask').hidden) renderPromoModal();
    }

    /** 储值类活动的引导提示（会员区）——不减免本单，只提示收银员引导顾客储值；点击直达充值 */
    function depositHints() {
        return (promo.hints || []).filter(function (h) { return h.ptype === '储值赠送'; });
    }

    function renderDepositTip() {
        var el = $('depositTip');
        var list = depositHints();
        if (!list.length) { el.hidden = true; el.innerHTML = ''; el.classList.remove('clickable'); el.onclick = null; return; }
        el.hidden = false;
        el.innerHTML = list.map(function (h) {
            return '💳 <b>' + esc(h.name) + '</b> ' + esc(h.ruleText || '') +
                ' · ' + esc(h.tip || '可引导顾客储值') +
                (state.member ? '（当前会员：' + esc(state.member.name) + '）' : '');
        }).join('<br>') +
        '<div style="margin-top:4px;font-size:11px;color:#1d4ed8;">点击本条' +
        (state.member ? '为该会员充值 ›' : '前往储值（需先选择会员） ›') + '</div>';
        el.classList.add('clickable');
        el.onclick = openRecharge;
    }

    function openPromoModal() {
        if (!state.data) { App.toast(T('cashier.pay.missingOrder', null, '缺少订单数据'), 'warn'); return; }
        if (promo.loading && !promo.matched.length && !promo.locked) {
            App.toast(T('cashier.pay.promoMatchingShort', null, '正在匹配本店活动，请稍候'), 'warn');
        }
        renderPromoModal();
        $('promoMask').hidden = false;
        if (!promo.matched.length && !promo.locked) requestPromoMatch();
    }
    function closePromoModal() { $('promoMask').hidden = true; }

    function renderPromoModal() {
        if (promo.locked) {
            $('promoSub').textContent = T('cashier.pay.promoLocked', { name: promo.name || '—', amount: money(promo.amount) },
                '本单优惠已随收款生效：' + (promo.name || '—') + ' −' + money(promo.amount));
        } else if (promo.loading && !promo.matched.length) {
            $('promoSub').textContent = T('cashier.pay.promoMatching', null, '正在匹配本店活动…');
        } else if (promo.matched.length) {
            $('promoSub').textContent = T('cashier.pay.promoMatches', { count: promo.matched.length },
                '命中 ' + promo.matched.length + ' 条 · 自动选用让利最多的一条') +
                (promo.checkedAt ? ' · ' + promo.checkedAt : '');
        } else {
            $('promoSub').textContent = T('cashier.pay.promoNone', null, '本单暂无命中活动') +
                (promo.skipped.length ? T('cashier.pay.promoNoneReason', null, '（下方为未命中原因）') : '');
        }

        var cur = activePromo();
        var rows = [];
        promo.matched.forEach(function (m, i) {
            var on = (!promo.locked && cur && cur.id === m.id);
            rows.push(
                '<div class="promo-row' + (on ? ' on' : '') + '" data-id="' + m.id + '">' +
                '<span class="pr-check">✓</span>' +
                '<div class="pr-main"><div class="pr-name">' + esc(m.name) +
                (i === 0 ? ' <span style="color:#16a34a;font-size:11px">' + T('cashier.pay.promoBest', null, '最优') + '</span>' : '') + '</div>' +
                '<div class="pr-desc">' + esc(m.ptype) + ' · ' + esc(m.condition || '') +
                (m.scopeDesc ? ' · ' + T('cashier.pay.promoScope', { scope: esc(m.scopeDesc) }, '适用 ' + esc(m.scopeDesc)) : '') + '</div></div>' +
                '<div class="pr-amt">-' + money(m.amount) + '</div>' +
                '</div>');
        });
        if (!promo.locked) {
            rows.push(
                '<div class="promo-row none' + (cur ? '' : ' on') + '" data-id="-1">' +
                '<span class="pr-check">✓</span>' +
                '<div class="pr-main"><div class="pr-name">' + T('cashier.pay.promoSkip', null, '本单不使用优惠') + '</div>' +
                '<div class="pr-desc">' + T('cashier.pay.promoSkipDesc', null, '按原价结算') + '</div></div>' +
                '<div class="pr-amt">-¥0.00</div>' +
                '</div>');
        }
        $('promoList').innerHTML = rows.length ? rows.join('')
            : '<div style="font-size:12px;color:#9ca3af;padding:10px 2px">' + T('cashier.pay.promoNoAvailable', null, '本单没有可用的活动') + '</div>';
        $('promoList').querySelectorAll('.promo-row').forEach(function (el) {
            el.onclick = function () { pickPromo(Number(el.dataset.id)); };
        });

        // 门店其他活动：买赠 / 储值赠送（不减免本单金额，只作收银员引导）
        var hs = promo.hints || [];
        $('promoHintTitle').hidden = !hs.length;
        $('promoHint').innerHTML = hs.map(function (h, i) {
            var dep = h.ptype === '储值赠送';
            return '<div class="hi' + (dep ? ' dep' : '') + '"' + (dep ? ' data-dep="' + i + '"' : '') + '>' +
                '<span>' + (dep ? '💳' : '🎁') + '</span>' +
                '<span><b>' + esc(h.name) + '</b> ' + esc(h.ruleText || '') +
                (h.scopeDesc ? ' · ' + T('cashier.pay.promoScope', { scope: esc(h.scopeDesc) }, '适用 ' + esc(h.scopeDesc)) : '') + '</span>' +
                '<span class="hi-tip">' + esc(h.tip || '') + (dep ? '<br>' + T('cashier.pay.promoRecharge', null, '点击充值 ›') : '') + '</span></div>';
        }).join('');
        $('promoHint').querySelectorAll('.hi.dep').forEach(function (el) {
            el.onclick = openRecharge;
        });

        var sk = promo.skipped || [];
        $('promoSkippedTitle').hidden = !sk.length;
        $('promoSkipped').innerHTML = sk.map(function (s) {
            return '<div class="sk"><span>' + esc(s.name) + '</span><i>' + esc(s.reason) + '</i></div>';
        }).join('');
        $('promoFoot').hidden = promo.locked;
    }

    function pickPromo(id) {
        if (promo.locked) { App.toast(T('cashier.pay.promoNoChange', null, '本单优惠已随收款生效，不可更改'), 'warn'); return; }
        promo.pickId = id;
        refreshFee();
        recomputeTotals();
        renderPromoModal();
        afterSvcRender();
        if (id === -1) {
            App.toast(T('cashier.pay.promoNotUse', null, '本单不使用优惠活动'), 'warn');
        } else if (id > 0) {
            var m = promo.matched.filter(function (x) { return x.id === id; })[0];
            if (m) App.toast(T('cashier.pay.promoChosen', { name: m.name, amount: money(m.amount) },
                '已选用「' + m.name + '」−' + money(m.amount)), 'success');
        }
    }

    /** 按店铺配置算默认服务费 */
    function calcAutoFee(cfg) {
        var subtotal = chargeBase();
        if (!cfg || !cfg.mode || cfg.mode === '不收') return 0;
        if (cfg.minConsume > 0 && subtotal < cfg.minConsume) return 0;   // 未达低消
        var fee = 0;
        if (cfg.mode === '比例') fee = subtotal * (Number(cfg.ratePercent) || 0) / 100;
        else if (cfg.mode === '人头') fee = (Number(state.data && state.data.people) || 0) * (Number(cfg.perPerson) || 0);
        else if (cfg.mode === '固定') fee = Number(cfg.fixedAmount) || 0;
        if (!cfg.autoEnabled) fee = 0;   // 不自动加收 → 默认 0，收银员可手动添加
        return round2(fee);
    }

    /** 重算本单应收（菜品小计 − 活动让利 + 服务费 + 价外加税） */
    function recomputeTotals() {
        var fee = svc.locked ? svc.fee : (svc.manual ? svc.fee : svc.auto);
        svc.fee = round2(Math.max(0, fee));
        state.promoAmount = promoAmount();
        state.memberDisc = memberDiscountAmount();
        state.couponAmt = couponDiscountAmount();
        state.total = round2((state.subtotal || 0) - state.memberDisc - state.couponAmt - state.promoAmount + svc.fee + extraTaxAmount());
        state.aa.total = state.total;
    }

    /**
     * 用服务端返回的订单应收刷新本地总额。
     * 服务端 total = 订单行 Amount + 已落库 ServiceFee；本单服务费若尚未落库
     * （首笔收款前），需把本地算出的服务费/价外加税补回去，否则会被抹掉。
     */
    function applyServerTotal(serverTotal) {
        var t = round2(Number(serverTotal) || 0);
        if (t <= 0) return;
        // 服务端 total 已含其已落库的服务费/活动让利/会员折扣；本地尚未落库的部分必须补回去，否则会被抹掉
        var addFee = svc.locked ? 0 : round2(svc.fee);
        var addPromo = promo.locked ? 0 : round2(promoAmount());
        var addMember = state.memberDiscLocked > 0.001 ? 0 : memberDiscountAmount();
        var addCpn = state.couponLocked > 0.001 ? 0 : couponDiscountAmount();
        state.total = round2(t + addFee + extraTaxAmount() - addPromo - addMember - addCpn);
        state.aa.total = state.total;
    }

    function onServiceFeeConfig(res) {
        if (svc.locked) return;   // 服务端已定 → 不覆盖
        if (!res || res.success === false) return;   // 拉不到配置按「不收」处理，不打扰收银
        svc.cfg = res.data || null;
        svc.mode = svc.cfg && svc.cfg.mode !== '不收' ? svc.cfg.mode : '';
        svc.rate = svc.cfg ? (svc.cfg.mode === '人头' ? (Number(svc.cfg.perPerson) || 0) : (Number(svc.cfg.ratePercent) || 0)) : 0;
        refreshFee();
        recomputeTotals();
        afterSvcRender();
    }

    /** 打开服务费调整弹窗（顶栏「服务费」按钮 / 应收明细行点击） */
    function openServiceModal() {
        if (!state.data) { App.toast(T('cashier.pay.missingOrder', null, '缺少订单数据'), 'warn'); return; }
        if (svc.locked || aaPaidTotal() > 0.001) {
            App.toast(T('cashier.pay.serviceLocked', null, '服务费已随首笔收款生效，本单不可再调整'), 'warn');
            return;
        }
        svc.draft = svc.fee > 0 ? svc.fee.toFixed(2) : '';
        $('svcAmount').textContent = (parseFloat(svc.draft) || 0).toFixed(2);
        var cfg = svc.cfg;
        var tip = [];
        if (cfg && cfg.mode && cfg.mode !== '不收') {
            var label = cfg.mode === '比例' ? (cfg.ratePercent + '%')
                : cfg.mode === '人头' ? ('¥' + cfg.perPerson + ' × ' + (state.data.people || 0))
                : money(cfg.fixedAmount);
            tip.push(T('cashier.pay.serviceConfigured', { rule: label, amount: money(svc.auto) }, '店铺默认：' + label + ' = ' + money(svc.auto)));
            if (cfg.minConsume > 0) tip.push('¥' + cfg.minConsume + ' · ' + (state.subtotal < cfg.minConsume
                ? T('cashier.pay.serviceMinUnmet', null, '未达，默认免收')
                : T('cashier.pay.serviceMinMet', null, '已达标')));
            if (!cfg.autoEnabled) tip.push(T('cashier.pay.serviceAutoOff', null, '本店已关闭自动加收'));
        } else {
            tip.push(T('cashier.pay.serviceNoConfig', null, '本店未设置服务费，可手动输入本单加收金额'));
        }
        $('svcSub').textContent = tip.join(' · ');
        renderSvcQuick();
        $('svcMask').hidden = false;
    }
    function closeServiceModal() { $('svcMask').hidden = true; }

    function renderSvcQuick() {
        var chips = [
            { label: T('cashier.pay.serviceNoCharge', null, '免收'), val: '' },
            { label: T('cashier.pay.serviceDefault', { amount: svc.auto.toFixed(2) }, '默认 ' + svc.auto.toFixed(2)), val: svc.auto > 0 ? svc.auto.toFixed(2) : '' }
        ];
        $('svcQuick').innerHTML = chips.map(function (c, i) {
            return '<button data-i="' + i + '">' + c.label + '</button>';
        }).join('');
        $('svcQuick').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () { svc.draft = chips[Number(b.dataset.i)].val; $('svcAmount').textContent = (parseFloat(svc.draft) || 0).toFixed(2); };
        });
    }

    function svcPressKey(k) {
        if (k === 'back') { svc.draft = svc.draft.slice(0, -1); }
        else if (k === '.') { if (svc.draft.indexOf('.') < 0) svc.draft = svc.draft === '' ? '0.' : svc.draft + '.'; }
        else { if (svc.draft.indexOf('.') >= 0 && svc.draft.length - svc.draft.indexOf('.') - 1 >= 2) return; svc.draft += k; }
        $('svcAmount').textContent = (parseFloat(svc.draft) || 0).toFixed(2);
    }
    function svcClear() { svc.draft = ''; $('svcAmount').textContent = '0.00'; }

    function svcConfirm() {
        var v = round2(parseFloat(svc.draft) || 0);
        if (v < 0) v = 0;
        svc.fee = v;
        svc.manual = (v !== svc.auto);
        recomputeTotals();
        closeServiceModal();
        afterSvcRender();
        App.toast(v > 0
            ? T('cashier.pay.serviceSuccess', { amount: money(v) }, '本单服务费 ' + money(v))
            : T('cashier.pay.serviceFree', null, '本单已免收服务费'), 'success');
    }

    /** 服务费变化后的统一刷新（AA 待收列表未开始收款时按新总额对账重摊） */
    function afterSvcRender() {
        renderDue();
        renderQuick();
        renderCalc();
        if (state.aa.shares && state.aa.shares.length) syncAaShares(false);
        if (state.aa.open) renderAa();
    }

    // ===================== 初始化 =====================
    function boot() {
        try {
            state.data = JSON.parse(sessionStorage.getItem('checkoutData') || 'null');
        } catch (e) { state.data = null; }

        App.onMessage(function (event) {
            var msg = event.data || {};
            if (msg.action === 'orderPayResult') {
                onOrderPayResult(msg.data || {});
            } else if (msg.action === 'renderOrderPayInfo') {
                onOrderPayInfo(msg.data || {});
            } else if (msg.action === 'checkoutResult') {
                var c = msg.data || {};
        if (c.Success) onPaySuccess(state.successMsg || (T('cashier.pay.paySuccess', null, '收款成功') + ' #' + c.SaleId));
                else { state.done = false; App.toast(T('cashier.pay.payFailed', null, '收款失败') + '：' + (c.Message || T('cashier.pay.unknownError', null, '未知错误')), 'error'); }
            } else if (msg.action === 'memberLookupResult') {
                if (state.lookupFor === 'sheet') onSheetMemberLookup(msg.data || {});
                else onMemberLookup(msg.data || {});
            } else if (msg.action === 'cashDrawerResult') {
                onCashDrawerResult(msg.data || {});
            } else if (msg.action === 'printReceiptResult') {
                onPrintReceiptResult(msg.data || {});
            } else if (msg.action === 'serviceFeeGetResult') {
                onServiceFeeConfig(msg.data || {});
            } else if (msg.action === 'payMethodsGetResult') {
                onPayMethods(msg.data || {});
            } else if (msg.action === 'posPromoMatchResult') {
                onPromoMatch(msg.data || {});
            } else if (msg.action === 'memberRechargePlansResult') {
                rcPlans = (msg.data && msg.data.plans) || [];
                renderRcPlans();
            } else if (msg.action === 'memberRechargeResult') {
                onRechargeResult(msg.data || {});
            } else if (msg.action === 'memberCouponListResult') {
                var cl = msg.data || {};
                state.coupons = cl.success ? (cl.coupons || []) : [];
                // 已落库的券不动；未选券时不自动选用（用券会消耗，由收银员决定）
                if (state.couponId > 0 && !state.coupons.some(function (c) { return c.id === state.couponId && c.status === '待用'; })) {
                    state.couponId = 0;
                }
                recomputeTotals();
                renderDue();
                renderQuick();
                renderCalc();
            } else if (msg.action === 'ordersHoldResult') {
                // 挂单回执：成功 → 提示并返回首页（桌台已置「挂单中」）
                var hd = msg.data || {};
                state.holdBusy = false;
                var holdBtn = document.getElementById('holdSubmit');
                if (holdBtn) holdBtn.disabled = false;
                if (hd.success) {
                    closeHold();
                    App.toast(hd.message || T('cashier.pay.holdSuccess', null, '已挂单，可在订单查询·待结账取回'), 'success', 3000);
                    setTimeout(function () { App.navTo('main'); }, 900);
                } else {
                    App.toast(hd.message || T('cashier.pay.holdFailed', null, '挂单失败'), 'error', 3000);
                }
            }
        });

        bindAaControls();

        // 储值弹窗：金额联动赠送预览 / 付款方式切换 / 点遮罩关闭
        $('rpAmount').addEventListener('input', previewRcGift);
        $('payManualGift').addEventListener('input', onManualGiftInput);
        document.querySelectorAll('#rpPays .rp-pay').forEach(function (b) {
            b.onclick = function () {
                rcPayMethod = b.dataset.pm;
                document.querySelectorAll('#rpPays .rp-pay').forEach(function (x) {
                    x.classList.toggle('on', x === b);
                });
            };
        });
        $('rechargeMask').addEventListener('click', function (e) {
            if (e.target === e.currentTarget) closeRecharge();
        });

        // 快捷收款模式：收银点餐但无菜品、金额由收银员现场输入 → 显示快捷收款面板。
        // 正常收银点餐已下单时会带 orderMode=quick 和取餐号，不走此纯金额分支。
        state.quick = !!(state.data && state.data.orderMode === 'quick' &&
            !(state.data.items || []).length && !(Number(state.data.totalAmount) > 0));

        if (!state.data || (!(state.data.totalAmount > 0) && !state.quick)) {
            App.toast(T('cashier.pay.missingOrder', null, '缺少订单数据，请从点餐页或订单页进入'), 'warn');
            renderMethods();
            renderQuick();
            renderCalc();
            return;
        }

        state.subtotal = (state.data.items || []).reduce(function (s, it) {
            return s + (Number(it.price) || 0) * (Number(it.qty) || 0);
        }, 0);
        state.subtotal = round2(state.subtotal);
        state.total = round2(Number(state.data.totalAmount) || state.subtotal);
        state.aa.total = state.total;
        // AA 默认人数 = 用餐人数（面板里可改）；分摊设置丢失时也能恢复出正确的人数
        if (Number(state.data.people) > 0) {
            state.aa.people = Math.max(2, Math.min(50, Math.round(Number(state.data.people))));
        }

        // 遗留链路（订单页继续收银）没有桌台订单，不支持会员余额与 AA
        if (!state.data.orderId) {
            $('memberPhone').disabled = true;
            $('memberSearchBtn').disabled = true;
            $('memberStatus').textContent = T('cashier.pay.memberUnsupported', null, '非桌台订单暂不支持会员余额');
        }

        // 快捷收款面板（收银快单 0000）：输金额 → 实时改本单应收，选支付方式点「收款」结账
        state.quickTotal = 0;
        if (state.quick) {
            var qb = $('quickBox');
            if (qb) qb.hidden = false;
            var qa = $('quickAmount');
            if (qa) {
                qa.addEventListener('input', function () {
                    if (!state.quick) return;
                    var v = round2(parseFloat(qa.value) || 0);
                    state.quickTotal = v;
                    state.total = v;
                    state.aa.total = v;
                    renderDue();
                    renderCalc();
                });
                qa.focus();
            }
            var qbtn = $('quickPayBtn');
            if (qbtn) qbtn.onclick = quickPay;
            // 快捷收款无菜品可折扣，会员余额/折扣不适用 → 禁用会员入口
            $('memberPhone').disabled = true;
            $('memberSearchBtn').disabled = true;
            $('memberStatus').textContent = T('cashier.pay.quickMember', null, '快捷收款 · 直接输实收金额');
        }

        renderHead();
        renderDue();
        renderInfo();
        renderMethods();
        renderQuick();
        bindKeypad();
        renderCalc();
        renderDepositTip();

        // 拉取该订单的收款进度（AA 已收部分会影响主面板待收）
        if (state.data.orderId) refreshPayInfo();

        // 拉取本店服务费配置（结账页展示 + 收款时随单上报）
        App.post({ action: 'serviceFeeGet', data: {} });

        // 拉取结账方式配置（启用/顺序/自定义显示名，来自老板端设置）
        App.post({ action: 'payMethodsGet', data: {} });

        // 匹配本店优惠活动（按本单菜品/分类/会员/当前时刻算让利）；快捷收款无菜品，跳过
        if (!state.quick) requestPromoMatch();
    }

    function refreshPayInfo() {
        if (!state.data || !state.data.orderId) return;
        App.post({ action: 'loadOrderPayInfo', data: { orderId: state.data.orderId, operatorNo: App.operatorNo() } });
    }

    // 结账方式配置到达：按后端「启用 + 顺序」原样重建支付方式卡。
    // 早前这里把列表白名单过滤成只剩「扫码/银行卡」，导致后台启用了现金/会员/团购券/挂账也不显示，
    // 客户反馈的「设置好以后结账页不同步」即由此而来。现改为全量渲染启用项。
    // 配置为空（拉取失败）时保留内置默认两卡，避免结账页无方式可选。
    function onPayMethods(res) {
        payCfg.loaded = true;
        var list = (res && res.data && res.data.list) || [];
        if (!list.length) return;
        var descMap = {
            '现金':   { descKey: 'cashDesc', icon: '💵', color: '#f59e0b' },
            '扫码':   { descKey: 'scanDesc', icon: '📱', color: '#2563eb' },
            '银行卡': { descKey: 'cardDesc', icon: '💳', color: '#10b981' },
            '会员':   { descKey: 'memberDesc', icon: '👤', color: '#8b5cf6' },
            '团购券': { descKey: 'voucherDesc', icon: '🎟️', color: '#ec4899' },
            '挂账':   { descKey: 'creditDesc', icon: '📝', color: '#64748b' }
        };
        var fallback = { descKey: 'customMethod', icon: '💰', color: '#0ea5e9' };
        METHODS = list.map(function (m) {
            var d = descMap[m.type] || fallback;
            return { key: m.key, name: m.label || m.key, descKey: d.descKey, icon: d.icon, color: d.color };
        });
        // 当前选中方式被改名/停用时回落到第一个
        if (!METHODS.some(function (m) { return m.key === state.payMethod; })) {
            state.payMethod = METHODS[0].key;
        }
        renderMethods();
        renderMemberTip();
        renderCalc();
    }

    // ===================== 渲染（主面板） =====================
    function renderHead() {
        var d = state.data;
        var sub = [];
        if (d.pickupNo) sub.push(T('cashier.pay.pickup', { number: d.pickupNo }, '取餐号 ' + d.pickupNo));
        if (d.orderMode === 'quick') sub.push(T('cashier.pay.cashierOrder', null, '收银点餐'));
        else if (d.tableNo) sub.push(d.tableNo);
        if (d.orderMode !== 'quick') sub.push(T('cashier.pay.dineIn', null, '堂食'));
        if (d.people) sub.push(T('cashier.pay.people', { count: d.people }, d.people + '人'));
        if (d.orderNo) sub.push(T('cashier.pay.orderNo', { number: d.orderNo }, '单号 #' + d.orderNo));
        $('orderSub').textContent = sub.join(' · ');
    }

    function renderDue() {
        var used = balanceUsed();
        $('dueAmount').textContent = state.total.toFixed(2);
        $('bkSubtotal').textContent = money(state.subtotal);
        cdUpdate();   // 客显：本单应收

        // 会员折扣（等级折扣/会员价；已落库时显示服务端值并标注已生效）
        var md = state.memberDisc || 0;
        $('bkDiscountRow').hidden = !(md > 0.005);
        $('bkDiscount').textContent = md > 0 ? '-' + money(md) : '-¥0.00';
        $('bkDiscount').title = (state.memberDiscLocked > 0.001 ? '已随收款生效' : '会员折扣 · 每单实时生效');

        // 优惠活动（本单命中的才显示该行；只有买赠/储值等活动时也显示入口，便于收银员查看）
        var pa = promoAmount();
        $('bkPromo').textContent = pa > 0 ? '-' + money(pa) : '¥0.00';
        $('bkPromoRow').hidden = !(promo.matched.length || promo.hints.length || promo.locked);
        $('bkPromoTag').textContent = promo.locked ? T('cashier.pay.active', null, '已生效')
            : (promo.matched.length > 1
                ? T('cashier.pay.promoCount', { count: promo.matched.length }, '共 ' + promo.matched.length + ' 条可选')
                : (promo.matched.length ? T('cashier.pay.view', null, '查看') : T('cashier.pay.otherPromo', null, '有其他活动')));
        var feeTxt = svc.fee > 0 ? '+' + money(svc.fee)
            : (svc.manual ? '已免收' : '+¥0.00');
        $('bkService').textContent = feeTxt;
        $('bkService').classList.toggle('orange', svc.fee > 0);

        // 会员券（选中/已落库显示抵扣额；有待用券时显示入口，点击选择）
        var cd = couponDiscountAmount();
        var usableN = usableCoupons().length;
        $('bkCouponRow').hidden = !(cd > 0.005 || usableN > 0);
        $('bkCoupon').textContent = cd > 0.005 ? '-' + money(cd)
            : (usableN > 0 ? T('cashier.pay.couponAvailable', { count: usableN }, usableN + ' 张可用') : '¥0.00');
        $('bkCouponTag').textContent = state.couponLocked > 0.001 ? T('cashier.pay.couponUsed', null, '已核销')
            : (cd > 0.005 ? couponNameText() || T('cashier.pay.selected', null, '已选用') : T('cashier.pay.choose', null, '选择'));
        $('bkCoupon').classList.toggle('green', cd > 0.005);

        // 其中税额（价内拆分，展示用）
        var tax = includedTaxAmount();
        $('bkTaxRow').hidden = !(tax > 0.005);
        $('bkTax').textContent = money(tax);
        var extra = extraTaxAmount();
        $('bkTaxExtraRow').hidden = !(extra > 0.005);
        $('bkTaxExtra').textContent = '+' + money(extra);

        var paid = aaPaidTotal();
        $('bkPaid').textContent = money(paid);
        $('bkPaid').style.color = paid > 0 ? '#34d399' : '';

        var inAll = round2(pa + md + cd);
        $('inDiscount').textContent = inAll > 0 ? '-' + money(inAll) : '-¥0.00';
        var inTag = promo.locked ? (promoName() + ' · 已随收款生效')
            : (pa > 0 ? (promoName() + ' · 自动选用')
                : (promo.matched.length ? '本单未使用活动' : '本单无可用活动'));
        if (md > 0.005) {
            inTag += ' · ' + T('cashier.pay.memberDiscount', null, '会员折扣') +
                (state.member && state.member.level ? ' · ' + state.member.level : '');
        }
        if (cd > 0.005) {
            inTag += ' · ' + (couponNameText() || T('cashier.pay.coupon', null, '优惠券'));
        }
        $('inDiscountTag').textContent = inTag;
        $('inService').textContent = feeTxt;
        $('inServiceTag').textContent = svc.mode
            ? (svc.mode === '比例' ? svc.rate + '%' : svc.mode === '人头' ? '¥' + svc.rate + '/人' : money(svc.fee))
            : '';
        $('inTax').textContent = T('cashier.pay.taxIncluded', null, '其中税额') + ' ' + money(tax) +
            (extra > 0.005 ? ' · +' + money(extra) : '');

        var wrap = $('bkBalanceWrap');
        if (used > 0) {
            wrap.hidden = false;
            $('bkBalance').textContent = '-' + money(used);
        } else {
            wrap.hidden = true;
        }
    }

    function renderInfo() {
        var d = state.data;
        $('inRemark').textContent = d.remark || T('cashier.pay.no', null, '无');
        var open = [];
        if (d.orderMode === 'quick') {
            if (d.pickupNo) open.push(T('cashier.pay.pickup', { number: d.pickupNo }, '取餐号 ' + d.pickupNo));
            open.push(T('cashier.pay.quickPickup', null, '收银点餐 · 快餐自取'));
        } else {
            if (d.tableNo) open.push(d.tableNo);
            open.push(T('cashier.pay.dineInPeople', { count: d.people || 0 }, '堂食 ' + (d.people || 0) + ' 人'));
        }
        if (d.durationMin) {
            open.push(T('cashier.pay.seated', { duration: d.durationMin < 60
                ? T('cashier.pay.minutes', { count: d.durationMin }, d.durationMin + ' 分钟')
                : T('cashier.pay.hoursMinutes', { hours: Math.floor(d.durationMin / 60), minutes: d.durationMin % 60 },
                    Math.floor(d.durationMin / 60) + ' 小时 ' + (d.durationMin % 60) + ' 分钟') },
                '已用餐 ' + (d.durationMin < 60 ? d.durationMin + ' 分钟' : Math.floor(d.durationMin / 60) + ' 小时 ' + (d.durationMin % 60) + ' 分钟')));
        } else if (d.openTime) {
            open.push(d.orderMode === 'quick'
                ? T('cashier.pay.ordered', { time: d.openTime }, d.openTime + ' 下单')
                : T('cashier.pay.opened', { time: d.openTime }, d.openTime + ' 开台'));
        }
        $('inOpen').textContent = open.join(' · ');
    }

    function renderMethods() {
        $('payGrid').innerHTML = METHODS.map(function (m) {
            return '<div class="pm' + (m.key === state.payMethod ? ' on' : '') + '" data-key="' + m.key + '">' +
                '<span class="check">✓</span>' +
                '<div class="pm-ic" style="background:' + m.color + '1a">' + m.icon + '</div>' +
                '<div class="pm-name">' + esc(m.name || T('cashier.pay.' + m.nameKey, null, m.key)) + '</div>' +
                '<div class="pm-desc">' + esc(T('cashier.pay.' + m.descKey, null, m.desc || '')) + '</div>' +
            '</div>';
        }).join('');
        $('payGrid').querySelectorAll('.pm').forEach(function (el) {
            el.onclick = function () {
                // 会员余额收款必须先选会员且余额可用（后端同步硬校验，2026-10-21）
                if (el.dataset.key === '会员余额') {
                    if (!state.member) {
                        App.toast(T('cashier.pay.noMemberBalance', null, '会员余额收款需先在左侧输入手机号选择会员'), 'warn');
                        var ph = $('memberPhone');
                        if (ph && !ph.disabled) ph.focus();
                        return;
                    }
                    if (!(Number(state.member.balance) > 0)) {
                        App.toast(T('cashier.pay.insufficientBalance', null, '该会员余额不足，无法使用会员余额收款'), 'warn');
                        return;
                    }
                    // 选「会员余额」即视为使用余额抵扣，自动勾上
                    var chk0 = $('useBalanceChk');
                    if (chk0 && !chk0.disabled && !chk0.checked) {
                        chk0.checked = true;
                        state.useBalance = true;
                    }
                }
                state.payMethod = el.dataset.key;
                renderMethods();
                renderMemberTip();
                renderCalc();
            };
        });
    }

    function renderQuick() {
        var t = remain();
        var chips = [
            { label: t > 0 ? T('cashier.pay.amountLeft', { amount: t.toFixed(2) }, '待收 ' + t.toFixed(2)) : T('cashier.pay.allPaid', null, '无待收'), val: String(t) },
            { label: T('cashier.pay.roundUp', null, '整数'), val: String(Math.ceil(t)) },
            { label: '+50', val: String(round2(t + 50)) },
            { label: '+100', val: String(round2(t + 100)) }
        ];
        $('quickRow').innerHTML = chips.map(function (c, i) {
            return '<button class="quick-btn" data-i="' + i + '">' + c.label + '</button>';
        }).join('');
        $('quickRow').querySelectorAll('.quick-btn').forEach(function (b) {
            b.onclick = function () {
                state.input = chips[Number(b.dataset.i)].val;
                state.replaceNext = true;   // 快捷键之后按数字键 → 整体覆盖，而不是在末尾追加
                renderCalc();
            };
        });
    }

    // 键盘输入：数字追加、小数点最多一个且保留两位；点过快捷键后首次输入整体覆盖
    function pressKey(k) {
        if (state.replaceNext) {
            state.input = '';
            state.replaceNext = false;
        }
        if (k === '.') {
            if (state.input.indexOf('.') >= 0) return;          // 已有小数点
            state.input = state.input === '' ? '0.' : state.input + '.';
        } else {
            if (state.input === '0') state.input = '';          // 去掉多余前导 0
            var dot = state.input.indexOf('.');
            if (dot >= 0) {
                if (state.input.length - dot - 1 >= 2) return;  // 小数最多两位
            } else if (state.input.length >= 8) {
                return;                                        // 整数最多八位
            }
            state.input += k;
        }
        renderCalc();
    }

    function bindKeypad() {
        $('keypad').querySelectorAll('.key[data-k]').forEach(function (b) {
            b.onclick = function () { pressKey(b.dataset.k); };
        });
    }

    function renderCalc() {
        var paid = paidAmount();
        var rm = remain();
        var used = balanceUsed();
        var diff = round2(paid - rm);
        var got = aaPaidTotal();

        $('paidAmount').textContent = paid.toFixed(2);

        var subs = [];
        if (got > 0) subs.push(T('cashier.pay.totalPaid', { amount: money(got) }, '整单已收 ' + money(got)));
        subs.push(T('cashier.pay.remaining', { amount: money(rm) }, '待收 ' + money(rm)));
        if (used > 0) subs.push(T('cashier.pay.balanceApplied', { amount: money(used) }, '本次余额抵扣 ' + money(used)));
        $('recvSub').textContent = subs.join(' · ');

        var changeEl = $('changeAmount');
        var label = $('changeLabel');
        if (rm <= 0) {
            label.textContent = T('cashier.pay.change', null, '应找零');
            changeEl.textContent = '¥0.00';
            changeEl.classList.remove('bad');
        } else if (diff >= 0) {
            label.textContent = T('cashier.pay.change', null, '应找零');
            changeEl.textContent = '¥' + diff.toFixed(2);
            changeEl.classList.remove('bad');
        } else {
            label.textContent = T('cashier.pay.payMore', null, '还需支付');
            changeEl.textContent = '¥' + Math.abs(diff).toFixed(2);
            changeEl.classList.add('bad');
        }

        var line = $('calcLine');
        if (rm <= 0) {
            line.innerHTML = used > 0
                ? T('cashier.pay.balanceReady', { amount: money(used) }, '本单已收齐，可直接确认收款')
                : T('cashier.pay.readyToConfirm', null, '本单已收齐，可直接确认收款');
        } else if (diff >= 0) {
            line.innerHTML = T('cashier.pay.cashCalc', {
                paid: money(paid), remaining: money(rm), change: money(diff)
            }, '现金实收 ' + money(paid) + ' - 待收 ' + money(rm) + ' = 找零 ' + money(diff));
        } else {
            line.innerHTML = '<span class="bad">' + T('cashier.pay.stillDue', {
                amount: money(Math.abs(diff)), method: state.payMethod
            }, '还差 ' + money(Math.abs(diff)) + '，请用「' + state.payMethod + '」收取') + '</span>';
        }

        cdUpdate();   // 客显：待收 / 找零 实时刷新
    }

    // ===================== 顾客显示屏（收银机背面 LED 客显） =====================
    // 中文标签会在 C# 端剥掉（LED 只认 ASCII 数字），只留金额数字右对齐显示
    function cdUpdate() {
        if (!App.isWebView) return;
        var rm = remain();
        var paid = paidAmount();
        var l2;
        if (rm <= 0.005) l2 = T('cashier.pay.displayCollected', null, '已收齐 0.00');
        else if (paid > 0) l2 = T('cashier.pay.displayDue', { amount: Math.max(0, round2(rm - paid)).toFixed(2) }, '待收 ' + Math.max(0, round2(rm - paid)).toFixed(2));
        else l2 = T('cashier.pay.displayDue', { amount: rm.toFixed(2) }, '待收 ' + rm.toFixed(2));
        App.post({
            action: 'customerDisplayShow',
            data: { line1: T('cashier.pay.displayTotal', { amount: (state.total || 0).toFixed(2) }, '合计 ' + (state.total || 0).toFixed(2)), line2: l2 }
        });
    }

    function clearAmount() { state.input = ''; state.replaceNext = false; renderCalc(); }
    function backspace() { state.input = state.input.slice(0, -1); state.replaceNext = false; renderCalc(); }

    // ===================== 会员（主面板） =====================
    function lookupMember() {
        if (!state.data || !state.data.orderId) { App.toast(T('cashier.pay.memberUnsupported', null, '当前订单不支持会员余额'), 'warn'); return; }
        var phone = ($('memberPhone').value || '').trim();
        if (!phone) { App.toast(T('cashier.pay.enterMemberPhone', null, '请输入会员手机号'), 'warn'); return; }
        state.lookupFor = 'main';
        $('memberStatus').textContent = T('cashier.pay.searching', null, '查询中…');
        App.post({ action: 'memberLookup', data: { phone: phone, operatorNo: App.operatorNo() } });
    }

    function onMemberLookup(res) {
        if (!res.success) {
            resetMemberUI();
            $('memberStatus').textContent = res.message || T('cashier.pay.memberNotFound', null, '未找到会员');
            App.toast(res.message || T('cashier.pay.memberNotFound', null, '未找到会员'), 'warn');
            return;
        }
        var list = res.members || [];
        if (list.length === 0) {
            resetMemberUI();
            $('memberStatus').textContent = T('cashier.pay.memberNotFound', null, '未找到会员');
            return;
        }
        if (list.length === 1) { selectMember(list[0]); return; }

        state.candidates = list;
        $('memberStatus').textContent = T('cashier.pay.memberMatches', { count: list.length }, '匹配到 ' + list.length + ' 位会员，请选择');
        var box = $('memberCands');
        box.hidden = false;
        box.innerHTML = list.map(function (m, i) {
            return '<div class="mb-cand" data-i="' + i + '">' +
                '<span class="c-name">' + esc(m.name) + '</span>' +
                '<span class="c-phone">' + esc(m.phone) + '</span>' +
                '<span class="c-lv">' + esc(m.level) + '</span>' +
                '<span class="c-bal">' + T('cashier.pay.memberBalanceLabel', { amount: money(m.balance) }, '余额 ' + money(m.balance)) + '</span>' +
            '</div>';
        }).join('');
        box.querySelectorAll('.mb-cand').forEach(function (el) {
            el.onclick = function () { selectMember(state.candidates[Number(el.dataset.i)]); };
        });
    }

    function resetMemberUI() {
        state.candidates = [];
        $('memberCands').hidden = true;
        $('memberCands').innerHTML = '';
    }

    function selectMember(m) {
        state.member = {
            id: m.id, name: m.name, level: m.level, phone: m.phone,
            cardNo: m.cardNo || '',
            points: m.points != null ? m.points : '',
            balance: Number(m.balance) || 0,
            levelRate: Number(m.levelRate) || 1,          // 等级折扣率（0.95 = 95折）
            levelColor: m.levelColor || ''
        };
        state.useBalance = false;
        if (aaPaidTotal() <= 0.001) {
            state.couponId = 0;
            state.couponLocked = 0;
        }
        state.coupons = [];
        App.post({ action: 'memberCouponList', data: { memberId: m.id } });
        resetMemberUI();

        $('memberSearch').hidden = true;
        $('memberChosen').hidden = false;
        $('memberAvatar').textContent = String(m.name || '会').slice(0, 1);
        $('memberName').textContent = m.name || '—';
        $('memberLevel').textContent = m.level || T('cashier.pay.ordinaryMember', null, '普通');
        $('memberPhoneText').textContent = (m.phone || '') + (m.cardNo ? ' · ' + m.cardNo : '');
        $('memberBalance').textContent = money(m.balance);
        $('memberStatus').textContent = T('cashier.pay.memberSelected', null, '已选择会员');

        var chk = $('useBalanceChk');
        var row = $('memberUseRow');
        row.hidden = false;
        $('memberAvail').textContent = T('cashier.pay.available', { amount: money(m.balance) }, '可用 ' + money(m.balance));
        if (membershipBalanceUsable()) {
            chk.disabled = false;
            chk.checked = false;
            row.classList.remove('off');
        } else {
            chk.disabled = true;
            chk.checked = false;
            row.classList.add('off');
        }
        renderMemberTip();
        renderDue();
        renderQuick();
        renderCalc();
        renderDepositTip();
        requestPromoMatch();   // 会员日 / 仅会员活动依赖会员身份 → 重新匹配
    }

    function membershipBalanceUsable() {
        return !!(state.member && Number(state.member.balance) > 0);
    }

    function clearMember() {
        state.member = null;
        state.useBalance = false;
        if (aaPaidTotal() <= 0.001) {   // 已有收款时券可能已核销，不能清
            state.couponId = 0;
            state.couponLocked = 0;
        }
        state.coupons = [];
        $('memberChosen').hidden = true;
        $('memberUseRow').hidden = true;
        $('memberTip').hidden = true;
        $('memberSearch').hidden = false;
        $('memberPhone').value = '';
        $('memberStatus').textContent = T('cashier.pay.memberNotSelected', null, '未选择 · 输入手机号查询');
        $('useBalanceChk').checked = false;
        resetMemberUI();
        renderDue();
        renderQuick();
        renderCalc();
        renderDepositTip();
        requestPromoMatch();   // 清掉会员后，仅会员类活动要重新判定
    }

    function onUseBalanceChange() {
        state.useBalance = !!$('useBalanceChk').checked;
        renderMemberTip();
        renderDue();
        renderQuick();
        renderCalc();
    }

    function renderMemberTip() {
        var tip = $('memberTip');
        if (!state.member) { tip.hidden = true; return; }

        if (!membershipBalanceUsable()) {
            tip.hidden = false;
            tip.className = 'mb-tip warn';
            tip.textContent = T('cashier.pay.zeroBalance', null, '该会员余额为 ¥0.00，无法抵扣，请用扫码支付 / 银行卡收款。');
            return;
        }
        if (!state.useBalance) { tip.hidden = true; return; }

        var used = balanceUsed();
        var rm = remain();
        tip.hidden = false;
        if (rm <= 0) {
            tip.className = 'mb-tip ok';
            tip.textContent = T('cashier.pay.balanceCovers', {
                balance: money(state.member.balance), due: money(pendingRemain())
            }, '会员余额 ' + money(state.member.balance) + ' 可全额抵扣待收 ' + money(pendingRemain()) + '，无需再收款。');
        } else {
            tip.className = 'mb-tip warn';
            tip.textContent = T('cashier.pay.balancePartial', {
                used: money(used), remaining: money(rm), method: state.payMethod
            }, '余额抵扣 ' + money(used) + ' 后仍差 ' + money(rm) + '，请在右侧填实收金额并用「' + state.payMethod + '」收取。');
        }
    }

    // ===================== 确认收款（主面板，一次收清剩余） =====================
    function confirmPay() {
        if (state.done || state.paying) return;
        // 快捷收款模式（含 2026.10.21.5 起的未建单上下文）：统一走 quickPay，避免落到遗留 checkout 链路
        if (state.quick) { quickPay(); return; }
        if (!state.data || !(state.total > 0)) { App.toast(T('cashier.pay.missingOrder', null, '缺少订单数据，请从点餐页进入'), 'warn'); return; }

        var rm = remain();
        var paid = paidAmount();
        var used = balanceUsed();

        if (pendingRemain() <= 0.001) {
            App.toast(T('cashier.pay.alreadySettled', { amount: money(aaPaidTotal()) }, '本单已收齐（已收 ' + money(aaPaidTotal()) + '），无需重复收款'), 'warn');
            return;
        }

        // AA 分账进行中：还有人不付清自己那份时，禁止用「整单收款」一键结清
        if (aaActive() && aaLeftCount() > 0) {
            App.toast('AA 分账还有 ' + aaLeftCount() + ' 位未收清（待收 ' + money(totalLeftShares()) +
                '），请点右上「AA制账」逐位收款', 'warn');
            return;
        }

        // 会员余额收款兜底：必须已选会员且真实发生余额抵扣（与后端硬校验对应，2026-10-21）
        if (state.payMethod === '会员余额' && (!state.member || used <= 0.001)) {
            App.toast(T('cashier.pay.memberUseRequired', null, '会员余额收款需先选择会员并勾选「使用会员余额」'), 'warn');
            return;
        }

        if (rm > 0.001 && paid + 0.001 < rm) {
            App.toast(T('cashier.pay.insufficientPayment', {
                amount: '¥' + (rm - paid).toFixed(2), method: state.payMethod
            }, '还差 ¥' + (rm - paid).toFixed(2) + ' 未收齐，请用「' + state.payMethod + '」收取后确认'), 'warn');
            return;
        }

        // 本笔入账 = 还需收的部分（多收的算找零）
        var thisPay = rm > 0.001 ? round2(Math.min(paid, rm)) : 0;
        var change = round2(Math.max(0, paid - thisPay));

        state.done = true;
        state.paying = true;
        state.aa.fromAa = false;

        var parts = [];
        if (used > 0) parts.push(state.member.name + ' ' + T('cashier.pay.balanceDeduction', null, '余额抵扣') + ' ' + money(used));
        if (thisPay > 0) parts.push(state.payMethod + ' ' + money(thisPay));
        if (change > 0) parts.push(T('cashier.pay.change', null, '找零') + ' ' + money(change));
        state.successMsg = T('cashier.pay.paySuccess', null, '收款成功') + (parts.length ? '｜' + parts.join(' · ') : '')
            + (state.data.orderMode === 'quick' ? '' : T('cashier.pay.tablePendingClear', null, '，桌台已置为待清台'));

        var pp = promoPayload();
        var mp = memberPayload();
        if (state.data.orderId) {
            App.post({
                action: 'orderPay',
                data: {
                    orderId: state.data.orderId,
                    method: state.payMethod,
                    amount: thisPay,
                    balanceUsed: used,
                    memberId: used > 0 ? state.member.id : 0,
                    changeAmount: change,
                    paidAmount: paid,          // 顾客实付/交付（净收款+找零），仅现金有意义
                    clientActionId: payActionId('main'),
                    remark: '整单收款',
                    operatorNo: App.operatorNo(),
                    device: App.deviceName(),
                    // 服务费 / 活动让利仅首笔收款生效（服务端有护栏）；税额为价内拆分展示值
                    serviceFee: svc.locked ? 0 : svc.fee,
                    serviceRate: svc.rate,
                    serviceMode: svc.mode,
                    promoId: pp.promoId,
                    promoName: pp.promoName,
                    promoAmount: pp.promoAmount,
                    memberDiscount: mp.memberDiscount,
                    memberLevel: mp.memberLevel,
                    couponId: couponPayload().couponId,
                    taxAmount: includedTaxAmount()
                }
            });
        } else {
            // 遗留链路（订单页继续收银）：保存结算单
            App.post({
                action: 'checkout',
                data: {
                    items: state.data.items || [],
                    totalAmount: state.total,
                    paidAmount: paid,
                    changeAmount: change,
                    payMethod: state.payMethod
                }
            });
        }
    }

    function onPaySuccess(msg) {
        showToast(msg);
        try {
            // 客显：收款完成画面（现金显示找零，扫码显示收齐）
            var chg = changeAmount();
            App.post({
                action: 'customerDisplayShow',
                data: { line1: '合计 ' + (state.total || 0).toFixed(2), line2: chg > 0.005 ? '找零 ' + chg.toFixed(2) : '已收齐 0.00' }
            });
            sessionStorage.removeItem('checkoutData');
            sessionStorage.removeItem('currentTable');
            sessionStorage.removeItem(AA_SPLIT_KEY);
        } catch (e) { /* 忽略 */ }
        setTimeout(function () {
            // 收银点餐/纯金额快单回首页；桌台单回桌台管理
            var pg = (state.data && state.data.orderMode !== 'quick'
                && state.data.orderId && state.data.tableNo) ? 'tables' : 'main';
            App.post({ action: 'navigate', page: pg });
        }, 900);
    }

    // ===================== 收款进度 / 收款回执 =====================
    function onOrderPayInfo(res) {
        if (!res || !res.success) {
            App.toast((res && res.message) || '加载收款进度失败', 'error');
            return;
        }
        var d = res.data || {};
        var a = state.aa;
        // 订单行已落会员折扣（首笔收款已发生）→ 以服务端为准，前端不再改
        state.memberDiscLocked = round2(Number(d.memberDiscount) || 0);
        if (state.memberDiscLocked > 0.001) state.memberDisc = state.memberDiscLocked;
        // 券抵扣同样已落库 → 定格
        state.couponLocked = round2(Number(d.couponDiscount) || 0);
        if (state.couponLocked > 0.001) state.couponId = Number(d.couponId) || 0;
        // 订单行已落服务费（首笔收款已发生）→ 以服务端为准，本单锁定不可再调。
        // 必须放在 applyServerTotal 之前：服务端 total 已含服务费，这里没定格就会再加一遍。
        if (Number(d.serviceFee) > 0.001) {
            svc.locked = true;
            svc.fee = round2(Number(d.serviceFee));
            svc.mode = String(d.serviceMode || '');
            svc.rate = Number(d.serviceRate) || 0;
            svc.auto = svc.fee;
        }
        // 订单已发生过收款 → 本单优惠已定格（服务端同样不再接受让利变更）。同样须在刷新总额之前。
        if (round2(Number(d.received) + Number(d.receivedBalance)) > 0.001) {
            promo.locked = true;
            promo.amount = round2(Number(d.promoAmount) || 0);
            promo.name = String(d.promoName || '');
        }
        applyServerTotal(d.total);
        a.received = round2(Number(d.received) || 0);
        a.receivedBalance = round2(Number(d.receivedBalance) || 0);
        a.remain = round2(Number(d.remain) || 0);
        a.settled = !!d.settled;
        a.orderNo = d.orderNo || '';
        if (d.pickupNo) state.data.pickupNo = d.pickupNo;
        if (d.tableNo === '') state.data.orderMode = 'quick';
        a.tableNo = d.tableNo || '';
        a.payments = d.payments || [];

        syncAaShares(false);      // 合并服务端收款记录，收过款的位不丢、其余人可继续收

        renderDue();
        renderQuick();
        renderCalc();
        if (a.open) renderAa();
    }

    function onOrderPayResult(res) {
        state.paying = false;
        var d = (res && res.data) || {};
        if (!res || !res.success) {
            state.done = false;
            state.aa.paying = false;      // 失败后放开按钮，别把收款入口锁死
            renderAa();
            App.toast((res && res.message) || '收款失败', 'error');
            return;
        }

        var a = state.aa;
        a.paying = false;
        // 收款成功后才释放幂等键；失败保留同一键，网络抖动重试不会重复入账。
        if (d.clientActionId) clearPayActionId(d.clientActionId);
        else { delete state.payActionIds.main; delete state.payActionIds.quick; }

        // ========== 先定格，再刷新总额 —— 顺序不能反 ==========
        // 本单的「服务费 / 活动让利 / 会员折扣 / 券抵扣」都是随**首笔收款**落到订单行的，
        // 而回执里的 total 是「订单金额 + 服务费 − 让利 − 会员折扣 − 券抵扣」后的结果。
        // applyServerTotal 会用「是否已定格」来决定要不要把本地这一份再补进去：
        //   addFee = svc.locked ? 0 : svc.fee          ← 未定格就再加一遍服务费
        //   addMember = memberDiscLocked>0 ? 0 : 本地会员折扣   ← 未定格就再减一遍折扣
        // 所以定格必须在 applyServerTotal **之前**做。放在之后 = 本次刷新完全没生效，
        // 服务费被重复累加 → state.total 虚高一个服务费 → remain > 0
        // → 小票被判成「预结单」（本店服务费按 10% 自动加收，故每单必现）。
        if (!svc.locked) { svc.locked = true; svc.auto = svc.fee; }
        if (!promo.locked) {
            var pAmt = round2(promoAmount()), pName = promoName();
            promo.locked = true;
            promo.amount = pAmt;
            promo.name = pName;
        }
        if (state.couponLocked <= 0.001) {
            state.couponLocked = round2(Number(d.couponDiscount) || 0);
            if (state.couponLocked > 0.001) state.couponId = Number(d.couponId) || 0;
        }
        if (state.memberDiscLocked <= 0.001) {
            state.memberDiscLocked = round2(Number(d.memberDiscount) || 0);
            if (state.memberDiscLocked > 0.001) state.memberDisc = state.memberDiscLocked;
        }

        a.received = round2(Number(d.received) || 0);
        a.receivedBalance = round2(Number(d.receivedBalance) || 0);
        a.remain = round2(Number(d.remain) || 0);
        a.settled = !!d.settled;
        // 本笔收款先在本地并入 a.payments：orderPay 回执不含 payments 数组，
        // 而自动打印发生在本函数内、早于 refreshPayInfo 回来，否则结账单上的收款明细是空的。
        a.payments = (a.payments || []).filter(function (p) {
            return Number(p.paySeq) !== Number(d.paySeq);
        });
        a.payments.push({
            paySeq: Number(d.paySeq) || 0,
            method: String(d.payMethod || ''),
            amount: Number(d.thisPay) || 0,
            balanceUsed: Number(d.balanceUsed) || 0,
            changeAmount: Number(d.changeAmount) || 0,
            memberName: String(d.memberName || '')
        });
        applyServerTotal(d.total);

        closeSheet();
        renderDue();
        renderQuick();
        renderCalc();

        var msg = T('cashier.pay.aaPersonPaid', { amount: money(Number(d.thisPay) || 0) }, '收款 ' + money(Number(d.thisPay) || 0));
        if (Number(d.balanceUsed) > 0) msg += ' (' + T('cashier.pay.balanceDeduction', null, '余额抵扣') + ' ' + money(Number(d.balanceUsed)) + ')';
        if (Number(d.pointsGiven) > 0) {
            msg += ' · 积分 +' + d.pointsGiven;
            state.lastEarnPoints = Number(d.pointsGiven) || 0;
        }

        if (d.settled) {
            // 收齐 → 整单统一结账完成（AA 全员收清才会走到这里）
            msg = (state.aa.fromAa ? T('cashier.pay.aaAllDone', null, 'AA 全员收清 · 本单已结账完成') : msg);
            printReceipt({ silent: true, docType: 'settle' });   // 结账完成自动出一张结账单（失败才提示）
            setTimeout(function () {
                if (state.aa.open) { state.aa.open = false; $('aaMask').hidden = true; }
                var tail = (state.data && state.data.orderMode === 'quick') ? '' : '｜' + T('cashier.pay.tablePendingClear', null, '桌台已置为待清台').replace(/^，/, '');
                onPaySuccess(msg + tail);
            }, 800);
        } else {
            state.aa.fromAa = false;
            refreshPayInfo();                  // 拉取最新进度 → syncAaShares 合并各笔收款
            App.toast(msg + '，' + T('cashier.pay.aaRemainToast', { amount: money(Number(d.remain) || 0) },
                '还剩 ' + money(Number(d.remain) || 0) + ' 待收'));
        }
    }

    // ===================== AA 分账面板 =====================
    function bindAaControls() {
        $('aaSeg').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () {
                state.aa.mode = b.dataset.m;
                state.aa.manualSplit = true;   // 主动调整分摊 = 启用 AA
                syncAaShares(true);
            };
        });
        $('aaTailSeg').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () {
                state.aa.tailMethod = b.dataset.m;
                persistAa();
                renderAa();
            };
        });
        $('shKeypad').querySelectorAll('.sh-key[data-k]').forEach(function (b) {
            b.onclick = function () { shPressKey(b.dataset.k); };
        });
        $('svcKeypad').querySelectorAll('.sh-key[data-k]').forEach(function (b) {
            b.onclick = function () { svcPressKey(b.dataset.k); };
        });
    }

    function openAa() {
        if (!state.data || !state.data.orderId || state.data.orderMode === 'quick') {
            App.toast(T('cashier.pay.aaOnlyTable', null, '仅桌台订单支持 AA 分账'), 'warn');
            return;
        }
        state.aa.open = true;
        $('aaMask').hidden = false;
        $('aaSub').textContent = (state.data.tableNo || '') + ' · 单号 #' + (state.data.orderNo || '');
        renderAa();
        refreshAa();
    }

    function closeAa() {
        state.aa.open = false;
        $('aaMask').hidden = true;
        closeSheet();
        renderDue();
        renderQuick();
        renderCalc();
    }

    function refreshAa() { refreshPayInfo(); }

    /** 从服务端收款记录汇总每位付款人的：累计已收 / 姓名 / 申报份额 */
    function collectPayerStats() {
        var r = { paidBy: {}, nameBy: {}, shareBy: {}, maxSeq: 0 };
        (state.aa.payments || []).forEach(function (p) {
            var seq = Number(p.payerSeq) || 0;
            if (seq <= 0) return;                     // 尾款 / 整单收款不计入 AA 位
            r.paidBy[seq] = round2((r.paidBy[seq] || 0) + (Number(p.amount) || 0) + (Number(p.balanceUsed) || 0));
            if (p.payerName) r.nameBy[seq] = p.payerName;
            if (Number(p.shareAmount) > 0) r.shareBy[seq] = round2(Number(p.shareAmount));
            if (seq > r.maxSeq) r.maxSeq = seq;
        });
        return r;
    }

    /**
     * 同步待收列表（核心）
     *  1) 列表永远保留 N 行（N = 就餐人数）——收过款的位不会消失，其余人可以继续收
     *  2) 每位的「份额 / 已收」合并自「本地列表 + 服务端收款记录」，服务端为准
     *  3) reSplit=true 时按「当前剩余未收」重新分摊【尚未收清的位】，已收清的位保持不动
     *     → 因此恒有 ∑份额 = 整单应收，全员收清时整单必然收齐（服务端自动结账）
     */
    function syncAaShares(reSplit) {
        var a = state.aa;
        loadAaSplit();
        var st = collectPayerStats();

        var people = Math.max(1, Math.min(50, Math.round(a.people) || 1));
        var n = Math.max(people, st.maxSeq);          // 已有收款记录的位不能被删掉
        if (!reSplit) n = Math.max(n, (a.shares || []).length);
        a.people = n;

        var old = {};
        (a.shares || []).forEach(function (s) { old[s.seq] = s; });

        var rows = [];
        for (var i = 1; i <= n; i++) {
            var o = old[i];
            rows.push({
                seq: i,
                name: (o && o.name) || st.nameBy[i] || (i + ''),
                amount: o ? round2(o.amount) : (st.shareBy[i] !== undefined ? st.shareBy[i] : 0),
                paid: st.paidBy[i] !== undefined ? st.paidBy[i] : (o ? round2(o.paid) : 0)
            });
        }

        var remainTotal = round2(Math.max(0, a.total - a.received - a.receivedBalance));
        var isBlank = function (r) { return round2(r.amount) <= 0.001 && round2(r.paid) <= 0.001; };
        var blanks = rows.filter(isBlank);

        // 对账：还没人付过钱、且分摊合计 ≠ 当前应收（服务费后到/被调整、翻页回来
        // 恢复了旧分摊等场景）→ 清掉旧份额，按最新应收整体重摊；已有人付款则不动
        var paidAny = round2(a.received + a.receivedBalance) > 0.001
            || rows.some(function (r) { return round2(r.paid) > 0.001; });
        var sumAmt = round2(rows.reduce(function (s, r) { return s + (Number(r.amount) || 0); }, 0));
        if (!paidAny && a.mode !== '自定义' && Math.abs(sumAmt - remainTotal) > 0.005) {
            rows.forEach(function (r) { r.amount = 0; });
            blanks = rows;
        }

        if (a.mode === '自定义') {
            // 自定义：只给「还没填过金额」的位兜底，已手填的保留
            if (blanks.length) {
                var othersLeft = rows.reduce(function (s, r) {
                    return s + (isBlank(r) ? 0 : Math.max(0, round2(r.amount - r.paid)));
                }, 0);
                var forBlanks = round2(Math.max(0, remainTotal - othersLeft));
                var avg = round2(forBlanks / blanks.length);
                blanks.forEach(function (r) { r.amount = avg; });
            }
        } else if (reSplit) {
            // 人均均摊 + 主动重摊（切模式 / 加减人数 / 生成待收列表）：
            // 把「剩余未收」平分给所有【未收清】的位（含空白位），旧份额不粘滞
            // → 减人再加人、改过自定义再切回均摊，都能恢复成真正的人均均摊
            var cleared = function (r) { return round2(r.amount) > 0.001 && round2(r.amount - r.paid) <= 0.001; };
            var pend2 = rows.filter(function (r) { return !cleared(r); });
            var m2 = pend2.length;
            if (m2 > 0) {
                var cents3 = Math.round(remainTotal * 100);
                var base3 = Math.floor(cents3 / m2);
                var extra3 = cents3 - base3 * m2;
                pend2.forEach(function (r, idx) {
                    r.amount = round2(r.paid + (base3 + (idx < extra3 ? 1 : 0)) / 100);
                });
            }
        } else if (blanks.length) {
            // 自动同步（打开面板 / 收款进度返回）：只补空白位，不动已分好的
            var othersLeft2 = rows.reduce(function (s, r) {
                return s + (isBlank(r) ? 0 : Math.max(0, round2(r.amount - r.paid)));
            }, 0);
            var forBlanks2 = round2(Math.max(0, remainTotal - othersLeft2));
            var cents = Math.round(forBlanks2 * 100);
            var base = Math.floor(cents / blanks.length);
            var extra = cents - base * blanks.length;
            blanks.forEach(function (r, idx) {
                r.amount = round2(r.paid + (base + (idx < extra ? 1 : 0)) / 100);
            });
        }

        a.shares = rows;
        persistAa();
        renderAa();
    }

    /** AA 分摊设置落 sessionStorage：翻页回来不丢人数与已分摊的份额 */
    function loadAaSplit() {
        var a = state.aa;
        if ((a.shares || []).length) return;
        var oid = state.data && state.data.orderId;
        if (!oid) return;
        try {
            var saved = JSON.parse(sessionStorage.getItem(AA_SPLIT_KEY) || 'null');
            if (!saved || Number(saved.orderId) !== Number(oid) || !(saved.shares || []).length) return;
            a.people = Math.max(1, Math.min(50, Number(saved.people) || saved.shares.length));
            a.mode = saved.mode === '自定义' ? '自定义' : '平均';
            a.tailMethod = saved.tailMethod === '银行卡' ? '银行卡' : '扫码支付';
            a.manualSplit = !!saved.manual;
            a.shares = saved.shares.map(function (s) {
                return {
                    seq: Number(s.seq) || 0,
                    name: String(s.name || ''),
                    amount: round2(Number(s.amount) || 0),
                    paid: round2(Number(s.paid) || 0)
                };
            });
        } catch (e) { /* 忽略 */ }
    }

    function persistAa() {
        var a = state.aa;
        var oid = state.data && state.data.orderId;
        if (!oid) return;
        try {
            if (a.settled) { sessionStorage.removeItem(AA_SPLIT_KEY); return; }
            sessionStorage.setItem(AA_SPLIT_KEY, JSON.stringify({
                orderId: oid,
                people: a.people,
                mode: a.mode,
                tailMethod: a.tailMethod,
                manual: !!a.manualSplit,
                shares: a.shares
            }));
        } catch (e) { /* 忽略 */ }
    }

    function aaPeople(delta) {
        var a = state.aa;
        var want = Math.max(1, Math.min(50, (a.people | 0) + delta));
        var st = collectPayerStats();
        if (want < st.maxSeq) {
            a.people = st.maxSeq;
            syncAaShares(true);
            App.toast(T('cashier.pay.aaTooManyPaid', { count: st.maxSeq }, '前 ' + st.maxSeq + ' 位已有收款记录，不能再减少人数'), 'warn');
            return;
        }
        a.people = want;
        a.manualSplit = true;   // 主动设定人数 = 启用 AA
        syncAaShares(true);
    }

    /** 生成 / 重新分摊待收列表 */
    function genAaShares(manual) {
        if (manual) state.aa.manualSplit = true;   // 点了「生成待收列表」= 启用 AA
        syncAaShares(true);
        var a = state.aa;
        if (!manual) return;
        var left = round2(Math.max(0, a.total - a.received - a.receivedBalance));
        App.toast(a.mode === '自定义'
            ? T('cashier.pay.aaGeneratedCustom', { amount: money(left), count: a.shares.length },
                '已按剩余 ' + money(left) + ' 补全 ' + a.shares.length + ' 位待收')
            : T('cashier.pay.aaGeneratedAverage', {
                count: a.shares.length, amount: money(a.shares.length ? a.shares[0].amount : 0)
            }, '已生成 ' + a.shares.length + ' 位待收，人均 ' + money(a.shares.length ? a.shares[0].amount : 0)));
    }

    /** 该位是否已收清 */
    function shareDone(s) { return round2(s.amount - s.paid) <= 0.001; }
    function aaDoneCount() {
        return (state.aa.shares || []).filter(shareDone).length;
    }
    /** 所有 AA 位是否都已收清 */
    function aaAllDone() {
        var arr = state.aa.shares || [];
        return arr.length > 0 && arr.every(shareDone);
    }

    function findShare(seq) {
        var hit = state.aa.shares.filter(function (s) { return s.seq === seq; });
        return hit.length ? hit[0] : null;
    }

    function renderAa() {
        var a = state.aa;
        var doneN = aaDoneCount();
        var allN = a.shares.length;
        var allDone = aaAllDone();
        var leftN = aaLeftCount();       // 还没付清自己那份的人数
        var tail = tailDiff();           // 只能一次性收掉的尾差（人均均摊时恒为 0）

        $('aaTotal').textContent = money(a.total);
        $('aaReceived').textContent = money(aaPaidTotal());
        $('aaRemain').textContent = money(a.remain);
        $('aaTailAmt').textContent = money(tail);
        $('aaPeopleNum').textContent = a.people;

        // 尾差按钮：只要还有人没付清，就不允许「一键结清」，必须逐位收款
        var tailBtn = $('aaTailBtn');
        tailBtn.disabled = leftN > 0 || tail <= 0.001 || a.settled || !!a.paying;
        tailBtn.textContent = leftN > 0
            ? T('cashier.pay.aaLeftHint', { count: leftN, amount: money(totalLeftShares()) },
                '还有 ' + leftN + ' 位待收 ' + money(totalLeftShares()))
            : (tail > 0.001
                ? T('cashier.pay.aaTail', null, '尾差') + ' ' + money(tail)
                : T('cashier.pay.aaTailNoTail', null, '无尾差可收'));

        $('aaListHint').textContent = allN
            ? T('cashier.pay.aaCollected', { done: doneN, total: allN }, '已收清 ' + doneN + '/' + allN + ' 位') + ' · ' +
                (a.mode === '自定义'
                    ? T('cashier.pay.aaCustomHint', { amount: money(shareTotal()) }, '可逐行改份额')
                    : T('cashier.pay.aaAverageHint', null, '人均均摊'))
            : '';

        // 全员状态横幅：只有 AA 各位都收清，整单才算结账完成
        var bn = $('aaBanner');
        if (allN && allDone && a.remain <= 0.01) {
            bn.hidden = false;
            bn.className = 'aa-banner ok';
            bn.innerHTML = '✓ ' + T('cashier.pay.aaAllClear', null, 'AA 各位已全部收清，本单结账完成。');
        } else if (allN && allDone && a.remain > 0.01) {
            bn.hidden = false;
            bn.className = 'aa-banner warn';
            bn.innerHTML = T('cashier.pay.aaTailOnly', { amount: money(tail) }, 'AA 各位都已收清，仅剩分摊尾差 ' + money(tail));
        } else if (allN && doneN > 0) {
            bn.hidden = false;
            bn.className = 'aa-banner info';
            bn.innerHTML = T('cashier.pay.aaPartialBanner', {
                done: doneN, total: allN, left: leftN, amount: money(totalLeftShares())
            }, '已收清 ' + doneN + '/' + allN + ' 位，还有 ' + leftN + ' 位待收 ' + money(totalLeftShares()));
        } else {
            bn.hidden = true;
            bn.innerHTML = '';
        }

        // 尾差卡提示随状态变化：还有人没付清时，禁止一键结清
        var th = $('aaTailHint');
        if (th) {
            if (leftN > 0) {
                th.innerHTML = T('cashier.pay.aaLeftHint', { count: leftN, amount: money(totalLeftShares()) },
                    '还有 ' + leftN + ' 位未收清');
            } else if (tail > 0.001) {
                th.innerHTML = T('cashier.pay.aaTailPayHint', { amount: money(tail) }, '各位都已收清，仅剩分摊尾差 ' + money(tail));
            } else {
                th.innerHTML = T('cashier.pay.aaNoTailHint', null, 'AA 各位都已收清，本单无尾差。');
            }
        }

        $('aaSeg').querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('on', b.dataset.m === a.mode);
        });
        $('aaTailSeg').querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('on', b.dataset.m === a.tailMethod);
        });

        renderAaList();
        renderAaPays();
    }

    /** 各位尚未收清的合计 */
    function totalLeftShares() {
        return round2(state.aa.shares.reduce(function (s, x) {
            return s + Math.max(0, round2((Number(x.amount) || 0) - (Number(x.paid) || 0)));
        }, 0));
    }

    /** 还有几位没收到自己那份（> 0 表示有人还没付） */
    function aaLeftCount() {
        return (state.aa.shares || []).filter(function (s) { return !shareDone(s); }).length;
    }

    /** 本单是否已真正进入 AA 分账：服务端已有认领位的收款，或本会话已生成过分摊 */
    function aaActive() {
        var a = state.aa;
        if (a.manualSplit) return true;
        return (a.payments || []).some(function (p) { return Number(p.payerSeq) > 0; });
    }

    /**
     * 可一次性收掉的「尾差」= 整单剩余 − 各位未收清的待收合计
     *   人均均摊时恒为 0（剩余的钱都归属于某个没付的人 → 必须逐位收款）
     *   自定义金额时 = 分摊合计比应收少的缺口（才允许一次扫码 / 刷卡收掉）
     */
    function tailDiff() {
        var a = state.aa;
        return round2(Math.max(0, a.remain - totalLeftShares()));
    }

    function shareTotal() {
        return round2(state.aa.shares.reduce(function (s, x) { return s + (Number(x.amount) || 0); }, 0));
    }

    function renderAaList() {
        var a = state.aa;
        var box = $('aaList');
        if (!a.shares.length) {
            box.innerHTML = '<div class="aa-empty">' + T('cashier.pay.aaEmptyList', null, '还没有待收列表，请设置人数后点「生成待收列表」') + '</div>';
            return;
        }
        box.innerHTML = a.shares.map(function (s) {
            var left = round2(Math.max(0, s.amount - s.paid));
            var done = left <= 0.001;
            var partial = !done && s.paid > 0.001;
            var amtHtml = (a.mode === '自定义' && !done)
                ? '<input class="r-amt" data-seq="' + s.seq + '" type="number" step="0.01" min="0" value="' + s.amount.toFixed(2) + '">'
                : '<span class="r-amt">' + money(s.amount) + '</span>';
            return '<div class="aa-row' + (done ? ' done' : (partial ? ' partial' : '')) + '">' +
                '<span class="r-no">' + s.seq + '</span>' +
                '<span class="r-name">' + esc(s.name) + '</span>' +
                amtHtml +
                '<span class="r-paid">' + T('cashier.pay.aaPaid', { amount: money(s.paid) }, '已收 ' + money(s.paid)) + '</span>' +
                '<span class="r-left">' + (done ? '<b class="g">✓ ' + T('cashier.pay.aaCleared', null, '已收清') + '</b>'
                    : T('cashier.pay.aaPending', { amount: money(left) }, '待收 ' + money(left))) + '</span>' +
                '<button class="r-btn" data-seq="' + s.seq + '"' + (done ? ' disabled' : '') + '>' +
                    (partial ? T('cashier.pay.aaSupplement', null, '补收') : T('cashier.pay.aaCollect', null, '收款')) + '</button>' +
            '</div>';
        }).join('');

        box.querySelectorAll('.r-btn[data-seq]').forEach(function (b) {
            b.onclick = function () { openSheet(Number(b.dataset.seq)); };
        });
        box.querySelectorAll('input.r-amt[data-seq]').forEach(function (inp) {
            inp.onchange = function () {
                var s = findShare(Number(inp.dataset.seq));
                if (!s) return;
                s.amount = round2(Math.max(0, parseFloat(inp.value) || 0));
                persistAa();
                renderAa();
            };
        });
    }

    function renderAaPays() {
        var a = state.aa;
        $('aaPayCount').textContent = a.payments.length
            ? T('cashier.pay.aaTransactions', { count: a.payments.length }, a.payments.length + ' 笔') : '';
        var box = $('aaPays');
        if (!a.payments.length) {
            box.innerHTML = '<div class="aa-empty">' + T('cashier.pay.aaNoRecords', null, '暂无收款记录') + '</div>';
            return;
        }
        box.innerHTML = a.payments.slice().reverse().map(function (p) {
            var t1 = (p.payerName ? esc(p.payerName) + ' · ' : '') + esc(p.method);
            var t2 = [];
            if (Number(p.balanceUsed) > 0) t2.push(T('cashier.pay.aaMemberDeduction', {
                amount: money(Number(p.balanceUsed))
            }, '余额抵 ' + money(Number(p.balanceUsed))) + (p.memberName ? '（' + esc(p.memberName) + '）' : ''));
            if (Number(p.changeAmount) > 0) t2.push(T('cashier.pay.change', null, '找零') + ' ' + money(Number(p.changeAmount)));
            t2.push((p.paidAt || '').slice(11, 16));
            return '<div class="aa-pay">' +
                '<span class="p-seq">' + p.paySeq + '</span>' +
                '<div class="p-main"><div class="p-t1">' + t1 + '</div><div class="p-t2">' + t2.join(' · ') + '</div></div>' +
                '<span class="p-amt">+' + money(round2((Number(p.amount) || 0) + (Number(p.balanceUsed) || 0))) + '</span>' +
            '</div>';
        }).join('');
    }

    /**
     * 尾差一次性结清：只收「各位都收清后剩下的分摊尾差」
     * 只要还有人没付清自己那份，这里就不允许收 —— 必须逐位收款、逐位收清
     */
    function aaTailPay() {
        var a = state.aa;
        if (a.settled) { App.toast(T('cashier.pay.aaSettled', null, '本单已结账'), 'warn'); return; }
        if (a.paying) return;

        var leftN = aaLeftCount();
        if (leftN > 0) {
            App.toast(T('cashier.pay.aaCannotOneClick', {
                count: leftN, amount: money(totalLeftShares())
            }, '还有 ' + leftN + ' 位未收清，请逐位收款'), 'warn');
            return;
        }
        var tail = tailDiff();
        if (tail <= 0.001) {
            App.toast(T('cashier.pay.aaNoTailNeedRows', null, '本单没有尾差，请逐位收款'), 'warn');
            return;
        }

        a.paying = true;
        state.aa.fromAa = true;
        renderAa();
        var pp = promoPayload();
        var mp = memberPayload();
        App.post({
            action: 'orderPay',
            data: {
                orderId: state.data.orderId,
                method: a.tailMethod,
                amount: tail,
                balanceUsed: 0,
                memberId: 0,
                payerSeq: 0,
                payerName: T('cashier.pay.aaTailName', null, '尾差'),
                shareAmount: tail,
                aaPlanTotal: shareTotal(),
                changeAmount: 0,
                clientActionId: payActionId('aa-tail'),
                remark: 'AA 尾差一次结清',
                operatorNo: App.operatorNo(),
                device: App.deviceName(),
                serviceFee: 0,               // 尾差是最后一笔，服务费已随首笔落库
                promoId: pp.promoId,
                promoName: pp.promoName,
                promoAmount: pp.promoAmount,
                    memberDiscount: mp.memberDiscount,
                    memberLevel: mp.memberLevel,
                taxAmount: includedTaxAmount()
            }
        });
    }

    // ===================== 单笔收款弹窗 =====================
    function openSheet(seq) {
        var a = state.aa;
        var s = findShare(seq);
        if (!s) return;
        var left = round2(Math.max(0, s.amount - s.paid));
        if (left <= 0.001) { App.toast(T('cashier.pay.aaCleared', null, '已收清'), 'warn'); return; }

        a.sheet = {
            seq: seq,
            name: s.name,
            shareAmount: s.amount,
            left: left,
            method: '现金',
            input: '',
            replaceNext: true,
            member: null
        };
        $('aaSheetMask').hidden = false;
        $('shPhone').value = '';
        $('shMemberInfo').hidden = true;
        $('shMemberInfo').innerHTML = '';
        setSheetAmount(String(left));
        renderSheet();
    }

    function closeSheet() {
        if (state.aa.sheet) state.aa.sheet = null;
        $('aaSheetMask').hidden = true;
    }

    function setSheetAmount(v) {
        if (!state.aa.sheet) return;
        state.aa.sheet.input = String(v);
        state.aa.sheet.replaceNext = true;
        renderSheetAmount();
    }

    function sheetCap() {
        var sh = state.aa.sheet;
        if (!sh) return 0;
        return round2(Math.min(sh.left, state.aa.remain));
    }

    function renderSheet() {
        var sh = state.aa.sheet;
        if (!sh) return;

        $('shTitle').textContent = T('cashier.pay.aaPersonTitle', { seq: sh.seq, name: sh.name }, '第 ' + sh.seq + ' 位 · ' + sh.name + ' 收款');
        $('shSub').innerHTML = T('cashier.pay.aaShareLabel', {
            share: money(sh.shareAmount), left: money(sh.left), remain: money(state.aa.remain)
        }, '本笔份额 ' + money(sh.shareAmount) + ' · 本笔待收 ' + money(sh.left) +
            ' · 整单剩余 ' + money(state.aa.remain)) +
            (sh.method === '现金' ? '<br>' + T('cashier.pay.aaCashHint', null, '现金按实收记账') : '');

        $('shMethods').innerHTML = AA_METHODS.map(function (m) {
            return '<div class="sh-m' + (m.key === sh.method ? ' on' : '') + '" data-m="' + m.key + '">' +
                '<div class="m-ic" style="color:' + m.color + '">' + m.icon + '</div>' +
                '<div class="m-nm">' + T('cashier.pay.' + ({'现金':'payCash','扫码支付':'payScan','银行卡':'payCard','会员余额':'payMember'}[m.key] || 'customMethod'), null, m.key) + '</div>' +
            '</div>';
        }).join('');
        $('shMethods').querySelectorAll('.sh-m').forEach(function (el) {
            el.onclick = function () {
                sh.method = el.dataset.m;
                if (sh.method === '会员余额') {
                    setSheetAmount(String(Math.min(sh.left, state.aa.remain)));
                } else {
                    sh.member = null;
                    setSheetAmount(String(sheetCap()));
                }
                renderSheet();
            };
        });

        $('shMember').hidden = sh.method !== '会员余额';

        $('shAmtLabel').textContent = sh.method === '会员余额'
            ? T('cashier.pay.aaBalanceAmount', null, '本次抵扣金额')
            : T('cashier.pay.aaPayAmount', null, '本次收款金额');
        renderSheetAmount();

        var cap = sheetCap();
        var chips = [
            { label: T('cashier.pay.aaCurrentDue', { amount: cap.toFixed(2) }, '本笔待收 ' + cap.toFixed(2)), val: String(cap) },
            { label: T('cashier.pay.aaOrderRemain', { amount: state.aa.remain.toFixed(2) }, '整单剩余 ' + state.aa.remain.toFixed(2)), val: String(state.aa.remain) },
            { label: T('cashier.pay.clearAmount', null, '清空'), val: '' }
        ];
        $('shQuick').innerHTML = chips.map(function (c, i) {
            return '<button data-i="' + i + '">' + c.label + '</button>';
        }).join('');
        $('shQuick').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () { setSheetAmount(chips[Number(b.dataset.i)].val); };
        });

        var ok = $('shOk');
        if (ok) ok.textContent = sh.method === '会员余额'
            ? T('cashier.pay.aaConfirmDeduct', null, '确认抵扣')
            : T('cashier.pay.confirmPay', null, '确认收款');
    }

    function renderSheetAmount() {
        var sh = state.aa.sheet;
        if (!sh) return;
        $('shAmount').textContent = (parseFloat(sh.input) || 0).toFixed(2);
    }

    function shPressKey(k) {
        var sh = state.aa.sheet;
        if (!sh) return;
        if (k === 'back') { sh.input = sh.input.slice(0, -1); sh.replaceNext = false; renderSheetAmount(); return; }
        if (sh.replaceNext) { sh.input = ''; sh.replaceNext = false; }
        if (k === '.') {
            if (sh.input.indexOf('.') >= 0) return;
            sh.input = sh.input === '' ? '0.' : sh.input + '.';
        } else {
            if (sh.input === '0') sh.input = '';
            var dot = sh.input.indexOf('.');
            if (dot >= 0) { if (sh.input.length - dot - 1 >= 2) return; }
            else if (sh.input.length >= 8) return;
            sh.input += k;
        }
        renderSheetAmount();
    }

    function shClear() {
        var sh = state.aa.sheet;
        if (!sh) return;
        sh.input = '';
        sh.replaceNext = false;
        renderSheetAmount();
    }

    function shLookupMember() {
        var phone = ($('shPhone').value || '').trim();
        if (!phone) { App.toast(T('cashier.pay.enterMemberPhone', null, '请输入会员手机号'), 'warn'); return; }
        state.lookupFor = 'sheet';
        $('shMemberInfo').hidden = false;
        $('shMemberInfo').textContent = T('cashier.pay.searching', null, '查询中…');
        App.post({ action: 'memberLookup', data: { phone: phone, operatorNo: App.operatorNo() } });
    }

    function onSheetMemberLookup(res) {
        var box = $('shMemberInfo');
        box.hidden = false;
        var sh = state.aa.sheet;
        if (!sh) return;

        if (!res.success || !(res.members || []).length) {
            box.innerHTML = '<span style="color:#dc2626">' + esc(res.message || T('cashier.pay.memberNotFound', null, '未找到会员')) + '</span>';
            return;
        }
        // 多条命中时取第一条（AA 场景下用余额支付的一般就是本人卡）
        var m = res.members[0];
        sh.member = { id: m.id, name: m.name, level: m.level, phone: m.phone, balance: Number(m.balance) || 0 };
        // 自动把抵扣金额设为 min(可用余额, 本笔可收金额)
        var canUse = round2(Math.min(Number(m.balance) || 0, sheetCap()));
        if (canUse > 0) setSheetAmount(String(canUse));
        box.innerHTML = '<div class="mi-row"><span><b>' + esc(m.name) + '</b> <i style="color:#9ca3af;font-style:normal">' +
            esc(m.level || '') + '</i></span><button class="mi-del" onclick="shClearMember()">移除</button></div>' +
            '<div class="mi-row" style="margin-top:4px"><span>可用余额</span><span class="mi-bal">' + money(m.balance) + '</span></div>';
        App.toast(T('cashier.pay.memberSelected', null, '已选择会员') + ' ' + m.name +
            (canUse > 0 ? '，' + T('cashier.pay.aaBalanceAmount', null, '抵扣') + ' ' + money(canUse) : ''));
    }

    function shClearMember() {
        if (state.aa.sheet) state.aa.sheet.member = null;
        $('shMemberInfo').hidden = true;
        $('shMemberInfo').innerHTML = '';
        $('shPhone').value = '';
    }

    function shConfirm() {
        var sh = state.aa.sheet;
        if (!sh || state.aa.paying) return;

        var amt = round2(parseFloat(sh.input) || 0);
        if (amt <= 0) { App.toast(T('cashier.pay.aaAmountRequired', null, '请输入收款金额'), 'warn'); return; }

        var cap = sheetCap();
        if (amt > cap + 0.001) {
            App.toast(T('cashier.pay.aaOverCap', { amount: money(cap) }, '超过本笔待收 ' + money(cap)), 'warn');
            return;
        }

        if (sh.method === '会员余额') {
            if (!sh.member) { App.toast(T('cashier.pay.aaSelectMember', null, '请先查询并选择会员'), 'warn'); return; }
            if (amt > Number(sh.member.balance) + 0.001) {
                App.toast(T('cashier.pay.aaMemberInsufficient', { amount: money(sh.member.balance) },
                    '会员余额不足（可用 ' + money(sh.member.balance) + '）'), 'warn');
                return;
            }
        }

        state.aa.paying = true;
        state.aa.fromAa = true;
        var pp = promoPayload();
        var mp = memberPayload();
        App.post({
            action: 'orderPay',
            data: {
                orderId: state.data.orderId,
                method: sh.method,
                amount: sh.method === '会员余额' ? 0 : amt,
                balanceUsed: sh.method === '会员余额' ? amt : 0,
                memberId: sh.method === '会员余额' && sh.member ? sh.member.id : 0,
                payerSeq: sh.seq,
                payerName: sh.name,
                shareAmount: sh.shareAmount,
                aaPlanTotal: shareTotal(),   // 分摊计划合计 → 服务端据此识别「还有几位未收」
                changeAmount: 0,
                clientActionId: payActionId('aa-' + sh.seq),
                remark: 'AA 分账 · 第' + sh.seq + '位',
                operatorNo: App.operatorNo(),
                device: App.deviceName(),
                // 服务费 / 活动让利仅首笔收款生效（服务端护栏：已有收款/已落库则忽略）
                serviceFee: svc.locked ? 0 : svc.fee,
                serviceRate: svc.rate,
                serviceMode: svc.mode,
                promoId: pp.promoId,
                promoName: pp.promoName,
                promoAmount: pp.promoAmount,
                    memberDiscount: mp.memberDiscount,
                    memberLevel: mp.memberLevel,
                taxAmount: includedTaxAmount()
            }
        });
    }

    // ===================== 选券弹窗 =====================
    function openCouponModal() {
        if (!state.member) { App.toast(T('cashier.pay.couponNeedMember', null, '请先选择会员'), 'warn'); return; }
        if (aaPaidTotal() > 0.001) { App.toast(T('cashier.pay.couponAlreadyPaid', null, '已有收款记录，券不可再使用'), 'warn'); return; }
        renderCouponModal();
        $('couponMask').hidden = false;
    }
    function renderCouponModal() {
        var box = $('couponList');
        var usable = usableCoupons();
        var chosen = couponPick();
        var html = '<div class="cp-item' + (!chosen ? ' on' : '') + '" data-id="0">' +
            '<div class="cp-left"><b>—</b><i>' + T('cashier.pay.couponNoUse', null, '不用券') + '</i></div>' +
            '<div class="cp-mid"><div class="cp-title">' + T('cashier.pay.couponNoUse', null, '不使用会员券') + '</div><div class="cp-meta">' +
            T('cashier.pay.couponNoUseMeta', null, '按现有优惠结算') + '</div></div>' +
            '<span class="cp-check">✓</span></div>';
        html += usable.map(function (c) {
            var cap = round2(Math.min(Number(c.amount) || 0, Math.max(0, (state.subtotal || 0) - memberDiscountAmount() - promoAmount())));
            return '<div class="cp-item' + (chosen && chosen.id === c.id ? ' on' : '') + '" data-id="' + c.id + '">' +
                '<div class="cp-left"><b>¥' + (Number(c.amount) || 0).toFixed(2).replace(/\.00$/, '') + '</b><i>' +
                    ((Number(c.minConsume) || 0) > 0
                        ? T('cashier.pay.couponThreshold', { amount: c.minConsume }, '满' + c.minConsume + '可用')
                        : T('cashier.pay.couponNoThreshold', null, '无门槛')) + '</i></div>' +
                '<div class="cp-mid"><div class="cp-title">' + esc(c.title) + '</div>' +
                    '<div class="cp-meta">' + esc(c.source) + ' · ' +
                    T('cashier.pay.couponExpire', {
                        date: esc(c.expireAt || T('cashier.pay.couponPermanent', null, '永久'))
                    }, '有效期至 ' + (c.expireAt || '永久')) + ' · ' +
                    T('cashier.pay.couponThisOrder', { amount: money(cap) }, '本单抵 ' + money(cap)) + '</div></div>' +
                '<span class="cp-check">✓</span></div>';
        }).join('');
        box.innerHTML = html;
        box.querySelectorAll('.cp-item').forEach(function (el) {
            el.onclick = function () { pickCoupon(Number(el.dataset.id)); };
        });
        $('couponFoot').textContent = usable.length
            ? T('cashier.pay.couponFoot', null, '券抵扣与会员折扣、活动优惠可叠加；随首笔收款自动核销。')
            : (state.couponLocked > 0.001
                ? T('cashier.pay.couponLocked', null, '本单已用券（随首笔收款核销）。')
                : T('cashier.pay.couponNone', null, '当前会员没有本单可用的券。'));
    }
    function pickCoupon(id) {
        if (aaPaidTotal() > 0.001) { App.toast(T('cashier.pay.couponAlreadyPaid', null, '已有收款记录，券不可再使用'), 'warn'); return; }
        state.couponId = id;
        renderCouponModal();
        recomputeTotals();
        renderDue();
        renderQuick();
        renderCalc();
    }
    function closeCouponModal() { $('couponMask').hidden = true; }

    // ===================== 钱箱 =====================
    /**
     * 打开钱箱：钱箱挂在小票机的 RJ11 口上，由宿主程序向打印机发送 ESC/POS 开箱指令。
     * 首次使用若系统里没找到小票机，宿主会弹出打印机选择框。
     */
    function openCashDrawer() {
        if (state.drawerBusy) return;
        state.drawerBusy = true;
        App.post({
            action: 'openCashDrawer',
            data: { operatorNo: App.operatorNo(), device: App.deviceName() }
        });
        // 宿主弹选择框时可能停留一会儿，防连点
        setTimeout(function () { state.drawerBusy = false; }, 1500);
    }

    function onCashDrawerResult(res) {
        state.drawerBusy = false;
        var d = res || {};
        if (d.success) {
            App.toast('钱箱已打开' + (d.printer ? '（' + d.printer + '）' : ''), 'success');
        } else {
            App.toast(d.message || '打开钱箱失败', 'error', 3000);
        }
    }

    // ===================== 打印小票（结账单 / 预结单） =====================
    /**
     * 打印小票：内容在本页组装（菜品明细 + 收款明细 + 金额），
     * 由宿主按 80mm 热敏纸排版后送小票机打印。
     * 结账完成时会自动打一张结账单（静默），平时也可随时点顶栏「打印小票」
     * —— 此时未收齐出预结单、已收齐出结账单。
     */
    function shopMeta() {
        try { return JSON.parse(localStorage.getItem('shopInfo') || '{}') || {}; }
        catch (e) { return {}; }
    }

    function buildReceipt(docType) {
        var d = state.data || {};
        var a = state.aa;
        var shop = shopMeta();

        // 规格 / 加料 / 做法分三个字段给宿主：加料混在规格括号里顾客和收银员都容易漏看
        var items = (d.items || []).map(function (it) {
            return {
                name: it.name || it.Name || '',
                spec: it.specText || it.spec || it.Spec || '',
                addon: it.addonText || '',
                taste: it.tasteText || '',
                skuName: it.skuName || '',
                price: Number(it.price) || 0,
                qty: Number(it.qty) || 0
            };
        });

        var payList = a.payments || [];
        var payments = payList.map(function (p) {
            return {
                method: p.method || '',
                amount: Number(p.amount) || 0,
                balanceUsed: Number(p.balanceUsed) || 0,
                changeAmount: Number(p.changeAmount) || 0,
                payerName: p.payerName || ''
            };
        });

        // 支付方式 = 各笔去重后的组合；找零 = 各笔找零之和
        var methods = [];
        var change = 0;
        var memberName = '';
        payList.forEach(function (p) {
            var m = p.method || '';
            if (m && methods.indexOf(m) < 0) methods.push(m);
            change = round2(change + (Number(p.changeAmount) || 0));
            if (!memberName && p.memberName) memberName = p.memberName;
        });

        var received = aaPaidTotal();          // 实收 + 会员余额抵扣
        var remain = pendingRemain();
        // 结清与否：优先由调用方显式声明（docType='settle' 结账单 / 'prebill' 预结单），
        // 未声明时才按金额推断 —— 否则金额算差一分钱标题就翻面（曾把结账单打成「预结单」）。
        var settledByAmount = remain <= 0.001 && (a.settled || received > 0);
        var isSettle = docType === 'settle' ? true
                     : (docType === 'prebill' ? false : settledByAmount);
        // 结账单不出现「尚未收齐」行（与小票页脚「本单已结清」保持一致）
        if (isSettle) remain = 0;

        var opName = App.operatorName ? App.operatorName() : '';
        var opNo = App.operatorNo ? App.operatorNo() : '';
        var operator = opName ? (opName + (opNo ? '（' + opNo + '）' : '')) : opNo;

        var member = state.member || null;

        return {
            docType: isSettle ? 'settle' : 'prebill',
            shopName: shop.shopName || '',
            title: isSettle ? '结账单' : '预结单',
            address: shop.address || '',
            phone: shop.phone || '',
            contact: shop.phone || '',
            source: d.source || d.orderSource || (d.tableNo ? '堂食' : ''),
            orderTime: d.openTime || d.time || '',
            orderNo: String(d.orderNo || a.orderNo || ''),
            pickupNo: String(d.pickupNo || ''),
            tableNo: String(d.tableNo || a.tableNo || ''),
            area: d.area || '',
            people: Number(d.people) || 0,
            waiter: d.waiter || '',
            operator: operator,
            openTime: d.openTime || '',
            remark: d.remark || '',
            items: items,
            payments: payments,
            totalAmount: round2(state.total),
            serviceFee: round2(svc.fee),
            serviceMode: svc.mode || '',
            serviceRate: round2(svc.rate),
            promoName: promoName(),
            promoAmount: promoAmount(),
            memberLevel: (member && state.memberDisc > 0.005) ? (member.level || '') : '',
            memberDiscount: round2(state.memberDisc || 0),
            couponName: couponDiscountAmount() > 0.005 ? (couponNameText() || '优惠券') : '',
            couponDiscount: round2(couponDiscountAmount() || 0),
            taxAmount: includedTaxAmount(),
            received: received,
            balanceUsed: round2(a.receivedBalance || 0),
            change: change,
            remain: remain,
            payMethod: methods.join(' + '),
            memberName: (member && member.name) || memberName || '',
            memberPhone: (member && member.phone) || '',
            // V2 模板字段（无自定义模板时 C# 仍走旧固定版式，新增字段不影响旧票面）
            memberCardNo: (member && member.cardNo) || '',
            memberFaceNo: '',
            memberLevel: (member && member.level) || '',
            balance: member ? round2(Number(member.balance) || 0) : 0,
            points: member && member.points != null ? String(member.points) : '',
            earnPoints: state.lastEarnPoints ? String(state.lastEarnPoints) : '',
            discount: round2(promoAmount() + (Number(state.memberDisc) || 0)),
            settled: isSettle
        };
    }

    /**
     * opts.silent  = true 时不弹成功提示（结账后自动打印用）
     * opts.docType = 'settle'（结账单）/ 'prebill'（预结单），显式声明单据类型，
     *                标题不再由金额推算；不传则按当前是否收齐自动推断。
     */
    function printReceipt(opts) {
        var o = opts || {};
        var silent = !!o.silent;
        if (state.printing) return;
        if (!state.data) { App.toast('缺少订单数据，无法打印小票', 'warn'); return; }
        state.printing = true;
        state.printSilent = silent;
        state.printDocType = o.docType || 'settle';
        App.post({ action: 'printReceipt', data: buildReceipt(o.docType) });
        // 回执未到时的兜底解锁（例如宿主异常）
        setTimeout(function () { state.printing = false; }, 8000);
    }

    function onPrintReceiptResult(res) {
        var d = res || {};
        state.printing = false;
        var docType = state.printDocType || 'settle';
        state.printDocType = 'settle';
        // 门店在前台单据开关里关闭了该单据：配置导致的预期跳过，不算打印故障。
        var docDisabled = d.code === 'E_FRONT_DOC_DISABLED';
        if (docDisabled) {
            console.info('[print] 前台单据未开启，已按门店配置跳过',
                'code=' + d.code, 'docType=' + docType);
        }
        if (state.printSilent) {          // 自动打印：只在真实失败时提示，避免和结账提示打架
            state.printSilent = false;
            if (!d.success && !docDisabled) App.toast('小票打印失败：' + (d.message || '未知错误'), 'error', 3500);
            return;
        }
        if (docDisabled) {
            App.toast(T('cashier.pay.frontDocDisabled', null, '门店未开启结账单，本次未打印'), 'warn', 3000);
        } else if (d.success) {
            App.toast('小票已发送到打印机' + (d.printer ? '（' + d.printer + '）' : ''), 'success');
        } else {
            App.toast('小票打印失败：' + (d.message || '未知错误'), 'error', 3500);
        }
    }

    // ===================== 会员储值（结账页内嵌充值） =====================
    var rcPlans = [];          // 本店储值档位
    var rcPickPromoId = 0;
    var rcPayMethod = '现金';
    var rcManualGift = null;   // 手工赠送金额；null=未填写，走活动档位
    var rcActionId = '';       // 充值幂等键：同一次打开弹窗内稳定

    function newRcActionId() {
        return 'rc-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
    }

    function openRecharge() {
        if (!state.member) {
            App.toast(T('cashier.pay.rechargeNeedMember', null, '请先输入手机号选择会员，再进行储值'), 'warn');
            var ph = $('memberPhone');
            if (ph && !ph.disabled) ph.focus();
            return;
        }
        rcPickPromoId = 0;
        rcPayMethod = '现金';
        rcActionId = newRcActionId();
        $('rpMember').textContent = T('cashier.pay.rechargeCurrent', {
            name: state.member.name, phone: state.member.phone || '', balance: money(state.member.balance)
        }, state.member.name + ' · ' + (state.member.phone || '') + ' · 当前余额 ' + money(state.member.balance));
        $('rpAmount').value = '';
        $('payManualGift').value = '';
        rcManualGift = null;
        $('rpGift').hidden = true;
        $('rpSubmit').disabled = false;
        document.querySelectorAll('#rpPays .rp-pay').forEach(function (b) {
            b.classList.toggle('on', b.dataset.pm === '现金');
        });
        rcPlans = [];
        $('rpPlans').innerHTML = '<div class="rp-loading">' + T('cashier.pay.rechargeLoading', null, '正在获取储值活动…') + '</div>';
        $('rechargeMask').hidden = false;
        App.post({ action: 'memberRechargePlans' });
    }

    function renderRcPlans() {
        var box = $('rpPlans');
        if (!rcPlans.length) {
            box.innerHTML = '<div class="rp-loading">' + T('cashier.pay.rechargeNoPlans', null, '本店暂无储值活动，可直接输入金额充值') + '</div>';
            return;
        }
        box.innerHTML = rcPlans.map(function (p) {
            return '<button class="rp-plan' + (p.promoId === rcPickPromoId ? ' on' : '') + '" data-id="' + p.promoId + '">' +
                '<span><div class="pp-name">' + esc(p.name) + '</div>' +
                '<div class="pp-rule">¥' + money(p.recharge) + ' → ¥' + money(p.giftAmount) + '</div></span>' +
                '<span class="pp-badge">+' + money(p.giftAmount) + '</span></button>';
        }).join('');
        box.querySelectorAll('.rp-plan').forEach(function (b) {
            b.onclick = function () {
                var p = null;
                for (var i = 0; i < rcPlans.length; i++) {
                    if (rcPlans[i].promoId === Number(b.dataset.id)) { p = rcPlans[i]; break; }
                }
                if (!p) return;
                rcPickPromoId = p.promoId;
                rcManualGift = null;
                $('payManualGift').value = '';
                $('rpAmount').value = p.recharge;
                renderRcPlans();
                previewRcGift();
            };
        });
    }

    function previewRcGift() {
        var amt = parseFloat($('rpAmount').value) || 0;
        var g = $('rpGift');
        if (rcManualGift !== null) {
            g.innerHTML = '手工赠送 ' + money(rcManualGift) + '，到账 ' + money(amt + rcManualGift);
            g.hidden = false;
            return;
        }
        var p = null;
        for (var i = 0; i < rcPlans.length; i++) {
            if (rcPlans[i].promoId === rcPickPromoId) { p = rcPlans[i]; break; }
        }
        if (p && amt >= p.recharge && p.giftAmount > 0) {
            g.innerHTML = T('cashier.pay.rechargeGift', {
                name: esc(p.name), gift: money(p.giftAmount), total: money(amt + p.giftAmount)
            }, '按「' + esc(p.name) + '」赠送 ' + money(p.giftAmount) + '，到账 ' + money(amt + p.giftAmount));
            g.hidden = false;
        } else {
            g.hidden = true;
        }
    }

    function onManualGiftInput() {
        var raw = ($('payManualGift').value || '').trim();
        if (raw === '') {
            rcManualGift = null;
        } else {
            rcManualGift = Math.max(0, parseFloat(raw) || 0);
            rcPickPromoId = 0;
            renderRcPlans();
        }
        previewRcGift();
    }

    function confirmRecharge() {
        var amt = parseFloat($('rpAmount').value) || 0;
        if (amt <= 0) { App.toast(T('cashier.pay.rechargeAmountRequired', null, '请输入充值金额'), 'warn'); return; }
        $('rpSubmit').disabled = true;
        var payload = {
            memberId: state.member.id,
            amount: amt,
            promoId: rcPickPromoId,
            payMethod: rcPayMethod,
            clientActionId: rcActionId,
            operatorNo: App.operatorNo()
        };
        if (rcManualGift !== null) {
            payload.promoId = 0;
            payload.manualGift = rcManualGift;
        }
        App.post({ action: 'memberRecharge', data: payload });
    }

    function onRechargeResult(d) {
        $('rpSubmit').disabled = false;
        if (!d.success) { App.toast(d.message || T('cashier.pay.rechargeFailed', null, '充值失败'), 'error'); return; }
        var dd = d.data || {};
        applyRechargedBalance(Number(dd.balance) || 0);
        closeRecharge();
        printRechargeReceipt(dd);   // 充值成功自动出充值单（V2 模板按 recharge 类型生效）
        App.toast(dd.gift > 0
            ? T('cashier.pay.rechargeSuccessGift', { amount: money(dd.amount + dd.gift), gift: money(dd.gift) },
                '充值成功！到账 ' + money(dd.amount + dd.gift) + '（赠 ' + money(dd.gift) + '）')
            : T('cashier.pay.rechargeSuccess', { amount: money(dd.amount) }, '充值成功，到账 ' + money(dd.amount)));
    }

    /** 充值单快照（本金/赠送/到账/支付），由宿主按 recharge 生效模板出纸 */
    function printRechargeReceipt(dd) {
        var shop = shopMeta();
        var member = state.member || {};
        var opName = App.operatorName ? App.operatorName() : '';
        var opNo = App.operatorNo ? App.operatorNo() : '';
        var principal = Number(dd.principal != null ? dd.principal : dd.amount) || 0;
        var gift = Number(dd.gift) || 0;
        App.post({
            action: 'printReceipt',
            data: {
                docType: 'recharge',
                title: T('cashier.pay.rechargeTitle', null, '充值单'),
                shopName: shop.shopName || '',
                address: shop.address || '',
                phone: shop.phone || '',
                contact: shop.phone || '',
                memberCardNo: member.cardNo || '',
                memberName: dd.name || member.name || '',
                memberLevel: member.level || '',
                memberPhone: member.phone || '',
                balance: Number(dd.balance) || 0,
                points: member.points != null ? String(member.points) : '',
                rechargeAmount: principal,
                giftAmount: gift,
                giftPoints: dd.giftPoints != null ? String(dd.giftPoints) : '',
                creditedAmount: Number(dd.creditAmount) || round2(principal + gift),
                payment: dd.payMethod || rcPayMethod || '现金',
                remark: dd.promoName || '',
                operator: opName ? (opName + (opNo ? '（' + opNo + '）' : '')) : opNo,
                settled: true
            }
        });
    }

    /** 充值成功后同步会员余额到结账页（余额显示 / 可用余额 / 抵扣开关） */
    function applyRechargedBalance(newBalance) {
        if (!state.member) return;
        state.member.balance = newBalance;
        $('memberBalance').textContent = money(newBalance);
        $('memberAvail').textContent = T('cashier.pay.available', { amount: money(newBalance) }, '可用 ' + money(newBalance));
        var chk = $('useBalanceChk');
        var row = $('memberUseRow');
        if (membershipBalanceUsable()) {
            chk.disabled = false;
            row.classList.remove('off');
        } else {
            chk.disabled = true;
            chk.checked = false;
            row.classList.add('off');
        }
        renderMemberTip();
        renderDue();
        renderQuick();
        renderCalc();
    }

    function closeRecharge() { $('rechargeMask').hidden = true; }

    // ===================== 其它 =====================
    function comingSoon(name) { App.toast(name + '功能即将上线，敬请期待'); }
    function goBack() { App.back(); }

    // ===================== 挂单（设计稿 68） =====================
    function openHold() {
        var d = state.data;
        if (!d || !d.orderId) { App.toast(T('cashier.pay.holdUnsupported', null, '该订单不支持挂单（无订单记录）'), 'warn'); return; }
        if (state.done) { App.toast(T('cashier.pay.holdAlreadySettled', null, '本单已结清，无需挂单'), 'warn'); return; }
        $('holdTable').textContent = (d.tableNo || '—') + (d.area ? ' · ' + d.area : '') + ' · ' +
            T('cashier.pay.people', { count: d.people || 0 }, (d.people || 0) + ' 人');
        $('holdDishes').textContent = d.dishCount || (d.items ? d.items.length : 0);
        $('holdAmount').textContent = money(state.total);
        $('holdPreview').textContent = T('cashier.pay.holdPreview', null, '挂单号待生成');
        $('holdNote').value = '';
        document.querySelectorAll('#holdReasonChips .chip').forEach(function (b, i) { b.classList.toggle('on', i === 0); });
        document.querySelectorAll('#holdRemindChips .chip').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-min') === '10'); });
        $('holdModal').hidden = false;
    }

    function closeHold() { $('holdModal').hidden = true; }

    function submitHold() {
        if (state.holdBusy) return;
        var reasonChip = document.querySelector('#holdReasonChips .chip.on');
        var reason = reasonChip ? reasonChip.getAttribute('data-reason') : '';
        var minChip = document.querySelector('#holdRemindChips .chip.on');
        var remindMin = minChip ? Number(minChip.getAttribute('data-min')) : 0;
        if (!reason) { App.toast(T('cashier.pay.holdReasonRequired', null, '请选择挂单原因'), 'warn'); return; }
        state.holdBusy = true;
        var btn = $('holdSubmit');
        if (btn) { btn.disabled = true; btn.textContent = T('cashier.pay.holdSubmitting', null, '提交中…'); }
        App.post({
            action: 'ordersHold',
            data: {
                orderId: state.data.orderId,
                reason: reason,
                note: ($('holdNote').value || '').trim(),
                remindMin: remindMin,
                operatorNo: App.operatorNo()
            }
        });
        setTimeout(function () {
            state.holdBusy = false;
            if (btn) { btn.disabled = false; btn.textContent = '✓ ' + T('cashier.pay.holdSubmit', null, '确定挂单'); }
        }, 6000);
    }

    // ===================== 快捷收款（收银快单 0000） =====================
    // 无菜品订单：收银员直接输入实收金额，服务端以首笔申报值作为本单应收（实收即应收）
    // 2026.10.21.5 起：进入页面不预建订单；orderId=0 → 服务端在收款这一刻原子建单（createQuick）
    function quickPay() {
        if (state.paying) return;
        if (!state.data) { App.toast('缺少订单数据', 'warn'); return; }
        var amt = round2(parseFloat(($('quickAmount') || {}).value) || 0);
        if (!(amt > 0)) { App.toast('请先输入收款金额', 'warn'); return; }
        if (amt > 100000) { App.toast('收款金额不能超过 ¥100,000', 'warn'); return; }
        if (aaPaidTotal() > 0.001) { App.toast('本单已有收款，请在右侧按待收金额继续收款', 'warn'); return; }
        var m = state.payMethod || '现金';
        if (m === '会员余额') { App.toast('快捷收款不支持会员余额，请选现金/扫码/银行卡', 'warn'); return; }

        state.paying = true;
        App.post({
            action: 'orderPay',
            data: {
                orderId: state.data.orderId || 0,
                createQuick: !state.data.orderId,
                method: m,
                amount: amt,
                balanceUsed: 0,
                memberId: 0,
                changeAmount: 0,
                clientActionId: payActionId('quick'),
                remark: '快捷收款',
                operatorNo: App.operatorNo(),
                device: App.deviceName(),
                quickTotal: amt
            }
        });
    }

    window.clearAmount = clearAmount;
    window.backspace = backspace;
    window.confirmPay = confirmPay;
    window.quickPay = quickPay;
    window.openCashDrawer = openCashDrawer;
    window.printReceipt = printReceipt;
    window.openServiceModal = openServiceModal;
    window.closeServiceModal = closeServiceModal;
    window.svcPressKey = svcPressKey;
    window.svcClear = svcClear;
    window.svcConfirm = svcConfirm;
    window.openPromoModal = openPromoModal;
    window.closePromoModal = closePromoModal;
    window.pickPromo = pickPromo;
    window.openCouponModal = openCouponModal;
    window.closeCouponModal = closeCouponModal;
    window.comingSoon = comingSoon;
    window.goBack = goBack;
    window.lookupMember = lookupMember;
    window.clearMember = clearMember;
    window.onUseBalanceChange = onUseBalanceChange;
    window.closeRecharge = closeRecharge;
    window.confirmRecharge = confirmRecharge;
    // 挂单
    window.openHold = openHold;
    window.closeHold = closeHold;
    window.submitHold = submitHold;
    // AA
    window.openAa = openAa;
    window.closeAa = closeAa;
    window.aaPeople = aaPeople;
    window.genAaShares = genAaShares;
    window.aaTailPay = aaTailPay;
    window.closeSheet = closeSheet;
    window.shClear = shClear;
    window.shConfirm = shConfirm;
    window.shLookupMember = shLookupMember;
    window.shClearMember = shClearMember;

    window.addEventListener('DOMContentLoaded', boot);
})();
