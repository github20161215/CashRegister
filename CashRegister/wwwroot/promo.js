/**
 * promo.js — 优惠活动管理
 * 数据链路：loadPromos → promoListResult；promoSave/promoToggle/promoCopy → *Result
 */
(function () {
    'use strict';

    var TYPES = ['满减', '折扣', '第二件半价', '会员日', '储值赠送', '买赠'];
    var ICONS = { '满减': '🧾', '折扣': '👤', '第二件半价': '🍽️', '会员日': '👤', '储值赠送': '💳', '买赠': '🍺' };
    var WEEK_NAMES = ['', '周一', '周二', '周三', '周四', '周五', '周六', '周日'];
    var STATE_ORDER = { '进行中': 0, '待开始': 1, '已结束': 2, '已停用': 3 };

    var App2 = window.App || {};
    function $(id) { return document.getElementById(id); }
    function esc(s) { return App2.escapeHtml ? App2.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }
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
            $('promoList').innerHTML = '<div class="promo-empty">' + esc((res && res.message) || '加载失败') + '</div>';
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
        if (state.scopeType === '全店') return '全店所有菜品都参与本活动';
        if (state.scopeType === '分类') {
            return state.selCats.length
                ? ('仅 ' + state.selCats.join('、') + ' 分类下的菜品参与')
                : '请至少选择一个分类';
        }
        var names = state.selProds.map(function (id) {
            var p = state.prods.filter(function (x) { return x.id === Number(id); })[0];
            return p ? p.name : ('#' + id);
        });
        if (!names.length) return '请至少选择一个菜品';
        return '仅指定 ' + names.length + ' 个菜品参与：' + names.slice(0, 4).join('、') + (names.length > 4 ? ' 等' : '');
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
            }).join('') : '<span class="scope-none">本店还没有菜品分类</span>';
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
            }).join('') : '<span class="scope-none">没有匹配的菜品</span>';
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
        $('topSummary').textContent = '进行中 ' + (s['进行中'] || 0) + ' · 待开始 ' + (s['待开始'] || 0)
            + ' · 已结束 ' + (s['已结束'] || 0) + ' · 本月让利 ' + money(state.monthBenefit);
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
                + esc(t) + '<b>' + counts[t] + '</b></button>';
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
            parts.push((s || '…') + ' 至 ' + (e || '…'));
        }
        if (it.weekDays) parts.push('每' + it.weekDays.split(',').map(function (w) { return WEEK_NAMES[Number(w)] || w; }).join('、'));
        if (it.timeStart && it.timeEnd) parts.push('每日 ' + it.timeStart + '-' + it.timeEnd);
        else if (it.timeStart) parts.push('每日 ' + it.timeStart + ' 后');
        if (!parts.length) parts.push('不限时段');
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
            case '满减': return '满 ' + (r.threshold || 0) + ' 减 ' + (r.offAmount || 0);
            case '折扣': case '会员日': return '打 ' + (r.discountRate || 0) + ' 折';
            case '第二件半价': return '第二件 ' + (r.rate || 50) + '%';
            case '储值赠送': return '充 ' + (r.recharge || 0) + ' 送 ' + (r.giftAmount || 0);
            case '买赠': return '买 ' + (r.buyQty || 0) + ' 送 ' + (r.giftQty || 0);
        }
        return '';
    }

    function renderList() {
        var box = $('promoList');
        var list = state.items.filter(function (it) { return state.tab === '全部' || it.ptype === state.tab; });
        if (!list.length) {
            box.innerHTML = '<div class="promo-empty">暂无「' + esc(state.tab) + '」活动，点右上「＋ 新建活动」创建</div>';
            return;
        }
        list = list.slice().sort(function (a, b) {
            return stateRank(a.state) - stateRank(b.state) || a.id - b.id;
        });
        var isRecharge = function (it) { return it.ptype === '储值赠送'; };
        box.innerHTML = list.map(function (it) {
            var ongoing = it.state === '进行中';
            var ended = it.state === '已结束';
            var useUnit = isRecharge(it) ? '笔' : '单';
            var desc = esc(it.scopeDesc || it.scope || '全店') + ' · ' + esc(describeTime(it)) + ' · '
                + (ongoing ? ('本月已用 <b>' + it.usedMonth + '</b> ' + useUnit)
                    : ended ? ('共 ' + it.usedCount + ' ' + useUnit)
                    : (it.usedCount > 0 ? ('累计 ' + it.usedCount + ' ' + useUnit) : '暂无使用'))
                + (it.noMemberStack ? ' · 与会员等级折扣不叠加' : '');
            var moneyHtml;
            if (it.state === '待开始') moneyHtml = '<b class="none">—</b><i>尚未开始</i>';
            else if (isRecharge(it)) moneyHtml = '<b class="more">' + money(it.benefitTotal) + '</b><i>送出金额</i>';
            else moneyHtml = '<b class="less">- ' + money(it.benefitTotal) + '</b><i>累计让利</i>';
            var action = ended
                ? '<button class="btn-edit btn-reopen" onclick="copyPromo(' + it.id + ')">复制重开</button>'
                : '<button class="btn-edit" onclick="openEditor(' + it.id + ')">编辑</button>';
            return '<div class="pcard' + (ended || it.state === '已停用' ? ' dim' : (it.state === '待开始' ? ' warn' : '')) + '">'
                + '<div class="p-ic">' + (ICONS[it.ptype] || '🎯') + '</div>'
                + '<div class="p-body">'
                    + '<div class="p-name-line"><span class="p-name">' + esc(it.name) + '</span>'
                    + '<span class="badge st-' + esc(it.state) + '">' + esc(it.state) + '</span></div>'
                    + '<div class="p-desc">' + desc + '</div>'
                + '</div>'
                + '<div class="p-right">'
                    + '<div class="p-money">' + moneyHtml + '</div>'
                    + '<label class="switch" title="' + (it.enabled ? '停用' : '启用') + '">'
                        + '<input type="checkbox"' + (it.enabled ? ' checked' : '') + ' onchange="togglePromo(' + it.id + ', this)">'
                        + '<span class="track"></span><span class="knob"></span></label>'
                    + action
                + '</div>'
                + '</div>';
        }).join('');
        $('listSub').textContent = '已按「进行中 → 待开始 → 已结束」排序 · 规则：'
            + list.slice(0, 1).map(ruleText).join('');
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
            App2.toast((res && res.message) || '操作失败', 'error');
            return;
        }
        App2.toast(res.message || '已更新', 'success');
        load();
    }

    window.copyPromo = function (id) {
        if (state.busy) return;
        state.busy = true;
        App2.post({ action: 'promoCopy', data: { id: id, operatorNo: App2.operatorNo() } });
    };
    function onCopy(res) {
        state.busy = false;
        if (!res || res.success === false) { App2.toast((res && res.message) || '复制失败', 'error'); return; }
        App2.toast(res.message || '已复制', 'success');
        load();
    }

    // ===================== 新建 / 编辑抽屉 =====================
    var curType = '满减';

    function renderTypeSeg() {
        $('fTypeSeg').innerHTML = TYPES.map(function (t) {
            return '<button data-t="' + t + '" class="' + (t === curType ? 'on' : '') + '">' + t + '</button>';
        }).join('');
        $('fTypeSeg').querySelectorAll('button').forEach(function (b) {
            b.onclick = function () { curType = b.dataset.t; renderTypeSeg(); renderRuleBox(); syncWeekBox(); };
        });
    }

    var RULE_FIELDS = {
        '满减': [['threshold', '满多少金额（元）', '200'], ['offAmount', '减免金额（元）', '20']],
        '折扣': [['discountRate', '折扣（几折，如 8.8）', '8.8']],
        '第二件半价': [['rate', '第二件优惠（%）', '50']],
        '会员日': [['discountRate', '会员日折扣（几折）', '8.8']],
        '储值赠送': [['recharge', '充值金额（元）', '1000'], ['giftAmount', '赠送金额（元）', '200']],
        '买赠': [['buyQty', '购买数量（件）', '2'], ['giftQty', '赠送数量（件）', '1']]
    };

    function renderRuleBox(values) {
        var fields = RULE_FIELDS[curType] || [];
        $('ruleBox').innerHTML = '<label>优惠规则</label><div class="rule-grid">'
            + fields.map(function (f) {
                var v = values && values[f[0]] !== undefined ? values[f[0]] : '';
                return '<div><label style="font-size:11px;color:#94a3b8">' + f[1] + '</label>'
                    + '<input type="number" step="0.01" min="0" data-rule="' + f[0] + '" value="' + esc(v) + '" placeholder="' + f[2] + '"></div>';
            }).join('') + '</div>';
    }

    function renderWeekChips(sel) {
        $('fWeekChips').innerHTML = WEEK_NAMES.slice(1).map(function (n, i) {
            var d = i + 1;
            return '<button data-d="' + d + '" class="' + (sel.indexOf(d) >= 0 ? 'on' : '') + '">' + n.replace('周', '') + '</button>';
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
        $('drawerTitle').textContent = it ? '编辑活动' : '新建活动';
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
        if (!name) { App2.toast('请填写活动名称', 'warn'); return; }
        var rule = {};
        var bad = false;
        $('ruleBox').querySelectorAll('input[data-rule]').forEach(function (inp) {
            var v = parseFloat(inp.value);
            rule[inp.dataset.rule] = isNaN(v) ? 0 : v;
        });
        var timeStart = $('fTimeStart').value, timeEnd = $('fTimeEnd').value;
        if (timeStart && timeEnd && timeStart >= timeEnd) { App2.toast('开始时间必须早于结束时间', 'warn'); return; }
        var ds = $('fDateStart').value, de = $('fDateEnd').value;
        if (ds && de && ds > de) { App2.toast('开始日期不能晚于结束日期', 'warn'); return; }
        if (state.scopeType !== '全店' && !scopeSelected().length) {
            App2.toast(state.scopeType === '分类' ? '请至少选择一个分类' : '请至少选择一个菜品', 'warn');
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
        if (!res || res.success === false) { App2.toast((res && res.message) || '保存失败', 'error'); return; }
        App2.toast(res.message || '已保存', 'success');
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
            return '<tr><td>' + (ICONS[t] || '') + ' ' + t + '</td><td class="num">' + list.length + '</td>'
                + '<td class="num">' + used + '</td><td class="num less">-' + money(ben) + '</td></tr>';
        }).join('');
        var top = items.slice().sort(function (a, b) { return b.benefitTotal - a.benefitTotal; }).slice(0, 5);
        var topHtml = top.length ? '<div class="st-sub">让利 TOP ' + top.length + '</div><table class="st-table"><tr><th>活动</th><th style="text-align:right">用单</th><th style="text-align:right">累计让利</th></tr>'
            + top.map(function (x) {
                return '<tr><td>' + esc(x.name) + ' <span class="badge st-' + esc(x.state) + '">' + esc(x.state) + '</span></td>'
                    + '<td class="num">' + x.usedCount + '</td><td class="num less">-' + money(x.benefitTotal) + '</td></tr>';
            }).join('') + '</table>' : '';

        $('statsBody').innerHTML =
            '<div class="stats-sum">'
            + '<div class="cell"><b>' + items.length + '</b><i>活动总数</i></div>'
            + '<div class="cell"><b>' + totalUsed + '</b><i>累计用单/笔</i></div>'
            + '<div class="cell"><b style="color:#ef4444">-' + money(totalBenefit) + '</b><i>累计让利/送出</i></div>'
            + '</div>'
            + '<div class="st-sub">按类型汇总</div>'
            + '<table class="st-table"><tr><th>类型</th><th style="text-align:right">活动数</th><th style="text-align:right">用单/笔</th><th style="text-align:right">让利</th></tr>' + rows + '</table>'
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
