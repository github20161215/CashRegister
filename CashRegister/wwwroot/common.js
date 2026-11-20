/**
 * common.js — 收银端所有页面的公共脚本
 *
 * 用法：在每个页面自己的脚本之前引入（各页面的 CSS 之后）
 *   <link rel="stylesheet" href="common.css">
 *   <script src="common.js"></script>
 *
 * 提供能力：
 *   1. 运行环境判断          App.isWebView
 *   2. WebView2 消息通道     App.post() / App.onMessage()
 *   3. 页面跳转              App.navTo(page) / App.back()
 *   4. 统一提示              App.toast() / 全局 showToast()
 *   5. 登录态                App.getUser() / setUser() / clearUser() / operatorNo() / operatorName()
 *   6. 设备与时间            App.deviceName() / App.now() / App.relTime()
 *   7. 格式化工具            App.maskPhone()（兼容保留）/ App.pad2() / App.escapeHtml()
 *   8. 网络状态              App.netState / onNetwork() / checkNetwork() / renderNetworkStatus()
 *   9. 后端基址 / 图片地址    App.getApiBase() / App.imgUrl(相对路径)
 *
 * 说明：页面自身的状态请挂在 App 上（Object.assign(App, {...})），
 *      不要再用 const App = {...} 重新声明，否则会与外层冲突。
 */
