/**
 * 收银员登录页逻辑
 * 公共能力（App.isWebView / App.post / App.toast / App.setUser 等）见 common.js
 */

// 页面自身状态（公共对象由 common.js 提供，此处只做扩展）
Object.assign(App, {
    loginBtn: null,
    empInput: null,
    pwdInput: null,
    rememberMe: null,
    employeeNo: null,
    password: null,
});

const T = (key, params, fallback) => App.t(key, params, fallback);

// ===== 网络状态指示灯 =====
// 公共逻辑在 common.js（App.netState / App.onNetwork / App.checkNetwork / App.renderNetworkStatus）
// C# 宿主每 10 秒探测一次（本机网络 + 收银服务），状态变化时推送 networkStatus 消息
function networkEl() {
    return document.querySelector('.network-status');
}

function applyNetworkStatus(state, info) {
    App.renderNetworkStatus(networkEl(), state, info);
}

// 订阅状态变化；并先按当前已知状态渲染一次（初始为"检测中"）
App.onNetwork(applyNetworkStatus);
applyNetworkStatus(App.netState, App.netInfo);

// 点击指示灯 → 立即重新检测
document.addEventListener('DOMContentLoaded', () => {
    const el = networkEl();
    if (!el) return;
    el.addEventListener('click', () => {
        App.renderNetworkStatus(el, 'checking', { detail: T('cashier.login.rechecking', null, '正在重新检测…') });
        App.checkNetwork();
    });
});

// ===== 初始化 =====
document.addEventListener('DOMContentLoaded', () => {
    App.loginBtn = document.getElementById('loginBtn');
    App.empInput = document.getElementById('employeeNo');
    App.pwdInput = document.getElementById('password');
    App.rememberMe = document.getElementById('rememberMe');

    // 填充记住的工号
    const savedNo = localStorage.getItem('rememberedEmployeeNo');
    if (savedNo) {
        App.empInput.value = savedNo;
        App.rememberMe.checked = true;
        App.pwdInput.focus();
    } else {
        App.rememberMe.checked = false;
        App.empInput.focus();
    }

    // 启动时钟
    updateDateTime();
    setInterval(updateDateTime, 1000);

    // 绑定回车
    document.addEventListener('keydown', handleKeydown);

    // 输入框清除错误样式
    App.empInput.addEventListener('input', () => clearError(App.empInput));
    App.pwdInput.addEventListener('input', () => clearError(App.pwdInput));
});

// ===== 时钟 =====
function updateDateTime() {
    const now = new Date();
    const hh = String(now.getHours()).padStart(2, '0');
    const mm = String(now.getMinutes()).padStart(2, '0');
    const el = document.getElementById('datetime');
    if (el) el.textContent = `${hh}:${mm}`;

    const weekdays = T('cashier.login.weekdays', null, '星期日,星期一,星期二,星期三,星期四,星期五,星期六').split(',');
    const dateEl = document.getElementById('date');
    if (dateEl) dateEl.textContent =
        T('cashier.login.weekdayFormat', {
            month: now.getMonth() + 1,
            day: now.getDate(),
            weekday: weekdays[now.getDay()] || ''
        }, `${now.getMonth() + 1} 月 ${now.getDate()} 日 ${weekdays[now.getDay()] || ''}`);
}

// ===== 密码显示/隐藏 =====
function togglePassword(btn) {
    const input = document.getElementById('password');
    const target = btn || window.event?.target;
    if (input.type === 'password') {
        input.type = 'text';
        if (target) target.textContent = T('cashier.login.hidePassword', null, '隐藏');
    } else {
        input.type = 'password';
        if (target) target.textContent = T('cashier.login.showPassword', null, '显示');
    }
}

// ===== Toast提示 ===== 由 common.js 的 App.toast 提供（全局 showToast 别名）

// ===== 表单错误样式 =====
function setError(input) {
    const wrapper = input.closest('.input-wrapper');
    if (wrapper) wrapper.classList.add('error');
}
function clearError(input) {
    const wrapper = input.closest('.input-wrapper');
    if (wrapper) wrapper.classList.remove('error');
}

// ===== 登录 =====
let pendingLogin = null;

