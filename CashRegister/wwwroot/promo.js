/**
 * promo.js — 优惠活动管理
 * 数据链路：loadPromos → promoListResult；promoSave/promoToggle/promoCopy → *Result
 */
(function () {
    'use strict';

    var TYPES = ['满减', '折扣', '第二件半价', '会员日', '储值赠送', '买赠'];
    var ICONS = { '满减': '🧾', '折扣': '👤', '第二件半价': '🍽️', '会员日': '👤', '储值赠送': '💳', '买赠': '🍺' };
    var WEEK_NAMES = ['', '周一', '周二', '周三', '周四', '周五', '周六', '周日'];
    var WEEK_KEYS = ['', 'weekMon', 'weekTue', 'weekWed', 'weekThu', 'weekFri', 'weekSat', 'weekSun'];
    var STATE_ORDER = { '进行中': 0, '待开始': 1, '已结束': 2, '已停用': 3 };
    var TYPE_KEYS = {
        '满减': 'typeFullReduction',
        '折扣': 'typeDiscount',
        '第二件半价': 'typeSecondHalf',
        '会员日': 'typeMemberDay',
        '储值赠送': 'typeTopupGift',
        '买赠': 'typeBuyGift'
    };
    var STATE_KEYS = {
        '进行中': 'stateOngoing',
        '待开始': 'statePending',
        '已结束': 'stateEnded',
        '已停用': 'stateDisabled'
    };

    var App2 = window.App || {};
    function $(id) { return document.getElementById(id); }
    function esc(s) { return App2.escapeHtml ? App2.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
    function T(key, params, fallback) {
        if (App2.t) return App2.t(key, params, fallback);
        return fallback || key;
    }
    function typeLabel(type) {
        return TYPE_KEYS[type] ? T('cashier.promo.' + TYPE_KEYS[type], null, type) : type;
    }
    function stateLabel(value) {
        return STATE_KEYS[value] ? T('cashier.promo.' + STATE_KEYS[value], null, value) : value;
    }
    function itemScopeLabel(item) {
        if (item.scopeType === '分类') {
            return item.scopeValues && item.scopeValues.length
                ? item.scopeValues.join('、')
                : T('cashier.promo.scopeAll', null, '全店通用');
        }
        if (item.scopeType === '菜品') {
            return T('cashier.promo.scopeProductCount', {
                count: (item.scopeValues || []).length
            }, '指定菜品（' + (item.scopeValues || []).length + '）');
        }
        return T('cashier.promo.scopeAll', null, '全店通用');
    }
    function money(n) {
        var v = Math.round((Number(n) || 0) * 100) / 100;
        var parts = v.toFixed(2).split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return '¥' + parts.join('.');
    }
    function stateRank(s) {
        var r = STATE_ORDER[s];
        return r === undefined ? 9 : r;
    }

    var state = {
        items: [], stats: {}, typeCounts: {}, monthBenefit: 0,
        tab: '全部',
        editing: null,      // 编辑中的活动对象或 null（新建）
        weekSel: [],        // 抽屉里勾选的周几
        busy: false,
        // 适用范围（结构化）：全店 / 分类名数组 / 菜品 id 数组
        scopeType: '全店',
        selCats: [],
        selProds: [],
        cats: [],           // 本店分类（选择器素材）
        prods: [],          // 本店在售菜品
        prodKw: ''          // 菜品搜索词
    };

    function scopeSelected() {
        return state.scopeType === '分类' ? state.selCats
            : state.scopeType === '菜品' ? state.selProds : [];
    }

    // ===================== 数据加载 =====================
    function load() {
        App2.post({ action: 'loadPromos', data: { operatorNo: App2.operatorNo() } });
    }

    function onList(res) {
        if (!res || res.success === false) {
            $('promoList').innerHTML = '<div class="promo-empty">' +
                esc((res && res.message) || T('cashier.promo.loadFailed', null, '加载失败')) + '</div>';
            return;
        }
        var d = res.data || {};
        state.items = d.items || [];
        state.stats = d.stats || {};
        state.typeCounts = d.typeCounts || {};
        state.monthBenefit = Number(d.monthBenefit) || 0;
        state.cats = d.categories || [];
        state.prods = d.products || [];
        renderTop();
        renderTabs();
        renderList();
    }

    // ===================== 适用范围选择器 =====================
    function scopeDescText() {
        if (state.scopeType === '全店') return T('cashier.promo.scopeAllTip', null, '全店所有菜品都参与本活动');
        if (state.scopeType === '分类') {
            return state.selCats.length
                ? T('cashier.promo.scopeCategorySelected', {
                    categories: state.selCats.join('、')
                }, '仅 ' + state.selCats.join('、') + ' 分类下的菜品参与')
                : T('cashier.promo.scopeCategoryRequired', null, '请至少选择一个分类');
        }
        var names = state.selProds.map(function (id) {
            var p = state.prods.filter(function (x) { return x.id === Number(id); })[0];
            return p ? p.name : ('#' + id);
        });
        if (!names.length) return T('cashier.promo.scopeProductRequired', null, '请至少选择一个菜品');
        var suffix = names.length > 4 ? T('cashier.promo.scopeProductMore', null, ' 等') : '';
        return T('cashier.promo.scopeProductSelected', {
            count: names.length,
            names: names.slice(0, 4).join('、') + suffix
        }, '仅指定 ' + names.length + ' 个菜品参与：' + names.slice(0, 4).join('、') + suffix);
    }

    function renderScope() {
        $('fScopeSeg').querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('on', b.dataset.t === state.scopeType);
        });
        $('fScopeCatPanel').hidden = state.scopeType !== '分类';
        $('fScopeProdPanel').hidden = state.scopeType !== '菜品';

        if (state.scopeType === '分类') {
            var sel = state.selCats;
            $('fScopeCats').innerHTML = state.cats.length ? state.cats.map(function (c) {
                return '<button class="scope-chip' + (sel.indexOf(c) >= 0 ? ' on' : '') + '" data-c="' + esc(c) + '">' + esc(c) + '</button>';
            }).join('') : '<span class="scope-none">' +
                T('cashier.promo.scopeCategoryEmpty', null, '本店还没有菜品分类') + '</span>';
            $('fScopeCats').querySelectorAll('.scope-chip').forEach(function (b) {
                b.onclick = function () {
                    var c = b.dataset.c, i = sel.indexOf(c);
                    if (i >= 0) sel.splice(i, 1); else sel.push(c);
                    renderScope();
                };
            });
        }

        if (state.scopeType === '菜品') {
            var sel2 = state.selProds;
            var kw = (state.prodKw || '').trim();
            var list = state.prods.filter(function (p) {
                if (!kw) return true;
                return (p.name || '').indexOf(kw) >= 0 || (p.category || '').indexOf(kw) >= 0;
            });
            $('fScopeProds').innerHTML = list.length ? list.map(function (p) {
                return '<button class="scope-chip' + (sel2.indexOf(p.id) >= 0 ? ' on' : '') + '" data-p="' + p.id + '">'
                    + esc(p.name) + '<i>¥' + (Number(p.price) || 0).toFixed(2) + '</i></button>';
            }).join('') : '<span class="scope-none">' +
                T('cashier.promo.scopeProductEmpty', null, '没有匹配的菜品') + '</span>';
            $('fScopeProds').querySelectorAll('.scope-chip').forEach(function (b) {
                b.onclick = function () {
                    var id = Number(b.dataset.p), i = sel2.indexOf(id);
                    if (i >= 0) sel2.splice(i, 1); else sel2.push(id);
                    renderScope();
                };
            });
        }

        $('fScopeTip').textContent = scopeDescText();
    }

    function setScopeType(t) {
        if (state.scopeType === t) return;
        state.scopeType = t;
        renderScope();
    }

    // ===================== 顶部与 tabs =====================
    function renderTop() {
        var s = state.stats;
        $('topSummary').textContent = T('cashier.promo.summary', {
            ongoing: s['进行中'] || 0,
            pending: s['待开始'] || 0,
            ended: s['已结束'] || 0,
            amount: money(state.monthBenefit)
        }, '进行中 ' + (s['进行中'] || 0) + ' · 待开始 ' + (s['待开始'] || 0) +
            ' · 已结束 ' + (s['已结束'] || 0) + ' · 本月让利 ' + money(state.monthBenefit));
        var u = App2.getUser ? App2.getUser() : null;
        $('shopChip').textContent = (u && u.shopName) ? u.shopName : '';
    }

    function renderTabs() {
        var counts = { '全部': state.items.length };
        for (var k in state.typeCounts) counts[k] = state.typeCounts[k];
        var html = '';
        // 固定顺序：全部 → 六类型（无活动的类型不显示）
        ['全部'].concat(TYPES).forEach(function (t) {
            if (!(t in counts)) return;
            html += '<button class="ptab' + (state.tab === t ? ' on' : '') + '" data-t="' + esc(t) + '">'
                + esc(t === '全部' ? T('cashier.promo.all', null, '全部') : typeLabel(t))
                + '<b>' + counts[t] + '</b></button>';
        });
        $('promoTabs').innerHTML = html;
        $('promoTabs').querySelectorAll('.ptab').forEach(function (b) {
            b.onclick = function () { state.tab = b.dataset.t; renderTabs(); renderList(); };
        });
    }

    // ===================== 列表 =====================
    function describeTime(it) {
        var parts = [];
        if (it.dateStart || it.dateEnd) {
            var s = shortDate(it.dateStart), e = shortDate(it.dateEnd);
            parts.push(T('cashier.promo.weekRange', {
                start: s || '…',
                end: e || '…'
            }, (s || '…') + ' 至 ' + (e || '…')));
        }
        if (it.weekDays) {
            var weekdays = it.weekDays.split(',').map(function (w) {
                var n = Number(w);
                return WEEK_KEYS[n] ? T('cashier.promo.' + WEEK_KEYS[n], null, WEEK_NAMES[n] || w) : w;
            }).join('、');
            parts.push(T('cashier.promo.everyWeekday', { names: weekdays }, '每' + weekdays));
        }
        if (it.timeStart && it.timeEnd) {
            parts.push(T('cashier.promo.dailyRange', {
                start: it.timeStart,
                end: it.timeEnd
            }, '每日 ' + it.timeStart + '-' + it.timeEnd));
        } else if (it.timeStart) {
            parts.push(T('cashier.promo.dailyAfter', { time: it.timeStart }, '每日 ' + it.timeStart + ' 后'));
        }
        if (!parts.length) parts.push(T('cashier.promo.allTimes', null, '不限时段'));
        return parts.join(' · ');
    }
    function shortDate(ds) {
        if (!ds) return '';
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ds);
        if (!m) return ds;
        return (new Date().getFullYear() === Number(m[1])) ? m[2] + '-' + m[3] : ds;
    }

    function ruleText(it) {
        var r = it.rule || {};
        switch (it.ptype) {
            case '满减':
                return T('cashier.promo.ruleFullReduction', {
                    threshold: r.threshold || 0,
                    amount: r.offAmount || 0
                }, '满 ' + (r.threshold || 0) + ' 减 ' + (r.offAmount || 0));
            case '折扣':
            case '会员日':
                return T('cashier.promo.ruleDiscount', {
                    discount: r.discountRate || 0
                }, '打 ' + (r.discountRate || 0) + ' 折');
            case '第二件半价':
                return T('cashier.promo.ruleSecondHalf', {
                    rate: r.rate || 50
                }, '第二件 ' + (r.rate || 50) + '%');
            case '储值赠送':
                return T('cashier.promo.ruleTopupGift', {
                    recharge: r.recharge || 0,
                    gift: r.giftAmount || 0
                }, '充 ' + (r.recharge || 0) + ' 送 ' + (r.giftAmount || 0));
            case '买赠':
                return T('cashier.promo.ruleBuyGift', {
                    buy: r.buyQty || 0,
                    gift: r.giftQty || 0
                }, '买 ' + (r.buyQty || 0) + ' 送 ' + (r.giftQty || 0));
        }
        return '';
    }

    function renderList() {
        var box = $('promoList');
        var list = state.items.filter(function (it) { return state.tab === '全部' || it.ptype === state.tab; });
        if (!list.length) {
            var label = state.tab === '全部' ? T('cashier.promo.all', null, '全部') : typeLabel(state.tab);
            box.innerHTML = '<div class="promo-empty">' + esc(T('cashier.promo.empty', {
                type: label
            }, '暂无「' + label + '」活动，点右上「＋ 新建活动」创建')) + '</div>';
            return;
        }
        list = list.slice().sort(function (a, b) {
            return stateRank(a.state) - stateRank(b.state) || a.id - b.id;
        });
        var isRecharge = function (it) { return it.ptype === '储值赠送'; };
        box.innerHTML = list.map(function (it) {
            var ongoing = it.state === '进行中';
            var ended = it.state === '已结束';
            var useUnit = isRecharge(it)
                ? T('cashier.promo.unitTransaction', null, '笔')
                : T('cashier.promo.unitOrder', null, '单');
            var useText = ongoing
                ? T('cashier.promo.usedMonth', { count: it.usedMonth, unit: useUnit },
                    '本月已用 ' + it.usedMonth + ' ' + useUnit)
                : ended
                    ? T('cashier.promo.usedTotal', { count: it.usedCount, unit: useUnit },
                        '共 ' + it.usedCount + ' ' + useUnit)
                    : (it.usedCount > 0
                        ? T('cashier.promo.usedCumulative', { count: it.usedCount, unit: useUnit },
                            '累计 ' + it.usedCount + ' ' + useUnit)
                        : T('cashier.promo.noUse', null, '暂无使用'));
            var desc = esc(itemScopeLabel(it)) + ' · ' + esc(describeTime(it)) + ' · '
                + useText
                + (it.noMemberStack ? ' · ' + T('cashier.promo.noMemberStackSuffix', null, '与会员等级折扣不叠加') : '');
            var moneyHtml;
            if (it.state === '待开始') {
                moneyHtml = '<b class="none">—</b><i>' + T('cashier.promo.notStarted', null, '尚未开始') + '</i>';
            } else if (isRecharge(it)) {
                moneyHtml = '<b class="more">' + money(it.benefitTotal) + '</b><i>' +
                    T('cashier.promo.giftSent', null, '送出金额') + '</i>';
            } else {
                moneyHtml = '<b class="less">- ' + money(it.benefitTotal) + '</b><i>' +
                    T('cashier.promo.totalBenefit', null, '累计让利') + '</i>';
            }
            var action = ended
                ? '<button class="btn-edit btn-reopen" onclick="copyPromo(' + it.id + ')">' +
                    T('cashier.promo.copyReopen', null, '复制重开') + '</button>'
                : '<button class="btn-edit" onclick="openEditor(' + it.id + ')">' +
                    T('cashier.promo.edit', null, '编辑') + '</button>';
            return '<div class="pcard' + (ended || it.state === '已停用' ? ' dim' : (it.state === '待开始' ? ' warn' : '')) + '">'
                + '<div class="p-ic">' + (ICONS[it.ptype] || '🎯') + '</div>'
                + '<div class="p-body">'
                    + '<div class="p-name-line"><span class="p-name">' + esc(it.name) + '</span>'
                    + '<span class="badge st-' + esc(it.state) + '">' + esc(stateLabel(it.state)) + '</span></div>'
                    + '<div class="p-desc">' + desc + '</div>'
                + '</div>'
                + '<div class="p-right">'
                    + '<div class="p-money">' + moneyHtml + '</div>'
                    + '<label class="switch" title="' + (it.enabled
                        ? T('cashier.promo.disable', null, '停用')
                        : T('cashier.promo.enable', null, '启用')) + '">'
                        + '<input type="checkbox"' + (it.enabled ? ' checked' : '') + ' onchange="togglePromo(' + it.id + ', this)">'
                        + '<span class="track"></span><span class="knob"></span></label>'
                    + action
                + '</div>'
                + '</div>';
        }).join('');
        $('listSub').textContent = T('cashier.promo.sortedRule', {
            rule: list.slice(0, 1).map(ruleText).join('')
        }, '已按「进行中 → 待开始 → 已结束」排序 · 规则：' + list.slice(0, 1).map(ruleText).join(''));
    }

    // ===================== 启停 / 复制重开 =====================
    window.togglePromo = function (id, input) {
        if (state.busy) { input.checked = !input.checked; return; }
        state.busy = true;
        App2.post({
            action: 'promoToggle',
            data: { id: id, operatorNo: App2.operatorNo() }
        });
        state._toggleEl = input;
    };
    function onToggle(res) {
        state.busy = false;
        if (!res || res.success === false) {
            if (state._toggleEl) state._toggleEl.checked = !state._toggleEl.checked;
            App2.toast((res && res.message) || T('cashier.promo.operationFailed', null, '操作失败'), 'error');
            return;
        }
        App2.toast(res.message || T('cashier.promo.updated', null, '已更新'), 'success');
        load();
    }

    window.copyPromo = function (id) {
        if (state.busy) return;
        state.busy = true;
        App2.post({ action: 'promoCopy', data: { id: id, operatorNo: App2.operatorNo() } });
    };
    function onCopy(res) {
        state.busy = false;
        if (!res || res.success === false) {
            App2.toast((res && res.message) || T('cashier.promo.copyFailed', null, '复制失败'), 'error');
            return;
        }
        App2.toast(res.message || T('cashier.promo.copied', null, '已复制'), 'success');
        load();
    }

    // ===================== 新建 / 编辑抽屉 =====================
    var curType = '满减';

    function renderTypeSeg() {
        $('fTypeSeg').innerHTML = TYPES.map(function (t) {
            return '<button data-t="' + t + '" class="' + (t === curType ? 'on' : '') + '">' +
                esc(typeLabel(t)) + '</button>';
        }).join('');
        $('fTypeSeg').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () { curType = b.dataset.t; renderTypeSeg(); renderRuleBox(); syncWeekBox(); };
        });
    }

    var RULE_FIELDS = {
        '满减': [['threshold', 'fieldThreshold', '200'], ['offAmount', 'fieldOffAmount', '20']],
        '折扣': [['discountRate', 'fieldDiscountRate', '8.8']],
        '第二件半价': [['rate', 'fieldSecondRate', '50']],
        '会员日': [['discountRate', 'fieldMemberDiscount', '8.8']],
        '储值赠送': [['recharge', 'fieldRecharge', '1000'], ['giftAmount', 'fieldGiftAmount', '200']],
        '买赠': [['buyQty', 'fieldBuyQty', '2'], ['giftQty', 'fieldGiftQty', '1']]
    };

    function renderRuleBox(values) {
        var fields = RULE_FIELDS[curType] || [];
        $('ruleBox').innerHTML = '<label>' + T('cashier.promo.ruleTitle', null, '优惠规则') + '</label><div class="rule-grid">'
            + fields.map(function (f) {
                var v = values && values[f[0]] !== undefined ? values[f[0]] : '';
                return '<div><label style="font-size:11px;color:#94a3b8">' +
                    T('cashier.promo.' + f[1], null, f[1]) + '</label>'
                    + '<input type="number" step="0.01" min="0" data-rule="' + f[0] + '" value="' + esc(v) + '" placeholder="' + f[2] + '"></div>';
            }).join('') + '</div>';
    }

    function renderWeekChips(sel) {
        $('fWeekChips').innerHTML = WEEK_KEYS.slice(1).map(function (key, i) {
            var d = i + 1;
            return '<button data-d="' + d + '" class="' + (sel.indexOf(d) >= 0 ? 'on' : '') + '">' +
                T('cashier.promo.' + key, null, WEEK_NAMES[d].replace('周', '')) + '</button>';
        }).join('');
        $('fWeekChips').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () {
                var d = Number(b.dataset.d);
                var idx = state.weekSel.indexOf(d);
                if (idx >= 0) state.weekSel.splice(idx, 1); else state.weekSel.push(d);
                b.classList.toggle('on', idx < 0);
            };
        });
    }

    function syncWeekBox() {
        $('weekBox').hidden = curType !== '会员日';
    }

    window.openEditor = function (id) {
        var it = id > 0 ? state.items.filter(function (x) { return x.id === id; })[0] : null;
        state.editing = it || null;
        curType = it ? it.ptype : '满减';
        state.weekSel = it && it.weekDays ? it.weekDays.split(',').map(Number) : (curType === '会员日' ? [3] : []);
        $('drawerTitle').textContent = it
            ? T('cashier.promo.editTitle', null, '编辑活动')
            : T('cashier.promo.newTitle', null, '新建活动');
        $('fName').value = it ? it.name : '';
        renderTypeSeg();
        renderRuleBox(it ? (it.rule || {}) : null);
        $('fDateStart').value = it ? (it.dateStart || '') : '';
        $('fDateEnd').value = it ? (it.dateEnd || '') : '';
        $('fTimeStart').value = it ? (it.timeStart || '') : '';
        $('fTimeEnd').value = it ? (it.timeEnd || '') : '';
        renderWeekChips(state.weekSel);
        // 适用范围结构化回显
        state.scopeType = (it && it.scopeType) ? it.scopeType : '全店';
        state.selCats = [];
        state.selProds = [];
        if (state.scopeType === '分类') {
            state.selCats = (it.scopeValues || []).map(function (v) { return String(v); });
        } else if (state.scopeType === '菜品') {
            state.selProds = (it.scopeValues || []).map(function (v) { return Number(v); }).filter(function (n) { return n > 0; });
        }
        state.prodKw = '';
        $('fScopeSearch').value = '';
        renderScope();
        $('fMemberOnly').checked = !!(it && it.memberOnly);
        $('fNoStack').checked = !!(it && it.noMemberStack);
        syncWeekBox();
        $('drawerOverlay').hidden = false;
        $('editorDrawer').hidden = false;
        setTimeout(function () { $('fName').focus(); }, 60);
    };
    window.closeEditor = function () {
        $('drawerOverlay').hidden = true;
        $('editorDrawer').hidden = true;
        state.editing = null;
    };

    window.setScopeType = setScopeType;
    window.savePromo = function () {
        if (state.busy) return;
        var name = $('fName').value.trim();
        if (!name) { App2.toast(T('cashier.promo.nameRequired', null, '请填写活动名称'), 'warn'); return; }
        var rule = {};
        var bad = false;
        $('ruleBox').querySelectorAll('input[data-rule]').forEach(function (inp) {
            var v = parseFloat(inp.value);
            rule[inp.dataset.rule] = isNaN(v) ? 0 : v;
        });
        var timeStart = $('fTimeStart').value, timeEnd = $('fTimeEnd').value;
        if (timeStart && timeEnd && timeStart >= timeEnd) {
            App2.toast(T('cashier.promo.timeRange', null, '开始时间必须早于结束时间'), 'warn');
            return;
        }
        var ds = $('fDateStart').value, de = $('fDateEnd').value;
        if (ds && de && ds > de) {
            App2.toast(T('cashier.promo.dateRange', null, '开始日期不能晚于结束日期'), 'warn');
            return;
        }
        if (state.scopeType !== '全店' && !scopeSelected().length) {
            App2.toast(state.scopeType === '分类'
                ? T('cashier.promo.scopeCategoryRequired', null, '请至少选择一个分类')
                : T('cashier.promo.scopeProductRequired', null, '请至少选择一个菜品'), 'warn');
            return;
        }
        if (bad) return;

        var payload = {
            id: state.editing ? state.editing.id : 0,
            name: name,
            ptype: curType,
            rule: rule,
            dateStart: ds, dateEnd: de,
            timeStart: timeStart, timeEnd: timeEnd,
            weekDays: state.weekSel.slice().sort(function (a, b) { return a - b; }).join(','),
            scopeType: state.scopeType,
            scopeValues: scopeSelected().slice(),
            memberOnly: $('fMemberOnly').checked,
            noMemberStack: $('fNoStack').checked,
            enabled: state.editing ? state.editing.enabled : true,
            operatorNo: App2.operatorNo()
        };
        state.busy = true;
        $('promoSaveBtn').disabled = true;
        App2.post({ action: 'promoSave', data: payload });
    };
    function onSave(res) {
        state.busy = false;
        $('promoSaveBtn').disabled = false;
        if (!res || res.success === false) {
            App2.toast((res && res.message) || T('cashier.promo.saveFailed', null, '保存失败'), 'error');
            return;
        }
        App2.toast(res.message || T('cashier.promo.saved', null, '已保存'), 'success');
        closeEditor();
        load();
    }

    // ===================== 效果统计 =====================
    window.openStats = function () {
        var items = state.items;
        var totalUsed = items.reduce(function (s, x) { return s + (x.usedCount || 0); }, 0);
        var totalBenefit = items.reduce(function (s, x) { return s + (x.benefitTotal || 0); }, 0);
        var rows = TYPES.filter(function (t) { return state.typeCounts[t]; }).map(function (t) {
            var list = items.filter(function (x) { return x.ptype === t; });
            var used = list.reduce(function (s, x) { return s + (x.usedCount || 0); }, 0);
            var ben = list.reduce(function (s, x) { return s + (x.benefitTotal || 0); }, 0);
            return '<tr><td>' + (ICONS[t] || '') + ' ' + esc(typeLabel(t)) + '</td><td class="num">' + list.length + '</td>'
                + '<td class="num">' + used + '</td><td class="num less">-' + money(ben) + '</td></tr>';
        }).join('');
        var top = items.slice().sort(function (a, b) { return b.benefitTotal - a.benefitTotal; }).slice(0, 5);
        var topHtml = top.length
            ? '<div class="st-sub">' + T('cashier.promo.statsTop', { count: top.length }, '让利 TOP ' + top.length) +
                '</div><table class="st-table"><tr><th>' + T('cashier.promo.statsPromo', null, '活动') +
                '</th><th style="text-align:right">' + T('cashier.promo.statsOrders', null, '用单') +
                '</th><th style="text-align:right">' + T('cashier.promo.totalBenefit', null, '累计让利') + '</th></tr>'
            + top.map(function (x) {
                return '<tr><td>' + esc(x.name) + ' <span class="badge st-' + esc(x.state) + '">' +
                    esc(stateLabel(x.state)) + '</span></td>'
                    + '<td class="num">' + x.usedCount + '</td><td class="num less">-' + money(x.benefitTotal) + '</td></tr>';
            }).join('') + '</table>' : '';

        $('statsBody').innerHTML =
            '<div class="stats-sum">'
            + '<div class="cell"><b>' + items.length + '</b><i>' +
                T('cashier.promo.statsTotal', null, '活动总数') + '</i></div>'
            + '<div class="cell"><b>' + totalUsed + '</b><i>' +
                T('cashier.promo.statsUsed', null, '累计用单/笔') + '</i></div>'
            + '<div class="cell"><b style="color:#ef4444">-' + money(totalBenefit) + '</b><i>' +
                T('cashier.promo.statsBenefit', null, '累计让利/送出') + '</i></div>'
            + '</div>'
            + '<div class="st-sub">' + T('cashier.promo.statsByType', null, '按类型汇总') + '</div>'
            + '<table class="st-table"><tr><th>' + T('cashier.promo.statsType', null, '类型') +
                '</th><th style="text-align:right">' + T('cashier.promo.statsCount', null, '活动数') +
                '</th><th style="text-align:right">' + T('cashier.promo.statsUsedShort', null, '用单/笔') +
                '</th><th style="text-align:right">' + T('cashier.promo.statsBenefitShort', null, '让利') +
                '</th></tr>' + rows + '</table>'
            + topHtml;
        $('statsOverlay').hidden = false;
    };
    window.closeStats = function () { $('statsOverlay').hidden = true; };

    // 顶栏「←」返回上一页（此前缺失，导致该按钮点击报 goBack is not defined）
    window.goBack = function () { App2.back(); };

    // ===================== 消息与启动 =====================
    App2.onMessage(function (event) {
        var msg = event.data || {};
        if (msg.action === 'promoListResult') onList(msg.data || {});
        else if (msg.action === 'promoSaveResult') onSave(msg.data || {});
        else if (msg.action === 'promoToggleResult') onToggle(msg.data || {});
        else if (msg.action === 'promoCopyResult') onCopy(msg.data || {});
    });

    document.addEventListener('DOMContentLoaded', function () {
        $('fScopeSeg').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () { setScopeType(b.dataset.t); };
        });
        $('fScopeSearch').addEventListener('input', function () {
            state.prodKw = $('fScopeSearch').value;
            renderScope();
        });
        load();
    });
})();
