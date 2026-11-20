// 会员管理（设计稿 10/20/21）
// 链路：loadMembers → renderMembers；memberLevelList → memberLevelListResult；
//       储值 memberRecharge（成功后打印凭证，联动升级；B5-09 起不发短信）；开卡 memberCreate（不再自动发新人券）；
//       券：memberCouponRules（开卡可领预览）/ memberCouponList（持券）/ memberCouponIssue（手动发券）
let members = [];
let currentFilter = 'all';
let selectedMemberId = null;

let levels = [];             // 本店等级（开卡下拉用）
let rcPlans = [];            // 储值档位 [{promoId,name,recharge,giftAmount}]
let rcMemberId = null;
let rcPickPromoId = 0;
let rcPayMethod = '扫码支付';
let rcManualGift = null;      // 手工赠送金额；null=未填写，走活动档位
let rcActionId = '';          // 充值幂等键：同一次打开弹窗内稳定
function newRechargeActionId() {
    return 'rc-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
}
let refundMemberId = null;

let couponRules = [];        // 开卡可领规则 [{scene,title,amount,minConsume,validDays}]
let couponTopPlan = null;    // 开卡预览用最优惠储值档位 {recharge,giftAmount}
let memberCoupons = [];      // 当前选中会员的持券列表
let couponTargetId = null;   // 发券弹窗选中的会员

function $(id) { return document.getElementById(id); }
function T(key, params, fallback) { return App.t(key, params, fallback); }
function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }
function couponStatusName(status) {
    const keys = { '待用': 'couponWaiting', '已用': 'couponUsed', '已过期': 'couponExpired' };
    return keys[status] ? T('cashier.member.' + keys[status], null, status) : status;
}
function genderName(gender) {
    const keys = { '女': 'female', '男': 'male', '保密': 'private' };
    return keys[gender] ? T('cashier.member.' + keys[gender], null, gender) : gender;
}
function logTypeName(type) {
    const keys = { '储值': 'rechargeLog', '退卡': 'refundLog' };
    return keys[type] ? T('cashier.member.' + keys[type], null, type) : type;
}

window.addEventListener('DOMContentLoaded', () => {
    App.post({ action: 'loadMembers' });
    App.post({ action: 'memberLevelList' });
    App.post({ action: 'memberCouponRules' });
});

App.onMessage((event) => {
    const msg = event.data || {};
    if (msg.action === 'renderMembers') {
        members = msg.data || [];
        renderList();
        renderTodayCount();
    } else if (msg.action === 'memberListError') {
        // 会员列表接口异常时，WinForms 宿主回传明确错误；页面不清空成白屏，
        // 显示“暂无会员”并 toast 真实原因。
        const d = msg.data || {};
        members = [];
        renderList();
        renderTodayCount();
        App.toast(d.message || T('cashier.member.loadFailed', null, '加载会员列表失败'), 'error', 4000);
    } else if (msg.action === 'printReceiptResult') {
        // 充值成功后的充值单是自动打印：门店关闭充值单属于配置跳过，不弹红色错误；
        // 打印机离线、模板损坏等真实失败仍然提示。
        const d = msg.data || {};
        if (d.code === 'E_FRONT_DOC_DISABLED') {
            console.info('[print] 前台单据未开启，已按门店配置跳过', 'code=' + d.code, 'docType=recharge');
        } else if (!d.success) {
            App.toast(d.message || T('cashier.member.printFailed', null, '打印失败'), 'error', 4000);
        }
    } else if (msg.action === 'memberLevelListResult') {
        const d = msg.data || {};
        if (d.success) {
            levels = d.levels || [];
            renderLevelSelect();
        }
    } else if (msg.action === 'memberCouponRulesResult') {
        const d = msg.data || {};
        if (d.success) {
            couponRules = d.rules || [];
            couponTopPlan = d.topPlan || null;
            renderGetList();
        }
    } else if (msg.action === 'memberCouponListResult') {
        const d = msg.data || {};
        if (d.success) {
            memberCoupons = d.coupons || [];
            renderCouponList();
        }
    } else if (msg.action === 'memberCouponIssueResult') {
        onIssueResult(msg.data || {});
    } else if (msg.action === 'memberRechargePlansResult') {
        const d = msg.data || {};
        rcPlans = d.plans || [];
        renderPlans();
        previewGift();
    } else if (msg.action === 'memberRechargeResult') {
        onRechargeResult(msg.data || {});
    } else if (msg.action === 'memberCreateResult') {
        onCreateResult(msg.data || {});
    } else if (msg.action === 'memberRefundCardResult') {
        onRefundResult(msg.data || {});
    }
});

function renderTodayCount() {
    const today = new Date().toISOString().slice(0, 10);
    const n = members.filter(m => (m.joinedAt || '').slice(0, 10) === today).length;
    $('sumToday').textContent = n;
}

