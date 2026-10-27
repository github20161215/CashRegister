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
            else App.toast(message || '报表加载失败', 'error');
            break;
        case 'reportExportResult':
            if (ok) exportCsv(data);
            else App.toast(message || '导出失败', 'error');
            break;
        case 'exportCsvResult':
            if (ok) App.toast('已导出，文件位置见弹出的文件夹', 'success', 4000);
            else App.toast(message || '导出失败', 'error', 3000);
            break;
    }
});

// ===================== 渲染 =====================
function money(v) { return (v || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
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

    // 顶部区间
    document.getElementById('dateInfo').textContent = (range.Label || '') + '  ' + (range.Start || '') + ' 至 ' + (range.End || '');
    document.getElementById('topRangeBtn').textContent = range.Label || '今日';
    document.getElementById('granBtn').textContent = isToday ? '按小时' : '按日';
    document.getElementById('trendSub').textContent = isToday
        ? '今日 08:00 起每小时实收金额'
        : (range.Label || '') + ' 按日实收金额';

    // ---- KPI：营业额 ----
    document.getElementById('statRevenue').textContent = money(totalRevenue);
    const revPrev = st.RevPrev || 0;
    const revWeek = st.RevPrevWeek;
    let revSub = '';
    if (isToday) {
        revSub = '较昨日 ' + cmpHtml(totalRevenue, revPrev, '%') + ' · 较上周同日 ' + cmpHtml(totalRevenue, revWeek || 0, '%');
    } else {
        revSub = '较上周期 ' + cmpHtml(totalRevenue, revPrev, '%');
    }
    revSub += '<br>桌台 ¥' + money(tableRevenue) + ' · 收银点餐 ¥' + money(quickRevenue);
    document.getElementById('statRevenueSub').innerHTML = revSub;

    // ---- KPI：订单数 ----
    document.getElementById('statOrders').textContent = totalOrders || st.Orders || 0;
    document.getElementById('statOrdersSub').innerHTML = '桌台点餐 <b>' + tableOrders +
        '</b> 单 · 收银点餐 <b>' + quickOrders + '</b> 单';

    // ---- KPI：客单价 ----
    document.getElementById('statAvg').textContent = (st.AvgPrice || 0).toFixed(2);
    document.getElementById('statAvgSub').innerHTML = '较上周期 ' + cmpAbsHtml(st.AvgPrice, st.AvgPrev || 0, '¥');

    // ---- KPI：翻台率 ----
    document.getElementById('statTurnover').textContent = (st.Turnover || 0).toFixed(1);
    let toSub = '较上周期 ' + cmpAbsHtml(st.Turnover, st.TurnoverPrev || 0, '');
    if (isToday) toSub += ' · 午市 <b>' + (st.LunchTurnover || 0).toFixed(1) + '</b>';
    document.getElementById('statTurnoverSub').innerHTML = toSub;

    // ---- 趋势图 ----
    renderRevenueChart(data.Hourly || [], isToday);

    // ---- 高峰脚注 ----
    const foot = document.getElementById('peakFooter');
    if (data.PeakText) { foot.textContent = data.PeakText; foot.hidden = false; }
    else foot.hidden = true;

    // ---- 支付构成 ----
    renderPaymentChart(data.Payments || {});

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
    if (Math.abs(d) < 0.005) return '<b class="flat">持平</b>';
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
                data: [{ type: 'max', name: '最高' }],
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

// 支付方式占比
function renderPaymentChart(payments) {
    const dom = document.getElementById('paymentChart');
    if (paymentChart) paymentChart.dispose();
    paymentChart = echarts.init(dom);

    const data = [
        { name: '扫码支付', value: payments.scan || 0, color: '#1677ff' },
        { name: '银行卡', value: payments.card || 0, color: '#10b981' },
        { name: '现金', value: payments.cash || 0, color: '#faad14' },
        { name: '会员 / 团购券', value: (payments.member || 0) + (payments.group || 0), color: '#8b5cf6' }
    ].filter(d => d.value > 0.004);

    const total = data.reduce((sum, d) => sum + d.value, 0);

    paymentChart.setOption({
        tooltip: { trigger: 'item', formatter: '{b}: ¥{c} ({d}%)' },
        series: [{
            type: 'pie',
            radius: ['60%', '85%'],
            avoidLabelOverlap: false,
            label: { show: false },
            data: data.map(d => ({ name: d.name, value: d.value, itemStyle: { color: d.color } }))
        }],
        graphic: [{
            type: 'text', left: 'center', top: '42%',
            style: { text: '实收合计', fontSize: 12, fill: '#999', textAlign: 'center' }
        }, {
            type: 'text', left: 'center', top: '52%',
            style: { text: money(total), fontSize: 20, fontWeight: 'bold', fill: '#333', textAlign: 'center' }
        }]
    });

    // 图例
    const legend = document.getElementById('paymentLegend');
    if (!data.length) {
        legend.innerHTML = '<div class="legend-empty">当前区间暂无收款流水</div>';
        return;
    }
    legend.innerHTML = data.map(d => `
        <div class="legend-item">
            <div class="legend-left">
                <span class="legend-dot" style="background:${d.color}"></span>
                <span>${esc(d.name)}</span>
            </div>
            <span class="legend-percent">${((d.value / total) * 100).toFixed(1)}%</span>
        </div>
    `).join('');
}

// TOP 5
function renderTopList(products) {
    const list = document.getElementById('topList');
    if (!products.length) {
        list.innerHTML = '<div class="legend-empty">当前区间暂无菜品销量</div>';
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
                <span class="top-qty">${p.Qty} 份</span>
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
    const names = { today: '今日', week: '本周', month: '本月', lastmonth: '上月', custom: '自定义' };
    document.getElementById('rpSpan').textContent = (names[r.range] || '') + ' · 区间跨度 ' + days + ' 天';
}

// 重算（弹窗内应用自定义区间并查询）
window.recalcRange = function () {
    applyRange(true);
};

// 应用区间：页面重查 + 顶部 tab 同步
window.applyRange = function (keepOpen) {
    const r = modalRange();
    if (r.range === 'custom' && (!r.from || !r.to)) {
        App.toast('请选择起止日期', 'error');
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
    else App.toast('区间已应用', 'success');
};

// 确定导出
window.doExport = function () {
    const sections = [];
    if (document.getElementById('ckSummary').checked) sections.push('summary');
    if (document.getElementById('ckDetail').checked) sections.push('detail');
    if (document.getElementById('ckTop').checked) sections.push('top');
    if (document.getElementById('ckPay').checked) sections.push('pay');
    if (!sections.length) {
        App.toast('请至少勾选一项导出内容', 'error');
        return;
    }
    const r = modalRange();
    if (r.range === 'custom' && (!r.from || !r.to)) {
        App.toast('请选择起止日期', 'error');
        return;
    }
    r.sections = sections;
    App.toast('正在导出…');
    App.post({ action: 'reportExport', data: r });
};

// CSV 组装（分节，BOM 由 C# 加）
function exportCsv(data) {
    const rows = (data && data.rows) || {};
    const rng = (data && data.range) || {};
    const lines = [];
    const q = (v) => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';

    lines.push(q('立收富 · 营业报表导出'));
    lines.push(q('统计区间：' + (rng.from || '') + ' 至 ' + (rng.to || '') + '（口径：实收=收款额−找零+储值抵扣，锚定收款时间；已退单不计营业额）'));

    if (rows.summary) {
        lines.push('');
        lines.push(q('一、营业额汇总（按日）'));
        lines.push([q('日期'), q('订单数'), q('实收金额')].join(','));
        let sTotal = 0, oTotal = 0;
        rows.summary.forEach(r => {
            sTotal += parseFloat(r.revenue) || 0;
            oTotal += parseInt(r.orders) || 0;
            lines.push([q(r.d), q(r.orders), q(r.revenue)].join(','));
        });
        lines.push([q('合计'), q(oTotal), q(sTotal.toFixed(2))].join(','));
    }
    if (rows.detail) {
        lines.push('');
        lines.push(q('二、订单明细（逐单流水）'));
        lines.push([q('下单时间'), q('订单号'), q('桌台'), q('状态'), q('支付方式'), q('收银员'), q('实收'), q('已退金额')].join(','));
        rows.detail.forEach(r => {
            lines.push([q(r.t), q(r.no), q(r.tbl), q(r.st), q(r.pm), q(r.cashier), q(r.received), q(r.refund || 0)].join(','));
        });
    }
    if (rows.top) {
        lines.push('');
        lines.push(q('三、菜品销量排行（TOP50）'));
        lines.push([q('排名'), q('菜品'), q('销量（份）'), q('销售额')].join(','));
        rows.top.forEach((r, i) => lines.push([q(i + 1), q(r.name), q(r.qty), q(r.amt)].join(',')));
    }
    if (rows.pay) {
        lines.push('');
        lines.push(q('四、支付方式构成'));
        lines.push([q('支付方式'), q('笔数'), q('实收金额')].join(','));
        rows.pay.forEach(r => lines.push([q(r.m), q(r.cnt), q(r.amt)].join(',')));
    }

    const name = '营业报表 ' + (rng.from || '') + '~' + (rng.to || '');
    App.post({ action: 'exportCsv', data: { name: name, csv: lines.join('\r\n') } });
}

// 返回
function goBack() { App.back(); }
