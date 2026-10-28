/**
 * tpl.js — 收银端「小票模板」（半自定义）
 *
 * 数据通道（C# RelayPosApi 透传 tpl-*，回执 data = {success,message,data}）：
 *   载荷   loadTpl    → renderTpl
 *          data:{stalls:[{id,name,status,printerId}],types:[{k,name}],
 *                templates:[{stallId,type,name,layout:{type,sections:[...]}}],
 *                defaults:{kitchen:{...},guest:{...}},cols:48}
 *   保存   tplSave    → tplSaveResult（回执同载荷）
 *   预览   tplPreview → tplPreviewResult（data:{rows:[{t,a,big}],cols,layout}）
 *
 * 版式结构：sections = [{k,on,align(l/c/r),big(0|1),text}]，顺序即打印顺序。
 */
(function () {
    'use strict';

    var state = {
        data: null,
        stallId: 0,
        type: 'kitchen',
        sections: [],
        dirty: false,
        seq: 0          // 预览请求序号：只认最后一次的响应
    };

    var META = {
        title: { nameKey: 'cashier.tpl.metaTitle', descKey: 'cashier.tpl.metaTitleDesc' },
        header: { nameKey: 'cashier.tpl.metaHeader', descKey: 'cashier.tpl.metaHeaderDesc' },
        orderNo: { nameKey: 'cashier.tpl.metaOrderNo' },
        table: { nameKey: 'cashier.tpl.metaTable' },
        time: { nameKey: 'cashier.tpl.metaTime' },
        stall: { nameKey: 'cashier.tpl.metaStall' },
        items: { nameKey: 'cashier.tpl.metaItems', descKey: 'cashier.tpl.metaItemsDesc' },
        total: { nameKey: 'cashier.tpl.metaTotal' },
        remark: { nameKey: 'cashier.tpl.metaRemark' },
        footer: { nameKey: 'cashier.tpl.metaFooter', descKey: 'cashier.tpl.metaFooterDesc' }
    };

    function $(id) { return document.getElementById(id); }
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function esc(s) { return App.escapeHtml(String(s == null ? '' : s)); }
    function clone(o) { return JSON.parse(JSON.stringify(o)); }
    function opData(extra) {
        var d = extra || {};
        d.operatorNo = App.operatorNo ? App.operatorNo() : '';
        d.operatorName = App.operatorName ? App.operatorName() : '';
        d.device = App.deviceName ? App.deviceName() : '';
        return d;
    }

    function findTpl(stallId, type) {
        var list = (state.data && state.data.templates) || [];
        for (var i = 0; i < list.length; i++) {
            if (list[i].stallId === stallId && list[i].type === type) return list[i];
        }
        return null;
    }

    // ===================== 加载 =====================
    function load() { App.post({ action: 'loadTpl' }); }

    function setSummary() {
        var count = ((state.data && state.data.templates) || []).length;
        var stalls = ((state.data && state.data.stalls) || []).length;
        $('subInfo').textContent = stalls > 0
            ? T('cashier.tpl.templateSummaryStalls', {
                count: count,
                stalls: stalls
            }, '共 ' + count + ' 个自定义模板 · ' + stalls + ' 个档口')
            : T('cashier.tpl.templateSummary', {
                count: count
            }, '共 ' + count + ' 个自定义模板');
    }

    function onList(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.tpl.loadFailed', null, '加载失败'), 'error');
            $('subInfo').textContent = T('cashier.tpl.loadFailed', null, '加载失败');
            return;
        }
        state.data = d.data || {};
        setSummary();
        $('previewSub').textContent = T('cashier.tpl.previewSize', {
            cols: state.data.cols || 48
        }, '80mm · ' + (state.data.cols || 48) + ' 列');
        buildScope();
        buildTypes();
        useTemplate();
        renderSections();
        preview();
    }

    function buildScope() {
        var sel = $('scopeSel');
        var html = '<option value="0">' + esc(T('cashier.tpl.globalDefault', null, '全局默认（所有档口）')) + '</option>';
        (state.data.stalls || []).forEach(function (s) {
            html += '<option value="' + s.id + '">' + esc(s.name) +
                (s.printerId ? '' : esc(T('cashier.tpl.unboundPrinter', null, '（未绑定厨打机）'))) + '</option>';
        });
        sel.innerHTML = html;
        sel.value = String(state.stallId);
    }

    function buildTypes() {
        var types = state.data.types || [{ k: 'kitchen', name: '制作单' }, { k: 'guest', name: '客单' }];
        $('typeTabs').innerHTML = types.map(function (t) {
            var typeName = t.k === 'kitchen'
                ? T('cashier.tpl.typeKitchen', null, '制作单')
                : (t.k === 'guest' ? T('cashier.tpl.typeGuest', null, '客单') : (t.name || t.k));
            return '<button class="type-tab' + (state.type === t.k ? ' active' : '') +
                '" onclick="switchType(\'' + t.k + '\')">' + esc(typeName) + '</button>';
        }).join('');
    }

    /** 当前作用域取版式：已存模板 → 内置默认 */
    function useTemplate() {
        var tpl = findTpl(state.stallId, state.type);
        var layout = tpl ? tpl.layout : (state.data.defaults || {})[state.type];
        state.sections = clone((layout && layout.sections) || []);
        state.dirty = false;

        var tip;
        if (tpl) {
            tip = T('cashier.tpl.currentSaved', null, '当前使用：已保存的模板');
        } else if (state.stallId > 0) {
            tip = T('cashier.tpl.currentInherited', null, '当前继承「全局默认 / 内置版式」，保存后成为该档口专属模板');
        } else {
            tip = T('cashier.tpl.currentBuiltIn', null, '当前使用：内置版式，保存后成为全店默认模板');
        }
        $('scopeTip').innerHTML = esc(tip);
    }

    // ===================== 区块编辑 =====================
    function renderSections() {
        $('sectionList').innerHTML = state.sections.map(function (s, i) {
            var meta = META[s.k] || {};
            var metaName = meta.nameKey ? T(meta.nameKey, null, s.k) : s.k;
            var metaDesc = meta.descKey ? T(meta.descKey, null, '') : '';
            var textInput = (s.k === 'header' || s.k === 'footer')
                ? '<input class="sec-text" type="text" maxlength="60" value="' + esc(s.text || '') +
                    '" placeholder="' + (s.k === 'header'
                        ? esc(T('cashier.tpl.headerPlaceholder', null, '留空不显示'))
                        : esc(T('cashier.tpl.footerPlaceholder', null, '留空用默认票尾'))) +
                    '" oninput="secText(' + i + ', this.value)">'
                : '<span class="sec-desc">' + esc(metaDesc) + '</span>';

            return '<div class="sec-row' + (s.on ? '' : ' off') + '" data-k="' + esc(s.k) + '">' +
                '<label class="switch"><input type="checkbox"' + (s.on ? ' checked' : '') +
                    ' onchange="toggleSec(' + i + ', this.checked)"><span class="slider"></span></label>' +
                '<div class="sec-name">' + esc(metaName) + '</div>' +
                '<div class="seg">' +
                    ['l', 'c', 'r'].map(function (a) {
                        var label = a === 'l'
                            ? T('cashier.tpl.alignLeft', null, '左')
                            : (a === 'c' ? T('cashier.tpl.alignCenter', null, '中') : T('cashier.tpl.alignRight', null, '右'));
                        return '<button class="seg-btn' + (s.align === a ? ' active' : '') +
                            '" onclick="secAlign(' + i + ',\'' + a + '\')">' + esc(label) + '</button>';
                    }).join('') +
                '</div>' +
                '<label class="big-chk"><input type="checkbox"' + (s.big ? ' checked' : '') +
                    ' onchange="secBig(' + i + ', this.checked)"> ' + esc(T('cashier.tpl.big', null, '大字')) + '</label>' +
                '<div class="sec-extra">' + textInput + '</div>' +
                '<div class="sec-move">' +
                    '<button class="mv-btn" onclick="moveSec(' + i + ',-1)"' + (i === 0 ? ' disabled' : '') + '>↑</button>' +
                    '<button class="mv-btn" onclick="moveSec(' + i + ',1)"' + (i === state.sections.length - 1 ? ' disabled' : '') + '>↓</button>' +
                '</div>' +
                '</div>';
        }).join('');
    }

    window.toggleSec = function (i, on) { state.sections[i].on = on ? 1 : 0; state.dirty = true; renderSections(); preview(); };
    window.secAlign = function (i, a) { state.sections[i].align = a; state.dirty = true; renderSections(); preview(); };
    window.secBig = function (i, on) { state.sections[i].big = on ? 1 : 0; state.dirty = true; preview(); };
    window.secText = function (i, v) { state.sections[i].text = v; state.dirty = true; };
    window.moveSec = function (i, d) {
        var j = i + d;
        if (j < 0 || j >= state.sections.length) return;
        var t = state.sections[i];
        state.sections[i] = state.sections[j];
        state.sections[j] = t;
        state.dirty = true;
        renderSections();
        preview();
    };

    window.resetLayout = function () {
        var def = (state.data.defaults || {})[state.type];
        if (!def) return;
        if (!App.confirm(T('cashier.tpl.resetConfirm', null, '恢复内置版式？当前未保存的调整会丢失。'))) return;
        state.sections = clone(def.sections);
        state.dirty = true;
        renderSections();
        preview();
    };

    window.onScopeChange = function () {
        state.stallId = parseInt($('scopeSel').value, 10) || 0;
        useTemplate();
        renderSections();
        preview();
    };

    window.switchType = function (k) {
        state.type = k === 'guest' ? 'guest' : 'kitchen';
        buildTypes();
        useTemplate();
        renderSections();
        preview();
    };

    // ===================== 预览 / 保存 =====================
    window.preview = function () {
        var box = $('previewBox');
        if (box) box.innerHTML = '<div class="pv-empty">' +
            esc(T('cashier.tpl.generating', null, '正在生成预览…')) + '</div>';
        var seq = ++state.seq;
        App.post({
            action: 'tplPreview',
            data: { type: state.type, stallId: state.stallId, layout: { sections: state.sections }, echo: seq }
        });
    };

    function onPreview(d) {
        var box = $('previewBox');
        // 丢弃过期响应（连点/切页签时先后到达顺序不保证）
        if (d && d.data && d.data.echo != null && d.data.echo !== state.seq) return;
        if (!d || !d.success) {
            box.innerHTML = '<div class="pv-empty">' + esc(T('cashier.tpl.previewFailed', {
                message: (d && d.message) || ''
            }, '预览失败：' + ((d && d.message) || ''))) + '</div>';
            return;
        }
        var rows = (d.data && d.data.rows) || [];
        if (!rows.length) {
            box.innerHTML = '<div class="pv-empty">' +
                esc(T('cashier.tpl.previewEmpty', null, '所有区块都关闭了，这张票会是空白')) + '</div>';
            return;
        }
        box.innerHTML = rows.map(function (r) {
            var cls = 'pv-line a-' + (r.a || 'l') + (r.big ? ' big' : '');
            return '<div class="' + cls + '">' + esc(r.t) + '</div>';
        }).join('');
    }

    window.saveTpl = function () {
        if (!state.data) return;
        App.post({
            action: 'tplSave',
            data: opData({
                stallId: state.stallId,
                type: state.type,
                layout: { sections: state.sections }
            })
        });
    };

    function onSave(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.tpl.saveFailed', null, '保存失败'), 'error');
            return;
        }
        App.toast(T('cashier.tpl.saved', null, '模板已保存，下次出单即生效'), 'success');
        state.data = d.data || state.data;
        state.dirty = false;
        setSummary();
        useTemplate();
        renderSections();
        preview();
    }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event.data || {};
        switch (msg.action) {
            case 'renderTpl': onList(msg.data); break;
            case 'tplSaveResult': onSave(msg.data); break;
            case 'tplPreviewResult': onPreview(msg.data); break;
        }
    });

    window.goBack = function () { App.back(); };
    window.addEventListener('DOMContentLoaded', function () {
        $('previewSub').textContent = T('cashier.tpl.previewSize', { cols: 48 }, '80mm · 48 列');
        load();
    });
})();