(function (W) {
    'use strict';

    // ===================== 运行环境 =====================
    // 是否运行在 WinForms + WebView2 宿主内（否则视为浏览器调试模式）
    const isWebView = !!(W.chrome && W.chrome.webview && W.chrome.webview.postMessage);

    // 全局共享对象：公共能力 + 各页面自身状态
    const App = W.App = W.App || {};
    App.isWebView = isWebView;

    // ===================== 界面语言 =====================
    // 统一运行时由 shared/i18n/cashier-runtime.template.js 生成，页面必须先加载 i18n.js。
    App.getLocale = function () {
        if (W.I18n) return W.I18n.current();
        if (W.__LSF_LOCALE__) return String(W.__LSF_LOCALE__);
        try { return W.localStorage.getItem('lsf_locale') || 'zh-CN'; }
        catch (e) { return 'zh-CN'; }
    };
    App.applyLocale = function (code) {
        if (W.I18n) {
            if (code) W.I18n.setLocale(code, { notifyHost: false });
            return W.I18n.applyDocumentLocale();
        }
        var direction = /^(ar-SA|ug-CN)$/i.test(code) ? 'rtl' : 'ltr';
        if (W.document && W.document.documentElement) {
            W.document.documentElement.lang = code;
            W.document.documentElement.dir = direction;
        }
        return direction;
    };
    App.setLocale = function (code) {
        if (W.I18n) return W.I18n.setLocale(code);
        return false;
    };
    App.t = function (key, params, fallback) {
        return W.I18n ? W.I18n.t(key, params, fallback) : (fallback || key);
    };
    if (W.I18n) W.I18n.applyDocumentLocale();

    // ===================== WebView2 消息通道 =====================
    /**
     * 向 C# 宿主发送消息（浏览器调试模式只打印日志，不报错）
     * @param {string|object} msg   字符串（action）或完整消息对象
     * @param {object}        data  当 msg 为字符串时附加的数据
     * @returns {boolean} 是否真正发送
     */
    App.post = function (msg, data) {
        if (!msg) return false;
        const payload = (typeof msg === 'string')
            ? Object.assign({ action: msg }, data || {})
            : msg;
        if (isWebView) {
            W.chrome.webview.postMessage(payload);
            return true;
        }
        console.log('[dev] 非 WebView 环境，消息未发送：', payload);
        return false;
    };

    /**
     * 监听 C# 宿主消息（浏览器调试时不注册，回调不会触发）
     * @param {(event: MessageEvent) => void} handler 与原生 addEventListener 签名一致
     */
    App.onMessage = function (handler) {
        if (typeof handler !== 'function') return false;
        if (!isWebView) return false;
        W.chrome.webview.addEventListener('message', handler);
        return true;
    };

    // ===================== 后端基址 / 图片地址 =====================
    /**
     * 取后端基址（不含结尾斜杠）。
     * C# 宿主会在页面脚本执行前注入 window.__LSF_API_BASE__（见 Form1.cs），
     * 未注入时（纯浏览器调试）回落本机 8081。
     */
    App.getApiBase = function () {
        var b = W.__LSF_API_BASE__ ? String(W.__LSF_API_BASE__) : '';
        return (b || 'http://localhost:8081').replace(/\/+$/, '');
    };

    /**
     * 图片相对路径 → 可直接塞进 <img src> / background-image 的绝对地址。
     *
     * 后端统一只存「相对路径」（uploads/products/SH-1027/202610/xxx.jpg），
     * 由各端拼自己的后端基址；这样收银台上传的菜品图，
     * 顾客手机的点餐 H5 / 点餐宝 / 老板 H5 都能正常取到。
     *
     * @param {string} p 相对路径或已是绝对地址 / dataURL
     * @returns {string} 可直接使用的图片地址（'' = 无图）
     */
    App.imgUrl = function (p) {
        p = String(p == null ? '' : p).trim();
        if (!p) return '';
        // 已是绝对地址或 base64：原样返回，兼容历史数据
        if (/^https?:\/\//i.test(p) || p.indexOf('data:image/') === 0) return p;
        return App.getApiBase() + '/' + p.replace(/^\/+/, '');
    };

    // ===================== 页面跳转 =====================
    /** 跳转到指定页面（不含扩展名），如 App.navTo('main') */
    App.navTo = function (page) {
        if (!page) return;
        if (isWebView) App.post({ action: 'navigate', page: page });
        else W.location.href = page + '.html';
    };

    /** 返回工作台：固定目标，不依赖 WebView 历史栈。 */
    App.home = function () {
        App.navTo('main');
    };

    /** 返回上一页（由 C# 宿主执行 WebView 后退） */
    App.back = function () {
        // 防连点：700ms 内只发一次。宿主侧也有防抖，这里先挡一道，
        // 免得连点把「尚未完成的导航」打断（表现为白屏）。
        var now = Date.now();
        if (App._backAt && now - App._backAt < 700) return;
        App._backAt = now;
        App.post({ action: 'goBack' });
    };

    // 全局兜底：页面顶栏「←」按钮统一用 onclick="goBack()"，
    // 若某页没自行定义 goBack，这里保证它仍然可用（页面自定义实现会覆盖此默认）。
    if (!window.goBack) {
        window.goBack = function () { App.back(); };
    }
    if (!window.goHome) {
        window.goHome = function () { App.home(); };
    }

    // ===================== 统一提示 =====================
    /**
     * Toast 提示（样式见 common.css，需页面已引入）
     * @param {string} msg
     * @param {'info'|'success'|'error'|'warn'} [type='info']
     * @param {number} [duration=2000] 毫秒
     */
    App.toast = function (msg, type, duration) {
        type = type || 'info';
        duration = duration || 2000;
        let el = document.getElementById('toast');
        if (!el) {
            el = document.createElement('div');
            el.id = 'toast';
            document.body.appendChild(el);
        }
        el.className = 'toast show ' + type;
        el.textContent = msg;
        clearTimeout(App._toastTimer);
        App._toastTimer = setTimeout(function () { el.className = 'toast'; }, duration);
        return el;
    };

    // 全局别名：页面脚本可直接调用 showToast(...)
    if (typeof W.showToast !== 'function') W.showToast = App.toast;

    // 确认对话框（统一入口，便于以后换成自定义弹窗）
    App.confirm = function (msg) {
        return W.confirm(msg);
    };

    // ===================== 登录态 =====================
    // 登录页写入 localStorage.currentUser，其它页面只读
    App.getUser = function () {
        try { return JSON.parse(W.localStorage.getItem('currentUser') || 'null'); }
        catch (e) { return null; }
    };
    App.setUser = function (user) {
        try { W.localStorage.setItem('currentUser', JSON.stringify(user || {})); }
        catch (e) { /* 忽略存储异常 */ }
        return user;
    };
    App.clearUser = function () {
        try {
            W.localStorage.removeItem('currentUser');
            W.sessionStorage.clear();
        } catch (e) { /* 忽略存储异常 */ }
    };
    /** 当前登录员工工号（用于接口的操作人参数） */
    App.operatorNo = function () {
        const u = App.getUser();
        return u ? (u.employeeNo || '') : '';
    };
    /** 当前登录员工姓名 */
    App.operatorName = function () {
        const u = App.getUser();
        return u ? (u.name || u.employeeNo || '未知') : '未知';
    };

    // ===================== 设备与时间 =====================
    /** 当前收银台/设备标识（用于操作日志） */
    App.deviceName = function () {
        try {
            return W.localStorage.getItem('deviceSn') ||
                W.localStorage.getItem('sn') ||
                W.localStorage.getItem('terminalNo') || '收银台';
        } catch (e) { return '收银台'; }
    };

    App.pad2 = function (n) { return String(n).padStart(2, '0'); };

    /** 当前时间字符串 'YYYY-MM-DD HH:mm:ss'（数据库友好格式） */
    App.now = function () {
        const d = new Date();
        return `${d.getFullYear()}-${App.pad2(d.getMonth() + 1)}-${App.pad2(d.getDate())} ` +
            `${App.pad2(d.getHours())}:${App.pad2(d.getMinutes())}:${App.pad2(d.getSeconds())}`;
    };

    /**
     * 数据库时间 → 相对时间文案：今天 08:12 / 昨天 21:30 / 3天前 / 8-15
     * @param {string} str 'YYYY-MM-DD HH:mm:ss'
     */
    App.relTime = function (str) {
        if (!str) return '—';
        const d = new Date(String(str).replace(' ', 'T'));
        if (isNaN(d)) return str;
        const now = new Date();
        const hm = `${App.pad2(d.getHours())}:${App.pad2(d.getMinutes())}`;
        const dayStart = x => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
        const diffDays = Math.round((dayStart(now) - dayStart(d)) / 86400000);
        if (diffDays <= 0) return `今天 ${hm}`;
        if (diffDays === 1) return `昨天 ${hm}`;
        if (diffDays < 7) return `${diffDays}天前`;
        return `${d.getMonth() + 1}-${d.getDate()}`;
    };

    // ===================== 格式化工具 =====================
    /** 手机号格式化：原样返回（历史脱敏逻辑已下线，全站明文展示） */
    App.maskPhone = function (phone) {
        const s = String(phone || '').trim();
        return s || '—';
    };

    /** HTML 转义（拼接模板字符串时防止 XSS / 布局破坏） */
    App.escapeHtml = function (str) {
        return String(str == null ? '' : str).replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        })[c]);
    };

    /** 姓名 → 头像文字（取首字） */
    App.avatarText = function (name) {
        return (name || '?').trim().charAt(0) || '?';
    };

    // ===================== 网络状态 =====================
    // 状态取值（由 C# 宿主探测后推送，见 Form1.CheckNetworkAsync）：
    //   checking        检测中（页面刚打开，还没拿到宿主回执）
    //   online          本机有网络 且 收银服务可达        → 绿色
    //   offline         本机网络断开                      → 红色
    //   service-offline 本机有网络，但连不上收银服务      → 橙色
    App.netState = 'checking';
    App.netInfo = {};
    const netListeners = [];

    /** 广播网络状态变化（同步调用所有订阅者 + 派发全局事件） */
    function emitNetwork(state, info) {
        App.netState = state;
        App.netInfo = info || {};
        netListeners.forEach(function (fn) {
            try { fn(state, App.netInfo); }
            catch (e) { console.error('[network] 回调异常：', e); }
        });
        try {
            document.dispatchEvent(new CustomEvent('app:network', {
                detail: { state: state, info: App.netInfo }
            }));
        } catch (e) { /* 旧内核不支持 CustomEvent 时忽略 */ }
    }

    /**
     * 订阅网络状态变化（会拿到当前状态之外的后续所有变化）
     * @param {(state: string, info: object) => void} fn
     */
    App.onNetwork = function (fn) {
        if (typeof fn !== 'function') return false;
        netListeners.push(fn);
        return true;
    };

    /** 主动检测一次：WebView 下请求宿主探测，浏览器下按 navigator.onLine 判断 */
    App.checkNetwork = function () {
        if (isWebView) {
            App.post({ action: 'checkNetwork' });
        } else {
            emitNetwork(W.navigator.onLine ? 'online' : 'offline', {
                browser: true,
                detail: '浏览器调试模式，按浏览器联网状态判断（WebView 下会精确到收银服务）'
            });
        }
    };

    /** 状态 → 文案 / 样式类，各页面通用 */
    App.netStateMap = {
        'checking':        { text: '检测网络中…',   cls: 'checking' },
        'online':          { text: '网络已连接',     cls: 'online' },
        'offline':         { text: '网络未连接',     cls: 'offline' },
        'service-offline': { text: '收银服务未连接', cls: 'service-offline' }
    };

    /**
     * 把网络状态渲染到指示灯元素上（元素内需含 .status-dot 与 .status-text）
     * @param {HTMLElement} el   如 document.querySelector('.network-status')
     * @param {string}      state
     * @param {object}      info C# 推来的详情（含 detail 文字说明）
     */
    App.renderNetworkStatus = function (el, state, info) {
        if (!el) return;
        const cfg = App.netStateMap[state] || App.netStateMap['checking'];
        el.classList.remove('checking', 'online', 'offline', 'service-offline');
        el.classList.add(cfg.cls);
        el.dataset.state = state;

        const textEl = el.querySelector('.status-text');
        const stateKeys = {
            checking: 'cashier.network.checking',
            online: 'cashier.network.online',
            offline: 'cashier.network.offline',
            'service-offline': 'cashier.network.serviceOffline'
        };
        if (textEl) textEl.textContent = App.t(stateKeys[state] || stateKeys.checking, null, cfg.text);

        const detail = (info && info.detail) || '';
        el.title = detail
            ? App.t('cashier.network.recheckWithDetail', { detail }, detail + '（点击重新检测）')
            : App.t('cashier.network.recheck', null, '点击重新检测');
    };

    // 宿主推来的网络状态：走公共通道统一分发，所有页面都能用
    App.onMessage(function (event) {
        const msg = event.data;
        if (!msg || msg.action !== 'networkStatus') return;
        const d = msg.data || {};
        emitNetwork(d.state || (d.online ? 'online' : 'offline'), d);
    });

    // 浏览器调试模式：跟随浏览器的在线/离线事件
    if (!isWebView) {
        W.addEventListener('online', function () { App.checkNetwork(); });
        W.addEventListener('offline', function () { App.checkNetwork(); });
    }

    // 页面就绪后检测一次（放在脚本末尾，保证各页面已注册好订阅）
    function bootNetwork() {
        App.checkNetwork();
        // 兜底：6 秒仍没拿到宿主回执（例如宿主未更新），先按系统联网状态显示，避免一直停在"检测中"
        W.setTimeout(function () {
            if (App.netState === 'checking') {
                emitNetwork(W.navigator.onLine ? 'online' : 'offline', {
                    fallback: true,
                    detail: '未收到宿主回执，暂按系统联网状态判断'
                });
            }
        }, 6000);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootNetwork);
    } else {
        W.setTimeout(bootNetwork, 0);
    }

})(window);