function renderList() {
    const keyword = $('searchInput').value.trim().toLowerCase();
    const list = $('memberList');

    let filtered = members.filter(m => {
        if (currentFilter !== 'all' && m.cardType !== currentFilter) return false;
        if (keyword) {
            const match = (m.name || '').toLowerCase().includes(keyword) ||
                          (m.phone || '').includes(keyword) ||
                          (m.cardNo || '').toLowerCase().includes(keyword);
            if (!match) return false;
        }
        return true;
    });

    if (filtered.length === 0) {
        list.innerHTML = '<div style="text-align:center;color:#999;padding:40px 0;">' + T('cashier.member.empty', null, '暂无会员') + '</div>';
        return;
    }

    list.innerHTML = filtered.map(m => {
        const quit = m.status && m.status !== '正常';
        return `
            <div class="member-item ${m.id === selectedMemberId ? 'active' : ''} ${quit ? 'quit' : ''}" data-id="${m.id}">
                <div class="avatar" style="background:${esc(m.levelColor || '#9ca3af')}">${m.name.charAt(0)}</div>
                <div class="member-info">
                    <div class="member-name-row">
                        <span class="member-name">${esc(m.name)}</span>
                        <span class="level-tag" style="background:${esc(m.levelColor || '#9ca3af')}">${esc(m.level)}</span>
                        ${quit ? '<span class="log-tag quit">' + T('cashier.member.refundedCard', null, '已退卡') + '</span>' : ''}
                    </div>
                    <div class="member-meta">${esc(m.phone)} · ${T('cashier.member.consumeCount', { count: m.consumeCount }, '消费 ' + m.consumeCount + ' 次')}</div>
                </div>
                <div class="member-right">
                    <div class="member-balance">¥${(m.balance || 0).toFixed(2)}</div>
                    <div class="member-balance-label">${T('cashier.member.balance', null, '余额')}</div>
                </div>
            </div>
        `;
    }).join('');

    list.querySelectorAll('.member-item').forEach(el => {
        el.onclick = () => selectMember(parseInt(el.dataset.id));
    });
}

function selectMember(id) {
    selectedMemberId = id;
    renderList();
    memberCoupons = [];
    App.post({ action: 'memberCouponList', data: { memberId: id } });

    const m = members.find(x => x.id === id);
    if (!m) return;
    const quit = m.status && m.status !== '正常';
    const color = m.levelColor || '#9ca3af';

    const detail = $('detailPanel');
    detail.innerHTML = `
        <div class="member-card">
            <div class="card-left">
                <div class="card-avatar" style="background:${esc(color)}">${m.name.charAt(0)}</div>
                <div>
                    <div class="card-name">${esc(m.name)}<span class="card-level" style="background:${esc(color)};color:#fff">${T('cashier.member.levelSuffix', { level: esc(m.level) }, esc(m.level) + '会员')}</span>
                        ${quit ? '<span class="log-tag quit">' + T('cashier.member.refundedCard', null, '已退卡') + '</span>' : ''}</div>
                    <div class="card-meta">${esc(m.phone)} · ${T('cashier.member.cardNo', { number: esc(m.cardNo) }, '卡号 ' + esc(m.cardNo))} · ${T('cashier.member.joined', { date: esc(m.joinedAt || '') }, '入会 ' + esc(m.joinedAt || ''))}
                        ${m.gender && m.gender !== '保密' ? ' · ' + esc(genderName(m.gender)) : ''}${m.birthday ? ' · ' + T('cashier.member.birthday', { date: esc(m.birthday).slice(5) }, '生日 ' + esc(m.birthday).slice(5)) : ''}</div>
                </div>
            </div>
            <div class="card-right">
                <div class="card-balance-label">${T('cashier.member.balance', null, '储值余额')}</div>
                <div class="card-balance">¥${(m.balance || 0).toFixed(2)}</div>
            </div>
        </div>

        <div class="stat-row">
            <div class="stat-card">
                <div class="stat-label">${T('cashier.member.giftBalance', null, '赠送金额')}</div>
                <div class="stat-value">¥${(m.giftBalance || 0).toFixed(2)}</div>
                <div class="stat-sub">${T('cashier.member.giftIncluded', null, '含在余额内 · 不可提现')}</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">${T('cashier.member.availablePoints', null, '可用积分')}</div>
                <div class="stat-value">${m.points} <span>${T('cashier.member.pointUnit', null, '分')}</span></div>
                <div class="stat-sub">${T('cashier.member.pointValue', { amount: money((m.points || 0) / 100) }, '可抵 $' + (m.points / 100).toFixed(2))}</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">${T('cashier.member.totalConsume', null, '累计消费')}</div>
                <div class="stat-value">¥${(m.totalConsume || 0).toFixed(2)}</div>
                <div class="stat-sub">${T('cashier.member.orderCount', { count: m.consumeCount, amount: money(m.consumeCount ? (m.totalConsume / m.consumeCount) : 0) }, '共 ' + m.consumeCount + ' 单')}</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">${T('cashier.member.coupons', null, '持有卡券')}</div>
                <div class="stat-value">${m.cardCount} <span>${T('cashier.member.couponUnit', null, '张')}</span></div>
                <div class="stat-sub" id="couponSub">${T('cashier.deposit.loading', null, '加载中…')}</div>
            </div>
        </div>

        <div class="section-title">${T('cashier.member.coupons', null, '卡券')}</div>
        <div class="log-list" id="couponList">
            <div style="text-align:center;color:#999;padding:14px 0;font-size:12px;">${T('cashier.deposit.loading', null, '正在获取持券…')}</div>
        </div>

        <div class="action-grid">
            <button class="btn-action btn-recharge" onclick="recharge(${m.id})" ${quit ? 'disabled' : ''}>💳 ${T('cashier.member.recharge', null, '储值充值')}</button>
            <button class="btn-action btn-deduct" onclick="refundCard(${m.id})" ${quit ? 'disabled' : ''}>🔄 ${T('cashier.member.refundCard', null, '退卡')}</button>
            <button class="btn-action btn-gift" onclick="App.navTo('promo')">${T('cashier.member.rechargeGift', null, '充值赠送')}</button>
        </div>

        <div class="section-title">${T('cashier.member.recentLogs', null, '最近消费记录')}</div>
        <div class="log-list">
            ${(m.logs || []).map(l => `
                <div class="log-item">
                    <div>
                        <div class="log-title">${esc(l.title)} <span class="log-tag ${l.type === '储值' ? 'recharge' : (l.type === '退卡' ? 'quit' : '')}">${esc(logTypeName(l.type))}</span></div>
                        <div class="log-meta">${esc(l.createdAt)} · ${esc(l.payMethod || '—')}</div>
                    </div>
                    <div class="log-right">
                        <div class="log-amount ${l.amount > 0 ? 'plus' : 'minus'}">${l.amount > 0 ? '+' : ''}¥${Math.abs(l.amount).toFixed(2)}</div>
                        ${l.pointsChange ? `<div class="log-sub">${T('cashier.member.pointsChange', { count: l.pointsChange }, '积分 +' + l.pointsChange)}</div>` : ''}
                    </div>
                </div>
            `).join('') || '<div style="text-align:center;color:#999;padding:20px 0;font-size:13px;">' + T('cashier.member.noLogs', null, '暂无记录') + '</div>'}
        </div>
    `;
}

