<template>
  <view class="sales-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.sales.title') }}</text>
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
        <text>{{ $t('boss.sales.' + t.nameKey) }}</text>
      </view>
    </view>

    <!-- 自定义日期选择 -->
    <view class="custom-range" v-if="range === 'custom'">
      <picker mode="date" :value="dateFrom" @change="e => dateFrom = e.detail.value">
        <view class="date-box"><text>{{ dateFrom || $t('boss.sales.startDate') }}</text></view>
      </picker>
      <text class="date-sep">{{ $t('boss.sales.to') }}</text>
      <picker mode="date" :value="dateTo" @change="e => dateTo = e.detail.value">
        <view class="date-box"><text>{{ dateTo || $t('boss.sales.endDate') }}</text></view>
      </picker>
      <view class="date-ok" @click="loadData"><text>{{ $t('boss.sales.query') }}</text></view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 营业额深色卡 -->
      <view class="rev-card">
        <view class="rev-glow"></view>
        <text class="rev-label">{{ $t('boss.sales.revenue', { range: revLabel }) }}</text>
        <view class="rev-amount">
          <text class="rmb">¥</text>
          <text class="num">{{ fmtMain(d.Revenue) }}</text>
        </view>
        <view class="rev-cmp">
          <template v-if="d.Growth !== null">
            <text class="cmp-label">{{ $t('boss.sales.comparePrevious') }}</text>
            <text class="cmp-val" :class="d.Growth >= 0 ? 'up' : 'down'">
              {{ d.Growth >= 0 ? '↑' : '↓' }} {{ Math.abs(d.Growth).toFixed(1) }}%
            </text>
          </template>
          <text class="cmp-label" v-else>{{ $t('boss.sales.noPrevious') }}</text>
          <text class="cmp-recv">{{ $t('boss.sales.received', { amount: fmtMain(d.Received) }) }}</text>
        </view>
      </view>

      <!-- 三统计卡 -->
      <view class="stat-row">
        <view class="stat-card">
          <text class="v">{{ d.Orders }}</text>
          <text class="l">{{ $t('boss.sales.orders') }}</text>
        </view>
        <view class="stat-card">
          <text class="v">{{ d.AvgPrice }}</text>
          <text class="l">{{ $t('boss.sales.avgPrice') }}</text>
        </view>
        <view class="stat-card">
          <text class="v">{{ d.AvgDishes }}</text>
          <text class="l">{{ $t('boss.sales.avgDishes') }}</text>
        </view>
      </view>

      <!-- 支付方式构成 -->
      <view class="card">
        <text class="card-title">{{ $t('boss.sales.paymentMix') }}</text>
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
            <text class="pl-name">{{ $t('boss.sales.' + seg.nameKey) }}</text>
            <text class="pl-pct">{{ seg.pctLabel }}</text>
          </view>
        </view>
        <view class="pay-refund" v-if="refundList.length">
          <text class="pay-section-title refund-title">{{ $t('boss.recon.refund') }}</text>
          <view class="pl-item refund" v-for="(seg, i) in refundList" :key="'rf-' + i">
            <view class="dot" style="background:#DC2626"></view>
            <text class="pl-name">{{ $t('boss.sales.' + seg.nameKey) }}</text>
            <text class="pl-pct refund-amt">-¥{{ fmtMain(seg.amount) }}</text>
          </view>
        </view>
        <view class="pay-refund pay-fund-mode" v-if="fundModeList.length">
          <text class="pay-section-title refund-title">{{ $t('cashier.report.refundFundMode') }} {{ fmtSigned(-Math.abs(fundModeTotal)) }}</text>
          <view class="pl-item refund" v-for="p in fundModeList" :key="'fm-' + p.key">
            <view class="dot" style="background:#DC2626"></view>
            <text class="pl-name">{{ $t(p.labelKey) }}</text>
            <text class="pl-pct refund-amt">{{ fmtSigned(-Math.abs(p.amount)) }}{{ p.count ? ' · ' + $t('boss.recon.transactionCount', { count: p.count }) : '' }}</text>
          </view>
        </view>
        <view class="pay-net" v-if="netList.length">
          <text class="pay-section-title">{{ $t('cashier.orders.netIncome') }} {{ fmtSigned(netTotal) }}</text>
          <view class="pl-item" v-for="(seg, i) in netList" :key="'net-' + i">
            <view class="dot" style="background:#64748B"></view>
            <text class="pl-name">{{ $t('boss.sales.' + seg.nameKey) }}</text>
            <text class="pl-pct" :class="{ 'refund-amt': seg.amount < 0 }">{{ fmtSigned(seg.amount) }}</text>
          </view>
        </view>
      </view>

      <!-- 分布图 -->
      <view class="card">
        <text class="card-title">{{ distLabel }}</text>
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
  scan:   { nameKey: 'payScan', color: '#2563EB' },
  member: { nameKey: 'payMember', color: '#F59E0B' },
  cash:   { nameKey: 'payCash', color: '#CBD5E1' },
  card:   { nameKey: 'payCard', color: '#10B981' },
  group:  { nameKey: 'payGroup', color: '#EF4444' }
}

