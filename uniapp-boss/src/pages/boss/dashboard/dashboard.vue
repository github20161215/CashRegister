<template>
  <view class="dashboard">
    <!-- 顶部栏 -->
    <view class="topbar">
      <view class="shop" @click="goShops">
        <view class="shop-badge">
          <lsf-icon name="store" :size="17" />
        </view>
        <text class="shop-name">{{ shopName }}</text>
        <lsf-icon name="chev-d" :size="13" class="shop-chev" />
      </view>
      <view class="bell" @click="goLogs">
        <lsf-icon name="bell" :size="20" />
      </view>
    </view>

    <!-- 今日营收卡（深色渐变） -->
    <view class="revenue-card">
      <view class="rev-glow"></view>
      <text class="rev-label">{{ $t('boss.dashboard.todayRevenue') }}</text>
      <view class="rev-row">
        <view class="rev-amount">
          <text class="rmb">¥</text>
          <text class="num">{{ fmtMain(today.revenue) }}</text>
        </view>
        <text class="rev-orders">{{ $t('boss.dashboard.orderCountValue', { count: today.orders }) }}</text>
      </view>
      <view class="rev-cmp" v-if="today.growth !== null">
        <text class="cmp-label">{{ $t('boss.dashboard.compareYesterday') }}</text>
        <text class="cmp-val" :class="today.growth >= 0 ? 'up' : 'down'">
          {{ today.growth >= 0 ? '↑' : '↓' }} {{ Math.abs(today.growth).toFixed(1) }}%
        </text>
      </view>
      <view class="rev-cmp" v-else>
        <text class="cmp-label">{{ $t('boss.dashboard.yesterdayRevenue', { amount: fmtMain(today.revYesterday) }) }}</text>
      </view>
    </view>

    <!-- 三统计卡 -->
    <view class="stat-row">
      <view class="stat-card">
        <text class="v">{{ today.orders }}</text>
        <text class="l">{{ $t('boss.dashboard.orders') }}</text>
      </view>
      <view class="stat-card">
        <text class="v">{{ fmtAvg(today.avgPrice) }}</text>
        <text class="l">{{ $t('boss.dashboard.avgPrice') }}</text>
      </view>
      <view class="stat-card">
        <text class="v">{{ today.refunds }}</text>
        <text class="l">{{ $t('boss.dashboard.refunds') }}</text>
      </view>
    </view>

    <!-- 近 7 天营业额 -->
    <view class="card">
      <view class="card-head">
        <text class="card-title">{{ $t('boss.dashboard.sevenDayRevenue') }}</text>
        <view class="detail" @click="goReports">
          <text class="detail-txt">{{ $t('boss.dashboard.detail') }}</text>
          <lsf-icon name="chev" :size="11" />
        </view>
      </view>
      <view class="week-chart">
        <view class="bar-col" v-for="(d, i) in week" :key="d.date">
          <view class="bar-wrap">
            <view class="bar" :class="{ today: i === week.length - 1 }" :style="{ height: barH(d.amount) }"></view>
          </view>
          <text class="bar-label" :class="{ today: i === week.length - 1 }">{{ d.label }}</text>
        </view>
      </view>
    </view>

    <!-- 今日支付构成 -->
    <view class="card">
      <text class="card-title">{{ $t('boss.dashboard.paymentMix') }}</text>
      <view class="pay-bar" v-if="payList.length">
        <view
          class="seg"
          v-for="p in payList"
          :key="p.key"
          :style="{ width: p.pct + '%', background: p.color }"
        ></view>
      </view>
      <view class="pay-empty" v-else>
        <text>{{ $t('boss.dashboard.noPayments') }}</text>
      </view>
      <view class="pay-legend" v-if="payList.length">
        <view class="pl-item" v-for="p in payList" :key="p.key">
          <view class="dot" :style="{ background: p.color }"></view>
          <text class="pl-name">{{ $t('boss.dashboard.' + p.nameKey) }}</text>
          <text class="pl-amt">{{ fmtInt(p.amount) }}</text>
        </view>
      </view>
      <view class="pay-refund" v-if="refundList.length">
        <text class="pay-section-title refund-title">{{ $t('boss.recon.refund') }}</text>
        <view class="pl-item refund" v-for="p in refundList" :key="'rf-' + p.key">
          <view class="dot" style="background:#DC2626"></view>
          <text class="pl-name">{{ $t('boss.dashboard.' + p.nameKey) }}</text>
          <text class="pl-amt refund-amt">-¥{{ fmtInt(p.amount) }}</text>
        </view>
      </view>
      <view class="pay-refund pay-fund-mode" v-if="fundModeList.length">
        <text class="pay-section-title refund-title">{{ $t('cashier.report.refundFundMode') }} {{ fmtSigned(-Math.abs(fundModeTotal)) }}</text>
        <view class="pl-item refund" v-for="p in fundModeList" :key="'fm-' + p.key">
          <view class="dot" style="background:#DC2626"></view>
          <text class="pl-name">{{ $t(p.labelKey) }}</text>
          <text class="pl-amt refund-amt">{{ fmtSigned(-Math.abs(p.amount)) }}{{ p.count ? ' · ' + $t('boss.recon.transactionCount', { count: p.count }) : '' }}</text>
        </view>
      </view>
      <view class="pay-net" v-if="netList.length">
        <text class="pay-section-title">{{ $t('cashier.orders.netIncome') }} {{ fmtSigned(netTotal) }}</text>
        <view class="pl-item" v-for="p in netList" :key="'net-' + p.key">
          <view class="dot" style="background:#64748B"></view>
          <text class="pl-name">{{ $t('boss.dashboard.' + p.nameKey) }}</text>
          <text class="pl-amt" :class="{ 'refund-amt': p.amount < 0 }">{{ fmtSigned(p.amount) }}</text>
        </view>
      </view>
    </view>

    <!-- 常用功能 -->
    <view class="card">
      <text class="card-title">{{ $t('boss.dashboard.quickActions') }}</text>
      <view class="quick-grid">
        <view class="q-item" v-for="m in quickMenus" :key="m.nameKey" @click="nav(m.path)">
          <view class="q-icon">
            <lsf-icon :name="m.icon" :size="22" />
          </view>
          <text class="q-name">{{ $t('boss.dashboard.' + m.nameKey) }}</text>
        </view>
      </view>
    </view>

    <view class="tab-space"></view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      shopName: '',
      today: { revenue: 0, orders: 0, avgPrice: 0, refunds: 0, revYesterday: 0, growth: null },
      week: [],
      payments: {},
      salesPayments: {},
      refundPayments: {},
      refundByFundMode: {},
      refundByFundModeCounts: {},
      netPayments: {},
      payMeta: [
        { key: 'scan',   nameKey: 'payScan', color: '#2563EB' },
        { key: 'cash',   nameKey: 'payCash', color: '#10B981' },
        { key: 'card',   nameKey: 'payCard', color: '#F59E0B' },
        { key: 'member', nameKey: 'payMember', color: '#8B5CF6' },
        { key: 'group',  nameKey: 'payGroup', color: '#EF4444' }
      ],
      quickMenus: [
        { nameKey: 'menuRevenue', icon: 'chart',  path: '/pages/boss/sales/sales' },
        { nameKey: 'menuOrders', icon: 'doc',    path: '/pages/boss/orders/orders' },
        { nameKey: 'menuRecon', icon: 'book',   path: '/pages/boss/recon/recon' },
        { nameKey: 'menuMembers', icon: 'member', path: '/pages/boss/members/members' }
      ]
    }
  },
  computed: {
    /** 销售构成：只用 SalesPayments 画正向销售图，不用净额 */
    payList() {
      const items = this.payMeta
        .map(m => ({ ...m, amount: Number(this.salesPayments[m.key] || 0) }))
        .filter(m => m.amount > 0.004)
      const total = items.reduce((s, m) => s + m.amount, 0)
      if (!items.length) return []
      return items.map(m => ({ ...m, pct: Math.max(8, Math.round(m.amount / total * 100)) }))
    },
    /** 退款构成：独立列出，红色负数；不参与销售占比 */
    refundList() {
      return this.payMeta
        .map(m => ({ ...m, amount: Number(this.refundPayments[m.key] || 0) }))
        .filter(m => Math.abs(m.amount) > 0.004)
    },
    /** 退款资金方式：部分+全额，金额与笔数同口径 */
    fundModeList() {
      return [
        { key: 'cash', labelKey: 'boss.dashboard.payCash' },
        { key: 'member', labelKey: 'boss.dashboard.payMember' },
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
    /** 净额：只做列表/总额，不画 100% 饼图；允许负值 */
    netList() {
      return this.payMeta
        .map(m => ({ ...m, amount: Number(this.netPayments[m.key] || 0) }))
        .filter(m => Math.abs(m.amount) > 0.004)
    },
    netTotal() {
      return this.netList.reduce((s, m) => s + Number(m.amount || 0), 0)
    }
  },
  onLoad() {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
    const shop = storage.get('shop_info')
    this.shopName = shop && shop.shopName ? shop.shopName : this.$t('boss.common.shopLoading')
    this.loadData()
  },
  onShow() {
    if (storage.token.get()) this.loadData()
  },
  methods: {
    /** 千分位 + 2 位小数（12,846.50） */
    fmtMain(n) {
      const v = Number(n || 0)
      const [i, d] = v.toFixed(2).split('.')
      return i.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + d
    },
    /** 千分位整数（5,395） */
    fmtInt(n) {
      const v = Math.round(Number(n || 0))
      return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, ',')
    },
    /** 客单价：69.1 风格（最多 1 位小数） */
    fmtAvg(n) {
      const v = Number(n || 0)
      return v % 1 === 0 ? String(v) : v.toFixed(1)
    },
    fmtSigned(n) {
      const v = Number(n || 0)
      return (v < 0 ? '-¥' : '¥') + this.fmtInt(Math.abs(v))
    },
    /** 柱高：最大值 104px，零值 8px */
    barH(amount) {
      const max = Math.max(...this.week.map(d => d.amount), 1)
      if (amount <= 0.004) return '8px'
      return Math.max(14, Math.round(amount / max * 104)) + 'px'
    },
    async loadData() {
      try {
        // request.js 已解包：resolve 的是响应体里的 data（{Shop,Today,Week,Payments}）
        const d = (await boss.dashboard()) || {}
        if (d.Shop && d.Shop.ShopName) {
          this.shopName = d.Shop.ShopName
          storage.set('shop_info', d.Shop)
        }
        if (d.Today) {
          this.today = {
            revenue: Number(d.Today.Revenue || 0),
            orders: Number(d.Today.Orders || 0),
            avgPrice: Number(d.Today.AvgPrice || 0),
            refunds: Number(d.Today.Refunds || 0),
            revYesterday: Number(d.Today.RevYesterday || 0),
            growth: d.Today.Growth === null ? null : Number(d.Today.Growth)
          }
        }
        this.week = (d.Week || []).map(w => ({ date: w.Date, label: w.Label, amount: Number(w.Amount || 0) }))
        this.payments = d.Payments || {}
        this.salesPayments = d.SalesPayments || d.Payments || {}
        this.refundPayments = d.RefundPayments || {}
        this.refundByFundMode = d.RefundByFundMode || {}
        this.refundByFundModeCounts = d.RefundByFundModeCounts || {}
        this.netPayments = d.NetPayments || d.Payments || {}
      } catch (e) {
        console.error('经营总览加载失败:', e)
        uni.showToast({ title: this.$t('boss.dashboard.loadFailed'), icon: 'none' })
      }
    },
    nav(path) {
      if (!path) {
        uni.showToast({ title: this.$t('boss.dashboard.featurePending'), icon: 'none' })
        return
      }
      uni.navigateTo({ url: path, fail: () => uni.switchTab({ url: path }) })
    },
    goReports() {
      uni.navigateTo({ url: '/pages/boss/reports/reports' })
    },
    goShops() {
      uni.navigateTo({ url: '/pages/boss/shops/shops' })
    },
    goLogs() {
      uni.navigateTo({ url: '/pages/boss/logs/logs' })
    }
  }
}
</script>