// ===================== 储值（宽版弹窗） =====================
function recharge(id) { openRecharge(id); }

function openRecharge(id) {
    const m = members.find(x => x.id === id);
    if (!m) { App.toast(T('cashier.member.memberDataMissing', null, '会员数据未加载'), 'warn'); return; }
    if (m.status && m.status !== '正常') {
        App.toast(T('cashier.member.memberRefunded', null, '该会员已退卡，不能储值'), 'warn');
        return;
    }
    rcMemberId = id;
    rcPickPromoId = 0;
    rcPayMethod = '扫码支付';
    rcActionId = newRechargeActionId();
    $('rpMember').textContent = T('cashier.member.rechargeSummary', {
        name: m.name,
        level: m.level,
        balance: money(m.balance)
    }, `${m.name} · ${m.level}会员 · 当前余额 ${money(m.balance)}`);
    $('rpAmount').value = '';
    $('rpManualGift').value = '';
    rcManualGift = null;
    $('rpSubmit').disabled = false;
    fillRechargeStats(m);
    document.querySelectorAll('#rpPays .rp-pay').forEach(b =>
        b.classList.toggle('on', b.dataset.pm === '现金' ? false : b.dataset.pm === '扫码支付'));
    rcPlans = [];
    $('rpPlans').innerHTML = '<div class="rp-loading">' + T('cashier.member.loadingPlans', null, '正在获取储值活动…') + '</div>';
    $('rpRules').innerHTML = '<tr><th>' + T('cashier.member.ruleRecharge', null, '充值金额') +
        '</th><th>' + T('cashier.member.ruleGift', null, '赠送') +
        '</th><th>' + T('cashier.member.ruleCredit', null, '到账') + '</th></tr>';
    $('rechargeMask').hidden = false;
    App.post({ action: 'memberRechargePlans' });
}

function fillRechargeStats(m) {
    $('rsBalance').textContent = money(m.balance);
    $('rsGiftIn').textContent = T('cashier.member.balanceWithGift', {
        amount: money(m.giftBalance || 0)
    }, '含赠送 ' + money(m.giftBalance || 0));
    $('rsRecharge').textContent = money(m.rechargeTotal || 0);
    $('rsGiftTotal').textContent = money(m.giftTotal || 0);
    $('rsAfter').textContent = money(m.balance);
    $('rsThisPay').textContent = money(0);
    $('rsThisGift').textContent = '+¥0.00';
    $('rsOld').textContent = money(m.balance);
    $('rpTotal').textContent = money(0);
}