function doLogin() {
    const employeeNo = App.empInput.value.trim();
    const password = App.pwdInput.value;

    // 表单验证
    if (!employeeNo) {
        setError(App.empInput);
        showToast(T('cashier.login.employeeRequired', null, '请输入工号或手机号'), 'error');
        App.empInput.focus();
        return;
    }
    if (!password) {
        setError(App.pwdInput);
        showToast(T('cashier.login.passwordRequired', null, '请输入登录密码'), 'error');
        App.pwdInput.focus();
        return;
    }

    // 断网时提前给出明确提示，避免提交后只看到一条泛泛的失败信息
    if (App.netState === 'offline') {
        showToast(T('cashier.login.networkOffline', null, '网络未连接，请检查网线或 WiFi 后重试'), 'error', 2500);
        App.renderNetworkStatus(networkEl(), 'checking', { detail: T('cashier.login.rechecking', null, '正在重新检测…') });
        App.checkNetwork();     // 顺手重测：网络已恢复的话，再点一次就能登录
        return;
    }

    // 记住工号
    if (App.rememberMe.checked) {
        localStorage.setItem('rememberedEmployeeNo', employeeNo);
    } else {
        localStorage.removeItem('rememberedEmployeeNo');
    }

    // 显示loading
    setLoading(true);

    if (App.isWebView) {
        // 发送给C#后端
        App.post({
            action: 'login',
            data: { employeeNo, password }
        });
    } else {
        // 浏览器调试模式：模拟登录
        setTimeout(() => {
            if (employeeNo === 'GX1027' && password === '123456') {
                showToast(T('cashier.login.mockSuccess', null, '登录成功（模拟）'), 'success', 1500);
                setTimeout(() => {
                    window.location.href = 'main.html';
                }, 1000);
            } else {
                showToast(T('cashier.login.mockInvalid', null, '工号或密码错误（模拟：GX1027 / 123456）'), 'error', 3000);
                setLoading(false);
            }
        }, 800);
    }
}

function setLoading(loading) {
    const btn = App.loginBtn;
    if (!btn) return;
    const textEl = btn.querySelector('.btn-text');
    const loadingEl = btn.querySelector('.btn-loading');
    if (loading) {
        btn.disabled = true;
        if (textEl) textEl.style.display = 'none';
        if (loadingEl) loadingEl.style.display = 'flex';
    } else {
        btn.disabled = false;
        if (textEl) textEl.style.display = 'inline';
        if (loadingEl) loadingEl.style.display = 'none';
    }
}

// ===== 切换门店 =====
function switchShop() {
    if (App.isWebView) {
        App.post({ action: 'switchShop' });
    } else {
        showToast(T('cashier.login.switchShopWebViewOnly', null, '切换门店功能（WebView环境可用）'));
    }
}

// ===== 忘记密码 =====
function forgotPassword(e) {
    if (e) e.preventDefault();
    showToast(T('cashier.login.contactManager', null, '请联系店长在后台重置密码'));
}

// ===== 扫码登录 =====
function loginByScan() {
    if (App.isWebView) {
        App.post({ action: 'loginByScan' });
    } else {
        showToast(T('cashier.login.useBossAppScan', null, '请使用老板助手APP扫码登录'));
    }
}

// ===== 切换语言 =====
function switchLanguage() {
    if (window.I18n) I18n.openPicker();
}

// ===== 绑定店铺 =====
// 前端异常上报：无 DevTools 的 WebView2 里，脚本报错会静默失败，
// 这里把错误回传宿主写入 webview.log，便于排查（不影响业务流程）。
window.addEventListener('error', function (e) {
    App.post({
        action: 'pageError',
        data: { message: (e.message || '') + ' @' + (e.filename || '') + ':' + (e.lineno || 0) }
    });
});
window.addEventListener('unhandledrejection', function (e) {
    App.post({
        action: 'pageError',
        data: { message: 'Promise 未捕获: ' + ((e.reason && e.reason.message) || e.reason) }
    });
});
// 流程：老板在「老板助手APP → 我的门店 → 设备管理」生成 8 位绑定码（10 分钟有效、一次性）
//      → 收银机输入绑定码 → 后端校验真伪/有效期/是否已用 → 写入 tbl_device_binds → 带出店铺信息
App.machineCode = '';           // 本机机器码（原始值）
App.machineCodePending = false; // 机器码请求是否在途，避免重复请求
App.binding = false;            // 防重复提交

function bindShop() {
    openBindDialog();
}

