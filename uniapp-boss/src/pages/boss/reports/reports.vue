<template>
  <view class="reports-page">
    <!-- 时间选择 -->
    <view class="time-selector">
      <view
        v-for="range in timeRanges"
        :key="range.key"
        class="range-item"
        :class="{ active: currentRange === range.key }"
        @click="switchRange(range.key)"
      >
        <text>{{ $t('boss.reports.' + range.nameKey) }}</text>
      </view>
    </view>

    <!-- 核心指标 -->
    <view class="metrics-card">
      <view class="metric-item">
        <text class="metric-value">¥{{ formatMoney(stats.revenue) }}</text>
        <text class="metric-label">{{ $t('boss.reports.revenue') }}</text>
      </view>
      <view class="metric-item">
        <text class="metric-value">{{ stats.orders }}</text>
        <text class="metric-label">{{ $t('boss.reports.orders') }}</text>
      </view>
      <view class="metric-item">
        <text class="metric-value">¥{{ formatMoney(stats.avgPrice) }}</text>
        <text class="metric-label">{{ $t('boss.reports.avgPrice') }}</text>
      </view>
    </view>

    <!-- 营业额趋势 -->
    <view class="card">
      <view class="card-header">
        <text class="card-title">{{ $t('boss.reports.trend') }}</text>
      </view>
      <view class="chart-placeholder">
        <text class="chart-icon">📈</text>
        <text class="chart-text">{{ $t('boss.reports.chart') }}</text>
      </view>
    </view>

    <!-- 支付方式占比 -->
    <view class="card">
      <view class="card-header">
        <text class="card-title">{{ $t('boss.reports.payments') }}</text>
      </view>
      <view class="pay-list">
        <view class="pay-item" v-for="(val, key) in payments" :key="key">
          <view class="pay-left">
            <view class="pay-dot" :class="key"></view>
            <text class="pay-name">{{ payNameMap[key] ? $t('boss.reports.' + payNameMap[key]) : key }}</text>
          </view>
          <view class="pay-right">
            <text class="pay-amount">¥{{ formatMoney(val) }}</text>
            <text class="pay-percent">{{ getPercent(val) }}%</text>
          </view>
        </view>
      </view>
    </view>

    <!-- 菜品销量排行 -->
    <view class="card">
      <view class="card-header">
        <text class="card-title">{{ $t('boss.reports.salesRank') }}</text>
      </view>
      <view class="rank-list">
        <view class="rank-item" v-for="(item, index) in topGoods" :key="index">
          <view class="rank-num" :class="'rank-' + (index + 1)">{{ index + 1 }}</view>
          <text class="rank-name">{{ item.name }}</text>
          <view class="rank-right">
            <text class="rank-qty">{{ $t('boss.reports.portion', { count: item.qty }) }}</text>
            <text class="rank-amount">¥{{ formatMoney(item.amount) }}</text>
          </view>
        </view>
      </view>
    </view>

    <view class="bottom-space"></view>
  </view>
</template>

<script>
import { formatMoney } from '@/utils/money.js'

export default {
  data() {
    return {
      currentRange: 'today',
      timeRanges: [
        { key: 'today', nameKey: 'today' },
        { key: 'yesterday', nameKey: 'yesterday' },
        { key: 'week', nameKey: 'week' },
        { key: 'month', nameKey: 'month' }
      ],
      stats: { revenue: 0, orders: 0, avgPrice: 0 },
      payments: {},
      payNameMap: {
        cash: 'cash',
        scan: 'scan',
        member: 'member',
        card: 'card'
      },
      topGoods: []
    }
  },
  computed: {
    totalPayment() {
      return Object.values(this.payments).reduce((a, b) => a + b, 0)
    }
  },
  onLoad() {
    this.loadData()
  },
  onShow() {
    this.loadData()
  },
  methods: {
    formatMoney,
    switchRange(key) {
      this.currentRange = key
      this.loadData()
    },
    async loadData() {
      // TODO: 调用报表API
    },
    getPercent(val) {
      if (this.totalPayment === 0) return 0
      return ((val / this.totalPayment) * 100).toFixed(1)
    }
  }
}
</script>

<style scoped>
.reports-page {
  min-height: 100vh;
  background: #F4F6FA;
}

.time-selector {
  display: flex;
  background: #fff;
  padding: 8px 16px;
  gap: 8px;
}

.range-item {
  flex: 1;
  padding: 8px 0;
  text-align: center;
  font-size: 13px;
  color: #64748B;
  border-radius: 8px;
  background: #F4F6FA;
}

.range-item.active {
  background: #2563EB;
  color: #fff;
  font-weight: 500;
}

.metrics-card {
  display: flex;
  background: #fff;
  margin: 12px 16px;
  border-radius: 12px;
  padding: 20px 0;
}

.metric-item {
  flex: 1;
  text-align: center;
  border-right: 1px solid #F4F6FA;
}

.metric-item:last-child {
  border-right: none;
}

.metric-value {
  display: block;
  font-size: 20px;
  font-weight: 700;
  color: #1F2937;
}

.metric-label {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 4px;
}

.card {
  background: #fff;
  margin: 0 16px 12px;
  border-radius: 12px;
  padding: 16px;
}

.card-header {
  margin-bottom: 12px;
}

.card-title {
  font-size: 15px;
  font-weight: 600;
  color: #1F2937;
}

.chart-placeholder {
  height: 160px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  background: #F8FAFC;
  border-radius: 8px;
}

.chart-icon {
  font-size: 36px;
}

.chart-text {
  font-size: 13px;
  color: #8A94A6;
  margin-top: 8px;
}

.pay-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.pay-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.pay-left {
  display: flex;
  align-items: center;
}

.pay-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  margin-right: 10px;
}

.pay-dot.cash { background: #0D9488; }
.pay-dot.scan { background: #2563EB; }
.pay-dot.member { background: #7C3AED; }
.pay-dot.card { background: #EA580C; }

.pay-name {
  font-size: 14px;
  color: #475569;
}

.pay-right {
  text-align: right;
}

.pay-amount {
  font-size: 14px;
  font-weight: 500;
  color: #1F2937;
  display: block;
}

.pay-percent {
  font-size: 11px;
  color: #8A94A6;
}

.rank-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.rank-item {
  display: flex;
  align-items: center;
}

.rank-num {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: #E1E6EF;
  color: #64748B;
  font-size: 12px;
  font-weight: 600;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-right: 12px;
}

.rank-num.rank-1 { background: #FBBF24; color: #fff; }
.rank-num.rank-2 { background: #94A3B8; color: #fff; }
.rank-num.rank-3 { background: #D97706; color: #fff; }

.rank-name {
  flex: 1;
  font-size: 14px;
  color: #1F2937;
}

.rank-right {
  text-align: right;
}

.rank-qty {
  font-size: 13px;
  color: #64748B;
  display: block;
}

.rank-amount {
  font-size: 14px;
  font-weight: 500;
  color: #1F2937;
}

.bottom-space {
  height: 20px;
}
</style>
