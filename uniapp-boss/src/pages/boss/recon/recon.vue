<template>
  <view class="recon-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.recon.title') }}</text>
      <view class="nav-right"></view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 对账日期 -->
      <view class="date-card">
        <view class="dc-left">
          <text class="dc-label">{{ $t('boss.recon.date') }}</text>
          <view class="dc-date-row">
            <picker mode="date" :value="date" @change="changeDate">
              <text class="dc-date">{{ d.Date || date }} {{ weekdayLabel(d.Weekday) }}</text>
            </picker>
          </view>
        </view>
        <view class="dc-cal"><lsf-icon name="doc" :size="20" /></view>
      </view>

      <!-- 四指标卡 -->
      <view class="kpi-grid">
        <view class="kpi">
          <text class="k-label">{{ $t('boss.recon.revenue') }}</text>
          <text class="k-val dark">¥{{ fmtShort(d.Revenue) }}</text>
        </view>
        <view class="kpi">
          <text class="k-label">{{ $t('boss.recon.received') }}</text>
          <text class="k-val green">¥{{ fmtShort(d.Received) }}</text>
        </view>
        <view class="kpi">
          <text class="k-label">{{ $t('boss.recon.refund') }}</text>
          <text class="k-val red">¥{{ fmtShort(d.Refund) }}</text>
        </view>
        <view class="kpi">
          <text class="k-label">{{ $t('boss.recon.discount') }}</text>
          <text class="k-val orange">¥{{ fmtShort(d.Discount) }}</text>
        </view>
      </view>

      <!-- 可导出的报表 -->
      <text class="sec-label">{{ $t('boss.recon.exports') }}</text>
      <view class="export-list">
        <view class="exp-item" v-for="(r, i) in exports" :key="i" @click="doExport(r)">
          <view class="exp-ico" :style="{ background: r.bg }">
            <lsf-icon :name="r.icon" :size="18" />
          </view>
          <view class="exp-mid">
            <text class="exp-name">{{ $t('boss.recon.' + r.nameKey) }}</text>
            <text class="exp-desc">{{ $t('boss.recon.' + r.descKey) }}</text>
          </view>
          <view class="exp-down"><lsf-icon name="back" :size="16" style="transform: rotate(90deg)" /></view>
        </view>
      </view>

      <!-- 支付渠道：销售 / 退款 / 净额 三段分别展示，退款用独立 refundCount -->
      <view class="card" v-if="(d.SalesChannels || []).length">
        <text class="card-title">{{ $t('boss.recon.salesAmount') }}</text>
        <view class="ch-row" v-for="(c, i) in d.SalesChannels" :key="'s-' + i">
          <text class="ch-name">{{ payMethodLabel(c.method) }}</text>
          <text class="ch-count">{{ $t('boss.recon.transactionCount', { count: c.salesCount != null ? c.salesCount : c.count }) }}</text>
          <text class="ch-amt">¥{{ fmt(c.amount) }}</text>
        </view>
      </view>
      <view class="card" v-if="(d.RefundChannels || []).length">
        <text class="card-title refund-title">{{ $t('boss.recon.refund') }}</text>
        <view class="ch-row" v-for="(c, i) in d.RefundChannels" :key="'r-' + i">
          <text class="ch-name">{{ payMethodLabel(c.method) }}</text>
          <text class="ch-count">{{ $t('boss.recon.transactionCount', { count: c.refundCount != null ? c.refundCount : c.count }) }}</text>
          <text class="ch-amt refund-amt">-¥{{ fmt(c.amount) }}</text>
        </view>
      </view>
      <view class="card fund-mode-card" v-if="fundModeList.length">
        <text class="card-title refund-title">{{ $t('cashier.report.refundFundMode') }} · -¥{{ fmt(fundModeTotal) }}</text>
        <view class="ch-row" v-for="(c, i) in fundModeList" :key="'fm-' + i">
          <text class="ch-name">{{ $t(c.labelKey) }}</text>
          <text class="ch-count">{{ $t('boss.recon.transactionCount', { count: c.count }) }}</text>
          <text class="ch-amt refund-amt">-¥{{ fmt(c.amount) }}</text>
        </view>
      </view>
      <view class="card" v-if="(d.Channels || []).length">
        <text class="card-title">{{ $t('cashier.orders.netIncome') }}</text>
        <view class="ch-row" v-for="(c, i) in d.Channels" :key="'n-' + i">
          <text class="ch-name">{{ payMethodLabel(c.method) }}</text>
          <text class="ch-count">{{ $t('boss.recon.transactionCount', { count: (c.salesCount || 0) + (c.refundCount || 0) }) }}</text>
          <text class="ch-amt" :class="{ 'refund-amt': Number(c.net != null ? c.net : c.amount) < 0 }">{{ fmtSigned(c.net != null ? c.net : c.amount) }}</text>
        </view>
      </view>

      <!-- 提示条 -->
      <view class="notice">
        <lsf-icon name="warn" :size="14" />
        <text class="notice-txt">{{ $t('boss.recon.notice') }}</text>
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
      date: '',
      d: { Channels: [], SalesChannels: [], RefundChannels: [], RefundByFundMode: {}, RefundByFundModeCounts: {}, Shifts: [], Dishes: [] },
      exports: [
        { key: 'shift', nameKey: 'shiftName', descKey: 'shiftDesc', icon: 'clock', bg: '#EFF6FF' },
        { key: 'daily', nameKey: 'dailyName', descKey: 'dailyDesc', icon: 'book', bg: '#EFF6FF' },
        { key: 'channel', nameKey: 'channelName', descKey: 'channelDesc', icon: 'pay', bg: '#EFF6FF' },
        { key: 'dish', nameKey: 'dishName', descKey: 'dishDesc', icon: 'dish', bg: '#EFF6FF' }
      ]
    }
  },
  onLoad() {
    this.date = this.today()
    this.loadData()
  },
  computed: {
    fundModeList() {
      const amounts = this.d.RefundByFundMode || {}
      const counts = this.d.RefundByFundModeCounts || {}
      return [
        { key: 'cash', labelKey: 'boss.recon.cash' },
        { key: 'member', labelKey: 'boss.dashboard.payMember' },
        { key: 'origin', labelKey: 'cashier.orders.originalRoute' }
      ].map(m => ({
        ...m,
        amount: Number(amounts[m.key] || 0),
        count: Number(counts[m.key] || 0)
      })).filter(m => Math.abs(m.amount) > 0.004 || m.count > 0)
    },
    fundModeTotal() {
      return this.fundModeList.reduce((s, m) => s + Number(m.amount || 0), 0)
    }
  },
  methods: {
    goBack() { goBackOr('/pages/boss/dashboard/dashboard') },
    today() {
      const d = new Date()
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
    },
    changeDate(e) {
      this.date = e.detail.value
      this.loadData()
    },
    weekdayLabel(value) {
      const map = {
        周一: 'weekMon', 星期一: 'weekMon',
        周二: 'weekTue', 星期二: 'weekTue',
        周三: 'weekWed', 星期三: 'weekWed',
        周四: 'weekThu', 星期四: 'weekThu',
        周五: 'weekFri', 星期五: 'weekFri',
        周六: 'weekSat', 星期六: 'weekSat',
        周日: 'weekSun', 星期日: 'weekSun', 周天: 'weekSun', 星期天: 'weekSun'
      }
      return map[value] ? this.$t('boss.promos.' + map[value]) : value
    },
    payMethodLabel(method) {
      const map = {
        现金: 'payCash',
        扫码支付: 'payScan',
        微信: 'payScan',
        支付宝: 'payScan',
        会员余额: 'payMember',
        银行卡: 'payCard',
        团购券: 'payGroup',
        团购券核销: 'payGroup'
      }
      return map[method] ? this.$t('boss.sales.' + map[method]) : method
    },
    fmt(n) {
      return Number(n || 0).toLocaleString(this.$i18n.locale || 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    },
    fmtSigned(n) {
      const v = Number(n || 0)
      return (v < 0 ? '-¥' : '¥') + this.fmt(Math.abs(v))
    },
    fmtShort(n) {
      const v = Number(n || 0)
      return v.toLocaleString(this.$i18n.locale || 'en-US', { maximumFractionDigits: 0 })
    },
    async loadData() {
      try {
        const res = await boss.recon(this.date)
        this.d = res || {}
      } catch (e) { /* request 层已 toast */ }
    },
    /* —— CSV 导出（H5 Blob 下载） —— */
    downloadCsv(filename, rows) {
      const csv = rows.map(r => r.map(c => '"' + String(c == null ? '' : c).replace(/"/g, '""') + '"').join(',')).join('\r\n')
      // #ifdef H5
      const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' })
      const a = document.createElement('a')
      a.href = URL.createObjectURL(blob)
      a.download = filename
      document.body.appendChild(a)
      a.click()
      document.body.removeChild(a)
      URL.revokeObjectURL(a.href)
      // #endif
      // #ifndef H5
      uni.showModal({ title: filename, content: csv.slice(0, 300), showCancel: false })
      // #endif
    },
    doExport(r) {
      const d = this.d
      const date = d.Date || this.date
      if (r.key === 'shift') {
        if (!(d.Shifts || []).length) return uni.showToast({ title: this.$t('boss.recon.noShift'), icon: 'none' })
        this.downloadCsv(`${this.$t('boss.recon.shiftFile')}_${date}.csv`, [
          [
            this.$t('boss.recon.shiftNo'), this.$t('boss.recon.cashier'), this.$t('boss.recon.openedAt'),
            this.$t('boss.recon.closedAt'), this.$t('boss.recon.amount'), this.$t('boss.recon.cash'),
            this.$t('boss.recon.cashDiff'), this.$t('boss.recon.status')
          ],
          ...d.Shifts.map(s => [s.shiftNo, s.cashierName, s.openedAt, s.closedAt, s.totalAmount, s.cashAmount, s.diffCash, s.status])
        ])
      } else if (r.key === 'daily') {
        this.downloadCsv(`${this.$t('boss.recon.dailyFile')}_${date}.csv`, [
          [this.$t('boss.recon.dateLabel'), date],
          [this.$t('boss.recon.revenue'), d.Revenue || 0],
          [this.$t('boss.recon.received'), d.Received || 0],
          [this.$t('boss.recon.refund'), d.Refund || 0],
          [this.$t('boss.recon.discount'), d.Discount || 0],
          [],
          [this.$t('boss.recon.salesAmount'), this.$t('boss.recon.count'), this.$t('boss.recon.amount')],
          ...(d.SalesChannels || []).map(c => [this.payMethodLabel(c.method), c.salesCount || 0, c.amount]),
          [this.$t('boss.recon.refund'), this.$t('boss.recon.count'), this.$t('boss.recon.amount')],
          ...(d.RefundChannels || []).map(c => [this.payMethodLabel(c.method), c.refundCount || 0, -Math.abs(c.amount)]),
          [this.$t('cashier.report.refundFundMode'), this.$t('boss.recon.count'), this.$t('boss.recon.amount')],
          ...this.fundModeList.map(c => [this.$t(c.labelKey), c.count, -Math.abs(c.amount)]),
          [this.$t('cashier.orders.netIncome'), this.$t('boss.recon.count'), this.$t('boss.recon.amount')],
          ...(d.Channels || []).map(c => [this.payMethodLabel(c.method), (c.salesCount || 0) + (c.refundCount || 0), c.net != null ? c.net : c.amount])
        ])
      } else if (r.key === 'channel') {
        if (!(d.Channels || []).length) return uni.showToast({ title: this.$t('boss.recon.noFlow'), icon: 'none' })
        this.downloadCsv(`${this.$t('boss.recon.channelFile')}_${date}.csv`, [
          [this.$t('boss.recon.paymentMethod'), this.$t('boss.recon.salesCount'), this.$t('boss.recon.refundCount'), this.$t('cashier.orders.netIncome')],
          ...d.Channels.map(c => [this.payMethodLabel(c.method), c.salesCount || 0, c.refundCount || 0, c.net != null ? c.net : c.amount])
        ])
      } else if (r.key === 'dish') {
        if (!(d.Dishes || []).length) return uni.showToast({ title: this.$t('boss.recon.noDishes'), icon: 'none' })
        this.downloadCsv(`${this.$t('boss.recon.dishFile')}_${date}.csv`, [
          [this.$t('boss.recon.dish'), this.$t('boss.recon.quantity'), this.$t('boss.recon.salesAmount')],
          ...d.Dishes.map(x => [x.name, x.qty, x.amount])
        ])
      }
    }
  }
}
</script>

<style lang="scss" scoped>
.recon-page {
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

.date-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 14px 16px 0;
  background: #fff;
  border-radius: 14px;
  padding: 14px 16px;
  .dc-label { font-size: 12px; color: #94A3B8; }
  .dc-date { font-size: 18px; font-weight: 700; color: #0F172A; }
  .dc-cal { color: #64748B; }
}

.kpi-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin: 10px 16px 0;
  .kpi {
    width: calc(50% - 5px);
    box-sizing: border-box;
    background: #fff;
    border-radius: 14px;
    padding: 14px 16px;
    .k-label { display: block; font-size: 12px; color: #94A3B8; }
    .k-val {
      display: block;
      margin-top: 6px;
      font-size: 24px;
      font-weight: 700;
      &.dark { color: #0F172A; }
      &.green { color: #059669; }
      &.red { color: #DC2626; }
      &.orange { color: #D97706; }
    }
  }
}

.sec-label {
  display: block;
  margin: 16px 16px 8px;
  font-size: 13px;
  color: #64748B;
}

.export-list {
  margin: 0 16px;
  background: #fff;
  border-radius: 14px;
  padding: 0 16px;
  .exp-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 14px 0;
    border-bottom: 1px solid #F1F5F9;
    &:last-child { border-bottom: none; }
    .exp-ico {
      width: 38px; height: 38px;
      border-radius: 11px;
      display: flex; align-items: center; justify-content: center;
      color: #2563EB;
    }
    .exp-mid { flex: 1; }
    .exp-name { display: block; font-size: 14px; font-weight: 600; color: #0F172A; }
    .exp-desc { display: block; margin-top: 2px; font-size: 11px; color: #94A3B8; }
    .exp-down { color: #94A3B8; padding: 6px; }
  }
}

.card {
  margin: 12px 16px 0;
  background: #fff;
  border-radius: 14px;
  padding: 16px;
  .card-title { display: block; font-size: 15px; font-weight: 600; color: #0F172A; margin-bottom: 10px; }
  .ch-row {
    display: flex;
    align-items: baseline;
    padding: 8px 0;
    border-bottom: 1px dashed #EEF2F7;
    &:last-child { border-bottom: none; }
    .ch-name { flex: 1; font-size: 14px; color: #334155; }
    .ch-count { font-size: 12px; color: #94A3B8; margin-right: 14px; }
    .ch-amt { font-size: 14px; font-weight: 600; color: #0F172A; }
    .ch-amt.refund-amt, .refund-amt { color: #DC2626; }
  }
}
.card-title.refund-title { color: #DC2626; }

.notice {
  display: flex;
  gap: 8px;
  align-items: flex-start;
  margin: 14px 16px 0;
  background: #EFF6FF;
  border-radius: 12px;
  padding: 12px 14px;
  color: #2563EB;
  .notice-txt { flex: 1; font-size: 12px; line-height: 1.6; }
}

.bottom-pad { height: calc(env(safe-area-inset-bottom) + 24px); }
</style>
