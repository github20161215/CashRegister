// 会员等级与权益（设计稿 47）
// 链路：loadMembers? → levelList → memberLevelListResult；保存 → memberLevelSave → memberLevelSaveResult → 重新拉取
var levels = [];            // 本店等级 [{id,name,badgeColor,discount,upgradeType,upgradeThreshold,benefits,autoDemote,memberCount}]
var editIndex = -1;         // 当前编辑行（-1 = 无）
var editIsNew = false;
var PICK_COLORS = ['#6b7280', '#94a3b8', '#f59e0b', '#a855f7', '#2563eb', '#10b981', '#ef4444', '#111827'];
var BENEFIT_POOL = ['商品会员价', '生日专属券', '专属优惠券', '免排队', '包间优先'];
var BENEFIT_KEYS = {
    '商品会员价': 'benefitMemberPrice',
    '生日专属券': 'benefitBirthdayCoupon',
    '专属优惠券': 'benefitExclusiveCoupon',
    '免排队': 'benefitSkipQueue',
    '包间优先': 'benefitPriorityRoom'
};

function $(id) { return document.getElementById(id); }
function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
function T(key, params, fallback) { return App.t(key, params, fallback); }

window.addEventListener('DOMContentLoaded', function () {
    requestLevels();
});

App.onMessage(function (event) {
    var msg = event.data || {};
    if (msg.action === 'memberLevelListResult') {
        var d = msg.data || {};
        if (!d.success) { App.toast(d.message || T('cashier.memberLevel.loadFailed', null, '等级获取失败'), 'error'); return; }
        levels = d.levels || [];
        renderList();
        if (editIndex < 0 || editIndex >= levels.length) {
            selectLevel(editIsNew && levels.length ? levels.length - 1 : 0);
        }
    } else if (msg.action === 'memberLevelSaveResult') {
        var r = msg.data || {};
        if (!r.success) { App.toast(r.message || T('cashier.memberLevel.saveFailed', null, '保存失败'), 'error'); return; }
        App.toast(T('cashier.memberLevel.saved', null, '等级设置已保存'), 'success');
        editIsNew = false;
        requestLevels();
    } else if (msg.action === 'memberLevelResetResult') {
        var r2 = msg.data || {};
        if (!r2.success) { App.toast(r2.message || T('cashier.memberLevel.resetFailed', null, '恢复失败'), 'error'); return; }
        App.toast(T('cashier.memberLevel.resetDone', null, '已恢复默认四级'), 'success');
        editIndex = 0;
        editIsNew = false;
        requestLevels();
    }
});

function requestLevels() { App.post({ action: 'memberLevelList' }); }

function discountText(d) {
    if (d >= 99.95) return T('cashier.memberLevel.noDiscount', null, '不打折');
    var value = (Math.round(d) / 10).toString().replace(/\.0$/, '');
    return T('cashier.memberLevel.discountValue', { discount: value }, value + ' 折');
}

function upgradeConditionLabel(l) {
    if (!(l.upgradeThreshold > 0)) {
        return T('cashier.memberLevel.conditionNone', null, '注册即得 · 无门槛');
    }
    var key = l.upgradeType === '累计消费' ? 'conditionSpend' : 'conditionRecharge';
    var fallback = '累计' + (l.upgradeType === '累计消费' ? '消费' : '充值') + '满 ¥' + l.upgradeThreshold;
    return T('cashier.memberLevel.' + key, { amount: l.upgradeThreshold }, fallback);
}

function benefitLabel(value) {
    var key = BENEFIT_KEYS[value];
    return key ? T('cashier.memberLevel.' + key, null, value) : value;
}

function renderList() {
    var box = $('lvList');
    box.innerHTML = levels.map(function (l, i) {
        var cond = upgradeConditionLabel(l);
        return '<div class="lv-item' + (i === editIndex && !editIsNew ? ' on' : '') + '" data-i="' + i + '">' +
            '<div class="lv-badge" style="background:' + esc(l.badgeColor) + '">' +
                esc((l.name || '会').slice(0, 1)) + '</div>' +
            '<div class="lv-mid"><div class="lv-name">' + esc(T('cashier.memberLevel.levelSuffix', { level: l.name }, l.name + '会员')) +
                (l.memberCount > 0 ? '<span class="lv-tag">' + esc(T('cashier.memberLevel.memberUnit', { count: l.memberCount }, l.memberCount + ' 人')) + '</span>' : '') + '</div>' +
            '<div class="lv-cond">' + cond + '</div></div>' +
            '<div class="lv-right"><div class="lv-discount">' + discountText(l.discount) + '</div>' +
            '<div class="lv-count">' + esc(T('cashier.memberLevel.memberUnit', { count: l.memberCount }, l.memberCount + ' 人')) + '</div></div>' +
        '</div>';
    }).join('');
    box.querySelectorAll('.lv-item').forEach(function (el) {
        el.onclick = function () { selectLevel(Number(el.dataset.i)); };
    });
    $('lvAdd').disabled = levels.length >= 6;
}

