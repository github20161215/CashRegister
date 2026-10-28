<template>
  <view class="orders-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.orders.title') }}</text>
      <view class="nav-right">
        <view class="nav-ico" @click="onSearchTap"><lsf-icon name="search" :size="19" /></view>
      </view>
    </view>

    <!-- 搜索框（点搜索图标展开） -->
    <view class="search-wrap" v-if="showSearch">
      <view class="search-box">
        <lsf-icon name="search" :size="15" />
        <input
          class="search-ipt"
          v-model="keyword"
          :placeholder="$t('boss.orders.searchPlaceholder')"
          confirm-type="search"
          @confirm="reload"
        />
        <lsf-icon v-if="keyword" name="close" :size="14" @click="clearKeyword" />
      </view>
    </view>

    <!-- 来源 tab -->
    <scroll-view class="tabs" scroll-x>
      <view class="tabs-inner">
        <view
          v-for="t in tabs" :key="t.key"
          class="t-item" :class="{ active: tab === t.key }"
          @click="switchTab(t.key)"
        >
          <text>{{ $t('boss.orders.' + t.nameKey) }} {{ counts[t.key] || 0 }}</text>
        </view>
      </view>
    </scroll-view>

    <!-- 下单日期筛选：接口默认不再返回全部历史订单 -->
    <view class="date-filter">
      <view class="date-presets">
        <text
          v-for="p in datePresets"
          :key="p.key"
          class="date-chip"
          :class="{ active: datePreset === p.key }"
          @click="setDatePreset(p.key)"
        >{{ $t('boss.orders.' + p.nameKey) }}</text>
      </view>
      <view class="date-pickers">
        <picker mode="date" :value="dateFrom" @change="changeDate('from', $event)">
          <view class="date-pick">{{ dateFrom || $t('boss.orders.unlimited') }}</view>
        </picker>
        <text class="date-sep">{{ $t('boss.orders.to') }}</text>
        <picker mode="date" :value="dateTo" @change="changeDate('to', $event)">
          <view class="date-pick">{{ dateTo || $t('boss.orders.unlimited') }}</view>
        </picker>
      </view>
    </view>

    <!-- 合计行 -->
    <view class="sum-row">
      <text class="sum-date">{{ summaryLabel }}</text>
      <view class="sum-right">
        <text class="sum-label">{{ $t('boss.orders.total') }}</text>
        <text class="sum-val">¥{{ fmt(sum) }}</text>
      </view>
    </view>

    <!-- 订单列表 -->
    <scroll-view class="list" scroll-y @scrolltolower="loadMore">
      <view class="order-card" v-for="o in list" :key="o.id" @click="goDetail(o)">
        <view class="oc-head">
          <view class="oc-left">
            <text class="oc-no">#{{ shortNo(o.orderNo) }}</text>
            <text class="oc-src">· {{ sourceLabel(o.source) }} {{ o.tableNo ? o.tableNo : '' }}</text>
          </view>
          <view class="oc-status" :class="statusCls(o.status)">{{ statusText(o.status) }}</view>
        </view>
        <text class="oc-summary">{{ o.summary || '—' }}</text>
        <view class="oc-foot">
          <text class="oc-time">{{ $t('boss.orders.orderedAt', { time: shortTime(o.time) }) }}<template v-if="o.paidAt"> · {{ $t('boss.orders.paidAt', { time: shortTime(o.paidAt) }) }}</template><template v-if="o.payMethod"> · {{ payMethodLabel(o.payMethod) }}</template><template v-if="o.memberName"> · {{ o.memberName }}</template></text>
          <text class="oc-amount" :class="{ refunded: o.status === '已退单', void: o.status === '已作废' || o.status === '已取消' }">¥{{ fmt(o.amount) }}</text>
        </view>
      </view>

      <view class="empty" v-if="!loading && list.length === 0">
        <lsf-icon name="doc" :size="42" />
        <text class="empty-text">{{ $t('boss.orders.empty') }}</text>
      </view>
      <view class="load-more" v-if="loading"><text>{{ $t('boss.orders.loading') }}</text></view>
      <view class="load-more" v-else-if="!hasMore && list.length > 0"><text>{{ $t('boss.orders.noMore') }}</text></view>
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
      tab: 'all',
      tabs: [
        { key: 'all', nameKey: 'all' },
        { key: 'dine', nameKey: 'dine' },
        { key: 'scan', nameKey: 'scan' },
        { key: 'takeout', nameKey: 'takeout' }
      ],
      counts: {},
      keyword: '',
      datePreset: 'today',
      dateFrom: '',
      dateTo: '',
      datePresets: [
        { key: 'today', nameKey: 'today' },
        { key: 'yesterday', nameKey: 'yesterday' },
        { key: 'week', nameKey: 'last7' },
        { key: 'all', nameKey: 'all' }
      ],
      showSearch: false,
      list: [],
      sum: 0,
      summaryText: '',
      page: 1,
      pages: 1,
      hasMore: false,
      loading: false
    }
  },
  computed: {
    summaryLabel() {
      if (!this.dateFrom && !this.dateTo) return this.$t('boss.orders.summaryAll')
      if (this.dateFrom && this.dateTo && this.dateFrom === this.dateTo) {
        return this.$t('boss.orders.summaryOnDate', { date: this.dateFrom })
      }
      return `${this.dateFrom || this.$t('boss.orders.unlimited')} ${this.$t('boss.orders.to')} ${this.dateTo || this.$t('boss.orders.unlimited')}`
    }
  },
  onLoad() {
    this.setDatePreset('today', false)
    this.reload()
  },
  onShow() {
    // 从详情返回时若有状态变化则刷新
    if (this._dirty) {
      this._dirty = false
      this.reload()
    }
  },
  methods: {
    goBack() { goBackOr('/pages/boss/dashboard/dashboard') },
    onSearchTap() {
      this.showSearch = !this.showSearch
      if (!this.showSearch && this.keyword) {
        this.keyword = ''
        this.reload()
      }
    },
    clearKeyword() {
      this.keyword = ''
      this.reload()
    },
    formatDate(d) {
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
    },
    setDatePreset(key, reload = true) {
      this.datePreset = key
      const now = new Date()
      if (key === 'today') {
        this.dateFrom = this.dateTo = this.formatDate(now)
      } else if (key === 'yesterday') {
        now.setDate(now.getDate() - 1)
        this.dateFrom = this.dateTo = this.formatDate(now)
      } else if (key === 'week') {
        const end = new Date()
        const start = new Date()
        start.setDate(start.getDate() - 6)
        this.dateFrom = this.formatDate(start)
        this.dateTo = this.formatDate(end)
      } else {
        this.dateFrom = ''
        this.dateTo = ''
      }
      if (reload) this.reload()
    },
    changeDate(which, e) {
      this.datePreset = 'custom'
      if (which === 'from') this.dateFrom = e.detail.value
      else this.dateTo = e.detail.value
      if (this.dateFrom && this.dateTo && this.dateFrom > this.dateTo) {
        const tmp = this.dateFrom
        this.dateFrom = this.dateTo
        this.dateTo = tmp
      }
      this.reload()
    },
    switchTab(k) {
      if (this.tab === k) return
      this.tab = k
      this.reload()
    },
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
    shortTime(t) {
      const s = String(t || '')
      return s.length >= 16 ? s.slice(11, 16) : s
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
    async reload() {
      this.page = 1
      this.list = []
      await this.fetchPage()
    },
    async loadMore() {
      if (this.loading || !this.hasMore) return
      this.page += 1
      await this.fetchPage()
    },
    async fetchPage() {
      this.loading = true
      try {
        const res = await boss.orderList({
          tab: this.tab,
          keyword: this.keyword,
          dateFrom: this.dateFrom,
          dateTo: this.dateTo,
          page: this.page,
          pageSize: 20
        })
        this.counts = res.counts || {}
        this.sum = res.sum || 0
        this.summaryText = res.summaryText || ''
        this.pages = res.pages || 1
        this.hasMore = this.page < this.pages
        this.list = this.page === 1 ? (res.list || []) : this.list.concat(res.list || [])
      } catch (e) { /* request 层已 toast */ }
      this.loading = false
    },
    goDetail(o) {
      uni.navigateTo({ url: '/pages/boss/order-detail/order-detail?id=' + o.id })
    }
  }
}
</script>