/* ===== 全部功能模块（更多页 与 首页自选卡片 共用） ===== */
window.APP_MODULES = [
    { icon: '📄', title: '订单', i18n: 'orders', page: 'orders' },
    { icon: '📊', title: '报表', i18n: 'report', page: 'report' },
    { icon: '👤', title: '会员管理', i18n: 'member', page: 'member' },
    { icon: '📦', title: '商品管理', i18n: 'products', page: 'products' },
    { icon: '🍱', title: '套餐设置', i18n: 'combo', page: 'combo' },
    { icon: '🎯', title: '优惠活动', i18n: 'promo', page: 'promo' },
    { icon: '🏆', title: '会员等级', i18n: 'memberLevel', page: 'member-level' },
    { icon: '📥', title: '库存管理', i18n: 'stock', page: 'stock' },
    { icon: '🏪', title: '档口管理', i18n: 'stall', page: 'stall' },
    { icon: '🛵', title: '聚合外卖', i18n: 'takeout', page: 'takeout' },
    { icon: '🖨️', title: '打印机管理', i18n: 'printer', page: 'printer' },
    { icon: '🚫', title: '沽清', i18n: 'soldout', page: 'soldout' },
    { icon: '🗄️', title: '商品存取', i18n: 'storage', page: 'storage' },
    { icon: '💳', title: '订金', i18n: 'deposit', page: 'deposit' },
    { icon: '📅', title: '桌台预订', i18n: 'reserve', page: 'reserve' },
    { icon: '🔔', title: '叫号取餐', i18n: 'call', page: 'call' },
    { icon: '📝', title: '挂账管理', i18n: 'credit', page: 'credit' },
    { icon: '⚙️', title: '设置', i18n: 'settings', page: 'settings' }
];

