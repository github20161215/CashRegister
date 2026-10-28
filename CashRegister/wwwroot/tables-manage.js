/**
 * tables-manage.js — 收银端「桌台管理」双栏页
 * 左栏点桌台 → 右侧表单同步；右上角「添加桌台」→ 右侧切到新增模式
 * 数据/写操作与桌台图共用同一组接口（loadTables / saveTable）
 */
(function () {
    var TABLE_TYPES = ['方桌', '圆桌', '卡座', '包间'];
    function T(key, params, fallback) { return App.t(key, params, fallback); }
    function typeName(type) {
        var keys = { '方桌': 'square', '圆桌': 'round', '卡座': 'booth', '包间': 'room' };
        return keys[type] ? T('cashier.tables.' + keys[type], null, type) : type;
    }

    var state = {
        areas: [],            // 后端已有区域
        extraAreas: [],       // 本次会话新增的区域
        list: [],
        staff: [],
        activeArea: '全部',
        form: blankForm(),
        loaded: false
    };

    function blankForm() {
        return {
            id: 0, tableNo: '', area: '', people: 4,
            tableType: '方桌', waiterNo: '', bookable: true, enabled: true
        };
    }

    // ===================== 初始化 =====================
    function boot() {
        App.onMessage(function (event) {
            var msg = event.data || {};
            if (msg.action === 'renderTables') applyData(msg.data || {});
            else if (msg.action === 'tableActionResult') {
                var d = msg.data || {};
                App.toast(d.message || (d.success ? T('cashier.tables.operationSuccess', null, '操作成功')
                    : T('cashier.tables.operationFailed', null, '操作失败')),
                    d.success ? 'success' : 'error');
            }
        });

        document.getElementById('areaSeg').addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            if (busyLock()) { App.toast(T('cashier.tables.busyAreaLock', null, '桌台使用中不能修改区域'), 'warn'); return; }
            state.form.area = b.dataset.area;
            renderForm();
        });
        document.getElementById('typeSeg').addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            state.form.tableType = b.dataset.type;
            renderForm();
        });
        document.getElementById('newArea').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') commitNewArea();
        });
        document.getElementById('newArea').addEventListener('blur', commitNewArea);

        App.post({ action: 'loadTables' });
    }

    // ===================== 数据 =====================
    function applyData(data) {
        state.areas = data.areas || [];
        state.list = data.list || [];
        state.staff = data.staff || [];
        state.loaded = true;
        if (state.activeArea !== '全部' && allAreas().indexOf(state.activeArea) < 0) {
            state.activeArea = '全部';
        }
        renderTabs();
        renderGrid();
        renderForm();
    }

    function allAreas() {
        var out = state.areas.slice();
        state.extraAreas.forEach(function (a) { if (out.indexOf(a) < 0) out.push(a); });
        return out;
    }

    function areaList() {
        if (state.activeArea === '全部') return state.list;
        return state.list.filter(function (t) { return t.area === state.activeArea; });
    }

    function busyLock() {
        if (!state.form.id) return false;
        var t = findTable(state.form.id);
        return !!t && t.state !== 'idle' && t.state !== 'disabled';
    }

    // ===================== 渲染 =====================
    function renderTabs() {
        var tabs = ['全部'].concat(allAreas());
        var box = document.getElementById('areaTabs');
        box.innerHTML = tabs.map(function (a) {
            return '<button class="area-tab' + (a === state.activeArea ? ' on' : '') +
                '" data-area="' + App.escapeHtml(a) + '">' + (a === '全部'
                    ? T('cashier.tables.all', null, '全部') : App.escapeHtml(a)) + '</button>';
        }).join('');
        box.querySelectorAll('.area-tab').forEach(function (b) {
            b.onclick = function () {
                state.activeArea = b.dataset.area;
                renderTabs();
                renderGrid();
                renderHead();
            };
        });
        renderHead();
    }

    function renderHead() {
        var list = areaList();
        var busy = list.filter(function (t) {
            return ['dining', 'reserved', 'cleaning'].indexOf(t.state) >= 0;
        }).length;
        var idle = list.filter(function (t) { return t.state === 'idle'; }).length;
        var visible = state.list.filter(function (t) { return t.state !== 'disabled'; }).length;
        document.getElementById('pageSub').textContent = T('cashier.tables.pageSummary', {
            area: state.activeArea === '全部' ? T('cashier.tables.all', null, '全部') : state.activeArea,
            total: visible, busy: busy, idle: idle
        }, state.activeArea + ' · 共 ' + visible + ' 桌 · 使用中 ' + busy + ' · 空闲 ' + idle);
        document.getElementById('plCount').innerHTML = T('cashier.tables.areaCount', {
            count: list.length, total: state.list.length
        }, '本区 ' + list.length + ' / 共 ' + state.list.length + ' 桌');
    }

    function renderGrid() {
        var wrap = document.getElementById('tgrid');
        var empty = document.getElementById('plEmpty');
        document.getElementById('skeleton').hidden = state.loaded;
        if (!state.loaded) return;

        var list = areaList();
        if (!list.length) {
            wrap.hidden = true;
            empty.hidden = false;
            return;
        }
        empty.hidden = true;
        wrap.hidden = false;
        wrap.innerHTML = list.map(function (t) {
            var cls = ['tcell', t.state];
            if (state.form.id === t.id) cls.push('sel');
            return '<div class="' + cls.join(' ') + '" data-id="' + t.id + '">' +
                '<div class="tc-no">' + App.escapeHtml(t.tableNo) + '</div>' +
                '<div class="tc-info">' + App.escapeHtml(cardInfo(t)) + '</div>' +
            '</div>';
        }).join('');
        wrap.querySelectorAll('.tcell').forEach(function (el) {
            el.onclick = function () { pick(Number(el.dataset.id)); };
        });
    }

    function cardInfo(t) {
        var people = T('cashier.tables.peopleTable', { count: t.people }, t.people + ' 人桌');
        if (t.state === 'disabled') return people + ' · ' + typeName(t.tableType || '方桌') + ' · ' + T('cashier.tables.disabledTable', null, '已停用');
        if (t.state === 'reserved') return people + ' · ' + T('cashier.tables.reservedAt', { time: t.reservedTime || '' }, '已预订 ' + (t.reservedTime || ''));
        if (t.state === 'dining') return people + (t.waiter ? ' · ' + t.waiter : '') + ' · ' + T('cashier.tables.diningState', null, '用餐中');
        if (t.state === 'cleaning') return people + ' · ' + T('cashier.tables.cleaningState', null, '待清台');
        var s = people + ' · ' + typeName(t.tableType || '方桌') + ' · ' + T('cashier.tables.idle', null, '空闲');
        if (t.bookable === false) s += ' · ' + T('cashier.tables.notBookableShort', null, '不可预订');
        return s;
    }

    // ===================== 表单 =====================
    function renderForm() {
        var f = state.form;
        document.getElementById('formTitle').textContent =
            f.id ? T('cashier.tables.editTitle', { table: f.tableNo }, '桌台设置 - ' + f.tableNo)
                : T('cashier.tables.newTableTitle', null, '新增桌台');

        // 区域按钮
        var areas = allAreas();
        if (areas.length && areas.indexOf(f.area) < 0) f.area = areas[0];
        document.getElementById('areaSeg').innerHTML = areas.map(function (a) {
            return '<button class="' + (a === f.area ? 'on' : '') + '" data-area="' +
                App.escapeHtml(a) + '">' + App.escapeHtml(a) + '</button>';
        }).join('');

        // 桌型
        document.getElementById('typeSeg').innerHTML = TABLE_TYPES.map(function (tp) {
            return '<button class="' + (tp === f.tableType ? 'on' : '') + '" data-type="' +
                tp + '">' + typeName(tp) + '</button>';
        }).join('');

        // 服务员下拉
        var sel = document.getElementById('fWaiter');
        var opts = ['<option value="">' + T('cashier.tables.defaultWaiter', null, '默认开台人（开台时登录账号）') + '</option>'];
        state.staff.forEach(function (s) {
            opts.push('<option value="' + App.escapeHtml(s.employeeNo) + '">' +
                App.escapeHtml(s.name + ' ' + s.employeeNo) + '</option>');
        });
        sel.innerHTML = opts.join('');
        sel.value = f.waiterNo || '';

        // 输入项
        var noEl = document.getElementById('fTableNo');
        noEl.value = f.tableNo;
        noEl.disabled = busyLock();
        document.getElementById('fPeople').value = f.people;
        document.getElementById('fBookable').checked = !!f.bookable;
        document.getElementById('fEnabled').checked = !!f.enabled;

        // 停用按钮：编辑中且当前启用才显示
        document.getElementById('btnDisable').hidden = !(f.id && f.enabled);

        // 左侧选中态
        renderGrid();
        renderHead();
    }

    function pick(id) {
        var t = findTable(id);
        if (!t) return;
        var st = null;
        state.staff.forEach(function (s) { if (s.name === t.waiter) st = s; });
        state.form = {
            id: t.id, tableNo: t.tableNo, area: t.area, people: t.people,
            tableType: t.tableType || '方桌',
            waiterNo: st ? st.employeeNo : '',
            bookable: t.bookable !== false,
            enabled: t.enabled !== false
        };
        renderForm();
    }

    function startAdd() {
        state.form = blankForm();
        if (state.activeArea !== '全部') state.form.area = state.activeArea;
        renderForm();
    }

    function toggleNewArea() {
        var el = document.getElementById('newArea');
        el.hidden = !el.hidden;
        if (!el.hidden) { el.value = ''; el.focus(); }
    }

    function commitNewArea() {
        var el = document.getElementById('newArea');
        var name = (el.value || '').trim();
        if (!name) { el.hidden = true; return; }
        if (allAreas().indexOf(name) < 0) state.extraAreas.push(name);
        state.form.area = name;
        el.value = '';
        el.hidden = true;
        renderForm();
    }

    // ===================== 保存 / 停用 =====================
    function collect() {
        var f = state.form;
        f.tableNo = document.getElementById('fTableNo').value.trim();
        f.people = parseInt(document.getElementById('fPeople').value, 10);
        f.waiterNo = document.getElementById('fWaiter').value;
        f.bookable = document.getElementById('fBookable').checked;
        f.enabled = document.getElementById('fEnabled').checked;
        return f;
    }

    function saveTable() {
        var f = collect();
        if (!f.area) { App.toast(T('cashier.tables.areaRequired', null, '请选择所属区域'), 'warn'); return; }
        if (!f.tableNo) { App.toast(T('cashier.tables.tableNoRequired', null, '请填写桌号/台号'), 'warn'); return; }
        if (!(f.people >= 1 && f.people <= 99)) { App.toast(T('cashier.tables.capacityRange', null, '容纳人数需为 1-99'), 'warn'); return; }

        var payload = {
            id: f.id, tableNo: f.tableNo, area: f.area, people: f.people,
            tableType: f.tableType, bookable: f.bookable ? 1 : 0,
            enabled: f.enabled ? 1 : 0, waiterNo: f.waiterNo,
            operatorNo: App.operatorNo(), device: App.deviceName()
        };
        // 记住保存目标，等列表刷新后自动选中
        pendingSelect = { id: f.id, area: f.area, tableNo: f.tableNo };
        App.post({ action: 'saveTable', data: payload });
    }

    var pendingSelect = null;

    function disableTable() {
        var f = collect();
        if (!f.id) return;
        if (!App.confirm(T('cashier.tables.disableConfirm', { area: f.area, table: f.tableNo },
            '确定停用「' + f.area + ' - ' + f.tableNo + '」吗？'))) return;
        pendingSelect = { id: f.id, area: f.area, tableNo: f.tableNo, keepDisabled: true };
        App.post({
            action: 'saveTable',
            data: {
                id: f.id, tableNo: f.tableNo, area: f.area, people: f.people,
                tableType: f.tableType, bookable: f.bookable ? 1 : 0, enabled: 0,
                waiterNo: f.waiterNo, operatorNo: App.operatorNo(), device: App.deviceName()
            }
        });
    }

    /** 列表刷新后：把保存过的桌台重新选中 */
    function afterRefreshSelect() {
        if (!pendingSelect) return;
        var target = null;
        state.list.forEach(function (t) {
            if (pendingSelect.id && t.id === pendingSelect.id) target = t;
            else if (!pendingSelect.id && t.area === pendingSelect.area && t.tableNo === pendingSelect.tableNo) target = t;
        });
        pendingSelect = null;
        if (target) pick(target.id);
    }

    // ===================== 工具 =====================
    function findTable(id) {
        for (var i = 0; i < state.list.length; i++) {
            if (state.list[i].id === id) return state.list[i];
        }
        return null;
    }

    function backToMap() { App.navTo('tables'); }
    function goBack() { App.back(); }

    window.backToMap = backToMap;
    window.goBack = goBack;
    window.startAdd = startAdd;
    window.toggleNewArea = toggleNewArea;
    window.saveTable = saveTable;
    window.disableTable = disableTable;

    // 数据到达后处理「保存后重选」
    var _applyData = applyData;
    applyData = function (data) {
        _applyData(data);
        afterRefreshSelect();
    };

    window.addEventListener('DOMContentLoaded', boot);
})();
