<template>
  <view class="od-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.orderDetail.title') }}</text>
      <view class="nav-right"></view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 深色实收卡 -->
      <view class="hero" v-if="o.id">
        <view class="hero-glow"></view>
        <text class="hero-label">{{ $t('boss.orderDetail.received') }}</text>
        <view class="hero-amount">¥{{ fmt(received) }}</view>
        <view class="hero-sub">
          <text class="hero-order">{{ $t('boss.orderDetail.orderNo', { orderNo: shortNo(o.orderNo) }) }}</text>
          <text class="hero-table">· {{ sourceLabel(o.source) }} {{ o.tableNo }}</text>
        </view>
        <view class="hero-status" :class="statusCls(o.status)">{{ statusText(o.status) }}</view>
      </view>

      <!-- 菜品明细 -->
      <view class="card" v-if="o.id">
        <view class="card-head">
          <text class="card-title">{{ $t('boss.orderDetail.dishes') }}</text>
          <text class="card-extra">{{ $t('boss.orderDetail.itemCount', { count: o.dishes.length }) }}</text>
        </view>
        <view class="dish-row" v-for="(d, i) in o.dishes" :key="i">
          <text class="d-name">{{ d.name }}<template v-if="d.spec">（{{ d.spec }}）</template></text>
          <text class="d-qty">× {{ d.qty }}</text>
          <text class="d-amount">¥{{ fmt(d.price * d.qty) }}</text>
        </view>
        <view class="dish-row svc" v-if="o.serviceFee > 0">
          <text class="d-name">{{ $t('boss.orderDetail.serviceFee') }}</text>
          <text class="d-qty"></text>
          <text class="d-amount">¥{{ fmt(o.serviceFee) }}</text>
        </view>
        <view class="dish-row disc" v-for="(d, i) in o.discounts" :key="'d' + i">
          <text class="d-name">{{ d.name }}</text>
          <text class="d-qty"></text>
          <text class="d-amount minus">− ¥{{ fmt(d.amount) }}</text>
        </view>
        <view class="dish-total">
          <text>{{ $t('boss.orderDetail.totalDue') }}</text>
          <text class="total-val">¥{{ fmt(totalDue) }}</text>
        </view>
      </view>

      <!-- 支付信息 -->
      <view class="card" v-if="o.id">
        <text class="card-title">{{ $t('boss.orderDetail.payments') }}</text>
        <view class="kv" v-for="(p, i) in o.payments" :key="'p' + i">
          <text class="k">{{ payMethodLabel(p.method) }}<template v-if="p.balanceUsed > 0">{{ $t('boss.orderDetail.balancePart', { amount: fmt(p.balanceUsed) }) }}</template><template v-if="Number(p.changeAmount) > 0"> · {{ $t('cashier.orders.tenderedTotal') }} ¥{{ fmt(p.tenderedAmount) }} · {{ $t('cashier.pay.change') }} ¥{{ fmt(p.changeAmount) }}</template></text>
          <text class="v">¥{{ fmt(p.amount + p.balanceUsed) }}</text>
        </view>
        <view class="kv" v-if="Number(o.tenderedAmount) > 0">
          <text class="k">{{ $t('cashier.orders.tenderedTotal') }}</text>
          <text class="v">¥{{ fmt(o.tenderedAmount) }}</text>
        </view>
        <view class="kv" v-if="Number(o.changeAmount) > 0">
          <text class="k">{{ $t('cashier.pay.change') }}</text>
          <text class="v">¥{{ fmt(o.changeAmount) }}</text>
        </view>
        <view class="kv" v-if="Number(o.netAppliedAmount) > 0">
          <text class="k">{{ $t('cashier.orders.actualIncome') }}</text>
          <text class="v">¥{{ fmt(o.netAppliedAmount) }}</text>
        </view>
        <view class="kv" v-if="lastPaidAt"><text class="k">{{ $t('boss.orderDetail.paidAt') }}</text><text class="v">{{ lastPaidAt }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.orderDetail.orderedAt') }}</text><text class="v">{{ o.time }}</text></view>
        <view class="kv"><text class="k">{{ $t('boss.orderDetail.cashier') }}</text><text class="v">{{ o.cashier || $t('boss.orderDetail.scanOrdering') }}</text></view>
        <view class="kv" v-if="o.memberName"><text class="k">{{ $t('boss.orderDetail.member') }}</text><text class="v">{{ o.memberName }}</text></view>
        <view class="kv" v-if="o.remark"><text class="k">{{ $t('boss.orderDetail.remark') }}</text><text class="v">{{ o.remark }}</text></view>
      </view>

      <view class="bottom-pad"></view>
    </scroll-view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      id: 0,
      o: { dishes: [], discounts: [], payments: [] }
    }
  },
  computed: {
    lastPaidAt() {
      const ps = this.o.payments || []
      return ps.length ? ps[ps.length - 1].paidAt : ''
    },
    // 应收口径与结账内核一致：菜品金额 + 服务费 − 各项让利。
    // 优惠只在 discounts[] 里（后端不返回顶层 promoAmount/memberDiscount/couponDiscount），
    // 直接按让利明细汇总，避免读不存在字段导致优惠单应收虚高
    totalDue() {
      const o = this.o || {}
      const n = v => Number(v) || 0
      const disc = (o.discounts || []).reduce((s, d) => s + (Number(d && d.amount) || 0), 0)
      return Math.round((
        n(o.amount) + n(o.serviceFee) - disc
      ) * 100) / 100
    },
    // 实收：按实际收款记录汇总（含会员余额抵扣）。amount 本身已是本笔实收净额
    // （收银/服务员端传 min(实付, 应收)），changeAmount 只是现金找零的展示信息，不可再减，否则重复扣找零。
    // 已退单订单原支付记录仍保留，需扣除退款金额
    received() {
      const o = this.o || {}
      const ps = o.payments || []
      if (!ps.length) return this.totalDue
      let sum = ps.reduce((s, p) => s + (Number(p.amount) || 0) + (Number(p.balanceUsed) || 0), 0)
      if ((Number(o.refundAmount) || 0) > 0) sum -= Number(o.refundAmount) || 0
      return Math.round(sum * 100) / 100
    }
  },
  onLoad(q) {
    this.id = parseInt(q.id || 0)
    this.loadData()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/orders/orders') },
    statusText(s) {
      if (s === '已结账') return this.$t('boss.orders.statusPaid')
      if (s === '已退单') return this.$t('boss.orders.statusRefunded')
      if (s === '已作废' || s === '已取消') return this.$t('boss.orders.statusVoid')
      return this.$t('boss.orders.statusDoing')
    },
    statusCls(s) {
      if (s === '已结账') return 'done'
      if (s === '已退单') return 'refunded'
      if (s === '已作废' || s === '已取消') return 'void'
      return 'doing'
    },
    shortNo(no) {
      const s = String(no || '')
      return s.length > 8 ? s.slice(-6) : s
    },
    sourceLabel(source) {
      const keys = { 堂食: 'sourceDine', 扫码: 'sourceScan', 扫码点餐: 'sourceScan', 外卖: 'sourceTakeout', 收银点单: 'sourceCashier' }
      return keys[source] ? this.$t('boss.orders.' + keys[source]) : source
    },
    payMethodLabel(method) {
      const keys = { 现金: 'cash', 扫码支付: 'scan', 微信: 'scan', 支付宝: 'scan', 会员余额: 'member', 银行卡: 'card' }
      return keys[method] ? this.$t('boss.reports.' + keys[method]) : method
    },
    fmt(n) {
      return Number(n || 0).toLocaleString(this.$i18n.locale || 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    },
    async loadData() {
      try {
        const res = await boss.orderDetail(this.id)
        this.o = res || {}
      } catch (e) { /* request 层已 toast */ }
    }
  }
}
</script>