App.moduleTitle = function (module) {
    if (!module) return '';
    return App.t('cashier.modules.' + (module.i18n || module.page), null, module.title || '');
};

/* ===== 首页自选卡片（固定卡之外，最多 5 个，存页面 id，本机生效） ===== */
App.HOME_CARDS_KEY = 'homeCards';
App.getHomeCards = function () {
    try {
        const v = JSON.parse(localStorage.getItem(App.HOME_CARDS_KEY) || '');
        if (Array.isArray(v)) {
            const valid = v.filter(p => APP_MODULES.some(m => m.page === p));
            return valid.slice(0, 5);
        }
    } catch (e) { /* 未设置过走默认 */ }
    return ['orders', 'member', 'products', 'stock', 'report'];
};
App.setHomeCards = function (pages) {
    const arr = (pages || []).filter(p => APP_MODULES.some(m => m.page === p)).slice(0, 5);
    localStorage.setItem(App.HOME_CARDS_KEY, JSON.stringify(arr));
};

/* ===== 卡片禁用（设置 → 卡片管理 中开关，本机生效） =====
   被禁用的卡片不再出现在首页与「更多」页，可随时重新启用。
   CARD_LOCKED 里的卡片不允许禁用：设置页本身若被禁用，收银端将无法再进入设置恢复。 */
App.DISABLED_CARDS_KEY = 'disabledCards';
App.CARD_LOCKED = ['settings'];
App.getDisabledCards = function () {
    try {
        const v = JSON.parse(localStorage.getItem(App.DISABLED_CARDS_KEY) || '');
        if (Array.isArray(v)) {
            return v.filter(p => APP_MODULES.some(m => m.page === p) && App.CARD_LOCKED.indexOf(p) < 0);
        }
    } catch (e) { /* 未设置过 */ }
    return [];
};
App.setDisabledCards = function (pages) {
    const arr = (pages || []).filter(p => APP_MODULES.some(m => m.page === p) && App.CARD_LOCKED.indexOf(p) < 0);
    localStorage.setItem(App.DISABLED_CARDS_KEY, JSON.stringify(arr));
};
App.isCardDisabled = function (page) {
    return App.getDisabledCards().indexOf(page) >= 0;
};