function openBindDialog() {
    const mask = document.getElementById('bindMask');
    if (!mask) return;
    mask.hidden = false;
    // 重置弹窗状态
    setBindError('');
    document.getElementById('bindInfoRow').textContent =
        T('cashier.binding.infoPlaceholder', null, '输入绑定码确认后，将自动带出门店名称、门店编号与本机收银台号。');
    document.getElementById('bindCodeInput').value = '';
    // 请求本机机器码（展示给老板，供后台核对登记）；已取到或正在取则不重复请求
    if (!App.machineCode && !App.machineCodePending) {
        App.machineCodePending = true;
        App.post({ action: 'getMachineCode' });
    }
    setTimeout(() => document.getElementById('bindCodeInput').focus(), 60);
}

function closeBindDialog() {
    const mask = document.getElementById('bindMask');
    if (mask) mask.hidden = true;
}

function setBindError(msg) {
    const el = document.getElementById('bindError');
    if (!el) return;
    el.hidden = !msg;
    el.textContent = msg || '';
    document.getElementById('bindCodeInput').classList.toggle('err', !!msg);
}

// 绑定码输入：自动大写、只留数字字母、4 位后加空格（8K4D XXXX）
function formatBindCode(input) {
    const v = input.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 8);
    input.value = v.length > 4 ? v.slice(0, 4) + ' ' + v.slice(4) : v;
}

function confirmBind() {
    if (App.binding) return;
    const input = document.getElementById('bindCodeInput');
    const code = input.value.replace(/[^A-Z0-9]/gi, '').toUpperCase();
    const terminalNo = (document.getElementById('bindTerminalNo').value || '01').replace(/\D/g, '') || '01';

    if (code.length !== 8) {
        setBindError(T('cashier.binding.invalidCode', null, '请输入完整的 8 位门店绑定码'));
        input.focus();
        return;
    }

    App.binding = true;
    const btn = document.getElementById('bindConfirmBtn');
    btn.disabled = true;
    btn.innerHTML = T('cashier.binding.binding', null, '绑定中…');
    setBindError('');

    App.post({
        action: 'bindShop',
        data: {
            bindCode: code,
            machineCode: App.machineCode,
            terminalNo,
            deviceName: T('cashier.binding.deviceName', { terminal: terminalNo }, '收银台 ' + terminalNo)
        }
    });
}

function bindFinished() {
    App.binding = false;
    const btn = document.getElementById('bindConfirmBtn');
    if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none">' +
            '<path d="M5 13l4 4L19 7" stroke="white" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>' +
            T('cashier.binding.confirm', null, '确认绑定');
    }
}

// 绑定码输入框：格式化 + 回车提交
document.addEventListener('DOMContentLoaded', () => {
    const input = document.getElementById('bindCodeInput');
    if (input) {
        input.addEventListener('input', () => { formatBindCode(input); setBindError(''); });
        input.addEventListener('keydown', e => { if (e.key === 'Enter') confirmBind(); });
    }
    // 点遮罩不关闭，避免误触丢输入；Esc 关闭
    document.addEventListener('keydown', e => {
        const mask = document.getElementById('bindMask');
        if (e.key === 'Escape' && mask && !mask.hidden) closeBindDialog();
    });

    // 进入登录页即按机器码带出店铺信息，并预取机器码（供绑定弹窗展示，避免打开弹窗时才开始取）
    App.post({ action: 'loadShopInfo' });
    App.machineCodePending = true;
    App.post({ action: 'getMachineCode' });
});

/** 店铺信息回填：登录页门店卡片 + localStorage（供其它页面读取） */
function applyShopInfo(d) {
    if (!d) return;
    const nameEl = document.querySelector('.shop-name');
    const metaEl = document.querySelector('.shop-meta');

    if (d.bound === false || !d.shopName) {
        if (nameEl) nameEl.textContent = T('cashier.binding.unbound', null, '未绑定店铺');
        if (metaEl) metaEl.textContent = T('cashier.binding.unboundHint', null, '本机尚未绑定，点击「绑定店铺」完成绑定');
        try { localStorage.removeItem('shopInfo'); } catch (e) { }
        return;
    }
    if (nameEl) nameEl.textContent = d.shopName;
    if (metaEl) metaEl.textContent =
        T('cashier.common.shopCode', { code: d.shopCode || '--' }, `门店编号 ${d.shopCode || '--'}`) + ' · ' +
        T('cashier.common.terminal', { terminal: d.terminalNo || '01' }, `本机为 ${d.terminalNo || '01'} 号收银台`);
    try { localStorage.setItem('shopInfo', JSON.stringify(d)); } catch (e) { }
}

// ===== 键盘事件 =====
function handleKeydown(e) {
    if (e.key === 'Enter' && !App.loginBtn.disabled) {
        e.preventDefault();
        doLogin();
    }
    // Escape清空密码
    if (e.key === 'Escape') {
        App.pwdInput.value = '';
    }
}

