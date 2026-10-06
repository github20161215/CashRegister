<template>
  <view class="sales-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">营业额明细</text>
      <view class="nav-right">
        <lsf-icon name="doc" :size="20" />
      </view>
    </view>

    <!-- 区间 tab -->
    <view class="range-tabs">
      <view
        v-for="t in rangeTabs" :key="t.key"
        class="range-tab" :class="{ active: range === t.key }"
        @click="switchRange(t.key)"
      >
        <text>{{ t.name }}</text>
      </view>
    </view>

    <!-- 自定义日期选择 -->
    <view class="custom-range" v-if="range === 'custom'">
      <picker mode="date" :value="dateFrom" @change="e => dateFrom = e.detail.value">
        <view class="date-box"><text>{{ dateFrom || '开始日期' }}</text></view>
      </picker>
      <text class="date-sep">至</text>
      <picker mode="date" :value="dateTo" @change="e => dateTo = e.detail.value">
        <view class="date-box"><text>{{ dateTo || '结束日期' }}</text></view>
      </picker>
      <view class="date-ok" @click="loadData"><text>查询</text></view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 营业额深色卡 -->
      <view class="rev-card">
        <view class="rev-glow"></view>
        <text class="rev-label">{{ revLabel }}营业额（元）</text>
        <view class="rev-amount">
          <text class="rmb">¥</text>
          <text class="num">{{ fmtMain(d.Revenue) }}</text>
        </view>
        <view class="rev-cmp">
          <template v-if="d.Growth !== null">
            <text class="cmp-label">较上期</text>
            <text class="cmp-val" :class="d.Growth >= 0 ? 'up' : 'down'">
              {{ d.Growth >= 0 ? '↑' : '↓' }} {{ Math.abs(d.Growth).toFixed(1) }}%
            </text>
          </template>
          <text class="cmp-label" v-else>上期无数据</text>
          <text class="cmp-recv">实收 ¥{{ fmtMain(d.Received) }}</text>
        </view>
      </view>

      <!-- 三统计卡 -->
      <view class="stat-row">
        <view class="stat-card">
          <text class="v">{{ d.Orders }}</text>
          <text class="l">订单数</text>
        </view>
        <view class="stat-card">
          <text class="v">{{ d.AvgPrice }}</text>
          <text class="l">客单价</text>
        </view>
        <view class="stat-card">
          <text class="v">{{ d.AvgDishes }}</text>
          <text class="l">单均菜品</text>
        </view>
      </view>

      <!-- 支付方式构成 -->
      <view class="card">
        <text class="card-title">支付方式构成</text>
        <view class="pay-bar" v-if="payTotal > 0">
          <view
            v-for="(seg, i) in paySegs" :key="i"
            class="pay-seg" :style="{ width: seg.pct + '%', background: seg.color }"
          ></view>
        </view>
        <view class="pay-bar" v-else><view class="pay-seg" style="width:100%;background:#E2E8F0"></view></view>
        <view class="pay-legend">
          <view class="pl-item" v-for="(seg, i) in payLegend" :key="i">
            <view class="dot" :style="{ background: seg.color }"></view>
            <text class="pl-name">{{ seg.name }}</text>
            <text class="pl-pct">{{ seg.pctLabel }}</text>
          </view>
        </view>
      </view>

      <!-- 分布图 -->
      <view class="card">
        <text class="card-title">{{ d.DistLabel || '时段分布' }}</text>
        <view class="chart">
          <view class="bar-item" v-for="(b, i) in distBars" :key="i">
            <view class="bar-wrap">
              <view class="bar" :class="{ hot: b.hot }" :style="{ height: b.h + 'px' }"></view>
            </view>
            <text class="bar-label">{{ b.label }}</text>
          </view>
        </view>
      </view>

      <view class="bottom-pad"></view>
    </scroll-view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

