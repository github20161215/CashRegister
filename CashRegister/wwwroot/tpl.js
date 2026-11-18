/**
 * tpl.js — 收银端「小票模板」V2（2026-11-17 需求）
 *
 * 九页签：结账单/充值单/兑换单/客单/撤单退单/后厨单/外卖商家联/外卖顾客联/外卖后厨联。
 * 本轮开放：settle / guest / cancel_refund / recharge；kitchen 兼容旧 sections；
 * 其余类型仅展示占位，不接收保存。
 *
 * 数据通道（C# RelayPosApi 透传 tpl-*，回执 data = {success,message,data}）：
 *   载荷   loadTpl    → renderTpl
 *          data:{stalls,types,groups,fields,templates,defaults,cols,layoutVersion}
 *   保存   tplSave    → tplSaveResult
 *   预览   tplPreview → tplPreviewResult（data:{rows,cols,layout,fields,echo}）
 *
 * v2 版式：{layoutVersion:2,type,image:{path,on},fields:[{k,on,fontSize,align,privacy,text,order}]}
 * kitchen 旧版式：{type:'kitchen',sections:[{k,on,align,big,text}]}
 */
(function () {
    'use strict';

    var state = {
        data: null,
        stallId: 0,
        type: 'settle',
        mode: 'fields',      // fields | sections | reserved | invalid
        layout: null,
        sections: [],
        dirty: false,
        seq: 0,
        invalidTpl: null,    // 损坏模板：禁止预览/保存，必须恢复内置版式
        imageDataUrl: ''     // 预览用图片（服务端下发 data URL）
    };

    var TYPE_FALLBACK = [
        { k: 'settle', name: '结账单', implemented: true },
        { k: 'recharge', name: '充值单', implemented: true, globalOnly: true },
        { k: 'exchange', name: '兑换单', implemented: false },
        { k: 'guest', name: '客单', implemented: true },
        { k: 'cancel_refund', name: '撤单/退单', implemented: true },
        { k: 'kitchen', name: '后厨单', implemented: true, legacySections: true },
        { k: 'takeaway_merchant', name: '外卖商家联', implemented: false },
        { k: 'takeaway_customer', name: '外卖顾客联', implemented: false },
        { k: 'takeaway_kitchen', name: '外卖后厨联', implemented: false }
    ];

    var LEGACY_META = {
        title: { name: '标题' },
        header: { name: '票头', custom: true },
        orderNo: { name: '单号' },
        table: { name: '桌台' },
        time: { name: '时间' },
        stall: { name: '出品' },
        items: { name: '菜品明细' },
        total: { name: '合计件数' },
        remark: { name: '备注' },
        footer: { name: '票尾', custom: true }
    };

    var OPTION_KEYS = ['itemNo', 'itemNameOwnLine', 'qtyUnit', 'qtyBeforePrice', 'comboDetail'];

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
    function types() { return (state.data && state.data.types) || TYPE_FALLBACK; }
    function typeMeta(k) {
        var list = types();
        for (var i = 0; i < list.length; i++) if (list[i].k === k) return list[i];
        return null;
    }
    function fieldsMeta(k) { return ((state.data && state.data.fields) || {})[k] || []; }
    function groups() { return (state.data && state.data.groups) || {}; }

    function findTpl(stallId, type) {
        var list = (state.data && state.data.templates) || [];
        for (var i = 0; i < list.length; i++) {
            if (list[i].stallId === stallId && list[i].type === type) return list[i];
        }
        return null;
    }

    function effStall() {
        var meta = typeMeta(state.type);
        return meta && meta.globalOnly ? 0 : state.stallId;
    }

    function setSummary() {
        var count = ((state.data && state.data.templates) || []).length;
        var stalls = ((state.data && state.data.stalls) || []).length;
        $('subInfo').textContent = stalls > 0
            ? T('cashier.tpl.templateSummaryStalls', { count: count, stalls: stalls },
                '共 ' + count + ' 个自定义模板 · ' + stalls + ' 个档口')
            : T('cashier.tpl.templateSummary', { count: count }, '共 ' + count + ' 个自定义模板');
    }

    // ===================== 加载 =====================
    function load() { App.post({ action: 'loadTpl' }); }

    function onList(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.tpl.loadFailed', null, '加载失败'), 'error');
            $('subInfo').textContent = T('cashier.tpl.loadFailed', null, '加载失败');
            return;
        }
        state.data = d.data || {};
        // 首次默认选中第一个已开放类型
        if (!typeMeta(state.type) || !typeMeta(state.type).implemented) state.type = 'settle';
        setSummary();
        $('previewSub').textContent = T('cashier.tpl.previewSize', { cols: state.data.cols || 48 },
            '80mm · ' + (state.data.cols || 48) + ' 列');
        buildScope();
        buildTypes();
        useTemplate();
        renderEditor();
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
        $('typeTabs').innerHTML = types().map(function (t) {
            var cls = 'type-tab' + (state.type === t.k ? ' active' : '') + (t.implemented ? '' : ' reserved');
            var title = t.implemented ? '' : ' title="' +
                esc(T('cashier.tpl.reservedHint', null, '该票据类型尚未开放配置')) + '"';
            return '<button class="' + cls + '"' + title + ' onclick="switchType(\'' + t.k + '\')">' +
                esc(t.name || t.k) + '</button>';
        }).join('');
    }

    function useTemplate() {
        var meta = typeMeta(state.type) || {};
        if (!meta.implemented) {
            state.mode = 'reserved';
            state.layout = null;
            state.sections = [];
            state.dirty = false;
            $('scopeTip').textContent = T('cashier.tpl.reservedHint', null, '该票据类型尚未开放配置（等待正式字段设计）');
            updateImageBar();
            return;
        }
        var tpl = findTpl(effStall(), state.type);
        state.invalidTpl = null;
        state.imageDataUrl = '';
        if (tpl && tpl.invalid) {
            // P1：损坏模板不得当作正常模板预览/保存；只能恢复内置版式后重新保存
            state.mode = 'invalid';
            state.invalidTpl = tpl;
            state.layout = null;
            state.sections = [];
            state.dirty = false;
            $('scopeTip').textContent = T('cashier.tpl.invalidTip',
                { code: tpl.errorCode || 'E_TPL_LAYOUT_INVALID' },
                '该模板已损坏（' + (tpl.errorCode || 'E_TPL_LAYOUT_INVALID') + '），已停止预览与打印；请恢复内置版式后重新保存。');
            updateImageBar();
            return;
        }
        if (state.type === 'kitchen') {
            state.mode = 'sections';
            var klayout = tpl ? tpl.layout : (state.data.defaults || {}).kitchen;
            state.sections = clone((klayout && klayout.sections) || []);
        } else {
            state.mode = 'fields';
            var layout = tpl ? tpl.layout : (state.data.defaults || {})[state.type];
            state.layout = clone(layout || { layoutVersion: 2, type: state.type, fields: [] });
            if (!state.layout.fields) state.layout.fields = [];
            if (!state.layout.image) state.layout.image = { path: '', on: 0 };
            state.imageDataUrl = state.layout.image.dataUrl || '';
        }
        state.dirty = false;
        var tip;
        if (tpl) tip = T('cashier.tpl.currentSaved', null, '当前使用：已保存的模板');
        else if (effStall() > 0) tip = T('cashier.tpl.currentInherited', null, '当前继承「全局默认 / 内置版式」，保存后成为该档口专属模板');
        else tip = T('cashier.tpl.currentBuiltIn', null, '当前使用：内置版式，保存后成为全店默认模板');
        if (meta.globalOnly) tip += ' ' + T('cashier.tpl.globalOnlyHint', null, '（该类型只保存全店模板）');
        $('scopeTip').textContent = tip;
        updateImageBar();
    }

    // ===================== 编辑：kitchen 旧版 sections =====================
    function renderSections() {
        $('editorList').innerHTML = state.sections.map(function (s, i) {
            var meta = LEGACY_META[s.k] || {};
            var textInput = meta.custom
                ? '<input class="sec-text" type="text" maxlength="60" value="' + esc(s.text || '') +
                    '" placeholder="' + esc(T('cashier.tpl.customPlaceholder', null, '留空不显示/用默认')) +
                    '" oninput="secText(' + i + ', this.value)">'
                : '<span class="sec-desc"></span>';
            return '<div class="sec-row' + (s.on ? '' : ' off') + '">' +
                '<label class="switch"><input type="checkbox"' + (s.on ? ' checked' : '') +
                    ' onchange="toggleSec(' + i + ', this.checked)"><span class="slider"></span></label>' +
                '<div class="sec-name">' + esc(meta.name || s.k) + '</div>' +
                '<div class="seg">' + alignButtons(s.align, 'secAlign(' + i + ',') + '</div>' +
                '<label class="big-chk"><input type="checkbox"' + (s.big ? ' checked' : '') +
                    ' onchange="secBig(' + i + ', this.checked)"> ' + esc(T('cashier.tpl.big', null, '大字')) + '</label>' +
                '<div class="sec-extra">' + textInput + '</div>' +
                '<div class="sec-move">' +
                    '<button class="mv-btn" onclick="moveSec(' + i + ',-1)"' + (i === 0 ? ' disabled' : '') + '>↑</button>' +
                    '<button class="mv-btn" onclick="moveSec(' + i + ',1)"' + (i === state.sections.length - 1 ? ' disabled' : '') + '>↓</button>' +
                '</div></div>';
        }).join('');
    }

    function alignButtons(cur, fnPrefix) {
        return ['left', 'center', 'right'].map(function (a) {
            var label = a === 'left' ? T('cashier.tpl.alignLeft', null, '左')
                : (a === 'center' ? T('cashier.tpl.alignCenter', null, '中') : T('cashier.tpl.alignRight', null, '右'));
            return '<button class="seg-btn' + (cur === a ? ' active' : '') +
                '" onclick="' + fnPrefix + '\'' + a + '\')">' + esc(label) + '</button>';
        }).join('');
    }

    window.toggleSec = function (i, on) { state.sections[i].on = on ? 1 : 0; state.dirty = true; renderEditor(); preview(); };
    window.secAlign = function (i, a) {
        var m = { left: 'l', center: 'c', right: 'r' };
        state.sections[i].align = m[a] || 'l';
        state.dirty = true; renderSections(); preview();
    };
    window.secBig = function (i, on) { state.sections[i].big = on ? 1 : 0; state.dirty = true; preview(); };
    window.secText = function (i, v) { state.sections[i].text = v; state.dirty = true; };
    window.moveSec = function (i, d) {
        var j = i + d;
        if (j < 0 || j >= state.sections.length) return;
        var t = state.sections[i]; state.sections[i] = state.sections[j]; state.sections[j] = t;
        state.dirty = true; renderSections(); preview();
    };

    // ===================== 编辑：v2 fields =====================
    function fieldIndex(k) {
        for (var i = 0; i < state.layout.fields.length; i++) {
            if (state.layout.fields[i].k === k) return i;
        }
        return -1;
    }

    function renderFields() {
        var list = state.layout.fields || [];
        var metaByKey = {};
        fieldsMeta(state.type).forEach(function (m) { metaByKey[m.k] = m; });
        var groupOrder = ['header', 'member', 'items', 'payment', 'bottom'];
        var groupNames = groups();
        var html = '';
        groupOrder.forEach(function (g) {
            var rows = list.filter(function (f) { return (metaByKey[f.k] || {}).group === g; });
            if (!rows.length) return;
            html += '<div class="field-group"><div class="group-title">' + esc(groupNames[g] || g) + '</div>';
            rows.forEach(function (f) {
                var m = metaByKey[f.k] || { label: f.k };
                var idx = fieldIndex(f.k);
                var isOption = OPTION_KEYS.indexOf(f.k) > -1;
                var sizeSel = isOption || f.k === 'image' ? '' :
                    '<select class="size-sel" onchange="fieldSize(' + idx + ', this.value)">' +
                    ['small', 'normal', 'large'].map(function (s) {
                        var label = s === 'small' ? T('cashier.tpl.sizeSmall', null, '小')
                            : (s === 'normal' ? T('cashier.tpl.sizeNormal', null, '标准') : T('cashier.tpl.sizeLarge', null, '大'));
                        return '<option value="' + s + '"' + ((f.fontSize || 'normal') === s ? ' selected' : '') +
                            '>' + esc(label) + '</option>';
                    }).join('') + '</select>';
                var privacy = m.sensitive
                    ? '<label class="privacy-chk"><input type="checkbox"' + (f.privacy ? ' checked' : '') +
                        ' onchange="fieldPrivacy(' + idx + ', this.checked)"> ' +
                        esc(T('cashier.tpl.privacy', null, '隐私保护')) + '</label>'
                    : '';
                var textInput = m.custom
                    ? '<input class="field-text" type="text" maxlength="200" value="' + esc(f.text || '') +
                        '" placeholder="' + esc(T('cashier.tpl.customPlaceholder', null, '留空不显示/用默认')) +
                        '" oninput="fieldText(' + idx + ', this.value)">'
                    : '';
                html += '<div class="field-row' + (f.on ? '' : ' off') + '" data-k="' + esc(f.k) + '">' +
                    '<label class="switch"><input type="checkbox"' + (f.on ? ' checked' : '') +
                        ' onchange="fieldToggle(' + idx + ', this.checked)"><span class="slider"></span></label>' +
                    '<div class="field-name">' + esc(m.label || f.k) + '</div>' +
                    sizeSel +
                    (isOption || f.k === 'image' ? '' : '<div class="seg">' +
                        alignButtons(f.align, 'fieldAlign(' + idx + ',') + '</div>') +
                    privacy +
                    '<div class="field-extra">' + textInput + '</div>' +
                    '<div class="sec-move">' +
                        '<button class="mv-btn" onclick="fieldMove(' + idx + ',-1)"' + (idx === 0 ? ' disabled' : '') + '>↑</button>' +
                        '<button class="mv-btn" onclick="fieldMove(' + idx + ',1)"' + (idx === list.length - 1 ? ' disabled' : '') + '>↓</button>' +
                    '</div></div>';
            });
            html += '</div>';
        });
        $('editorList').innerHTML = html;
    }

    window.fieldToggle = function (i, on) { state.layout.fields[i].on = on ? 1 : 0; state.dirty = true; renderEditor(); preview(); };
    window.fieldSize = function (i, v) { state.layout.fields[i].fontSize = v; state.dirty = true; preview(); };
    window.fieldAlign = function (i, v) { state.layout.fields[i].align = v; state.dirty = true; renderFields(); preview(); };
    window.fieldPrivacy = function (i, on) { state.layout.fields[i].privacy = on ? 1 : 0; state.dirty = true; preview(); };
    window.fieldText = function (i, v) { state.layout.fields[i].text = v; state.dirty = true; };
    window.fieldMove = function (i, d) {
        var j = i + d;
        if (j < 0 || j >= state.layout.fields.length) return;
        var t = state.layout.fields[i]; state.layout.fields[i] = state.layout.fields[j]; state.layout.fields[j] = t;
        state.layout.fields.forEach(function (f, n) { f.order = n; });
        state.dirty = true; renderFields(); preview();
    };

    /** 前台票（settle/recharge/cancel_refund）没有档口上下文：禁用作用域选择，避免“可保存但无效” */
    function updateScopeState() {
        var sel = $('scopeSel');
        if (!sel) return;
        var meta = typeMeta(state.type) || {};
        var disabled = !!meta.globalOnly || state.mode === 'reserved' || state.mode === 'invalid';
        sel.disabled = disabled;
        if (meta.globalOnly) {
            state.stallId = 0;
            sel.value = '0';
        }
    }

    function renderEditor() {
        updateScopeState();
        if (state.mode === 'reserved') {
            $('editorList').innerHTML = '<div class="editor-empty">' +
                esc(T('cashier.tpl.reservedHint', null, '该票据类型尚未开放配置（等待正式字段设计）')) + '</div>';
            return;
        }
        if (state.mode === 'invalid') {
            var code = (state.invalidTpl && state.invalidTpl.errorCode) || 'E_TPL_LAYOUT_INVALID';
            $('editorList').innerHTML = '<div class="editor-invalid">' +
                '<div class="invalid-title">⛔ ' + esc(T('cashier.tpl.invalidTitle', null, '模板已损坏')) + '</div>' +
                '<div class="invalid-desc">' +
                    esc(T('cashier.tpl.invalidDesc', { code: code },
                        '错误码 ' + code + '：已禁止预览、保存和真实打印。请恢复内置版式后重新保存。')) +
                '</div>' +
                '<button class="btn-primary" onclick="resetLayout()">' +
                    esc(T('cashier.tpl.restoreBuiltin', null, '恢复内置版式')) + '</button>' +
                '</div>';
            return;
        }
        if (state.mode === 'sections') renderSections();
        else renderFields();
    }

    window.resetLayout = function () {
        var def = (state.data.defaults || {})[state.type];
        if (!def) return;
        var wasInvalid = state.mode === 'invalid';
        if (!App.confirm(T('cashier.tpl.resetConfirm', null, '恢复内置版式？当前未保存的调整会丢失。'))) return;
        state.invalidTpl = null;
        if (state.type === 'kitchen') {
            state.mode = 'sections';
            state.sections = clone(def.sections || []);
        } else {
            state.mode = 'fields';
            state.layout = clone(def);
            if (!state.layout.image) state.layout.image = { path: '', on: 0 };
        }
        state.imageDataUrl = '';
        state.dirty = true;
        updateImageBar();
        renderEditor();
        preview();
        if (wasInvalid) {
            $('scopeTip').textContent = T('cashier.tpl.restoredTip', null,
                '已恢复内置版式：确认无误后点「保存模板」写回，损坏模板才会真正解除。');
        }
    };

    window.onScopeChange = function () {
        if (state.dirty && !App.confirm(T('cashier.tpl.dirtyConfirm', null, '当前模板有未保存修改，切换后丢失。继续？'))) {
            $('scopeSel').value = String(state.stallId);   // 取消则回到原作用域
            return;
        }
        state.stallId = parseInt($('scopeSel').value, 10) || 0;
        useTemplate(); renderEditor(); preview();
    };

    window.switchType = function (k) {
        if (state.dirty && !App.confirm(T('cashier.tpl.dirtyConfirm', null, '当前模板有未保存修改，切换后丢失。继续？'))) {
            return;
        }
        state.type = k;
        buildTypes();
        useTemplate();
        renderEditor();
        preview();
    };

    // ===================== 顶部图片（P2） =====================
    function updateImageBar() {
        var bar = $('imageBar');
        if (!bar) return;
        var show = state.mode === 'fields' && state.layout && state.layout.layoutVersion === 2;
        bar.hidden = !show;
        if (!show) return;
        var img = state.layout.image || { path: '', on: 0 };
        $('imgOn').checked = !!img.on;
        var src = state.imageDataUrl || imagePreviewSrc(img);
        var thumb = $('imgThumb');
        thumb.hidden = !src;
        if (src) thumb.src = src; else thumb.removeAttribute('src');
    }

    function imagePreviewSrc(img) {
        return (img && img.dataUrl) || '';
    }

    function showPreviewImage(url) {
        var el = $('previewImg');
        if (!el) return;
        if (url) { el.src = url; el.hidden = false; }
        else { el.hidden = true; el.removeAttribute('src'); }
    }

    window.pickImage = function () {
        if (state.mode !== 'fields' || !state.layout) return;
        $('imgFile').click();
    };

    window.onImagePicked = function (input) {
        var file = input && input.files && input.files[0];
        if (!file) return;
        var okTypes = ['image/png', 'image/jpeg', 'image/webp'];
        if (okTypes.indexOf(String(file.type || '').toLowerCase()) < 0) {
            App.toast(T('cashier.tpl.imageTypeError', null, '只允许 PNG/JPG/WEBP 图片'), 'error');
            input.value = '';
            return;
        }
        if (file.size > 2 * 1024 * 1024) {
            App.toast(T('cashier.tpl.imageSizeError', null, '图片不能超过 2MB'), 'error');
            input.value = '';
            return;
        }
        var reader = new FileReader();
        state.imageUploadKey = state.type + '|' + effStall();
        reader.onload = function () {
            App.post({
                action: 'tplImageUpload',
                data: opData({ filename: file.name, data: String(reader.result || '') })
            });
        };
        reader.onerror = function () {
            App.toast(T('cashier.tpl.imageUploadFailed', null, '图片读取失败'), 'error');
        };
        reader.readAsDataURL(file);
        input.value = '';
    };

    function onImageUpload(d) {
        if (!d || !d.success || !d.data) {
            App.toast((d && d.message) || T('cashier.tpl.imageUploadFailed', null, '图片上传失败'), 'error', 3500);
            return;
        }
        // 上传期间切换了类型/作用域：丢弃结果，避免把图片挂到别的模板上
        if (state.imageUploadKey && state.imageUploadKey !== state.type + '|' + effStall()) return;
        if (!state.layout) return;
        state.layout.image = { path: d.data.path, on: 1 };
        state.imageDataUrl = d.data.dataUrl || '';
        state.dirty = true;
        state.imageUploadKey = '';
        updateImageBar();
        preview();
        App.toast(T('cashier.tpl.imageUploaded', null, '图片已上传，保存模板后生效'), 'success');
    }

    function onImageDelete(d) {
        if (!d || !d.success) {
            App.toast((d && d.message) || T('cashier.tpl.imageDeleteFailed', null, '图片删除失败'), 'error');
            return;
        }
        if (state.layout && state.layout.image && state.layout.image.path === (d.data && d.data.path)) {
            state.layout.image = { path: '', on: 0 };
            state.imageDataUrl = '';
            state.dirty = true;
            updateImageBar();
            preview();
        }
        App.toast(T('cashier.tpl.imageDeleted', null, '图片已删除'), 'success');
    }

    window.toggleImage = function (on) {
        if (!state.layout) return;
        var img = state.layout.image || { path: '', on: 0 };
        if (on && !img.path) {
            $('imgOn').checked = false;
            App.toast(T('cashier.tpl.imageRequired', null, '请先上传图片再启用打印'), 'warn');
            return;
        }
        state.layout.image = { path: img.path, on: on ? 1 : 0 };
        state.dirty = true;
        preview();
    };

    window.deleteImage = function () {
        if (!state.layout || !state.layout.image || !state.layout.image.path) {
            // 未保存的新图片也要清掉本地引用
            if (state.layout) {
                state.layout.image = { path: '', on: 0 };
                state.imageDataUrl = '';
                state.dirty = true;
                updateImageBar();
                preview();
            }
            return;
        }
        if (!App.confirm(T('cashier.tpl.imageDeleteConfirm', null, '删除该图片？已保存的其他模板如引用同一图片也会失效。'))) return;
        App.post({ action: 'tplImageDelete', data: opData({ path: state.layout.image.path }) });
    };

    // ===================== 预览 / 保存 =====================
    function currentLayout() {
        if (state.mode === 'sections') return { sections: state.sections };
        return state.layout;
    }

    window.preview = function () {
        if (state.mode === 'reserved') {
            $('previewBox').innerHTML = '<div class="pv-empty">' +
                esc(T('cashier.tpl.reservedHint', null, '该票据类型尚未开放配置（等待正式字段设计）')) + '</div>';
            return;
        }
        if (state.mode === 'invalid') {
            // 损坏模板禁止预览（后端也会 fail-closed，这里不发出请求）
            $('previewImg').hidden = true;
            $('previewBox').innerHTML = '<div class="pv-empty">' +
                esc(T('cashier.tpl.invalidPreview', null, '模板已损坏，已停止预览；请先恢复内置版式。')) + '</div>';
            return;
        }
        var box = $('previewBox');
        if (box) box.innerHTML = '<div class="pv-empty">' + esc(T('cashier.tpl.generating', null, '正在生成预览…')) + '</div>';
        var seq = ++state.seq;
        App.post({
            action: 'tplPreview',
            data: { type: state.type, stallId: effStall(), layout: currentLayout(), echo: seq }
        });
    };

    function onPreview(d) {
        var box = $('previewBox');
        if (d && d.data && d.data.echo != null && d.data.echo !== state.seq) return;
        if (!d || !d.success) {
            $('previewImg').hidden = true;
            box.innerHTML = '<div class="pv-empty">' + esc(T('cashier.tpl.previewFailed', {
                message: (d && d.message) || ''
            }, '预览失败：' + ((d && d.message) || ''))) + '</div>';
            return;
        }
        var imgUrl = (d.data && d.data.imageDataUrl) || '';
        state.imageDataUrl = imgUrl;
        showPreviewImage(imgUrl);
        updateImageBar();
        var rows = (d.data && d.data.rows) || [];
        if (!rows.length) {
            box.innerHTML = '<div class="pv-empty">' + esc(T('cashier.tpl.previewEmpty', null, '所有字段都关闭了，这张票会是空白')) + '</div>';
            return;
        }
        box.innerHTML = rows.map(function (r) {
            var size = r.size || (r.big ? 'large' : 'normal');
            var a = r.a === 'left' ? 'l' : (r.a === 'center' ? 'c' : (r.a === 'right' ? 'r' : (r.a || 'l')));
            var cls = 'pv-line a-' + a + ' size-' + size + (r.big ? ' big' : '');
            return '<div class="' + cls + '">' + esc(r.t) + '</div>';
        }).join('');
    }

    window.saveTpl = function () {
        if (!state.data || state.mode === 'reserved') return;
        if (state.mode === 'invalid') {
            App.toast(T('cashier.tpl.invalidSaveBlocked', null,
                '模板已损坏，禁止直接保存；请先恢复内置版式。'), 'error');
            return;
        }
        App.post({
            action: 'tplSave',
            data: opData({
                stallId: effStall(),
                type: state.type,
                layout: currentLayout()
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
        renderEditor();
        preview();
    }

    // ===================== 消息分发 =====================
    App.onMessage(function (event) {
        var msg = event.data || {};
        switch (msg.action) {
            case 'renderTpl': onList(msg.data); break;
            case 'tplSaveResult': onSave(msg.data); break;
            case 'tplPreviewResult': onPreview(msg.data); break;
            case 'tplImageUploadResult': onImageUpload(msg.data); break;
            case 'tplImageDeleteResult': onImageDelete(msg.data); break;
        }
    });

    window.goBack = function () {
        if (state.dirty && !App.confirm(T('cashier.tpl.dirtyConfirm', null, '当前模板有未保存修改，切换后丢失。继续？'))) return;
        App.back();
    };
    window.addEventListener('DOMContentLoaded', function () {
        $('previewSub').textContent = T('cashier.tpl.previewSize', { cols: 48 }, '80mm · 48 列');
        load();
    });
})();