function bestPromoId() {
    // 赠送比例最高的档位 = 最划算
    let best = 0, rate = 0;
    rcPlans.forEach(p => {
        if (p.recharge > 0 && p.giftAmount / p.recharge > rate) { rate = p.giftAmount / p.recharge; best = p.promoId; }
    });
    return best;
}

function giftOf(amt) {
    let gift = 0;
    rcPlans.forEach(p => { if (amt >= p.recharge && p.giftAmount > gift) gift = p.giftAmount; });
    return gift;
}

function renderPlans() {
    const box = $('rpPlans');
    if (!rcPlans.length) {
        box.innerHTML = '<div class="rp-loading">' +
            T('cashier.member.noPlans', null, '本店暂无储值活动档位，可直接输入金额充值（无赠送）') + '</div>';
        return;
    }
    const best = bestPromoId();
    box.innerHTML = rcPlans.map(p => {
        const credit = p.recharge + p.giftAmount;
        const fold = credit > 0 ? (p.recharge / credit * 10).toFixed(1).replace(/\.0$/, '') : '10';
        return `<button class="rp-plan2 ${p.promoId === rcPickPromoId ? 'on' : ''}" data-id="${p.promoId}">
            ${p.promoId === best ? '<span class="pp-best">' + T('cashier.member.bestValue', null, '最划算') + '</span>' : ''}
            <div class="pp-amt">¥${p.recharge.toFixed(0).replace(/\B(?=(\d{3})+(?!\d))/g, ',')}</div>
            <div class="pp-gift">${T('cashier.member.giftAmount', { amount: p.giftAmount.toFixed(0) }, '送 ¥' + p.giftAmount.toFixed(0))}</div>
            <div class="pp-credit">${T('cashier.member.creditAndRate', { amount: credit.toFixed(0), rate: fold }, '到账 ¥' + credit.toFixed(0) + ' · 折合 ' + fold + ' 折')}</div>
        </button>`;
    }).join('');
    box.querySelectorAll('.rp-plan2').forEach(b => {
        b.onclick = () => {
            const p = rcPlans.find(x => x.promoId === parseInt(b.dataset.id));
            if (!p) return;
            rcPickPromoId = p.promoId;
            rcManualGift = null;
            $('rpManualGift').value = '';
            $('rpAmount').value = p.recharge;
            renderPlans();
            previewGift();
        };
    });
    // 赠送规则表
    $('rpRules').innerHTML = '<tr><th>' + T('cashier.member.ruleRecharge', null, '充值金额') +
        '</th><th>' + T('cashier.member.ruleGift', null, '赠送') +
        '</th><th>' + T('cashier.member.ruleCredit', null, '到账') + '</th></tr>' +
        rcPlans.map(p => `<tr><td>¥${p.recharge.toFixed(0)}</td><td>¥${p.giftAmount.toFixed(0)}</td><td>¥${(p.recharge + p.giftAmount).toFixed(0)}</td></tr>`).join('');
}

function previewGift() {
    const m = members.find(x => x.id === rcMemberId);
    if (!m) return;
    const amt = parseFloat($('rpAmount').value) || 0;
    // 手工赠送优先；填写后不再叠加活动档位
    const gift = rcManualGift !== null ? rcManualGift : giftOf(amt);
    $('rpTotal').textContent = money(amt);
    $('rsAfter').textContent = money(m.balance + amt + gift);
    $('rsThisPay').textContent = money(amt);
    $('rsThisGift').textContent = '+¥' + gift.toFixed(2);
}

function onManualGiftInput() {
    const raw = ($('rpManualGift').value || '').trim();
    if (raw === '') {
        rcManualGift = null;
    } else {
        rcManualGift = Math.max(0, parseFloat(raw) || 0);
        // 手工赠送与活动档位互斥：清掉档位选择
        rcPickPromoId = 0;
        renderPlans();
    }
    previewGift();
}

function clearManualGift() {
    rcManualGift = null;
    $('rpManualGift').value = '';
    previewGift();
}

function clearAmount() {
    $('rpAmount').value = '';
    rcPickPromoId = 0;
    rcManualGift = null;
    $('rpManualGift').value = '';
    renderPlans();
    previewGift();
}

function confirmRecharge() {
    const amt = parseFloat($('rpAmount').value) || 0;
    if (amt <= 0) { App.toast(T('cashier.member.rechargeAmountRequired', null, '请输入充值金额'), 'warn'); return; }
    $('rpSubmit').disabled = true;
    const payload = {
        memberId: rcMemberId, amount: amt, promoId: rcPickPromoId, payMethod: rcPayMethod,
        clientActionId: rcActionId, operatorNo: App.operatorNo()
    };
    if (rcManualGift !== null) {
        payload.promoId = 0;
        payload.manualGift = rcManualGift;
    }
    App.post({ action: 'memberRecharge', data: payload });
}