// ===== 监听C#消息 =====
// 读取输入框里记住的工号（用于登录成功后兜底）
function employeeNoSaved() {
    return (App.empInput && App.empInput.value.trim()) ||
        localStorage.getItem('rememberedEmployeeNo') || '';
}

App.onMessage((event) => {
    const msg = event.data;
    if (!msg || !msg.action) return;

    switch (msg.action) {
        case 'loginResult':
            setLoading(false);
            if (msg.data && msg.data.success) {
                if (msg.data.mustChangePassword) {
                    pendingLogin = msg.data;
                    const oldPwd = window.prompt(T('cashier.login.changePasswordRequired', null, '首次登录必须修改密码。请输入当前密码：'), '');
                    if (!oldPwd) { setLoading(false); return; }
                    const newPwd = window.prompt(T('cashier.login.changePasswordNew', null, '请输入新密码（8~64 位）：'), '');
                    if (!newPwd) { setLoading(false); return; }
                    App.post({ action: 'changePassword', data: { oldPassword: oldPwd, newPassword: newPwd } });
                    return;
                }
                // 保存当前登录用户信息，供主界面使用
                App.setUser({
                    employeeNo: msg.data.employeeNo || employeeNoSaved(),
                    name: msg.data.name || '',
                    role: msg.data.role || '收银员',
                    hasReturnPwd: msg.data.hasReturnPwd === true,
                    loginAt: new Date().toISOString()
                });
                const user = App.getUser();

                showToast(T('cashier.login.welcomeBack', {
                    name: user.name || user.employeeNo,
                    role: user.role
                }, `欢迎回来，${user.name || user.employeeNo}（${user.role}）`), 'success', 1200);
                setTimeout(() => App.navTo('main'), 800);
            } else {
                showToast(T('cashier.login.loginFailed', {
                    message: msg.data?.message || T('cashier.login.defaultInvalidCredentials', null, '账号或密码错误')
                }, '登录失败：' + (msg.data?.message || '账号或密码错误')), 'error', 3000);
            }
            break;

        case 'changePasswordResult':
            setLoading(false);
            if (msg.data && msg.data.success) {
                showToast(T('cashier.login.changePasswordSuccess', null, '密码已修改'), 'success', 1200);
                setTimeout(() => {
                    const p = pendingLogin || {};
                    App.setUser({ employeeNo: p.employeeNo || employeeNoSaved(), name: p.name || '', role: p.role || '收银员', hasReturnPwd: p.hasReturnPwd === true, loginAt: new Date().toISOString() });
                    App.navTo('main');
                }, 800);
            } else {
                showToast((msg.data && (msg.data.message || msg.data.errorCode)) || T('cashier.login.changePasswordFailed', null, '密码修改失败'), 'error', 3000);
            }
            break;

        case 'machineCodeResult':
            App.machineCode = (msg.data && msg.data.machineCode) || '';
            App.machineCodePending = false;
            const mcEl = document.getElementById('bindMachineCode');
            if (mcEl) mcEl.textContent = (msg.data && msg.data.display) ||
                T('cashier.binding.machineCodeFailed', null, '获取失败，请关闭后重开');
            break;

        case 'bindShopResult': {
            bindFinished();
            const d = msg.data || {};
            if (d.success) {
                // 弹窗内的信息卡片先展示带出的店铺信息
                const row = document.getElementById('bindInfoRow');
                if (row) row.textContent = d.shopName + '　' +
                    T('cashier.common.shopCode', { code: d.shopCode || '--' }, `门店编号 ${d.shopCode || '--'}`) + '　' +
                    T('cashier.common.terminal', { terminal: d.terminalNo || '01' }, `本机为 ${d.terminalNo || '01'} 号收银台`);
                applyShopInfo(d);
                showToast(T('cashier.binding.success', { shop: d.shopName }, '绑定成功：' + d.shopName), 'success', 2500);
                setTimeout(closeBindDialog, 900);
            } else {
                setBindError(d.message || T('cashier.binding.failed', null, '绑定失败，请核对绑定码'));
            }
            break;
        }

        // 注：networkStatus 已由 common.js 公共通道统一分发到 App.onNetwork，
        //     这里不再重复处理，避免两处逻辑打架。

        case 'shopInfo':
            // 登录页打开时按机器码带出（可能为未绑定状态）
            applyShopInfo(msg.data);
            break;
    }
});