const PAY_COLORS = {
  scan:   { name: '扫码支付', color: '#2563EB' },
  member: { name: '会员余额', color: '#F59E0B' },
  cash:   { name: '现金',     color: '#CBD5E1' },
  card:   { name: '银行卡',   color: '#10B981' },
  group:  { name: '团购券',   color: '#EF4444' }
}

export default {
  data() {
    return {
      range: 'today',
      rangeTabs: [
        { key: 'today', name: '今日' },
        { key: 'week', name: '本周' },
        { key: 'month', name: '本月' },
        { key: 'custom', name: '自定义' }
      ],
      dateFrom: '',
      dateTo: '',
      d: {
        Revenue: 0, Received: 0, Growth: null, Orders: 0,
        AvgPrice: 0, AvgDishes: 0, Payments: {}, DistLabel: '时段分布', Dist: []
      }
    }
  },
  computed: {
    revLabel() {
      const m = { today: '今日', week: '近7天', month: '本月' }
      return m[this.range] || '所选区间'
    },
    payTotal() {
      const p = this.d.Payments || {}
      return (p.scan || 0) + (p.cash || 0) + (p.card || 0) + (p.member || 0) + (p.group || 0)
    },
    paySegs() {
      return this.payLegend.filter(s => s.pct > 0)
    },
    payLegend() {
      const p = this.d.Payments || {}
      const total = this.payTotal
      return Object.keys(PAY_COLORS).map(k => {
        const v = p[k] || 0
        const pct = total > 0 ? Math.round(v / total * 100) : 0
        return {
          key: k,
          name: PAY_COLORS[k].name,
          color: PAY_COLORS[k].color,
          pct,
          pctLabel: total > 0 ? (v > 0 ? pct + '%' : '0%') : '—'
        }
      })
    },
    distBars() {
      const list = this.d.Dist || []
      const max = Math.max(...list.map(x => x.Amount), 0.0001)
      return list.map((x, i) => ({
        label: (x.Label || '').replace('时', ''),
        h: Math.max(6, Math.round(x.Amount / max * 110)),
        hot: x.Amount > 0 && x.Amount === Math.max(...list.map(y => y.Amount))
      }))
    }
  },
  onLoad() {
    this.loadData()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/dashboard/dashboard') },
    switchRange(k) {
      if (this.range === k && k !== 'custom') return
      this.range = k
      if (k !== 'custom') this.loadData()
    },
    fmtMain(n) {
      return Number(n || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    },
    async loadData() {
      const p = { range: this.range }
      if (this.range === 'custom') {
        if (!this.dateFrom || !this.dateTo) {
          return uni.showToast({ title: '请选择起止日期', icon: 'none' })
        }
        p.dateFrom = this.dateFrom
        p.dateTo = this.dateTo
      }
      try {
        const res = await boss.salesDetail(p)
        this.d = res || {}
      } catch (e) { /* request 层已 toast */ }
    }
  }
}
</script>

<style lang="scss" scoped>
.sales-page {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: #F1F5F9;
}

/* ===== 顶部导航 ===== */
.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 16px 12px;
  background: #fff;
  .nav-back { width: 34px; height: 34px; display: flex; align-items: center; }
  .nav-title { flex: 1; font-size: 17px; font-weight: 600; color: #0F172A; }
  .nav-right { width: 34px; height: 34px; display: flex; align-items: center; justify-content: flex-end; color: #64748B; }
}

/* ===== 区间 tab ===== */
.range-tabs {
  display: flex;
  margin: 12px 16px 0;
  background: #E2E8F0;
  border-radius: 12px;
  padding: 3px;
  .range-tab {
    flex: 1;
    text-align: center;
    padding: 9px 0;
    font-size: 14px;
    color: #475569;
    border-radius: 10px;
    &.active { background: #fff; color: #0F172A; font-weight: 600; box-shadow: 0 1px 4px rgba(15, 23, 42, .08); }
  }
}

.custom-range {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 10px 16px 0;
  .date-box {
    flex: 1;
    background: #fff;
    border-radius: 10px;
    padding: 9px 12px;
    font-size: 13px;
    color: #0F172A;
    text-align: center;
  }
  .date-sep { color: #94A3B8; font-size: 13px; }
  .date-ok {
    background: #2563EB;
    color: #fff;
    border-radius: 10px;
    padding: 9px 16px;
    font-size: 13px;
    font-weight: 500;
  }
}

.body { flex: 1; height: 0; }

/* ===== 深色营业额卡 ===== */
.rev-card {
  position: relative;
  margin: 14px 16px 0;
  padding: 20px;
  border-radius: 18px;
  background: linear-gradient(118deg, #0B1739 0%, #10214D 55%, #142A66 100%);
  overflow: hidden;
}
.rev-glow {
  position: absolute;
  right: -46px; top: -46px;
  width: 130px; height: 130px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(37, 99, 235, .55) 0%, rgba(37, 99, 235, 0) 70%);
}
.rev-label { font-size: 13px; color: #94A3B8; }
.rev-amount {
  display: flex; align-items: baseline; gap: 4px;
  margin-top: 8px;
  .rmb { font-size: 20px; font-weight: 600; color: #fff; }
  .num { font-size: 38px; font-weight: 700; color: #fff; letter-spacing: .5px; }
}
.rev-cmp {
  display: flex; align-items: center; gap: 8px;
  margin-top: 10px;
  .cmp-label { font-size: 13px; color: #94A3B8; }
  .cmp-val {
    font-size: 13px; font-weight: 600;
    &.up { color: #34D399; }
    &.down { color: #F87171; }
  }
  .cmp-recv { margin-left: auto; font-size: 13px; color: #CBD5E1; }
}

/* ===== 三统计卡 ===== */
.stat-row {
  display: flex; gap: 10px;
  margin: 12px 16px 0;
  .stat-card {
    flex: 1;
    background: #fff;
    border-radius: 14px;
    padding: 14px 16px;
    .v { display: block; font-size: 22px; font-weight: 700; color: #0F172A; }
    .l { display: block; margin-top: 4px; font-size: 12px; color: #94A3B8; }
  }
}

/* ===== 通用卡片 ===== */
.card {
  margin: 12px 16px 0;
  background: #fff;
  border-radius: 14px;
  padding: 16px;
  .card-title { display: block; font-size: 15px; font-weight: 600; color: #0F172A; margin-bottom: 14px; }
}

/* ===== 支付构成 ===== */
.pay-bar {
  display: flex;
  height: 10px;
  border-radius: 5px;
  overflow: hidden;
  background: #F1F5F9;
}
.pay-legend {
  display: flex;
  flex-wrap: wrap;
  margin-top: 14px;
  .pl-item {
    width: 50%;
    display: flex; align-items: center; gap: 7px;
    padding: 5px 0;
    .dot { width: 9px; height: 9px; border-radius: 3px; }
    .pl-name { font-size: 13px; color: #475569; }
    .pl-pct { margin-left: auto; font-size: 13px; font-weight: 600; color: #0F172A; }
  }
}

/* ===== 柱状图 ===== */
.chart {
  display: flex;
  align-items: flex-end;
  gap: 6px;
  height: 150px;
  padding-top: 6px;
  .bar-item {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    height: 100%;
    .bar-wrap {
      flex: 1;
      display: flex;
      align-items: flex-end;
      width: 100%;
    }
    .bar {
      width: 100%;
      max-width: 22px;
      margin: 0 auto;
      border-radius: 6px 6px 3px 3px;
      background: #DBEAFE;
      &.hot { background: #2563EB; }
    }
    .bar-label { margin-top: 6px; font-size: 10px; color: #94A3B8; }
  }
}

.bottom-pad { height: calc(env(safe-area-inset-bottom) + 24px); }
</style>