function onRechargeResult(d) {
    $('rpSubmit').disabled = false;
    if (!d.success) { App.toast(d.message || T('cashier.member.rechargeFailed', null, '充值失败'), 'error'); return; }
    const dd = d.data || {};
    const m = members.find(x => x.id === rcMemberId);
    if (m) {
        m.balance = dd.balance;
        if (!dd.duplicate) {
            // 幂等重复请求返回首次快照：余额绝对赋值，累计值不能再次累加。
            m.giftBalance = (m.giftBalance || 0) + dd.gift;
            m.rechargeTotal = (m.rechargeTotal || 0) + dd.amount;
            m.giftTotal = (m.giftTotal || 0) + dd.gift;
            if (dd.upgraded) m.level = dd.upgradeTo;
        }
    }
    // 打印储值凭证（复用小票通道）
    printDepositReceipt(dd);
    closeRecharge();
    if (dd.upgraded) App.post({ action: 'loadMembers' });
    renderList();
    if (selectedMemberId === rcMemberId) selectMember(rcMemberId);
    let msg = dd.gift > 0
        ? T('cashier.member.rechargeSuccessGift', {
            credit: (dd.amount + dd.gift).toFixed(2),
            gift: dd.gift.toFixed(2)
        }, `储值成功！到账 ${(dd.amount + dd.gift).toFixed(2)}（赠 ${dd.gift.toFixed(2)}）`)
        : T('cashier.member.rechargeSuccess', { amount: dd.amount.toFixed(2) }, `储值成功，到账 ${dd.amount.toFixed(2)}`);
    if (dd.upgraded) msg += T('cashier.member.upgraded', { level: dd.upgradeTo }, `；🎉 累计充值达门槛，已升级为${dd.upgradeTo}会员`);
    if (dd.duplicate) App.post({ action: 'loadMembers' });
    App.toast(msg, 'success', 3600);
}

function printDepositReceipt(dd) {
    const m = members.find(x => x.id === rcMemberId) || {};
    const shop = JSON.parse(localStorage.getItem('shopInfo') || '{}');
    App.post({
        action: 'printReceipt',
        data: {
            // V2 充值单模板：本金/赠送/到账/支付按充值结果快照出纸
            docType: 'recharge',
            shopName: shop.shopName || shop.name || '',
            title: T('cashier.member.receiptTitle', null, '储值凭证'),
            address: shop.address || '',
            phone: shop.phone || '',
            contact: shop.phone || '',
            orderNo: 'CZ' + Date.now(),
            operator: App.operatorName(),
            memberCardNo: m.cardNo || '',
            memberName: dd.name || m.name || '',
            memberPhone: m.phone || '',
            memberLevel: m.level || '',
            points: m.points != null ? String(m.points) : '',
            balance: Number(dd.balance) || 0,
            rechargeAmount: Number(dd.principal != null ? dd.principal : dd.amount) || 0,
            giftAmount: Number(dd.gift) || 0,
            giftPoints: dd.giftPoints != null ? String(dd.giftPoints) : '',
            creditedAmount: Number(dd.creditAmount) || 0,
            payment: dd.payMethod || T('cashier.member.defaultCash', null, '现金'),
            remark: dd.promoName || '',
            items: [
                {
                    name: T('cashier.member.receiptRecharge', null, '储值充值'),
                    spec: dd.promoName && dd.gift > 0
                        ? T('cashier.member.receiptPromo', { name: dd.promoName }, '（' + dd.promoName + '）')
                        : '',
                    price: dd.amount,
                    qty: 1
                },
                { name: T('cashier.member.receiptGift', null, '赠送金额'), spec: '', price: 0, qty: dd.gift }
            ],
            payments: [{
                method: dd.payMethod || T('cashier.member.defaultCash', null, '现金'),
                amount: dd.amount,
                balanceUsed: 0,
                changeAmount: 0,
                payerName: ''
            }],
            totalAmount: dd.amount,
            received: dd.amount,
            balance: dd.balance,
            settled: true
        }
    });
}

function closeRecharge() { $('rechargeMask').hidden = true; }

// ===================== 快速开卡 =====================
function openCreate() {
    $('cPhone').value = '';
    $('cName').value = '';
    $('cBirthday').value = '';
    $('cRecommender').value = '';
    $('cSync').checked = true;
    $('cSubmit').disabled = false;
    document.querySelectorAll('#cGender .cp-seg button, #cGender button').forEach(b =>
        b.classList.toggle('on', b.dataset.g === '女'));
    renderLevelSelect();
    updateCardFace();
    renderGetList();
    $('createMask').hidden = false;
}