/* ===== 顾客显示屏（收银机背面 LED 客显）公共下发 ===== */
App.cdShow = function (line1, line2) {
    if (!App.isWebView) return;
    App.post({ action: 'customerDisplayShow', data: { line1: line1 || '', line2: line2 || '' } });
};
// 闲置时钟画面：默认所有页面加载后及每分钟下发（第一行 HH:MM，第二行 月-日）。
// 点餐页 / 结账页设 window.CD_NO_IDLE = true 关闭时钟，改由业务内容（TOTAL / 应收）接管。
App.cdClock = function () {
    const d = new Date();
    const p = n => (n < 10 ? '0' : '') + n;
    App.cdShow(p(d.getHours()) + ':' + p(d.getMinutes()), p(d.getMonth() + 1) + '-' + p(d.getDate()));
};
window.addEventListener('load', function () {
    if (window.CD_NO_IDLE || !App.isWebView) return;
    App.cdClock();
    setInterval(App.cdClock, 60000);
});

/* ===== 全屏模式：右上角窗口按钮（所有页面注入，登录页也有）=====
 * 无边框全屏下没有系统标题栏，收银机又不一定配键盘鼠标，
 * 这里自绘「最小化 / 向下还原 / 退出」三个按钮，走 C# 宿主动作。
 * 形状做成深色胶囊，与弹窗里的浅色圆形 ✕ 区分开（见 common.css）。 */