<style scoped>
.dashboard {
  min-height: 100vh;
  background: #F4F6FA;
}

/* ===== 顶部栏 ===== */
.topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 46px 16px 10px;
  background: #fff;
}

.shop {
  display: flex;
  align-items: center;
  max-width: 80%;
}

.shop-badge {
  width: 30px;
  height: 30px;
  border-radius: 9px;
  background: #EFF5FF;
  color: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.shop-name {
  font-size: 17px;
  font-weight: 600;
  color: #1F2937;
  margin-left: 9px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.shop-chev {
  color: #8A94A6;
  margin-left: 4px;
  flex-shrink: 0;
}

.bell {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #1F2937;
}

.bell:active {
  background: #F1F4F9;
}

/* ===== 营收卡 ===== */
.revenue-card {
  position: relative;
  margin: 8px 16px 0;
  padding: 22px 20px 20px;
  border-radius: 18px;
  background: linear-gradient(118deg, #0B1739 0%, #10214D 55%, #142A66 100%);
  overflow: hidden;
}

.rev-glow {
  position: absolute;
  right: -46px;
  top: -46px;
  width: 190px;
  height: 190px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(37, 99, 235, 0.55) 0%, rgba(37, 99, 235, 0) 68%);
}

.rev-label {
  font-size: 13px;
  color: #93A4C8;
  position: relative;
}

.rev-row {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  margin-top: 10px;
  position: relative;
}

.rev-amount {
  display: flex;
  align-items: baseline;
  color: #fff;
}

.rmb {
  font-size: 20px;
  font-weight: 600;
}

.num {
  font-size: 40px;
  font-weight: 700;
  margin-left: 4px;
  letter-spacing: 0.5px;
}

.rev-orders {
  font-size: 13px;
  color: #C4CFE8;
  padding-bottom: 7px;
}

.rev-cmp {
  display: flex;
  align-items: center;
  margin-top: 12px;
  position: relative;
}

.cmp-label {
  font-size: 12px;
  color: #93A4C8;
}

.cmp-val {
  font-size: 13px;
  font-weight: 600;
  margin-left: 8px;
}

.cmp-val.up {
  color: #34D399;
}

.cmp-val.down {
  color: #F87171;
}

/* ===== 三统计卡 ===== */
.stat-row {
  display: flex;
  gap: 10px;
  margin: 12px 16px 0;
}

.stat-card {
  flex: 1;
  background: #fff;
  border-radius: 14px;
  padding: 16px 0 13px;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.stat-card .v {
  font-size: 21px;
  font-weight: 700;
  color: #1F2937;
}

.stat-card .l {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 6px;
}

/* ===== 通用卡片 ===== */
.card {
  background: #fff;
  margin: 12px 16px 0;
  border-radius: 14px;
  padding: 16px;
}

.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.card-title {
  font-size: 16px;
  font-weight: 600;
  color: #1F2937;
}

.detail {
  display: flex;
  align-items: center;
  color: #8A94A6;
}

.detail-txt {
  font-size: 13px;
  margin-right: 2px;
}

/* ===== 近 7 天柱状图 ===== */
.week-chart {
  display: flex;
  align-items: flex-end;
  margin-top: 18px;
}

.bar-col {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.bar-wrap {
  height: 112px;
  display: flex;
  align-items: flex-end;
}

.bar {
  width: 26px;
  border-radius: 8px 8px 4px 4px;
  background: #DBEAFE;
  transition: height 0.3s ease;
}

.bar.today {
  background: #2563EB;
}

.bar-label {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 10px;
}

.bar-label.today {
  color: #2563EB;
  font-weight: 600;
}

/* ===== 支付构成 ===== */
.pay-bar {
  display: flex;
  height: 12px;
  border-radius: 6px;
  overflow: hidden;
  margin-top: 16px;
  gap: 3px;
}

.seg {
  height: 100%;
  border-radius: 6px;
}

.pay-empty {
  margin-top: 16px;
  padding: 18px 0;
  text-align: center;
  font-size: 13px;
  color: #B0B9C8;
  background: #F7F9FC;
  border-radius: 10px;
}

.pay-legend {
  display: flex;
  flex-wrap: wrap;
  margin-top: 16px;
  row-gap: 10px;
}

.pl-item {
  width: 33.3%;
  display: flex;
  align-items: center;
}

.dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}

.pl-name {
  font-size: 12px;
  color: #64748B;
  margin-left: 6px;
}

.pl-amt {
  font-size: 12px;
  font-weight: 600;
  color: #1F2937;
  margin-left: 5px;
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
.pay-net .pl-item { width: 50%; }
.pl-item.refund .pl-name { color: #DC2626; }
.refund-amt { color: #DC2626 !important; }

/* ===== 常用功能 ===== */
.quick-grid {
  display: flex;
  margin-top: 8px;
}

.q-item {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 10px 0 4px;
}

.q-item:active .q-icon {
  background: #DBEAFE;
}

.q-icon {
  width: 46px;
  height: 46px;
  border-radius: 14px;
  background: #EFF5FF;
  color: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
}

.q-name {
  font-size: 12px;
  color: #475569;
  margin-top: 9px;
}

.tab-space {
  height: calc(24px + constant(safe-area-inset-bottom));
  height: calc(24px + env(safe-area-inset-bottom));
}
</style>