<style lang="scss" scoped>
.od-page {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: #F1F5F9;
}

.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 16px 12px;
  background: #fff;
  .nav-back { width: 34px; height: 34px; display: flex; align-items: center; }
  .nav-title { flex: 1; font-size: 17px; font-weight: 600; color: #0F172A; }
  .nav-right { width: 34px; }
}

.body { flex: 1; height: 0; }

/* ===== 深色实收卡 ===== */
.hero {
  position: relative;
  margin: 14px 16px 0;
  padding: 22px 20px;
  border-radius: 18px;
  background: linear-gradient(118deg, #0B1739 0%, #10214D 55%, #142A66 100%);
  overflow: hidden;
}
.hero-glow {
  position: absolute;
  right: -46px; top: -46px;
  width: 130px; height: 130px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(37, 99, 235, .55) 0%, rgba(37, 99, 235, 0) 70%);
}
.hero-label { font-size: 13px; color: #94A3B8; }
.hero-amount {
  margin-top: 6px;
  font-size: 38px;
  font-weight: 700;
  color: #fff;
}
.hero-sub {
  display: flex; gap: 4px;
  margin-top: 8px;
  .hero-order, .hero-table { font-size: 13px; color: #CBD5E1; }
}
.hero-status {
  position: absolute;
  right: 18px; top: 22px;
  font-size: 12px;
  padding: 5px 12px;
  border-radius: 9px;
  &.done { background: rgba(16, 185, 129, .18); color: #34D399; }
  &.doing { background: rgba(37, 99, 235, .22); color: #93C5FD; }
  &.refunded { background: rgba(239, 68, 68, .18); color: #FCA5A5; }
  &.void { background: rgba(148, 163, 184, .22); color: #CBD5E1; }
}

/* ===== 通用卡片 ===== */
.card {
  margin: 12px 16px 0;
  background: #fff;
  border-radius: 14px;
  padding: 16px;
  .card-head { display: flex; justify-content: space-between; margin-bottom: 12px; }
  .card-title { font-size: 15px; font-weight: 600; color: #0F172A; }
  .card-extra { font-size: 12px; color: #94A3B8; }
}
.card > .card-title { display: block; margin-bottom: 12px; }

.dish-row {
  display: flex;
  align-items: baseline;
  padding: 9px 0;
  border-bottom: 1px dashed #EEF2F7;
  .d-name { flex: 1; font-size: 14px; color: #334155; }
  .d-qty { width: 48px; text-align: right; font-size: 13px; color: #94A3B8; margin-right: 14px; }
  .d-amount { width: 88px; text-align: right; font-size: 14px; font-weight: 600; color: #0F172A; }
  &.disc .d-amount {
    color: #DC2626;
    font-weight: 500;
    &.minus { color: #DC2626; }
  }
}
.dish-total {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  padding-top: 12px;
  font-size: 14px;
  color: #334155;
  .total-val { font-size: 19px; font-weight: 700; color: #DC2626; }
}

.kv {
  display: flex;
  justify-content: space-between;
  padding: 9px 0;
  border-bottom: 1px dashed #EEF2F7;
  &:last-child { border-bottom: none; }
  .k { font-size: 13px; color: #94A3B8; }
  .v { font-size: 13px; color: #0F172A; font-weight: 500; text-align: right; max-width: 62%; }
}

.bottom-pad { height: calc(env(safe-area-inset-bottom) + 24px); }
</style>