function selectLevel(i) {
    editIndex = i;
    editIsNew = false;
    renderList();
    var l = levels[i];
    if (!l) return;
    $('lvEditTitle').textContent = T('cashier.memberLevel.editLevelNamed', { level: l.name },
        '编辑等级 · ' + l.name + '会员');
    $('lvName').value = l.name;
    $('lvDiscount').value = l.discount;
    $('lvThreshold').value = l.upgradeThreshold;
    $('lvPointsRate').value = l.pointsRate || 1;
    renderColors(l.badgeColor);
    renderUpType(l.upgradeType);
    renderBenefits(l.benefits || []);
}

function addLevel() {
    if (levels.length >= 6) { App.toast(T('cashier.memberLevel.maxLevels', null, '最多 6 个等级'), 'warn'); return; }
    editIndex = levels.length;   // 虚拟行（未保存）
    editIsNew = true;
    renderList();
    $('lvEditTitle').textContent = T('cashier.memberLevel.newLevel', null, '新增等级');
    $('lvName').value = '';
    $('lvDiscount').value = 95;
    $('lvThreshold').value = 0;
    $('lvPointsRate').value = 1;
    renderColors(PICK_COLORS[3]);
    renderUpType('累计充值');
    renderBenefits([]);
}

function renderColors(pick) {
    $('lvColors').innerHTML = PICK_COLORS.map(function (c) {
        return '<div class="color-dot' + (c === pick ? ' on' : '') + '" data-c="' + c + '" style="background:' + c + '"></div>';
    }).join('');
    $('lvColors').querySelectorAll('.color-dot').forEach(function (el) {
        el.onclick = function () { renderColors(el.dataset.c); };
    });
}

function renderUpType(t) {
    $('lvUpType').querySelectorAll('button').forEach(function (b) {
        b.classList.toggle('on', b.dataset.t === t);
        b.onclick = function () { renderUpType(b.dataset.t); };
    });
}

function renderBenefits(picked) {
    $('lvBenefits').innerHTML = BENEFIT_POOL.map(function (b) {
        return '<span class="benefit-chip' + (picked.indexOf(b) >= 0 ? ' on' : '') + '" data-b="' + esc(b) + '">' + esc(benefitLabel(b)) + '</span>';
    }).join('');
    $('lvBenefits').querySelectorAll('.benefit-chip').forEach(function (el) {
        el.onclick = function () { el.classList.toggle('on'); };
    });
}

function saveLevel() {
    var name = ($('lvName').value || '').trim();
    if (!name) { App.toast(T('cashier.memberLevel.nameRequired', null, '请填写等级名称'), 'warn'); return; }
    if (editIsNew && levels.filter(function (l) { return l.name === name; }).length) {
        App.toast(T('cashier.memberLevel.nameExists', { name: name }, '等级名「' + name + '」已存在'), 'warn'); return;
    }
    var discount = parseFloat($('lvDiscount').value);
    if (isNaN(discount) || discount < 50 || discount > 100) {
        App.toast(T('cashier.memberLevel.discountRange', null, '折扣须在 50 ~ 100 之间'), 'warn');
        return;
    }
    var pRate = parseInt($('lvPointsRate').value, 10);
    if (isNaN(pRate) || pRate < 1 || pRate > 99) {
        App.toast(T('cashier.memberLevel.pointsRange', null, '积分倍率须在 1 ~ 99 之间'), 'warn');
        return;
    }
    var benefits = [];
    $('lvBenefits').querySelectorAll('.benefit-chip.on').forEach(function (el) { benefits.push(el.dataset.b); });
    var color = '#6b7280';
    var onDot = $('lvColors').querySelector('.color-dot.on');
    if (onDot) color = onDot.dataset.c;
    var upType = '累计充值';
    var onSeg = $('lvUpType').querySelector('button.on');
    if (onSeg) upType = onSeg.dataset.t;
    App.post({
        action: 'memberLevelSave',
        data: {
            id: editIsNew ? 0 : (levels[editIndex] ? levels[editIndex].id : 0),
            name: name,
            badgeColor: color,
            discount: discount,
            upgradeType: upType,
            upgradeThreshold: parseFloat($('lvThreshold').value) || 0,
            pointsRate: pRate,
            benefits: benefits,
            operatorNo: App.operatorNo()
        }
    });
}

function resetDefaults() {
    if (!App.confirm(T('cashier.memberLevel.confirmReset', null,
        '恢复默认将重置为「普通 / 白银 / 黄金 / 铂金」四级并删除自建等级，确定？'))) return;
    App.post({ action: 'memberLevelReset', data: { operatorNo: App.operatorNo() } });
}

function goBack() { App.back(); }
window.saveLevel = saveLevel;
window.resetDefaults = resetDefaults;
window.addLevel = addLevel;
window.goBack = goBack;
