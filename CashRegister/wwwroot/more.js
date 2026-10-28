// 全部功能模块清单移至 common.js（window.APP_MODULES），供更多页与首页自选卡片共用
const modules = window.APP_MODULES;

document.addEventListener('DOMContentLoaded', () => {
    const grid = document.getElementById('moreGrid');
    // 已禁用的卡片不在「更多」页显示（设置 → 卡片管理 中开关，可随时启用）
    const list = modules.filter(m => !(App.isCardDisabled && App.isCardDisabled(m.page)));
    grid.innerHTML = list.map((m, i) => `
        <div class="module-card ${m.disabled ? 'disabled' : ''}"
             data-index="${i}"
             onclick="${m.disabled ? '' : `goTo('${m.page}')`}">
            <div class="card-icon">${m.icon}</div>
            <div class="card-title">${App.moduleTitle(m)}</div>
        </div>
    `).join('');
});

function goTo(page) {
    App.post({ action: 'navigate', page });
}

function goBack() {
    App.post({ action: 'goBack' });
}
