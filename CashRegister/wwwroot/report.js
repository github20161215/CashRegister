/**
 * report.js — 收银端「营业报表」（设计稿 09 / 65）
 *
 * 数据通道（C# 透传）：
 *   查询   App.post({action:'loadReport', data:{range,from,to}})
 *          → renderReport   {success,message,data:{Range,Stats,Granularity,Hourly,Payments,TopProducts,PeakText}}
 *   导出   App.post({action:'reportExport', data:{range,from,to,sections:[summary,detail,top,pay]}})
 *          → reportExportResult {success,data:{rows:{summary,detail,top,pay}}}
 *          → 拼 CSV → App.post({action:'exportCsv', data:{name,csv}}) → exportCsvResult（C# 落盘 文档\立收富导出\）
 *
 * 口径：实收 = Σ(收款额 − 找零 + 储值抵扣)，锚定 paid_at，已退单不计营业额（与订单页/交班一致）。
 */
let revenueChart, paymentChart;
let currentRange = 'today';     // 当前页面生效区间
let customFrom = '', customTo = '';   // 自定义日期
let lastData = null;            // 最近一次 renderReport 数据

window.addEventListener('DOMContentLoaded', () => {
    loadReport();
});

// ===================== 查询 =====================
function loadReport() {
    const q = { range: currentRange };
    if (currentRange === 'custom') { q.from = customFrom; q.to = customTo; }
    App.post({ action: 'loadReport', data: q });
}

App.onMessage((event) => {
    const msg = event.data;
    if (!msg || !msg.action) return;
    const ok = msg.data && msg.data.success;
    const message = (msg.data && msg.data.message) || '';
    const data = (msg.data && msg.data.data) || null;

    switch (msg.action) {
        case 'renderReport':
            if (ok) renderReport(data);
            else App.toast(message || T('cashier.report.loadFailed', null, '报表加载失败'), 'error');
            break;
        case 'reportExportResult':
            if (ok) exportCsv(data);
            else App.toast(message || T('cashier.report.exportFailed', null, '导出失败'), 'error');
            break;
        case 'exportCsvResult':
            if (ok) App.toast(T('cashier.report.exported', null, '已导出，文件位置见弹出的文件夹'), 'success', 4000);
            else App.toast(message || T('cashier.report.exportFailed', null, '导出失败'), 'error', 3000);
            break;
    }
});