function renderLevelSelect() {
    const sel = $('cLevel');
    if (!sel) return;
    const cur = sel.value;
    const opts = levels.length ? levels : [{ name: '普通' }];
    sel.innerHTML = opts.map(l => {
        const label = T('cashier.member.levelOption', { level: l.name }, l.name + '会员');
        const discount = l.discount < 100
            ? T('cashier.member.discountSuffix', { discount: l.discount }, '（' + l.discount + ' 折）')
            : '';
        return `<option value="${esc(l.name)}">${esc(label + discount)}</option>`;
    }).join('');
    if (cur && opts.some(l => l.name === cur)) sel.value = cur;
}

function updateCardFace() {
    const name = ($('cName').value || '').trim() || '—';
    const phone = ($('cPhone').value || '').trim();
    const level = $('cLevel').value || '普通';
    $('mcfName').textContent = name;
    $('mcfMeta').textContent = (phone || T('cashier.member.phonePending', null, '待填写手机号')) + ' · ' +
        T('cashier.member.levelOption', { level: level }, level + '会员');
    $('mcfFoot').textContent = T('cashier.member.cardFaceCreated', { date: App.now().slice(0, 10) },
        '开卡日期 · ' + App.now().slice(0, 10));
}

function confirmCreate() {
    const phone = ($('cPhone').value || '').replace(/\D/g, '');
    const name = ($('cName').value || '').trim();
    if (phone.length !== 11) { App.toast(T('cashier.member.invalidPhone', null, '请输入 11 位手机号'), 'warn'); return; }
    if (!name) { App.toast(T('cashier.member.nameRequired', null, '请填写会员姓名'), 'warn'); return; }
    $('cSubmit').disabled = true;
    const gb = document.querySelector('#cGender button.on');
    App.post({
        action: 'memberCreate',
        data: {
            phone: phone, name: name,
            gender: gb ? gb.dataset.g : '保密',
            birthday: $('cBirthday').value || '',
            level: $('cLevel').value || '普通',
            recommender: ($('cRecommender').value || '').trim(),
            syncDining: $('cSync').checked,
            // B5-09：开卡不再发送短信；后端默认不发送，显式关闭以兼容旧接口
            notifySms: false,
            operatorNo: App.operatorNo()
        }
    });
}

function onCreateResult(d) {
    $('cSubmit').disabled = false;
    if (!d.success) { App.toast(d.message || T('cashier.member.createFailed', null, '开卡失败'), 'error'); return; }
    const dd = d.data || {};
    closeCreate();
    App.post({ action: 'loadMembers' });
    let msg = T('cashier.member.createSuccess', {
        cardNo: dd.cardNo,
        level: dd.level
    }, `开卡成功！卡号 ${dd.cardNo}（${dd.level}会员）`);
    if (dd.couponAmount > 0) {
        msg += T('cashier.member.couponArrived', {
            title: dd.couponTitle,
            amount: dd.couponAmount
        }, `，${dd.couponTitle} ¥${dd.couponAmount} 已到账`);
    }
    if (dd.birthdayCoupon) msg += T('cashier.member.birthdayCouponArrived', null, '，生日专属券已到账');
    if (dd.smsSent) msg += T('cashier.member.smsSent', null, '，短信已通知');
    App.toast(msg, 'success', 3600);
}

function closeCreate() { $('createMask').hidden = true; }

// ===================== 退卡 =====================
function refundCard(id) {
    const m = members.find(x => x.id === id);
    if (!m) return;
    if (m.status && m.status !== '正常') {
        App.toast(T('cashier.member.memberRefunded', null, '该会员已退卡'), 'warn');
        return;
    }
    refundMemberId = id;
    const balance = m.balance || 0;
    const gift = m.giftBalance || 0;
    const principal = Math.max(0, balance - gift);
    $('refundBody').innerHTML =
        `<div>${T('cashier.member.refundMemberLine', {
            name: '<b>' + esc(m.name) + '</b>',
            cardNo: esc(m.cardNo),
            level: esc(m.level)
        }, '<b>' + esc(m.name) + '</b>（' + esc(m.cardNo) + ' · ' + esc(m.level) + '会员）')}</div>` +
        `<div>${T('cashier.member.refundBalanceLine', {
            balance: '<b>' + money(balance) + '</b>',
            gift: '<b>' + money(gift) + '</b>'
        }, '当前余额 <b>' + money(balance) + '</b>，其中赠送金额 <b>' + money(gift) + '</b>')}</div>` +
        `<div>${T('cashier.member.refundPrincipalLine', {
            amount: '<span class="rf-amount">' + money(principal) + '</span>'
        }, '退卡仅退未消费本金：<span class="rf-amount">' + money(principal) + '</span>')}</div>` +
        `<div class="rf-warn">${T('cashier.member.refundWarning', null, '赠送金额不可提现、不可折现，退卡后自动作废；会员历史记录保留，状态置为「已退卡」。请先确认已将本金以现金方式退还顾客。')}</div>`;
    $('refundBtn').disabled = false;
    $('refundMask').hidden = false;
}

