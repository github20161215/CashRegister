<template>
  <view class="recon-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">对账报表</text>
      <view class="nav-right"></view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 对账日期 -->
      <view class="date-card">
        <view class="dc-left">
          <text class="dc-label">对账日期</text>
          <view class="dc-date-row">
            <picker mode="date" :value="date" @change="changeDate">
              <text class="dc-date">{{ d.Date || date }} {{ d.Weekday || '' }}</text>
            </picker>
          </view>
        </view>
        <view class="dc-cal"><lsf-icon name="doc" :size="20" /></view>
      </view>

      <!-- 四指标卡 -->
      <view class="kpi-grid">
        <view class="kpi">
          <text class="k-label">营业额</text>
          <text class="k-val dark">¥{{ fmtShort(d.Revenue) }}</text>
        </view>
        <view class="kpi">
          <text class="k-label">实收合计</text>
          <text class="k-val green">¥{{ fmtShort(d.Received) }}</text>
        </view>
        <view class="kpi">
          <text class="k-label">退款</text>
          <text class="k-val red">¥{{ fmtShort(d.Refund) }}</text>
        </view>
        <view class="kpi">
          <text class="k-label">优惠让利</text>
          <text class="k-val orange">¥{{ fmtShort(d.Discount) }}</text>
        </view>
      </view>

      <!-- 可导出的报表 -->
      <text class="sec-label">可导出的报表</text>
      <view class="export-list">
        <view class="exp-item" v-for="(r, i) in exports" :key="i" @click="doExport(r)">
          <view class="exp-ico" :style="{ background: r.bg }">
            <lsf-icon :name="r.icon" :size="18" />
          </view>
          <view class="exp-mid">
            <text class="exp-name">{{ r.name }}</text>
            <text class="exp-desc">{{ r.desc }}</text>
          </view>
          <view class="exp-down"><lsf-icon name="back" :size="16" style="transform: rotate(90deg)" /></view>
        </view>
      </view>

      <!-- 支付渠道明细（当日有数据时展示） -->
      <view class="card" v-if="(d.Channels || []).length">
        <text class="card-title">支付渠道对账（{{ d.Date }}）</text>
        <view class="ch-row" v-for="(c, i) in d.Channels" :key="i">
          <text class="ch-name">{{ c.method }}</text>
          <text class="ch-count">{{ c.count }} 笔</text>
          <text class="ch-amt">¥{{ fmt(c.amount) }}</text>
        </view>
      </view>

      <!-- 提示条 -->
      <view class="notice">
        <lsf-icon name="warn" :size="14" />
        <text class="notice-txt">报表数据来自收银机本地流水，断网期间的订单会在恢复联网后自动补齐，不会丢单。</text>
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
      d: { Channels: [], Shifts: [], Dishes: [] },
      exports: [
        { key: 'shift',   name: '交班对账',     desc: '按班次汇总，核对现金与差额', icon: 'clock', bg: '#EFF6FF' },
        { key: 'daily',   name: '日结汇总',     desc: '当日营收、退款、折扣一览',   icon: 'book',  bg: '#EFF6FF' },
        { key: 'channel', name: '支付渠道对账', desc: '微信 / 支付宝 / 会员余额分账', icon: 'pay', bg: '#EFF6FF' },
        { key: 'dish',    name: '菜品销售报表', desc: '销量、毛利、退菜排行',       icon: 'dish',  bg: '#EFF6FF' }
      ]
    }
  },
  onLoad() {
    this.date = this.today()
    this.loadData()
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
    fmt(n) {
      return Number(n || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    },
    fmtShort(n) {
      const v = Number(n || 0)
      return v.toLocaleString('zh-CN', { maximumFractionDigits: 0 })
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
        if (!(d.Shifts || []).length) return uni.showToast({ title: '当日无交班记录', icon: 'none' })
        this.downloadCsv(`交班对账_${date}.csv`, [
          ['班次号', '收银员', '开班时间', '关班时间', '营业额', '现金', '现金差额', '状态'],
          ...d.Shifts.map(s => [s.shiftNo, s.cashierName, s.openedAt, s.closedAt, s.totalAmount, s.cashAmount, s.diffCash, s.status])
        ])
      } else if (r.key === 'daily') {
        this.downloadCsv(`日结汇总_${date}.csv`, [
          ['日期', date],
          ['营业额', d.Revenue || 0],
          ['实收合计', d.Received || 0],
          ['退款', d.Refund || 0],
          ['优惠让利', d.Discount || 0],
          [],
          ['支付渠道', '笔数', '金额'],
          ...(d.Channels || []).map(c => [c.method, c.count, c.amount])
        ])
      } else if (r.key === 'channel') {
        if (!(d.Channels || []).length) return uni.showToast({ title: '当日无收款流水', icon: 'none' })
        this.downloadCsv(`支付渠道对账_${date}.csv`, [
          ['支付方式', '笔数', '金额'],
          ...d.Channels.map(c => [c.method, c.count, c.amount])
        ])
      } else if (r.key === 'dish') {
        if (!(d.Dishes || []).length) return uni.showToast({ title: '当日无菜品销售', icon: 'none' })
        this.downloadCsv(`菜品销售报表_${date}.csv`, [
          ['菜品', '销量', '销售额'],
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
  }
}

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