<style lang="scss" scoped>
.orders-page {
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
  .nav-right { display: flex; gap: 16px; }
  .nav-ico { width: 32px; height: 32px; display: flex; align-items: center; justify-content: flex-end; color: #334155; }
}

.search-wrap {
  background: #fff;
  padding: 0 16px 10px;
  .search-box {
    display: flex;
    align-items: center;
    gap: 8px;
    background: #F1F5F9;
    border-radius: 10px;
    padding: 8px 12px;
    color: #94A3B8;
    .search-ipt { flex: 1; font-size: 13px; color: #0F172A; }
  }
}

.tabs {
  background: #fff;
  padding: 4px 16px 12px;
  white-space: nowrap;
  .tabs-inner { display: inline-flex; gap: 8px; }
  .t-item {
    display: inline-block;
    padding: 8px 14px;
    border-radius: 10px;
    background: #fff;
    border: 1px solid #E2E8F0;
    font-size: 13px;
    color: #475569;
    &.active {
      background: #2563EB;
      border-color: #2563EB;
      color: #fff;
      font-weight: 500;
    }
  }
}

.date-filter {
  background: #fff;
  padding: 0 16px 10px;
  display: flex;
  flex-direction: column;
  gap: 7px;
}
.date-presets { display: flex; gap: 6px; flex: none; }
.date-chip {
  padding: 5px 9px;
  border-radius: 8px;
  background: #F1F5F9;
  color: #64748B;
  font-size: 12px;
}
.date-chip.active { background: #EFF4FF; color: #2563EB; font-weight: 600; }
.date-pickers { display: flex; align-items: center; gap: 5px; min-width: 0; }
.date-pick {
  flex: 1;
  min-width: 82px;
  padding: 5px 7px;
  border: 1px solid #E2E8F0;
  border-radius: 8px;
  color: #475569;
  font-size: 11px;
  text-align: center;
  box-sizing: border-box;
}
.date-sep { color: #94A3B8; font-size: 11px; flex: none; }

.sum-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 16px 4px;
  .sum-date { font-size: 12px; color: #94A3B8; }
  .sum-right {
    display: flex; align-items: baseline; gap: 6px;
    .sum-label { font-size: 12px; color: #64748B; }
    .sum-val { font-size: 16px; font-weight: 700; color: #0F172A; }
  }
}

.list { flex: 1; height: 0; }

.order-card {
  margin: 10px 16px 0;
  background: #fff;
  border-radius: 14px;
  padding: 14px 16px;
  .oc-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    .oc-left { display: flex; align-items: baseline; gap: 4px; }
    .oc-no { font-size: 15px; font-weight: 700; color: #0F172A; }
    .oc-src { font-size: 12px; color: #94A3B8; }
    .oc-status {
      font-size: 11px;
      padding: 3px 9px;
      border-radius: 999px;
      &.done { background: #ECFDF5; color: #059669; }
      &.doing { background: #EFF6FF; color: #2563EB; }
      &.refunded { background: #FEF2F2; color: #DC2626; }
      &.void { background: #F1F5F9; color: #94A3B8; }
    }
  }
  .oc-summary {
    display: block;
    margin-top: 10px;
    font-size: 14px;
    color: #0F172A;
    font-weight: 500;
  }
  .oc-foot {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    margin-top: 10px;
    .oc-time { font-size: 11px; color: #94A3B8; flex: 1; margin-right: 8px; }
    .oc-amount {
      font-size: 16px;
      font-weight: 700;
      color: #0F172A;
      &.refunded { color: #CBD5E1; text-decoration: line-through; }
      &.void { color: #CBD5E1; }
    }
  }
}

.empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 70px 0;
  color: #CBD5E1;
  .empty-text { margin-top: 12px; font-size: 13px; color: #94A3B8; }
}

.load-more { text-align: center; padding: 14px 0 4px; font-size: 12px; color: #94A3B8; }
.bottom-pad { height: calc(env(safe-area-inset-bottom) + 20px); }
</style>