export default {
  data() {
    return {
      range: 'today',
      rangeTabs: [
        { key: 'today', nameKey: 'today' },
        { key: 'week', nameKey: 'week' },
        { key: 'month', nameKey: 'month' },
        { key: 'custom', nameKey: 'custom' }
      ],
      dateFrom: '',
      dateTo: '',
      d: {
        Revenue: 0, Received: 0, Growth: null, Orders: 0,
        AvgPrice: 0, AvgDishes: 0, Payments: {}, SalesPayments: {}, RefundPayments: {}, NetPayments: {},
        RefundByFundMode: {}, RefundByFundModeCounts: {}, DistLabel: '', Dist: []
      }
    }
  },
  computed: {
    revLabel() {
      if (this.range === 'today') return this.$t('boss.sales.today')
      if (this.range === 'week') return this.$t('boss.sales.rangeWeek')
      if (this.range === 'month') return this.$t('boss.sales.month')
      return this.$t('boss.sales.rangeCustom')
    },
    distLabel() {
      const label = this.d.DistLabel || ''
      return label && label !== '时段分布' ? label : this.$t('boss.sales.distDefault')
    },
    payTotal() {
      const p = this.salesPayments
      return (p.scan || 0) + (p.cash || 0) + (p.card || 0) + (p.member || 0) + (p.group || 0)
    },
    salesPayments() {
      return this.d.SalesPayments || this.d.Payments || {}
    },
    refundPayments() {
      return this.d.RefundPayments || {}
    },
    netPayments() {
      return this.d.NetPayments || this.d.Payments || {}
    },
    paySegs() {
      return this.payLegend.filter(s => s.pct > 0)
    },
    payLegend() {
      const p = this.salesPayments
      const total = this.payTotal
      return Object.keys(PAY_COLORS).map(k => {
        const v = p[k] || 0
        const pct = total > 0 ? Math.round(v / total * 100) : 0
        return {
          key: k,
          nameKey: PAY_COLORS[k].nameKey,
          color: PAY_COLORS[k].color,
          pct,
          pctLabel: total > 0 ? (v > 0 ? pct + '%' : '0%') : '—'
        }
      })
    },
    refundList() {
      return Object.keys(PAY_COLORS).map(k => ({
        key: k, nameKey: PAY_COLORS[k].nameKey, amount: Number(this.refundPayments[k] || 0)
      })).filter(x => Math.abs(x.amount) > 0.004)
    },
    refundByFundMode() {
      return this.d.RefundByFundMode || {}
    },
    refundByFundModeCounts() {
      return this.d.RefundByFundModeCounts || {}
    },
    fundModeList() {
      return [
        { key: 'cash', labelKey: 'boss.sales.payCash' },
        { key: 'member', labelKey: 'boss.sales.payMember' },
        { key: 'origin', labelKey: 'cashier.orders.originalRoute' }
      ].map(m => ({
        ...m,
        amount: Number(this.refundByFundMode[m.key] || 0),
        count: Number(this.refundByFundModeCounts[m.key] || 0)
      })).filter(m => Math.abs(m.amount) > 0.004 || m.count > 0)
    },
    fundModeTotal() {
      return this.fundModeList.reduce((s, m) => s + Number(m.amount || 0), 0)
    },
    netList() {
      return Object.keys(PAY_COLORS).map(k => ({
        key: k, nameKey: PAY_COLORS[k].nameKey, amount: Number(this.netPayments[k] || 0)
      })).filter(x => Math.abs(x.amount) > 0.004)
    },
    netTotal() {
      return this.netList.reduce((s, x) => s + Number(x.amount || 0), 0)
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
      return Number(n || 0).toLocaleString(this.$i18n.locale || 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    },
    fmtSigned(n) {
      const v = Number(n || 0)
      return (v < 0 ? '-¥' : '¥') + this.fmtMain(Math.abs(v))
    },
    async loadData() {
      const p = { range: this.range }
      if (this.range === 'custom') {
        if (!this.dateFrom || !this.dateTo) {
          return uni.showToast({ title: this.$t('boss.sales.selectDates'), icon: 'none' })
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
.pay-section-title {
  display: block;
  margin-top: 14px;
  padding-top: 10px;
  border-top: 1px dashed #E2E8F0;
  font-size: 12px;
  font-weight: 600;
  color: #64748B;
}
.pay-section-title.refund-title { color: #DC2626; }
.pay-refund .pl-item,
.pay-net .pl-item {
  width: 50%;
  display: flex; align-items: center; gap: 7px;
  padding: 5px 0;
  .dot { width: 9px; height: 9px; border-radius: 3px; }
  .pl-name { font-size: 13px; color: #475569; }
  .pl-pct { margin-left: auto; font-size: 13px; font-weight: 600; color: #0F172A; }
}
.refund-amt { color: #DC2626 !important; }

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
