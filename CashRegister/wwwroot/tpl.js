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
        title: { name: '档口标题', desc: '制作单显示【档口名】，客单显示「客单」' },
        header: { name: '自定义票头', desc: '如「加急 · 请先出」' },
        orderNo: { name: '单号' },
        table: { name: '桌台' },
        time: { name: '时间' },
        stall: { name: '出品档口' },
        items: { name: '菜品明细', desc: '含分隔线' },
        total: { name: '合计件数' },
        remark: { name: '备注' },
        footer: { name: '票尾', desc: '留空用档口票尾或系统默认' }
    };

    function $(id) { return document.getElementById(id); }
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

    function onList(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || '加载失败', 'error');
            $('subInfo').textContent = '加载失败';
            return;
        }
        state.data = d.data || {};
        $('subInfo').innerHTML = '共 <b>' + ((state.data.templates || []).length) + '</b> 个自定义模板' +
            (state.data.stalls && state.data.stalls.length ? ' · <b>' + state.data.stalls.length + '</b> 个档口' : '');
        $('previewSub').textContent = '80mm · ' + (state.data.cols || 48) + ' 列';
        buildScope();
        buildTypes();
        useTemplate();
        renderSections();
        preview();
    }

    function buildScope() {
        var sel = $('scopeSel');
        var html = '<option value="0">全局默认（所有档口）</option>';
        (state.data.stalls || []).forEach(function (s) {
            html += '<option value="' + s.id + '">' + esc(s.name) + (s.printerId ? '' : '（未绑定厨打机）') + '</option>';
        });
        sel.innerHTML = html;
        sel.value = String(state.stallId);
    }

    function buildTypes() {
        var types = state.data.types || [{ k: 'kitchen', name: '制作单' }, { k: 'guest', name: '客单' }];
        $('typeTabs').innerHTML = types.map(function (t) {
            return '<button class="type-tab' + (state.type === t.k ? ' active' : '') +
                '" onclick="switchType(\'' + t.k + '\')">' + esc(t.name) + '</button>';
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
            tip = '当前使用：已保存的模板';
        } else if (state.stallId > 0) {
            tip = '当前继承「全局默认 / 内置版式」，保存后成为该档口专属模板';
        } else {
            tip = '当前使用：内置版式，保存后成为全店默认模板';
        }
        $('scopeTip').innerHTML = esc(tip);
    }

    // ===================== 区块编辑 =====================
    function renderSections() {
        $('sectionList').innerHTML = state.sections.map(function (s, i) {
            var meta = META[s.k] || { name: s.k };
            var textInput = (s.k === 'header' || s.k === 'footer')
                ? '<input class="sec-text" type="text" maxlength="60" value="' + esc(s.text || '') +
                    '" placeholder="' + (s.k === 'header' ? '留空不显示' : '留空用默认票尾') +
                    '" oninput="secText(' + i + ', this.value)">'
                : '<span class="sec-desc">' + esc(meta.desc || '') + '</span>';

            return '<div class="sec-row' + (s.on ? '' : ' off') + '" data-k="' + esc(s.k) + '">' +
                '<label class="switch"><input type="checkbox"' + (s.on ? ' checked' : '') +
                    ' onchange="toggleSec(' + i + ', this.checked)"><span class="slider"></span></label>' +
                '<div class="sec-name">' + esc(meta.name) + '</div>' +
                '<div class="seg">' +
                    ['l', 'c', 'r'].map(function (a) {
                        var label = a === 'l' ? '左' : (a === 'c' ? '中' : '右');
                        return '<button class="seg-btn' + (s.align === a ? ' active' : '') +
                            '" onclick="secAlign(' + i + ',\'' + a + '\')">' + label + '</button>';
                    }).join('') +
                '</div>' +
                '<label class="big-chk"><input type="checkbox"' + (s.big ? ' checked' : '') +
                    ' onchange="secBig(' + i + ', this.checked)"> 大字</label>' +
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
        if (!App.confirm('恢复内置版式？当前未保存的调整会丢失。')) return;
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
        if (box) box.innerHTML = '<div class="pv-empty">正在生成预览…</div>';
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
            box.innerHTML = '<div class="pv-empty">预览失败：' + esc((d && d.message) || '') + '</div>';
            return;
        }
        var rows = (d.data && d.data.rows) || [];
        if (!rows.length) {
            box.innerHTML = '<div class="pv-empty">所有区块都关闭了，这张票会是空白</div>';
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
        if (!d || !d.success) { App.toast((d && d.message) || '保存失败', 'error'); return; }
        App.toast('模板已保存，下次出单即生效', 'success');
        state.data = d.data || state.data;
        state.dirty = false;
        $('subInfo').innerHTML = '共 <b>' + ((state.data.templates || []).length) + '</b> 个自定义模板';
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
    window.addEventListener('DOMContentLoaded', function () { load(); });
})();
