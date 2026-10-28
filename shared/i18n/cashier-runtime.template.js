(function (W, D) {
    'use strict';

    const METADATA = __LOCALES__;
    const MESSAGES = __MESSAGES__;
    const DEFAULT_LOCALE = 'zh-CN';
    const FALLBACK_LOCALE = 'en-US';
    const STORAGE_KEY = 'lsf_locale';
    const LEGACY_CODES = {
        en: 'en-US', es: 'es-ES', ja: 'ja-JP', ko: 'ko-KR', th: 'th-TH',
        vi: 'vi-VN', ms: 'ms-MY', id: 'id-ID', ar: 'ar-SA', de: 'de-DE',
        fr: 'fr-FR', pt: 'pt-BR', it: 'it-IT', tr: 'tr-TR', ug: 'ug-CN',
        ru: 'ru-RU', lo: 'lo-LA', km: 'km-KH', my: 'my-MM', fil: 'fil-PH',
        bo: 'bo-CN'
    };
    const CODES = new Set(METADATA.map(function (item) { return item.code; }));

    function normalize(code) {
        code = String(code || '').trim();
        if (CODES.has(code)) return code;
        if (LEGACY_CODES[code]) return LEGACY_CODES[code];
        if (/^zh/i.test(code)) {
            return /TW|HK|Hant/i.test(code) ? 'zh-TW' : 'zh-CN';
        }
        return '';
    }

    function readSaved() {
        try { return W.localStorage.getItem(STORAGE_KEY) || ''; }
        catch (e) { return ''; }
    }

    let locale = normalize(W.__LSF_LOCALE__) || normalize(readSaved()) ||
        normalize(D.documentElement.lang) || normalize(W.navigator.language) || DEFAULT_LOCALE;
    W.__LSF_LOCALE__ = locale;

    function metadata(code) {
        return METADATA.find(function (item) { return item.code === code; }) || null;
    }

    function lookup(bundle, key) {
        if (!bundle) return '';
        const parts = String(key || '').split('.');
        let value = bundle;
        for (let i = 0; i < parts.length; i++) {
            if (!value || typeof value !== 'object') return '';
            value = value[parts[i]];
        }
        return typeof value === 'string' ? value : '';
    }

    function interpolate(text, params) {
        if (!text || !params) return text;
        return text.replace(/\{([A-Za-z0-9_]+)\}/g, function (match, name) {
            return Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : match;
        });
    }

    function t(key, params, fallback) {
        const text = lookup(MESSAGES[locale], key) || lookup(MESSAGES[FALLBACK_LOCALE], key) ||
            lookup(MESSAGES[DEFAULT_LOCALE], key) || fallback || key;
        return interpolate(text, params || {});
    }

    function applyDocumentLocale() {
        const meta = metadata(locale);
        const direction = meta && meta.direction === 'rtl' ? 'rtl' : 'ltr';
        D.documentElement.lang = locale;
        D.documentElement.dir = direction;
        return direction;
    }

    function elementParams(el) {
        const raw = el.getAttribute('data-i18n-params');
        if (!raw) return null;
        try { return JSON.parse(raw); }
        catch (e) { return null; }
    }

    function apply(root) {
        root = root || D;
        root.querySelectorAll('[data-i18n]').forEach(function (el) {
            el.textContent = t(el.getAttribute('data-i18n'), elementParams(el), el.textContent);
        });
        root.querySelectorAll('[data-i18n-placeholder]').forEach(function (el) {
            el.setAttribute('placeholder', t(el.getAttribute('data-i18n-placeholder'), null, el.placeholder || ''));
        });
        root.querySelectorAll('[data-i18n-title]').forEach(function (el) {
            el.setAttribute('title', t(el.getAttribute('data-i18n-title'), null, el.title || ''));
        });
        root.querySelectorAll('[data-i18n-aria-label]').forEach(function (el) {
            el.setAttribute('aria-label', t(el.getAttribute('data-i18n-aria-label'), null, el.getAttribute('aria-label') || ''));
        });
        root.querySelectorAll('[data-i18n-alt]').forEach(function (el) {
            el.setAttribute('alt', t(el.getAttribute('data-i18n-alt'), null, el.getAttribute('alt') || ''));
        });
    }

    function notifyHost() {
        const payload = { action: 'setLocale', data: { locale: locale } };
        if (W.App && typeof W.App.post === 'function') {
            W.App.post(payload);
            return;
        }
        if (W.chrome && W.chrome.webview && W.chrome.webview.postMessage) {
            W.chrome.webview.postMessage(payload);
        }
    }

    function setLocale(code, options) {
        code = normalize(code);
        if (!code) return false;
        options = options || {};
        locale = code;
        W.__LSF_LOCALE__ = code;
        try { W.localStorage.setItem(STORAGE_KEY, code); }
        catch (e) { /* storage may be unavailable */ }
        applyDocumentLocale();
        apply(options.root || D);
        if (options.notifyHost !== false) notifyHost();
        try {
            W.dispatchEvent(new CustomEvent('lsf-locale-change', { detail: { locale: code } }));
        } catch (e) { /* older WebView */ }
        return true;
    }

    function closePicker(mask) {
        if (mask && mask.parentNode) mask.parentNode.removeChild(mask);
    }

    function openPicker(options) {
        options = options || {};
        const existing = D.getElementById('lsfLocalePicker');
        if (existing) closePicker(existing);

        const mask = D.createElement('div');
        mask.id = 'lsfLocalePicker';
        mask.style.cssText = 'position:fixed;inset:0;z-index:2147483647;background:rgba(15,23,42,.58);display:flex;align-items:center;justify-content:center;padding:24px;';
        const panel = D.createElement('div');
        panel.style.cssText = 'width:min(880px,96vw);max-height:88vh;overflow:auto;background:#fff;border-radius:18px;box-shadow:0 24px 80px rgba(15,23,42,.3);padding:24px;color:#0f172a;font-family:"Microsoft YaHei",Arial,sans-serif;';
        const title = D.createElement('h2');
        title.textContent = t('cashier.localePicker.title');
        title.style.cssText = 'margin:0 0 6px;font-size:24px;';
        const subtitle = D.createElement('p');
        subtitle.textContent = t('cashier.localePicker.subtitle');
        subtitle.style.cssText = 'margin:0 0 18px;color:#64748b;line-height:1.55;';
        const grid = D.createElement('div');
        grid.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;';
        METADATA.forEach(function (item) {
            const button = D.createElement('button');
            button.type = 'button';
            button.style.cssText = 'text-align:left;border:1px solid ' + (item.code === locale ? '#1677ff' : '#dbe3ef') +
                ';background:' + (item.code === locale ? '#eff6ff' : '#fff') +
                ';border-radius:12px;padding:12px 14px;cursor:pointer;font:inherit;color:inherit;';
            const name = D.createElement('div');
            name.textContent = item.nativeName || item.name || item.code;
            name.style.cssText = 'font-size:16px;font-weight:600;';
            const meta = D.createElement('div');
            meta.textContent = item.code + (item.status === 'released'
                ? ' · ' + t('cashier.localePicker.released')
                : ' · ' + t('cashier.localePicker.draftFallback'));
            meta.style.cssText = 'font-size:12px;color:#64748b;margin-top:3px;';
            button.appendChild(name);
            button.appendChild(meta);
            button.addEventListener('click', function () {
                setLocale(item.code);
                closePicker(mask);
                if (typeof options.onSelect === 'function') {
                    options.onSelect(item.code);
                } else {
                    setTimeout(function () { W.location.reload(); }, 120);
                }
            });
            grid.appendChild(button);
        });
        const cancel = D.createElement('button');
        cancel.type = 'button';
        cancel.textContent = t('cashier.localePicker.cancel');
        cancel.style.cssText = 'margin-top:18px;padding:10px 18px;border:1px solid #cbd5e1;background:#fff;border-radius:10px;cursor:pointer;font:inherit;';
        cancel.addEventListener('click', function () { closePicker(mask); });
        panel.appendChild(title);
        panel.appendChild(subtitle);
        panel.appendChild(grid);
        panel.appendChild(cancel);
        mask.appendChild(panel);
        mask.addEventListener('click', function (event) {
            if (event.target === mask) closePicker(mask);
        });
        D.body.appendChild(mask);
        return mask;
    }

    function dateText(value) {
        try {
            return new Intl.DateTimeFormat(locale, {
                year: 'numeric', month: 'short', day: 'numeric',
                weekday: 'short', hour: '2-digit', minute: '2-digit'
            }).format(value || new Date());
        } catch (e) {
            return String(value || new Date());
        }
    }

    W.I18n = {
        current: function () { return locale; },
        normalize: normalize,
        t: t,
        setLocale: setLocale,
        apply: apply,
        applyDocumentLocale: applyDocumentLocale,
        openPicker: openPicker,
        options: function () { return METADATA.slice(); },
        direction: function () { return D.documentElement.dir || 'ltr'; },
        dateText: dateText
    };

    applyDocumentLocale();
    apply(D);
    D.addEventListener('DOMContentLoaded', function () { apply(D); }, { once: true });
})(window, document);