function confirmRefund() {
    $('refundBtn').disabled = true;
    App.post({ action: 'memberRefundCard', data: { memberId: refundMemberId, operatorNo: App.operatorNo() } });
}

function onRefundResult(d) {
    $('refundBtn').disabled = false;
    if (!d.success) { App.toast(d.message || T('cashier.member.refundFailed', null, '退卡失败'), 'error'); return; }
    const dd = d.data || {};
    const m = members.find(x => x.id === refundMemberId);
    if (m) { m.balance = 0; m.giftBalance = 0; m.status = '已退卡'; }
    closeRefund();
    renderList();
    if (selectedMemberId === refundMemberId) selectMember(refundMemberId);
    App.toast(T('cashier.member.refundSuccess', { amount: money(dd.refunded) },
        `退卡完成，已退本金 ${money(dd.refunded)}`));
}

function closeRefund() { $('refundMask').hidden = true; }

// ===================== 卡券 =====================
function renderCouponList() {
    const box = $('couponList');
    if (!box) return;
    const m = members.find(x => x.id === selectedMemberId);
    if (m) {
        const wait = memberCoupons.filter(c => c.status === '待用').length;
        const sub = $('couponSub');
        if (sub) sub.textContent = wait > 0
            ? T('cashier.member.couponSubWaiting', { count: wait }, '待用 ' + wait + ' 张')
            : (memberCoupons.length
                ? T('cashier.member.couponSubNoneWaiting', null, '无待用券')
                : T('cashier.member.couponSubNone', null, '暂无卡券'));
    }
    if (!memberCoupons.length) {
        box.innerHTML = '<div style="text-align:center;color:#999;padding:14px 0;font-size:12px;">' +
            T('cashier.member.noCoupons', null, '暂无卡券') + '</div>';
        return;
    }
    box.innerHTML = memberCoupons.map(c => {
        const off = c.status !== '待用';
        return `<div class="log-item">
            <div>
                <div class="log-title">🎟️ ${esc(c.title)} ¥${c.amount.toFixed(2).replace(/\.00$/, '')}${c.minConsume > 0
                    ? '（' + T('cashier.member.couponThreshold', { amount: c.minConsume }, '满 ¥' + c.minConsume) + '）'
                    : '（' + T('cashier.member.couponNoThreshold', null, '无门槛') + '）'}
                    <span class="log-tag ${off ? 'quit' : 'recharge'}">${esc(couponStatusName(c.status))}</span></div>
                <div class="log-meta">${T('cashier.member.couponSource', { source: esc(c.source) }, esc(c.source) + '发放')} · ${c.expireAt
                    ? T('cashier.member.couponExpire', { date: esc(c.expireAt) }, '有效期至 ' + esc(c.expireAt))
                    : T('cashier.member.couponPermanent', null, '永久有效')} · ${esc((c.createdAt || '').slice(0, 10))}</div>
            </div>
        </div>`;
    }).join('');
}

function renderGetList() {
    const box = $('cGetList');
    if (!box) return;
    const items = [];
    (couponRules || []).forEach(r => {
        // 只展示真实配置过的开卡权益；后端未配置时 couponRules 为空，不显示任何活动
        if (r.scene === '生日') {
            items.push(`<div class="cp-get-item"><span class="cpi-icon">🎂</span><div><b>${esc(r.title)} ¥${Number(r.amount).toFixed(0)}</b><em>${T('cashier.member.birthdayBenefit', null, '按填写的生日自动发放')}</em></div><span class="cpi-tag">${T('cashier.member.birthdayTag', null, '生日当天')}</span></div>`);
        }
    });
    if (couponTopPlan) {
        items.push(`<div class="cp-get-item"><span class="cpi-icon">💳</span><div><b>${T('cashier.member.topupBenefit', {
            recharge: couponTopPlan.recharge.toFixed(0),
            gift: couponTopPlan.giftAmount.toFixed(0)
        }, '储值 ' + couponTopPlan.recharge.toFixed(0) + ' 送 ' + couponTopPlan.giftAmount.toFixed(0))}</b><em>${T('cashier.member.topupBenefitHint', null, '当场储值即可到账')}</em></div><span class="cpi-tag">${T('cashier.member.topupTag', null, '储值可选')}</span></div>`);
    }
    // 没有任何可领权益时整块隐藏，不再显示「本店暂未配置开卡权益」占位
    const title = document.querySelector('.cp-get-title');
    if (title) title.hidden = items.length === 0;
    box.hidden = items.length === 0;
    box.innerHTML = items.join('');
}

// ---------- 手动发券弹窗 ----------
function sendCoupon() {
    couponTargetId = null;
    $('cpTarget').textContent = T('cashier.member.pickMember', null, '选择会员后发放');
    $('cpSearch').value = '';
    $('cpAmount').value = '';
    $('cpMin').value = '';
    $('cpDays').value = 30;
    $('cpTitle').value = '';
    $('cpSubmit').disabled = false;
    renderPickList();
    $('couponMask').hidden = false;
}