(function () {
    function injectWinBtns() {
        if (document.getElementById('appWinBtns')) return;
        var wrap = document.createElement('div');
        wrap.id = 'appWinBtns';
        wrap.innerHTML =
            '<button type="button" class="app-win-btn" id="appMinBtn" title="最小化到任务栏">&#8212;</button>' +
            '<button type="button" class="app-win-btn" id="appRestoreBtn" title="向下还原">&#10064;</button>' +
            '<button type="button" class="app-win-btn" id="appCloseBtn" title="关闭收银系统">&#10005;</button>';
        document.body.appendChild(wrap);

        // 最小化：窗口收到任务栏，桌面露出来（对应「不配键鼠也能回桌面」）
        wrap.querySelector('#appMinBtn').addEventListener('click', function () {
            App.post({ action: 'appMinimize' });
        });

        // 向下还原 / 最大化：无边框模式下来回切，避免出现系统标题栏与自绘按钮重复
        wrap.querySelector('#appRestoreBtn').addEventListener('click', function () {
            App.post({ action: 'appRestoreDown' });
        });

        // 退出：二次确认，防止误触直接关掉收银台
        wrap.querySelector('#appCloseBtn').addEventListener('click', function () {
            if (window.confirm('确定退出收银系统吗？')) App.post({ action: 'appClose' });
        });

        // 宿主回报窗口状态后同步按钮文案（向下还原 ↔ 最大化）
        App.onMessage(function (e) {
            var m = e && e.data;
            if (!m || m.action !== 'appWindowState') return;
            var btn = document.getElementById('appRestoreBtn');
            if (!btn) return;
            var max = !!(m.data && m.data.maximized);
            btn.title = max ? '向下还原' : '最大化';
            btn.innerHTML = max ? '&#10064;' : '&#9633;';
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', injectWinBtns);
    } else {
        injectWinBtns();
    }
})();

/* ===== 软键盘：输入控件聚焦时请宿主弹出系统触摸键盘，失焦后收回 =====
 * 收银机没有物理键盘；宿主端以 exe 目录 keyboard.json {"enabled":true} 为总开关，
 * 未配置时 C# 直接忽略（开发机不会误弹）。 */
(function () {
    if (!App.isWebView) return;
    var hideTimer = null;

    function isEditable(el) {
        if (!el || !el.tagName) return false;
        if (el.isContentEditable) return true;
        if (el.hasAttribute && el.hasAttribute('data-keyboard')) return true;
        var tag = el.tagName.toUpperCase();
        if (tag === 'TEXTAREA') return true;
        if (tag === 'INPUT') {
            var t = (el.type || 'text').toLowerCase();
            // 按钮类、开关类输入不弹键盘
            return ['button', 'submit', 'reset', 'checkbox', 'radio', 'file', 'image', 'hidden', 'range']
                .indexOf(t) < 0;
        }
        return false;
    }

    document.addEventListener('focusin', function (e) {
        if (!isEditable(e.target)) return;
        if (hideTimer) { window.clearTimeout(hideTimer); hideTimer = null; }
        App.post({ action: 'keyboardShow' });
    });
    document.addEventListener('focusout', function (e) {
        if (!isEditable(e.target)) return;
        // 延迟收回：给「输入框 → 点页面按钮」留时间，避免键盘闪烁
        if (hideTimer) window.clearTimeout(hideTimer);
        hideTimer = window.setTimeout(function () {
            hideTimer = null;
            App.post({ action: 'keyboardHide' });
        }, 500);
    });
})();

/* ===================== 服务器地址自愈弹窗（应急改址） =====================
 * 为什么做成本地能力：后端地址一变，收银端连不上后端、登录页同样连不上，
 * 所以「改地址」必须是不依赖后端、且免登录也能打开的操作。
 * 鉴权怎么绕开死结：新地址 ping 通之后，拿店长账号去【新地址】登录校验
 * —— 校验针对新地址而不是旧后端，就不存在「要先连上才能鉴权」的循环。
 * 两层策略：① 候选地址自动自愈（C# 侧，无感）② 手动填写（需店长工号+密码）
 *
 * 【2026-10-11】删掉了原来的「扫局域网发现」一层（C# 侧原生 TCP 扫 192.168.x.1-254
 * 的 8081，需要确认门店）。那是「后端跑在店里」时代的产物；现在后端只在云端，
 * 店里网段里扫不出任何后端，点了只会白等 8 秒。二维码同理：原来编的是
 * http://本机IP:8081，其他设备根本连不上，现改为编当前服务地址本身。
 */
(function (W) {
    'use strict';
    const App = W.App = W.App || {};
    if (App.openServerDialog) return;   // 防重复注入

    const S = {
        baseUrl: '', cands: [], testUrl: '', testOk: false, lastShop: '',
        lanUrl: '', lanIp: '', lanFound: false, lanEndpoints: null
    };
    let qrLoaded = false, qrLoading = null;

    const $ = id => document.getElementById(id);
    const esc = s => App.escapeHtml(s == null ? '' : s);
    const val = id => { const el = $(id); return el ? String(el.value || '').trim() : ''; };

    function ensureStyles() {
        if ($('srvDlgStyle')) return;
        const style = document.createElement('style');
        style.id = 'srvDlgStyle';
        style.textContent = [
            '#srvDlgMask{position:fixed;inset:0;background:rgba(17,24,39,.45);display:none;align-items:center;justify-content:center;z-index:9999}',
            '#srvDlgMask.show{display:flex}',
            '.srv-dlg{width:560px;max-height:86vh;overflow:auto;background:#fff;border-radius:14px;box-shadow:0 12px 40px rgba(0,0,0,.22);font-size:14px;color:#1F2937}',
            '.srv-head{display:flex;align-items:center;justify-content:space-between;padding:16px 18px;border-bottom:1px solid #EEF0F3}',
            '.srv-title{font-size:16px;font-weight:600}',
            '.srv-x{border:0;background:transparent;font-size:18px;color:#9AA3AF;cursor:pointer;line-height:1}',
            '.srv-body{padding:16px 18px 20px}',
            '.srv-cur{background:#F6F7FA;border-radius:10px;padding:12px 14px;line-height:1.8;word-break:break-all}',
            '.srv-sec{margin:18px 0 6px;font-size:13px;color:#6B7280;font-weight:600}',
            '.srv-body > .srv-sec:first-child{margin-top:0}',
            '.srv-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}',
            '.srv-btn{border:1px solid #D0D5DD;background:#fff;border-radius:8px;padding:8px 14px;font-size:13px;cursor:pointer;color:#344054}',
            '.srv-btn:hover{background:#F9FAFB}',
            '.srv-btn.primary{background:#2563EB;border-color:#2563EB;color:#fff}',
            '.srv-btn.primary:hover{background:#1D4ED8}',
            '.srv-btn:disabled{opacity:.5;cursor:not-allowed}',
            '.srv-item{display:flex;align-items:center;justify-content:space-between;gap:10px;border:1px solid #EEF0F3;border-radius:10px;padding:10px 12px;margin-top:8px}',
            '.srv-item.now{border-color:#2563EB;background:#F5F9FF}',
            '.srv-item .m{min-width:0}',
            '.srv-item .u{font-family:Consolas,monospace;font-size:13px;word-break:break-all}',
            '.srv-item .s{font-size:12px;color:#6B7280;margin-top:2px}',
            '.srv-in{width:100%;box-sizing:border-box;border:1px solid #D0D5DD;border-radius:8px;padding:9px 12px;font-size:13px;margin-top:8px;outline:none}',
            '.srv-in:focus{border-color:#2563EB}',
            '.srv-2{display:flex;gap:10px}',
            '.srv-tip{font-size:12px;color:#6B7280;margin-top:8px;line-height:1.7}',
            '.srv-tip.ok{color:#15803D}',
            '.srv-tip.err{color:#B91C1C}',
            '.srv-actions{display:flex;gap:10px;margin-top:18px}',
            '.srv-qr{display:flex;gap:14px;align-items:center}',
            '.srv-qr img,.srv-qr canvas{border:1px solid #EEF0F3;border-radius:8px;display:block}'
        ].join('');
        document.head.appendChild(style);
    }

    function buildDom() {
        if ($('srvDlgMask')) return;
        const mask = document.createElement('div');
        mask.id = 'srvDlgMask';
        mask.innerHTML =
            '<div class="srv-dlg" role="dialog">' +
              '<div class="srv-head"><div class="srv-title">收银服务地址</div>' +
                '<button class="srv-x" id="srvX" type="button">&#10005;</button></div>' +
              '<div class="srv-body">' +
                '<div class="srv-cur" id="srvCur">读取中…</div>' +
                '<div class="srv-sec">① 历史可用地址</div><div id="srvCands"></div>' +
                '<div class="srv-sec">② 手动填写（完整地址，可含端口）</div>' +
                '<input class="srv-in" id="srvUrl" placeholder="例如 https://cashregister.zs-sy.com">' +
                '<div class="srv-row" style="margin-top:8px"><button class="srv-btn" id="srvTest" type="button">测试连接</button>' +
                  '<span class="srv-tip" id="srvTestTip" style="margin-top:0"></span></div>' +
                '<div class="srv-sec">店长校验（修改地址需要）</div>' +
                '<div class="srv-2"><input class="srv-in" id="srvEmp" placeholder="店长工号">' +
                  '<input class="srv-in" id="srvPwd" type="password" placeholder="密码"></div>' +
                '<div class="srv-actions">' +
                  '<button class="srv-btn primary" id="srvApply" type="button">应用并连接</button>' +
                  '<button class="srv-btn" id="srvRestore" type="button">恢复默认</button></div>' +
                '<div class="srv-tip" id="srvMsg"></div>' +
                '<div class="srv-sec">当前服务地址（其他设备可扫码或手填）</div>' +
                '<div class="srv-qr"><div id="srvQrBox"></div><div class="srv-tip" id="srvLan" style="margin-top:0"></div></div>' +
              '</div>' +
            '</div>';
        document.body.appendChild(mask);

        $('srvX').addEventListener('click', close);
        mask.addEventListener('click', e => { if (e.target === mask) close(); });
        $('srvTest').addEventListener('click', doTest);
        $('srvApply').addEventListener('click', () => doApply(S.testOk ? S.testUrl : val('srvUrl')));
        $('srvRestore').addEventListener('click', doRestore);
    }

    function msg(t, cls) { const el = $('srvMsg'); if (el) { el.textContent = t || ''; el.className = 'srv-tip ' + (cls || ''); } }
    function testTip(t, cls) { const el = $('srvTestTip'); if (el) { el.textContent = t || ''; el.className = 'srv-tip ' + (cls || ''); } }

    function open() {
        ensureStyles(); buildDom();
        if (!App.isWebView) {
            App.toast('浏览器调试模式：修改服务器地址需在收银机上操作', 'warn', 3000);
        }
        $('srvDlgMask').classList.add('show');
        msg('');
        if (!val('srvUrl') && S.baseUrl) $('srvUrl').value = S.baseUrl;
        App.checkNetwork();      // 打开弹窗顺手重测一次（保留原「点击指示灯重新检测」的行为）
        App.post('apiBaseInfo');
    }
    function close() { const m = $('srvDlgMask'); if (m) m.classList.remove('show'); }

    function render() {
        const cur = $('srvCur');
        if (cur) {
            const shop = S.lastShop ? '（' + esc(S.lastShop) + '）' : '';
            cur.innerHTML = '当前地址：<b>' + esc(S.baseUrl || '未设置') + '</b>' + shop;
        }

        const c = $('srvCands');
        if (c) {
            const k = u => String(u || '').replace(/\/+$/, '').toLowerCase();
            c.innerHTML = !S.cands.length
                ? '<div class="srv-tip">暂无历史记录（成功连接一次后会自动记住）</div>'
                : S.cands.map(it => {
                    const now = k(it.url) === k(S.baseUrl);
                    return '<div class="srv-item' + (now ? ' now' : '') + '"><div class="m">' +
                           '<div class="u">' + esc(it.url) + '</div>' +
                           '<div class="s">' + esc(it.shop || '') + (now ? ' · 当前使用中' : '') + '</div></div>' +
                           (now ? '' : '<button class="srv-btn" data-apply="' + esc(it.url) + '" type="button">切换</button>') +
                           '</div>';
                }).join('');
        }

        // 每个「使用 / 切换」都要店长校验（节点每次 render 都是新建的，直接绑即可）
        const box = $('srvDlgMask');
        if (box) box.querySelectorAll('[data-apply]').forEach(b => {
            b.addEventListener('click', () => doApply(b.getAttribute('data-apply')));
        });

        const tip = $('srvLan');
        if (tip) {
            if (!S.lanFound || !S.lanUrl) {
                tip.innerHTML = '未读取到本机局域网地址（离线版初始化后自动生成）。<br>' +
                    '请确认已通过安装包完成初始化，或在收银机网络连通后重新打开本窗口。';
            } else {
                const e = S.lanEndpoints || {};
                const row = (label, url) => url
                    ? '<div style="display:flex;gap:8px;line-height:1.9"><span style="flex:none;width:54px;color:#6B7280">' +
                      esc(label) + '</span><b style="word-break:break-all">' + esc(url) + '</b></div>'
                    : '';
                tip.innerHTML =
                    '局域网地址（手机 / 其他电脑）：<b>' + esc(S.lanUrl) + '</b>' +
                    '<div style="margin-top:6px">' +
                      row('顾客 H5', e.h5) + row('老板端', e.boss) +
                      row('KDS', e.kds) + row('点餐宝', e.waiter) +
                      row('探活', e.ping) +
                    '</div>' +
                    '<div style="margin-top:6px;color:#6B7280">二维码使用该局域网地址；换网络/改 IP 后由开机任务自动更新。</div>';
            }
        }
        renderQr();
    }

    function loadQr() {
        if (qrLoaded) return Promise.resolve(true);
        if (qrLoading) return qrLoading;
        qrLoading = new Promise(res => {
            const s = document.createElement('script');
            s.src = 'js/qrcode.min.js';
            s.onload = () => { qrLoaded = true; res(true); };
            s.onerror = () => res(false);
            document.head.appendChild(s);
        });
        return qrLoading;
    }

    function renderQr() {
        const box = $('srvQrBox');
        if (!box) return;
        // 离线版二维码必须指向局域网地址；baseUrl 在收银机上通常是 127.0.0.1，
        // 手机扫码会直接失败。没有 LAN 地址时才退回 baseUrl（云版场景）。
        const text = (S.lanFound && S.lanUrl) ? S.lanUrl : (S.baseUrl || '');
        if (!text) { box.innerHTML = ''; return; }
        loadQr().then(ok => {
            if (!ok || typeof W.QRCode === 'undefined') { box.innerHTML = '<div class="srv-tip">二维码组件未加载</div>'; return; }
            box.innerHTML = '';
            new W.QRCode(box, { text, width: 120, height: 120, correctLevel: W.QRCode.CorrectLevel.M });
        });
    }

    function doTest() {
        const url = val('srvUrl');
        if (!url) { testTip('请先填写地址', 'err'); return; }
        S.testOk = false; S.testUrl = '';
        testTip('测试中…');
        App.post('testApiBase', { url });
    }

    function doApply(url) {
        url = String(url || '').trim();
        if (!url) { msg('请先填写或选择一个地址', 'err'); return; }
        if (!val('srvEmp') || !val('srvPwd')) { msg('修改服务器地址需要店长工号与密码', 'err'); return; }
        const b = $('srvApply'); if (b) b.disabled = true;
        msg('正在校验并切换…');
        App.post('applyApiBase', { url, requireAuth: true, employeeNo: val('srvEmp'), password: val('srvPwd') });
    }

    function doRestore() { msg('正在恢复…'); App.post('restoreApiBase', {}); }

    App.onMessage(ev => {
        const m = ev.data;
        if (!m || !m.action) return;
        const d = m.data || {};
        switch (m.action) {
            case 'apiBaseInfoResult':
                S.baseUrl = d.baseUrl || '';
                S.cands = d.candidates || []; S.lastShop = d.lastShopName || '';
                S.lanUrl = d.lanUrl || '';
                S.lanIp = d.lanIp || '';
                S.lanFound = d.lanFound === true;
                S.lanEndpoints = d.lanEndpoints || null;
                render();
                break;
            case 'testApiBaseResult':
                S.testOk = !!d.ok; S.testUrl = d.ok ? (d.url || '') : '';
                testTip(d.ok ? ('连接成功 · ' + (d.shop || '门店') + '（' + (d.ms || 0) + 'ms）')
                             : ('失败：' + (d.message || '无法连接')),
                        d.ok ? 'ok' : 'err');
                break;
            case 'applyApiBaseResult':
                if (d.ok) {
                    S.baseUrl = d.baseUrl || '';
                    App.toast('服务器地址已更新，正在重新加载…', 'success', 2000);
                    setTimeout(() => W.location.reload(), 1000);
                } else {
                    const b = $('srvApply'); if (b) b.disabled = false;
                    msg('失败：' + (d.message || ''), 'err');
                }
                break;
            case 'restoreApiBaseResult':
                if (d.ok) {
                    App.toast('已恢复：' + (d.url || d.baseUrl || ''), 'success', 2000);
                    setTimeout(() => W.location.reload(), 1000);
                } else msg(d.message || '恢复失败', 'err');
                break;
            case 'apiBaseChanged':
                App.toast('已自动切换到可用地址：' + (d.to || ''), 'success', 3000);
                break;
            case 'apiBaseSuggest':
                App.toast('发现可用地址 ' + (d.url || '') + '（' + (d.shop || '') + '），请在服务器地址中确认', 'warn', 4500);
                break;
        }
    });

    App.openServerDialog = open;
    App.closeServerDialog = close;

    // 点击网络指示灯 → 打开「服务器地址」弹窗。
    // 用捕获阶段 + stopPropagation，统一接管各页原有的「点击重新检测」行为
    // （login.js / main.js / tables.html 的监听与内联 onclick 都不必改动）。
    document.addEventListener('click', function (e) {
        const t = e.target;
        if (t && t.closest && t.closest('.network-status')) {
            e.preventDefault();
            e.stopPropagation();
            open();
        }
    }, true);

})(window);