// ===================== 渲染 =====================
function T(key, params, fallback) { return App.t(key, params, fallback); }
function money(v) { return (v || 0).toLocaleString(App.getLocale ? App.getLocale() : 'zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
function esc(s) { return App.escapeHtml ? App.escapeHtml(String(s == null ? '' : s)) : String(s == null ? '' : s); }

function renderReport(data) {
    lastData = data;
    const st = data.Stats || {};
    const range = data.Range || {};
    const isToday = data.Granularity === 'hour';
    const tableOrders = Number(st.TableOrders != null ? st.TableOrders : (st.DineIn || 0));
    const quickOrders = Number(st.QuickOrders != null ? st.QuickOrders : (st.Takeaway || 0));
    const totalOrders = tableOrders + quickOrders;
    const tableRevenue = Number(st.TableRevenue || 0);
    const quickRevenue = Number(st.QuickRevenue || 0);
    const totalRevenue = tableRevenue + quickRevenue > 0.001
        ? tableRevenue + quickRevenue
        : Number(st.Revenue || 0);
    const activeRangeLabel = {
        today: T('cashier.report.today', null, '今日'),
        week: T('cashier.report.week', null, '本周'),
        month: T('cashier.report.month', null, '本月'),
        lastmonth: T('cashier.report.lastMonth', null, '上月'),
        custom: T('cashier.report.customRange', null, '自定义')
    }[currentRange] || range.Label || T('cashier.report.today', null, '今日');

    // 顶部区间
    document.getElementById('dateInfo').textContent = activeRangeLabel + '  ' + (range.Start || '') + ' ' +
        T('cashier.report.to', null, '至') + ' ' + (range.End || '');
    document.getElementById('topRangeBtn').textContent = activeRangeLabel;
    document.getElementById('granBtn').textContent = isToday
        ? T('cashier.report.hourly', null, '按小时')
        : T('cashier.report.daily', null, '按日');
    document.getElementById('trendSub').textContent = isToday
        ? T('cashier.report.trendToday', null, '今日 08:00 起每小时实收金额')
        : T('cashier.report.trendRange', { range: activeRangeLabel },
            activeRangeLabel + ' 按日实收金额');

    // ---- KPI：营业额 ----
    document.getElementById('statRevenue').textContent = money(totalRevenue);
    const revPrev = st.RevPrev || 0;
    const revWeek = st.RevPrevWeek;
    let revSub = '';
    if (isToday) {
        revSub = T('cashier.report.yesterday', null, '较昨日') + ' ' + cmpHtml(totalRevenue, revPrev, '%') +
            ' · ' + T('cashier.report.lastWeekday', null, '较上周同日') + ' ' +
            cmpHtml(totalRevenue, revWeek || 0, '%');
    } else {
        revSub = T('cashier.report.prevPeriod', null, '较上周期') + ' ' + cmpHtml(totalRevenue, revPrev, '%');
    }
    revSub += '<br>' + T('cashier.report.tableRevenue', { amount: '¥' + money(tableRevenue) },
        '桌台 ¥' + money(tableRevenue)) + ' · ' +
        T('cashier.report.quickRevenue', { amount: '¥' + money(quickRevenue) },
            '收银点餐 ¥' + money(quickRevenue));
    document.getElementById('statRevenueSub').innerHTML = revSub;

    // ---- KPI：订单数 ----
    document.getElementById('statOrders').textContent = totalOrders || st.Orders || 0;
    document.getElementById('statOrdersSub').innerHTML =
        T('cashier.report.tableOrders', { count: '<b>' + tableOrders + '</b>' },
            '桌台点餐 <b>' + tableOrders + '</b> 单') + ' · ' +
        T('cashier.report.quickOrders', { count: '<b>' + quickOrders + '</b>' },
            '收银点餐 <b>' + quickOrders + '</b> 单');

    // ---- KPI：客单价 ----
    document.getElementById('statAvg').textContent = (st.AvgPrice || 0).toFixed(2);
    document.getElementById('statAvgSub').innerHTML = T('cashier.report.prevPeriod', null, '较上周期') + ' ' +
        cmpAbsHtml(st.AvgPrice, st.AvgPrev || 0, '¥');

    // ---- KPI：翻台率 ----
    document.getElementById('statTurnover').textContent = (st.Turnover || 0).toFixed(1);
    let toSub = T('cashier.report.prevPeriod', null, '较上周期') + ' ' +
        cmpAbsHtml(st.Turnover, st.TurnoverPrev || 0, '');
    if (isToday) toSub += ' · <b>' + (st.LunchTurnover || 0).toFixed(1) + '</b>';
    document.getElementById('statTurnoverSub').innerHTML = toSub;

    // ---- 趋势图 ----
    renderRevenueChart(data.Hourly || [], isToday);

    // ---- 高峰脚注 ----
    const foot = document.getElementById('peakFooter');
    if (data.PeakText) { foot.textContent = data.PeakText; foot.hidden = false; }
    else foot.hidden = true;

    // ---- 支付构成 ----
    renderPaymentChart(data);

    // ---- TOP5 ----
    renderTopList(data.TopProducts || []);

    // 弹窗跨度提示
    updateSpan();
}

/** 同比涨跌 html（百分比）。上升绿 / 下降红（设计稿约定） */
function cmpHtml(cur, prev, unit) {
    if (!prev || prev <= 0) return '<b class="flat">—</b>';
    const pct = (cur - prev) / prev * 100;
    const cls = pct >= 0 ? 'up' : 'down';
    const arrow = pct >= 0 ? '↑' : '↓';
    return '<b class="' + cls + '">' + arrow + ' ' + Math.abs(pct).toFixed(1) + unit + '</b>';
}

/** 差值涨跌 html（¥ / 次） */
function cmpAbsHtml(cur, prev, unit) {
    const d = (cur || 0) - (prev || 0);
    if (Math.abs(d) < 0.005) return '<b class="flat">' + T('cashier.report.flat', null, '持平') + '</b>';
    const cls = d >= 0 ? 'up' : 'down';
    const arrow = d >= 0 ? '↑' : '↓';
    const val = unit === '¥' ? unit + Math.abs(d).toFixed(2) : Math.abs(d).toFixed(1);
    return '<b class="' + cls + '">' + arrow + ' ' + val + '</b>';
}

// 营业额趋势图
function renderRevenueChart(hourly, isToday) {
    const dom = document.getElementById('revenueChart');
    if (revenueChart) revenueChart.dispose();
    revenueChart = echarts.init(dom);

    const labels = hourly.map(h => h.Hour);
    const values = hourly.map(h => h.Amount);

    revenueChart.setOption({
        grid: { left: 50, right: 20, top: 30, bottom: 40 },
        tooltip: {
            trigger: 'axis',
            formatter: (params) => params[0].name + '  ¥' + money(params[0].value),
            backgroundColor: '#1a2332',
            textStyle: { color: '#fff' }
        },
        xAxis: {
            type: 'category',
            data: labels,
            axisLine: { lineStyle: { color: '#e8e8e8' } },
            axisLabel: { color: '#999' }
        },
        yAxis: {
            type: 'value',
            axisLine: { show: false },
            axisTick: { show: false },
            splitLine: { lineStyle: { color: '#f5f5f5' } },
            axisLabel: {
                color: '#999',
                formatter: (val) => val >= 1000 ? (val / 1000).toFixed(1) + 'k' : val
            }
        },
        series: [{
            type: 'line',
            data: values,
            smooth: true,
            symbolSize: 8,
            lineStyle: { color: '#1677ff', width: 3 },
            itemStyle: { color: '#1677ff' },
            areaStyle: {
                color: new echarts.graphic.LinearGradient(0, 0, 0, 1, [
                    { offset: 0, color: 'rgba(22,119,255,0.3)' },
                    { offset: 1, color: 'rgba(22,119,255,0.02)' }
                ])
            },
            markPoint: {
                data: [{ type: 'max', name: T('cashier.report.max', null, '最高') }],
                symbol: 'circle',
                symbolSize: 12,
                itemStyle: { color: '#ff7a00' },
                label: {
                    formatter: (p) => p.name + ' ¥' + money(p.value),
                    backgroundColor: '#1a2332',
                    color: '#fff',
                    padding: [6, 10],
                    borderRadius: 6,
                    offset: [0, -25]
                }
            }
        }]
    });
}

// 支付方式：Sales 画正向销售图，Refund 单独红色负数，Net 只做净额列表
function renderPaymentChart(data) {
    const dom = document.getElementById('paymentChart');
    if (paymentChart) paymentChart.dispose();
    paymentChart = echarts.init(dom);

    const sales = (data && (data.SalesPayments || data.Payments)) || {};
    const refunds = (data && data.RefundPayments) || {};
    const net = (data && (data.NetPayments || data.Payments)) || {};
    const fundModes = (data && data.RefundByFundMode) || {};
    const fundModeCounts = (data && data.RefundByFundModeCounts) || {};
    const labels = {
        scan: T('cashier.pay.payScan', null, '扫码支付'),
        card: T('cashier.pay.payCard', null, '银行卡'),
        cash: T('cashier.pay.payCash', null, '现金'),
        member: T('cashier.pay.member', null, '会员余额') + ' / ' + T('cashier.pay.payVoucher', null, '团购券'),
        group: T('cashier.pay.payVoucher', null, '团购券')
    };
    const colors = { scan: '#1677ff', card: '#10b981', cash: '#faad14', member: '#8b5cf6', group: '#ef4444' };
    const salesData = Object.keys(labels).map(k => ({ key: k, name: labels[k], value: Number(sales[k] || 0), color: colors[k] }))
        .filter(d => d.value > 0.004);
    const salesTotal = salesData.reduce((sum, d) => sum + d.value, 0);
    const netTotal = Object.keys(labels).reduce((sum, k) => sum + Number(net[k] || 0), 0);

    paymentChart.setOption({
        tooltip: { trigger: 'item', formatter: '{b}: ¥{c} ({d}%)' },
        series: [{
            type: 'pie',
            radius: ['60%', '85%'],
            avoidLabelOverlap: false,
            label: { show: false },
            data: salesData.map(d => ({ name: d.name, value: d.value, itemStyle: { color: d.color } }))
        }],
        graphic: [{
            type: 'text', left: 'center', top: '42%',
            style: { text: T('cashier.report.revenue', null, '营业额'), fontSize: 12, fill: '#999', textAlign: 'center' }
        }, {
            type: 'text', left: 'center', top: '52%',
            style: { text: money(salesTotal), fontSize: 20, fontWeight: 'bold', fill: '#333', textAlign: 'center' }
        }]
    });

    const legend = document.getElementById('paymentLegend');
    const moneySigned = (v) => (Number(v) < 0 ? '-¥' : '¥') + money(Math.abs(Number(v) || 0));
    const refundRows = Object.keys(labels).map(k => ({ key: k, name: labels[k], value: Number(refunds[k] || 0) }))
        .filter(x => Math.abs(x.value) > 0.004);
    const fundModeRows = [
        { key: 'cash', name: T('cashier.pay.payCash', null, '现金') },
        { key: 'member', name: T('boss.dashboard.payMember', null, '会员余额') },
        { key: 'origin', name: T('cashier.orders.originalRoute', null, '原路退回') }
    ].map(d => ({ ...d, value: Number(fundModes[d.key] || 0), count: Number(fundModeCounts[d.key] || 0) }))
        .filter(x => Math.abs(x.value) > 0.004 || x.count > 0);
    const fundModeTotal = fundModeRows.reduce((sum, d) => sum + d.value, 0);
    const netRows = Object.keys(labels).map(k => ({ key: k, name: labels[k], value: Number(net[k] || 0) }))
        .filter(x => Math.abs(x.value) > 0.004);
    if (!salesData.length && !refundRows.length && !fundModeRows.length && !netRows.length) {
        legend.innerHTML = '<div class="legend-empty">' +
            T('cashier.report.noPayments', null, '当前区间暂无收款流水') + '</div>';
        return;
    }
    let html = '';
    if (salesData.length) {
        html += '<div class="legend-section-title">' + esc(T('cashier.report.revenue', null, '营业额')) +
            ' · ¥' + money(salesTotal) + '</div>';
        html += salesData.map(d => `
            <div class="legend-item">
                <div class="legend-left">
                    <span class="legend-dot" style="background:${d.color}"></span>
                    <span>${esc(d.name)}</span>
                </div>
                <span class="legend-percent">${((d.value / salesTotal) * 100).toFixed(1)}%</span>
            </div>
        `).join('');
    }
    if (refundRows.length) {
        html += '<div class="legend-section-title refund-title">' + esc(T('cashier.report.refund', null, '退款')) + '</div>';
        html += refundRows.map(d => `
            <div class="legend-item legend-refund">
                <div class="legend-left"><span class="legend-dot" style="background:#dc2626"></span><span>${esc(d.name)}</span></div>
                <span class="legend-percent" style="color:#dc2626">${moneySigned(-Math.abs(d.value))}</span>
            </div>
        `).join('');
    }
    if (fundModeRows.length) {
        html += '<div class="legend-section-title refund-title fund-mode-title">' + esc(T('cashier.report.refundFundMode', null, '退款资金方式')) +
            ' · ' + moneySigned(-Math.abs(fundModeTotal)) + '</div>';
        html += fundModeRows.map(d => {
            const countText = d.count > 0 ? T('boss.recon.transactionCount', { count: d.count }, '{count} 笔') : '';
            return `
            <div class="legend-item legend-refund fund-mode-row">
                <div class="legend-left"><span class="legend-dot" style="background:#dc2626"></span><span>${esc(d.name)}</span></div>
                <span class="legend-percent" style="color:#dc2626">${moneySigned(-Math.abs(d.value))}${countText ? ' · ' + esc(countText) : ''}</span>
            </div>`;
        }).join('');
    }
    if (netRows.length) {
        html += '<div class="legend-section-title">' + esc(T('cashier.orders.netIncome', null, '净收入')) +
            ' · ' + moneySigned(netTotal) + '</div>';
        html += netRows.map(d => `
            <div class="legend-item">
                <div class="legend-left"><span class="legend-dot" style="background:#64748b"></span><span>${esc(d.name)}</span></div>
                <span class="legend-percent" style="color:${d.value < 0 ? '#dc2626' : '#0f172a'}">${moneySigned(d.value)}</span>
            </div>
        `).join('');
    }
    legend.innerHTML = html;
}

// TOP 5
function renderTopList(products) {
    const list = document.getElementById('topList');
    if (!products.length) {
        list.innerHTML = '<div class="legend-empty">' +
            T('cashier.report.noTop', null, '当前区间暂无菜品销量') + '</div>';
        return;
    }
    const max = products[0].qty || 1;
    list.innerHTML = products.map((p, i) => {
        const percent = (p.qty / max) * 100;
        const barClass = i === 0 ? 'orange' : 'blue';
        return `
            <div class="top-item">
                <span class="top-rank">${i + 1}</span>
                <span class="top-name">${esc(p.Name)}</span>
                <div class="top-bar-wrapper">
                    <div class="top-bar ${barClass}" style="width:${percent}%"></div>
                </div>
                <span class="top-qty">${esc(T('cashier.report.qtyUnit', { count: p.Qty }, p.Qty + ' 份'))}</span>
            </div>
        `;
    }).join('');
}

// ===================== 顶部区间切换 =====================
function switchRange(btn) {
    document.querySelectorAll('.top-actions .tab').forEach(t => t.classList.remove('active'));
    btn.classList.add('active');
    currentRange = btn.dataset.range;
    loadReport();
}

// ===================== 弹窗（设计稿65） =====================
window.openModal = function (mode) {
    // 同步当前生效区间到弹窗
    document.querySelectorAll('#rangeChips .chip').forEach(c => {
        c.classList.toggle('on', c.dataset.preset === (currentRange === 'custom' ? 'custom' : currentRange));
    });
    if (currentRange === 'custom' && customFrom) {
        document.getElementById('rpFrom').value = customFrom;
        document.getElementById('rpTo').value = customTo;
    }
    document.getElementById('rangeRow').hidden = currentRange !== 'custom';
    updateSpan();
    document.getElementById('rpMask').hidden = false;
};

window.closeModal = function () {
    document.getElementById('rpMask').hidden = true;
};

// 区间 chip 切换
document.querySelectorAll('#rangeChips .chip').forEach(c => {
    c.addEventListener('click', () => {
        if (c.disabled) return;
        document.querySelectorAll('#rangeChips .chip').forEach(x => x.classList.remove('on'));
        c.classList.add('on');
        document.getElementById('rangeRow').hidden = c.dataset.preset !== 'custom';
        updateSpan();
    });
});

// 对比维度单选（按分店禁用）
document.querySelectorAll('.cmp-card').forEach(card => {
    card.addEventListener('click', () => {
        if (card.classList.contains('disabled')) return;
        document.querySelectorAll('.cmp-card').forEach(x => {
            x.classList.remove('on');
            x.querySelector('b').textContent = x.querySelector('b').textContent.replace(/^◉/, '○');
        });
        card.classList.add('on');
        card.querySelector('b').textContent = card.querySelector('b').textContent.replace(/^○/, '◉');
    });
});

// 导出内容勾选联动卡片高亮
document.querySelectorAll('.exp-card input').forEach(ck => {
    ck.addEventListener('change', () => ck.closest('.exp-card').classList.toggle('on', ck.checked));
});

// 导出格式 tab
document.querySelectorAll('.fmt-tabs .fmt').forEach(f => {
    f.addEventListener('click', () => {
        if (f.disabled) return;
        document.querySelectorAll('.fmt-tabs .fmt').forEach(x => x.classList.remove('on'));
        f.classList.add('on');
    });
});

// 当前弹窗选中的区间
function modalRange() {
    const chip = document.querySelector('#rangeChips .chip.on');
    const preset = chip ? chip.dataset.preset : 'today';
    if (preset !== 'custom') return { range: preset };
    return {
        range: 'custom',
        from: document.getElementById('rpFrom').value,
        to: document.getElementById('rpTo').value
    };
}

function updateSpan() {
    const r = modalRange();
    let days = 1;
    if (r.range === 'custom' && r.from && r.to) {
        days = Math.max(1, Math.round((new Date(r.to) - new Date(r.from)) / 86400000) + 1);
    } else if (r.range === 'week') days = 7;
    else if (r.range === 'month' || r.range === 'lastmonth') days = 30;
    const names = {
        today: T('cashier.report.today', null, '今日'),
        week: T('cashier.report.week', null, '本周'),
        month: T('cashier.report.month', null, '本月'),
        lastmonth: T('cashier.report.lastMonth', null, '上月'),
        custom: T('cashier.report.customRange', null, '自定义')
    };
    document.getElementById('rpSpan').textContent = T('cashier.report.span', {
        period: names[r.range] || '',
        days: days
    }, (names[r.range] || '') + ' · 区间跨度 ' + days + ' 天');
}

// 重算（弹窗内应用自定义区间并查询）
window.recalcRange = function () {
    applyRange(true);
};

// 应用区间：页面重查 + 顶部 tab 同步
window.applyRange = function (keepOpen) {
    const r = modalRange();
    if (r.range === 'custom' && (!r.from || !r.to)) {
        App.toast(T('cashier.report.selectDates', null, '请选择起止日期'), 'error');
        return;
    }
    currentRange = r.range;
    if (r.range === 'custom') { customFrom = r.from; customTo = r.to; }

    // 顶部 tab 高亮同步
    document.querySelectorAll('.top-actions .tab').forEach(t => {
        t.classList.toggle('active', t.dataset.range === r.range);
    });

    loadReport();
    if (keepOpen !== true) closeModal();
    else App.toast(T('cashier.report.rangeApplied', null, '区间已应用'), 'success');
};

// 确定导出
window.doExport = function () {
    const sections = [];
    if (document.getElementById('ckSummary').checked) sections.push('summary');
    if (document.getElementById('ckDetail').checked) sections.push('detail');
    if (document.getElementById('ckTop').checked) sections.push('top');
    if (document.getElementById('ckPay').checked) sections.push('pay');
    if (!sections.length) {
        App.toast(T('cashier.report.selectSection', null, '请至少勾选一项导出内容'), 'error');
        return;
    }
    const r = modalRange();
    if (r.range === 'custom' && (!r.from || !r.to)) {
        App.toast(T('cashier.report.selectDates', null, '请选择起止日期'), 'error');
        return;
    }
    r.sections = sections;
    App.toast(T('cashier.report.exporting', null, '正在导出…'));
    App.post({ action: 'reportExport', data: r });
};

// CSV 组装（分节，BOM 由 C# 加）
function exportCsv(data) {
    const rows = (data && data.rows) || {};
    const rng = (data && data.range) || {};
    const lines = [];
    const q = (v) => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';

    lines.push(q(T('cashier.report.csvTitle', null, '立收富 · 营业报表导出')));
    lines.push(q(T('cashier.report.csvRange', { from: rng.from || '', to: rng.to || '' },
        '统计区间：' + (rng.from || '') + ' 至 ' + (rng.to || ''))));

    if (rows.summary) {
        lines.push('');
        lines.push(q(T('cashier.report.csvSummary', null, '一、营业额汇总（按日）')));
        lines.push([q(T('cashier.report.csvDate', null, '日期')), q(T('cashier.report.csvOrders', null, '订单数')),
            q(T('cashier.report.csvActual', null, '实收金额'))].join(','));
        let sTotal = 0, oTotal = 0;
        rows.summary.forEach(r => {
            sTotal += parseFloat(r.revenue) || 0;
            oTotal += parseInt(r.orders) || 0;
            lines.push([q(r.d), q(r.orders), q(r.revenue)].join(','));
        });
        lines.push([q(T('cashier.report.csvTotal', null, '合计')), q(oTotal), q(sTotal.toFixed(2))].join(','));
    }
    if (rows.detail) {
        lines.push('');
        lines.push(q(T('cashier.report.csvDetail', null, '二、订单明细（逐单流水）')));
        lines.push([
            T('cashier.report.csvOrderTime', null, '下单时间'),
            T('cashier.report.csvOrderNo', null, '订单号'),
            T('cashier.report.csvTable', null, '桌台'),
            T('cashier.report.csvStatus', null, '状态'),
            T('cashier.report.csvPayment', null, '支付方式'),
            T('cashier.report.csvCashier', null, '收银员'),
            T('cashier.report.csvReceived', null, '实收'),
            T('cashier.report.csvRefund', null, '已退金额')
        ].map(q).join(','));
        rows.detail.forEach(r => {
            lines.push([q(r.t), q(r.no), q(r.tbl), q(r.st), q(r.pm), q(r.cashier), q(r.received), q(r.refund || 0)].join(','));
        });
    }
    if (rows.top) {
        lines.push('');
        lines.push(q(T('cashier.report.csvTop', null, '三、菜品销量排行（TOP50）')));
        lines.push([q(T('cashier.report.csvRank', null, '排名')), q(T('cashier.report.csvDish', null, '菜品')),
            q(T('cashier.report.csvQty', null, '销量（份）')), q(T('cashier.report.csvAmount', null, '销售额'))].join(','));
        rows.top.forEach((r, i) => lines.push([q(i + 1), q(r.name), q(r.qty), q(r.amt)].join(',')));
    }
    if (rows.pay) {
        lines.push('');
        lines.push(q(T('cashier.report.csvPay', null, '四、支付方式构成')));
        lines.push([q(T('cashier.report.csvPayMethod', null, '支付方式')), q(T('cashier.report.csvCount', null, '笔数')),
            q(T('cashier.report.csvActual', null, '实收金额'))].join(','));
        rows.pay.forEach(r => lines.push([q(r.m), q(r.cnt), q(r.amt)].join(',')));
    }

    const name = T('cashier.report.csvFileName', { from: rng.from || '', to: rng.to || '' },
        '营业报表 ' + (rng.from || '') + '~' + (rng.to || ''));
    App.post({ action: 'exportCsv', data: { name: name, csv: lines.join('\r\n') } });
}

// 返回
function goBack() { App.back(); }
