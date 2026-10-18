// 会员管理（设计稿 10/20/21）
// 链路：loadMembers → renderMembers；memberLevelList → memberLevelListResult；
//       储值 memberRecharge（成功后打印凭证，联动升级/短信）；开卡 memberCreate（自动发新人券）；
//       券：memberCouponRules（开卡可领预览）/ memberCouponList（持券）/ memberCouponIssue（手动发券）
let members = [];
let currentFilter = 'all';
let selectedMemberId = null;

let levels = [];             // 本店等级（开卡下拉用）
let rcPlans = [];            // 储值档位 [{promoId,name,recharge,giftAmount}]
let rcMemberId = null;
let rcPickPromoId = 0;
let rcPayMethod = '扫码支付';
let refundMemberId = null;

let couponRules = [];        // 开卡可领规则 [{scene,title,amount,minConsume,validDays}]
let couponTopPlan = null;    // 开卡预览用最优惠储值档位 {recharge,giftAmount}
let memberCoupons = [];      // 当前选中会员的持券列表
let couponTargetId = null;   // 发券弹窗选中的会员

function $(id) { return document.getElementById(id); }
function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
function money(n) { return '¥' + (Math.round((Number(n) || 0) * 100) / 100).toFixed(2); }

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
        list.innerHTML = '<div style="text-align:center;color:#999;padding:40px 0;">暂无会员</div>';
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
                        ${quit ? '<span class="log-tag quit">已退卡</span>' : ''}
                    </div>
                    <div class="member-meta">${esc(m.phone)} · 消费 ${m.consumeCount} 次</div>
                </div>
                <div class="member-right">
                    <div class="member-balance">¥${(m.balance || 0).toFixed(2)}</div>
                    <div class="member-balance-label">余额</div>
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
                    <div class="card-name">${esc(m.name)}<span class="card-level" style="background:${esc(color)};color:#fff">${esc(m.level)}会员</span>
                        ${quit ? '<span class="log-tag quit">已退卡</span>' : ''}</div>
                    <div class="card-meta">${esc(m.phone)} · 卡号 ${esc(m.cardNo)} · 入会 ${esc(m.joinedAt || '')}
                        ${m.gender && m.gender !== '保密' ? ' · ' + esc(m.gender) : ''}${m.birthday ? ' · 生日 ' + esc(m.birthday).slice(5) : ''}</div>
                </div>
            </div>
            <div class="card-right">
                <div class="card-balance-label">储值余额</div>
                <div class="card-balance">¥${(m.balance || 0).toFixed(2)}</div>
            </div>
        </div>

        <div class="stat-row">
            <div class="stat-card">
                <div class="stat-label">赠送金额</div>
                <div class="stat-value">¥${(m.giftBalance || 0).toFixed(2)}</div>
                <div class="stat-sub">含在余额内 · 不可提现</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">可用积分</div>
                <div class="stat-value">${m.points} <span>分</span></div>
                <div class="stat-sub">可抵 ¥${(m.points / 100).toFixed(2)}</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">累计消费</div>
                <div class="stat-value">¥${(m.totalConsume || 0).toFixed(2)}</div>
                <div class="stat-sub">共 ${m.consumeCount} 单 · 客单 ¥${m.consumeCount ? (m.totalConsume / m.consumeCount).toFixed(0) : 0}</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">持有卡券</div>
                <div class="stat-value">${m.cardCount} <span>张</span></div>
                <div class="stat-sub" id="couponSub">加载中…</div>
            </div>
        </div>

        <div class="section-title">卡券 <em style="font-style:normal;font-weight:400;font-size:11px;color:#999">无门槛券结账自动可选，满减券满额可用</em></div>
        <div class="log-list" id="couponList">
            <div style="text-align:center;color:#999;padding:14px 0;font-size:12px;">正在获取持券…</div>
        </div>

        <div class="action-grid">
            <button class="btn-action btn-recharge" onclick="recharge(${m.id})" ${quit ? 'disabled' : ''}>💳 储值充值</button>
            <button class="btn-action btn-deduct" onclick="refundCard(${m.id})" ${quit ? 'disabled' : ''}>🔄 退卡</button>
            <button class="btn-action btn-gift" onclick="App.navTo('promo')">充值赠送</button>
        </div>

        <div class="section-title">最近消费记录</div>
        <div class="log-list">
            ${(m.logs || []).map(l => `
                <div class="log-item">
                    <div>
                        <div class="log-title">${esc(l.title)} <span class="log-tag ${l.type === '储值' ? 'recharge' : (l.type === '退卡' ? 'quit' : '')}">${esc(l.type)}</span></div>
                        <div class="log-meta">${esc(l.createdAt)} · ${esc(l.payMethod || '—')}</div>
                    </div>
                    <div class="log-right">
                        <div class="log-amount ${l.amount > 0 ? 'plus' : 'minus'}">${l.amount > 0 ? '+' : ''}¥${Math.abs(l.amount).toFixed(2)}</div>
                        ${l.pointsChange ? `<div class="log-sub">积分 +${l.pointsChange}</div>` : ''}
                    </div>
                </div>
            `).join('') || '<div style="text-align:center;color:#999;padding:20px 0;font-size:13px;">暂无记录</div>'}
        </div>
    `;
}

// ===================== 储值（宽版弹窗） =====================
function recharge(id) { openRecharge(id); }

function openRecharge(id) {
    const m = members.find(x => x.id === id);
    if (!m) { App.toast('会员数据未加载', 'warn'); return; }
    if (m.status && m.status !== '正常') { App.toast('该会员已退卡，不能储值', 'warn'); return; }
    rcMemberId = id;
    rcPickPromoId = 0;
    rcPayMethod = '扫码支付';
    $('rpMember').textContent = `${m.name} · ${m.level}会员 · 当前余额 ${money(m.balance)}`;
    $('rpAmount').value = '';
    $('rpSubmit').disabled = false;
    fillRechargeStats(m);
    document.querySelectorAll('#rpPays .rp-pay').forEach(b =>
        b.classList.toggle('on', b.dataset.pm === '现金' ? false : b.dataset.pm === '扫码支付'));
    rcPlans = [];
    $('rpPlans').innerHTML = '<div class="rp-loading">正在获取储值活动…</div>';
    $('rpRules').innerHTML = '<tr><th>充值金额</th><th>赠送</th><th>到账</th></tr>';
    $('rechargeMask').hidden = false;
    App.post({ action: 'memberRechargePlans' });
}

function fillRechargeStats(m) {
    $('rsBalance').textContent = money(m.balance);
    $('rsGiftIn').textContent = '含赠送 ' + money(m.giftBalance || 0);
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
        box.innerHTML = '<div class="rp-loading">本店暂无储值活动档位，可直接输入金额充值（无赠送）</div>';
        return;
    }
    const best = bestPromoId();
    box.innerHTML = rcPlans.map(p => {
        const credit = p.recharge + p.giftAmount;
        const fold = credit > 0 ? (p.recharge / credit * 10).toFixed(1).replace(/\.0$/, '') : '10';
        return `<button class="rp-plan2 ${p.promoId === rcPickPromoId ? 'on' : ''}" data-id="${p.promoId}">
            ${p.promoId === best ? '<span class="pp-best">最划算</span>' : ''}
            <div class="pp-amt">¥${p.recharge.toFixed(0).replace(/\B(?=(\d{3})+(?!\d))/g, ',')}</div>
            <div class="pp-gift">送 ¥${p.giftAmount.toFixed(0)}</div>
            <div class="pp-credit">到账 ¥${credit.toFixed(0)} · 折合 ${fold} 折</div>
        </button>`;
    }).join('');
    box.querySelectorAll('.rp-plan2').forEach(b => {
        b.onclick = () => {
            const p = rcPlans.find(x => x.promoId === parseInt(b.dataset.id));
            if (!p) return;
            rcPickPromoId = p.promoId;
            $('rpAmount').value = p.recharge;
            renderPlans();
            previewGift();
        };
    });
    // 赠送规则表
    $('rpRules').innerHTML = '<tr><th>充值金额</th><th>赠送</th><th>到账</th></tr>' +
        rcPlans.map(p => `<tr><td>¥${p.recharge.toFixed(0)}</td><td>¥${p.giftAmount.toFixed(0)}</td><td>¥${(p.recharge + p.giftAmount).toFixed(0)}</td></tr>`).join('');
}

function previewGift() {
    const m = members.find(x => x.id === rcMemberId);
    if (!m) return;
    const amt = parseFloat($('rpAmount').value) || 0;
    const gift = giftOf(amt);
    $('rpTotal').textContent = money(amt);
    $('rsAfter').textContent = money(m.balance + amt + gift);
    $('rsThisPay').textContent = money(amt);
    $('rsThisGift').textContent = '+¥' + gift.toFixed(2);
}

function clearAmount() {
    $('rpAmount').value = '';
    rcPickPromoId = 0;
    renderPlans();
    previewGift();
}

function confirmRecharge() {
    const amt = parseFloat($('rpAmount').value) || 0;
    if (amt <= 0) { App.toast('请输入充值金额', 'warn'); return; }
    $('rpSubmit').disabled = true;
    App.post({
        action: 'memberRecharge',
        data: { memberId: rcMemberId, amount: amt, promoId: rcPickPromoId, payMethod: rcPayMethod, notifySms: $('rpSms').checked, operatorNo: App.operatorNo() }
    });
}

function onRechargeResult(d) {
    $('rpSubmit').disabled = false;
    if (!d.success) { App.toast(d.message || '充值失败', 'error'); return; }
    const dd = d.data || {};
    const m = members.find(x => x.id === rcMemberId);
    if (m) {
        m.balance = dd.balance;
        m.giftBalance = (m.giftBalance || 0) + dd.gift;
        m.rechargeTotal = (m.rechargeTotal || 0) + dd.amount;
        m.giftTotal = (m.giftTotal || 0) + dd.gift;
        if (dd.upgraded) m.level = dd.upgradeTo;
    }
    // 打印储值凭证（复用小票通道）
    printDepositReceipt(dd);
    closeRecharge();
    if (dd.upgraded) App.post({ action: 'loadMembers' });
    renderList();
    if (selectedMemberId === rcMemberId) selectMember(rcMemberId);
    let msg = dd.gift > 0
        ? `储值成功！到账 ${(dd.amount + dd.gift).toFixed(2)}（赠 ${dd.gift.toFixed(2)}）`
        : `储值成功，到账 ${dd.amount.toFixed(2)}`;
    if (dd.upgraded) msg += `；🎉 累计充值达门槛，已升级为${dd.upgradeTo}会员`;
    if (dd.smsSent) msg += '，短信已通知';
    App.toast(msg, 'success', 3600);
}

function printDepositReceipt(dd) {
    const m = members.find(x => x.id === rcMemberId) || {};
    const shop = JSON.parse(localStorage.getItem('shopInfo') || '{}');
    App.post({
        action: 'printReceipt',
        data: {
            shopName: shop.shopName || shop.name || '',
            title: '储值凭证',
            orderNo: 'CZ' + Date.now(),
            operator: App.operatorName(),
            memberName: dd.name || m.name || '',
            memberPhone: m.phone || '',
            items: [
                { name: '储值充值', spec: dd.promoName && dd.gift > 0 ? '（' + dd.promoName + '）' : '', price: dd.amount, qty: 1 },
                { name: '赠送金额', spec: '', price: 0, qty: dd.gift }
            ],
            payments: [{ method: dd.payMethod || '现金', amount: dd.amount, balanceUsed: 0, changeAmount: 0, payerName: '' }],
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
    $('cSms').checked = true;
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
    sel.innerHTML = opts.map(l => `<option value="${esc(l.name)}">${esc(l.name)}会员${l.discount < 100 ? '（' + l.discount + ' 折）' : ''}</option>`).join('');
    if (cur && opts.some(l => l.name === cur)) sel.value = cur;
}

function updateCardFace() {
    const name = ($('cName').value || '').trim() || '—';
    const phone = ($('cPhone').value || '').trim();
    const level = $('cLevel').value || '普通';
    $('mcfName').textContent = name;
    $('mcfMeta').textContent = (phone || '待填写手机号') + ' · ' + level + '会员';
    $('mcfFoot').textContent = '开卡门店 · ' + App.now().slice(0, 10) + ' 开卡';
}

function confirmCreate() {
    const phone = ($('cPhone').value || '').replace(/\D/g, '');
    const name = ($('cName').value || '').trim();
    if (phone.length !== 11) { App.toast('请输入 11 位手机号', 'warn'); return; }
    if (!name) { App.toast('请填写会员姓名', 'warn'); return; }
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
            notifySms: $('cSms').checked,
            operatorNo: App.operatorNo()
        }
    });
}

function onCreateResult(d) {
    $('cSubmit').disabled = false;
    if (!d.success) { App.toast(d.message || '开卡失败', 'error'); return; }
    const dd = d.data || {};
    closeCreate();
    App.post({ action: 'loadMembers' });
    let msg = `开卡成功！卡号 ${dd.cardNo}（${dd.level}会员）`;
    if (dd.couponAmount > 0) msg += `，${dd.couponTitle} ¥${dd.couponAmount} 已到账`;
    if (dd.birthdayCoupon) msg += '，生日专属券已到账';
    if (dd.smsSent) msg += '，短信已通知';
    App.toast(msg, 'success', 3600);
}

function closeCreate() { $('createMask').hidden = true; }

// ===================== 退卡 =====================
function refundCard(id) {
    const m = members.find(x => x.id === id);
    if (!m) return;
    if (m.status && m.status !== '正常') { App.toast('该会员已退卡', 'warn'); return; }
    refundMemberId = id;
    const balance = m.balance || 0;
    const gift = m.giftBalance || 0;
    const principal = Math.max(0, balance - gift);
    $('refundBody').innerHTML =
        `<div><b>${esc(m.name)}</b>（${esc(m.cardNo)} · ${esc(m.level)}会员）</div>` +
        `<div>当前余额 <b>${money(balance)}</b>，其中赠送金额 <b>${money(gift)}</b></div>` +
        `<div>退卡仅退未消费本金：<span class="rf-amount">${money(principal)}</span></div>` +
        `<div class="rf-warn">赠送金额不可提现、不可折现，退卡后自动作废；会员历史记录保留，状态置为「已退卡」。请先确认已将本金以现金方式退还顾客。</div>`;
    $('refundBtn').disabled = false;
    $('refundMask').hidden = false;
}

function confirmRefund() {
    $('refundBtn').disabled = true;
    App.post({ action: 'memberRefundCard', data: { memberId: refundMemberId, operatorNo: App.operatorNo() } });
}

function onRefundResult(d) {
    $('refundBtn').disabled = false;
    if (!d.success) { App.toast(d.message || '退卡失败', 'error'); return; }
    const dd = d.data || {};
    const m = members.find(x => x.id === refundMemberId);
    if (m) { m.balance = 0; m.giftBalance = 0; m.status = '已退卡'; }
    closeRefund();
    renderList();
    if (selectedMemberId === refundMemberId) selectMember(refundMemberId);
    App.toast(`退卡完成，已退本金 ${money(dd.refunded)}`);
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
        if (sub) sub.textContent = wait > 0 ? `待用 ${wait} 张` : (memberCoupons.length ? '无待用券' : '暂无卡券');
    }
    if (!memberCoupons.length) {
        box.innerHTML = '<div style="text-align:center;color:#999;padding:14px 0;font-size:12px;">暂无卡券</div>';
        return;
    }
    box.innerHTML = memberCoupons.map(c => {
        const off = c.status !== '待用';
        return `<div class="log-item">
            <div>
                <div class="log-title">🎟️ ${esc(c.title)} ¥${c.amount.toFixed(2).replace(/\.00$/, '')}${c.minConsume > 0 ? '（满¥' + c.minConsume + '）' : '（无门槛）'}
                    <span class="log-tag ${off ? 'quit' : 'recharge'}">${esc(c.status)}</span></div>
                <div class="log-meta">${esc(c.source)}发放 · ${c.expireAt ? '有效期至 ' + esc(c.expireAt) : '永久有效'} · ${esc((c.createdAt || '').slice(0, 10))}</div>
            </div>
        </div>`;
    }).join('');
}

function renderGetList() {
    const box = $('cGetList');
    if (!box) return;
    const items = [];
    (couponRules || []).forEach(r => {
        if (r.scene === '新人') {
            items.push(`<div class="cp-get-item"><span class="cpi-icon">🎟️</span><div><b>${esc(r.title)} ¥${Number(r.amount).toFixed(0)}</b><em>无门槛，有效期 ${r.validDays} 天</em></div><span class="cpi-tag">开卡即到账</span></div>`);
        } else if (r.scene === '生日') {
            items.push(`<div class="cp-get-item"><span class="cpi-icon">🎂</span><div><b>${esc(r.title)} ¥${Number(r.amount).toFixed(0)}</b><em>按填写的生日自动发放</em></div><span class="cpi-tag">生日当天</span></div>`);
        }
    });
    if (couponTopPlan) {
        items.push(`<div class="cp-get-item"><span class="cpi-icon">💳</span><div><b>储值 ${couponTopPlan.recharge.toFixed(0)} 送 ${couponTopPlan.giftAmount.toFixed(0)}</b><em>当场储值即可到账</em></div><span class="cpi-tag">储值可选</span></div>`);
    }
    box.innerHTML = items.join('') ||
        '<div class="cp-get-item"><span class="cpi-icon">🎟️</span><div><b>本店暂未配置开卡权益</b><em>可在「优惠活动」里配置储值赠送</em></div></div>';
}

// ---------- 手动发券弹窗 ----------
function sendCoupon() {
    couponTargetId = null;
    $('cpTarget').textContent = '选择会员后发放';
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
        </div>`).join('') : '<div class="cp-pick-empty">未找到会员</div>';
    list.querySelectorAll('.cp-pick-item').forEach(el => {
        el.onclick = () => {
            couponTargetId = parseInt(el.dataset.id);
            const m = members.find(x => x.id === couponTargetId);
            $('cpTarget').textContent = m ? `${m.name} · ${m.level}会员 · ${m.phone}` : '选择会员后发放';
            renderPickList();
        };
    });
}

function confirmIssue() {
    const amount = parseFloat($('cpAmount').value) || 0;
    if (!couponTargetId) { App.toast('请先选择会员', 'warn'); return; }
    if (amount <= 0) { App.toast('请填写券面额', 'warn'); return; }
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
    if (!d.success) { App.toast(d.message || '发券失败', 'error'); return; }
    const dd = d.data || {};
    const m = members.find(x => x.id === couponTargetId);
    if (m) m.cardCount = (m.cardCount || 0) + 1;
    const target = couponTargetId;
    closeCoupon();
    renderList();
    if (selectedMemberId === target) selectMember(target);
    App.toast(`已发放「${dd.title}」¥${dd.amount}${dd.minConsume > 0 ? '（满¥' + dd.minConsume + '）' : '（无门槛）'}`);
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
document.querySelectorAll('#rpPays .rp-pay').forEach(b => {
    b.onclick = () => {
        rcPayMethod = b.dataset.pm;
        document.querySelectorAll('#rpPays .rp-pay').forEach(x => x.classList.toggle('on', x === b));
    };
});