function renderPickList() {
    const kw = ($('cpSearch').value || '').trim().toLowerCase();
    const list = $('cpPickList');
    const pool = members
        .filter(m => !m.status || m.status === '正常')
        .filter(m => {
            if (!kw) return true;
            return (m.name || '').toLowerCase().includes(kw) ||
                   (m.phone || '').includes(kw) ||
                   (m.cardNo || '').toLowerCase().includes(kw);
        }).slice(0, 30);
    list.innerHTML = pool.length ? pool.map(m => `
        <div class="cp-pick-item ${m.id === couponTargetId ? 'on' : ''}" data-id="${m.id}">
            <div class="avatar" style="background:${esc(m.levelColor || '#9ca3af')}">${m.name.charAt(0)}</div>
            <div><div class="pi-name">${esc(m.name)} · ${esc(m.level)}</div><div class="pi-meta">${esc(m.phone)} · ${esc(m.cardNo)}</div></div>
        </div>`).join('') : '<div class="cp-pick-empty">' +
        T('cashier.member.memberNotFound', null, '未找到会员') + '</div>';
    list.querySelectorAll('.cp-pick-item').forEach(el => {
        el.onclick = () => {
            couponTargetId = parseInt(el.dataset.id);
            const m = members.find(x => x.id === couponTargetId);
            $('cpTarget').textContent = m
                ? T('cashier.member.memberOption', {
                    name: m.name,
                    level: m.level,
                    phone: m.phone
                }, `${m.name} · ${m.level}会员 · ${m.phone}`)
                : T('cashier.member.pickMember', null, '选择会员后发放');
            renderPickList();
        };
    });
}

function confirmIssue() {
    const amount = parseFloat($('cpAmount').value) || 0;
    if (!couponTargetId) { App.toast(T('cashier.member.selectMemberFirst', null, '请先选择会员'), 'warn'); return; }
    if (amount <= 0) { App.toast(T('cashier.member.couponAmountRequired', null, '请填写券面额'), 'warn'); return; }
    $('cpSubmit').disabled = true;
    App.post({
        action: 'memberCouponIssue',
        data: {
            memberId: couponTargetId, amount: amount,
            minConsume: parseFloat($('cpMin').value) || 0,
            validDays: parseInt($('cpDays').value, 10) || 0,
            title: ($('cpTitle').value || '').trim(),
            operatorNo: App.operatorNo()
        }
    });
}

function onIssueResult(d) {
    $('cpSubmit').disabled = false;
    if (!d.success) { App.toast(d.message || T('cashier.member.issueFailed', null, '发券失败'), 'error'); return; }
    const dd = d.data || {};
    const m = members.find(x => x.id === couponTargetId);
    if (m) m.cardCount = (m.cardCount || 0) + 1;
    const target = couponTargetId;
    closeCoupon();
    renderList();
    if (selectedMemberId === target) selectMember(target);
    const threshold = dd.minConsume > 0
        ? T('cashier.member.issuedThreshold', { amount: dd.minConsume }, '（满¥' + dd.minConsume + '）')
        : T('cashier.member.issuedNoThreshold', null, '（无门槛）');
    App.toast(T('cashier.member.issueSuccess', {
        title: dd.title,
        amount: dd.amount,
        threshold: threshold
    }, `已发放「${dd.title}」¥${dd.amount}${threshold}`));
}

function closeCoupon() { $('couponMask').hidden = true; }

// ===================== 其它 =====================
function openLevelPage() { App.navTo('member-level'); }
function goBack() { App.post({ action: 'goBack' }); }

// 筛选
document.querySelectorAll('.tab').forEach(tab => {
    tab.onclick = () => {
        document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
        tab.classList.add('active');
        currentFilter = tab.dataset.filter;
        renderList();
    };
});
$('searchInput').addEventListener('input', renderList);

// 开卡弹窗联动
['cPhone', 'cName'].forEach(id => $(id).addEventListener('input', updateCardFace));
$('cLevel').addEventListener('change', updateCardFace);
document.querySelectorAll('#cGender button').forEach(b => {
    b.onclick = () => {
        document.querySelectorAll('#cGender button').forEach(x => x.classList.toggle('on', x === b));
    };
});
['createMask', 'rechargeMask', 'refundMask', 'couponMask'].forEach(id => {
    $(id).addEventListener('click', (e) => {
        if (e.target === e.currentTarget) $(id).hidden = true;
    });
});
$('cpSearch').addEventListener('input', renderPickList);
$('rpAmount').addEventListener('input', previewGift);
$('rpManualGift').addEventListener('input', onManualGiftInput);
document.querySelectorAll('#rpPays .rp-pay').forEach(b => {
    b.onclick = () => {
        rcPayMethod = b.dataset.pm;
        document.querySelectorAll('#rpPays .rp-pay').forEach(x => x.classList.toggle('on', x === b));
    };
});
