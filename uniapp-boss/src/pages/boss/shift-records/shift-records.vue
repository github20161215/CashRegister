<template>
  <view class="shift-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">
          <text>{{ $t('boss.shifts.title') }}</text>
          <text v-if="summary.total" class="nb-sub">{{ $t('boss.shifts.count', { count: summary.total }) }}</text>
        </view>
      </view>
      <view class="nb-right">
        <view class="nb-btn" @click="refresh">
          <lsf-icon name="refresh" :size="20" />
        </view>
      </view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 顶部汇总 -->
      <view v-if="loaded" class="sum-card">
        <view class="sum">
          <view class="sum-num">{{ summary.total || 0 }}</view>
          <view class="sum-label">{{ $t('boss.shifts.total') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num c-blue">{{ summary.todayCount || 0 }}</view>
          <view class="sum-label">{{ $t('boss.shifts.today') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num" :class="summary.diffCount ? 'c-red' : 'c-gray'">{{ summary.diffCount || 0 }}</view>
          <view class="sum-label">{{ $t('boss.shifts.diffCount') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num c-orange">¥{{ formatMoney(summary.amount) }}</view>
          <view class="sum-label">{{ $t('boss.shifts.amount') }}</view>
        </view>
      </view>

      <!-- 筛选 tabs -->
      <scroll-view class="tabs" scroll-x :show-scrollbar="false">
        <view class="tabs-inner">
          <view
            v-for="t in filterTabs"
            :key="t.key"
            class="tab"
            :class="{ on: activeTab === t.key }"
            @click="switchTab(t.key)"
          >
            <text>{{ $t('boss.shifts.' + t.nameKey) }}</text>
          </view>
        </view>
      </scroll-view>

      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <text class="empty-icon">⚠️</text>
        <text class="empty-text">{{ error }}</text>
        <button class="retry" @click="refresh">{{ $t('boss.shifts.retry') }}</button>
      </view>

      <!-- 空态 -->
      <view v-else-if="!list.length" class="empty">
        <text class="empty-icon">🧾</text>
        <text class="empty-text">{{ $t('boss.shifts.empty') }}</text>
        <text class="empty-sub">{{ $t('boss.shifts.emptyHelp') }}</text>
      </view>

      <!-- 记录列表 -->
      <view v-else class="rec-list">
        <view v-for="r in list" :key="r.id" class="rec-card" @click="openDetail(r)">
          <view class="rec-top">
            <view class="rec-no">
              <text class="rec-name">{{ r.cashierName || '—' }}</text>
              <text class="rec-shift">{{ r.shiftNo }}</text>
            </view>
            <view class="rec-status" :class="r.status === '已交班' ? 'done' : 'open'">
              {{ statusLabel(r.status) }}
            </view>
          </view>
          <view class="rec-meta">
            <text>{{ r.shopName || r.shopCode }}</text>
            <text v-if="r.openedAt">{{ fmtRange(r) }}</text>
          </view>
          <view class="rec-nums">
            <view class="rn">
              <text class="rn-label">{{ $t('boss.shifts.actualReceived') }}</text>
              <text class="rn-val">¥{{ formatMoney(r.totalAmount) }}</text>
            </view>
            <view class="rn">
              <text class="rn-label">{{ $t('boss.shifts.actualCash') }}</text>
              <text class="rn-val">{{ r.status === '已交班' ? '¥' + formatMoney(r.actualCash) : '—' }}</text>
            </view>
            <view class="rn">
              <text class="rn-label">{{ $t('boss.shifts.difference') }}</text>
              <text
                v-if="r.status === '已交班'"
                class="rn-val"
                :class="Math.abs(r.diffCash) < 0.01 ? 'c-green' : 'c-red'"
              >{{ diffText(r.diffCash) }}</text>
              <text v-else class="rn-val">—</text>
            </view>
          </view>
        </view>

        <!-- 加载更多 -->
        <view v-if="hasMore" class="more" @click="loadMore">
          <text>{{ loading ? $t('boss.shifts.loading') : $t('boss.shifts.loadMore') }}</text>
        </view>
        <view v-else-if="list.length" class="end-tip">
          <text>{{ $t('boss.shifts.endCount', { count: total }) }}</text>
        </view>
      </view>

      <view class="bottom-space"></view>
    </scroll-view>

    <!-- ============ 详情抽屉 ============ -->
    <view v-if="detail" class="drawer-mask" @click="closeDetail">
      <view class="drawer" @click.stop>
        <view class="dw-head">
          <view class="dw-title">
            <text>{{ detail.cashierName || '—' }} · {{ detail.shiftNo }}</text>
            <text class="dw-status" :class="detail.status === '已交班' ? 'done' : 'open'">{{ statusLabel(detail.status) }}</text>
          </view>
          <view class="dw-actions">
            <view class="dw-print" :class="{ printing }" @click="printShift">
              <text>{{ printing ? $t('boss.shifts.printing') : '🖨 ' + $t('boss.shifts.print') }}</text>
            </view>
            <view class="dw-close" @click="closeDetail">✕</view>
          </view>
        </view>

        <scroll-view class="dw-body" scroll-y>
          <view class="dw-meta">
            <text>{{ detail.shopName || detail.shopCode }}</text>
            <text>{{ detail.openedAt }} ~ {{ detail.closedAt || $t('boss.shifts.inProgress') }}</text>
            <text v-if="detail.remark" class="dw-remark">{{ $t('boss.shifts.remark', { remark: detail.remark }) }}</text>
          </view>

          <!-- 资金对账 -->
          <view class="dw-card">
            <view class="dw-card-title">{{ $t('boss.shifts.funds') }}</view>
            <view class="dw-row"><text>{{ $t('boss.shifts.shiftReceived') }}</text><b class="c-blue">¥{{ formatMoney(detail.totalAmount) }}</b></view>
            <view class="dw-row"><text>{{ $t('boss.shifts.orders') }}</text><b>{{ $t('boss.shifts.ordersValue', { done: detail.doneCount, pending: detail.pendingCount }) }}</b></view>
            <view class="dw-row"><text>{{ $t('boss.shifts.discountTotal') }}</text><b class="c-red">-¥{{ formatMoney(detail.discountTotal) }}</b></view>
            <view class="dw-sep"></view>
            <view class="dw-row"><text>{{ $t('boss.shifts.openingCash') }}</text><b>¥{{ formatMoney(detail.openingCash) }}</b></view>
            <view class="dw-row"><text>{{ $t('boss.shifts.cashIncome') }}</text><b>+¥{{ formatMoney(detail.cashIncome) }}</b></view>
            <view class="dw-row"><text>{{ $t('boss.shifts.cashExpense') }}</text><b class="c-red">-¥{{ formatMoney(detail.cashExpense) }}</b></view>
            <view class="dw-row"><text>{{ $t('boss.shifts.expectedCash') }}</text><b>¥{{ formatMoney(detail.expectedCash) }}</b></view>
            <view class="dw-row"><text>{{ $t('boss.shifts.countedCash') }}</text><b>{{ detail.status === '已交班' ? '¥' + formatMoney(detail.actualCash) : '—' }}</b></view>
            <view class="dw-row big">
              <text>{{ $t('boss.shifts.difference') }}</text>
              <b v-if="detail.status === '已交班'" :class="Math.abs(detail.diffCash) < 0.01 ? 'c-green' : 'c-red'">
                {{ diffText(detail.diffCash) }}{{ Math.abs(detail.diffCash) < 0.01 ? '（' + $t('boss.shifts.balanced') + '）' : (detail.diffCash > 0 ? '（' + $t('boss.shifts.over') + '）' : '（' + $t('boss.shifts.short') + '）') }}
              </b>
              <b v-else>—</b>
            </view>
            <view class="dw-row"><text>{{ $t('boss.shifts.closedBy') }}</text><b>{{ detail.closedByName || '—' }}</b></view>
          </view>

          <!-- 收款方式 -->
          <view class="dw-card">
            <view class="dw-card-title">{{ $t('boss.shifts.payments') }}</view>
            <view class="dw-row" v-for="(v, k) in detail.payments" :key="k">
              <text>{{ payName(k) }}</text><b>¥{{ formatMoney(v) }}</b>
            </view>
          </view>

          <!-- 现金支出 -->
          <view class="dw-card" v-if="detail.cashouts && detail.cashouts.length">
            <view class="dw-card-title">{{ $t('boss.shifts.cashouts', { count: detail.cashouts.length }) }}</view>
            <view class="dw-row" v-for="(c, i) in detail.cashouts" :key="i">
              <text>{{ c.time }} {{ c.reason }}<template v-if="c.operatorName"> · {{ c.operatorName }}</template></text>
              <b class="c-red">-¥{{ formatMoney(c.amount) }}</b>
            </view>
          </view>

          <!-- 订单明细 -->
          <view class="dw-card" v-if="detail.details && detail.details.length">
            <view class="dw-card-title">{{ $t('boss.shifts.orderDetails', { count: detail.details.length }) }}</view>
            <view class="dw-row" v-for="(d, i) in detail.details" :key="i">
              <text>{{ d.time }} {{ d.tableNo ? $t('boss.shifts.tableOrder', { table: d.tableNo }) : '—' }} {{ payName(d.payMethod) || (d.settled ? $t('boss.shifts.settled') : $t('boss.shifts.unsettled')) }}</text>
              <b>¥{{ formatMoney(d.amount) }}</b>
            </view>
          </view>

          <!-- 菜品销量 -->
          <view class="dw-card" v-if="detail.sold && detail.sold.length">
            <view class="dw-card-title">{{ $t('boss.shifts.sold', { count: detail.sold.length }) }}</view>
            <view class="dw-row" v-for="(s, i) in detail.sold" :key="i">
              <text>{{ s.name }} ×{{ s.qty }}</text><b>¥{{ formatMoney(s.amount) }}</b>
            </view>
          </view>

          <view class="dw-bottom-space"></view>
        </scroll-view>
      </view>
    </view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import { formatMoney } from '@/utils/money.js'
import { goBackOr } from '@/utils/nav.js'

const PAY_NAMES = {
  scan: 'payScan', cash: 'payCash', card: 'payCard',
  member: 'payMember', group: 'payGroup', refund: 'payRefund'
}

export default {
  data() {
    return {
      list: [],
      total: 0,
      page: 1,
      pages: 1,
      summary: {},
      scope: 'shop',
      shopName: '',
      activeTab: '',
      filterTabs: [
        { key: '', nameKey: 'all' },
        { key: '已交班', nameKey: 'closed' },
        { key: '进行中', nameKey: 'ongoing' },
        { key: '__diff__', nameKey: 'diffCount' }
      ],
      loading: false,
      loaded: false,
      error: '',
      detail: null,
      printing: false
    }
  },
  computed: {
    hasMore() {
      return this.page < this.pages
    }
  },
  onLoad() {
    this.refresh()
  },
  methods: {
    formatMoney,
    goBack() { goBackOr('/pages/boss/dashboard/dashboard') },
    statusLabel(status) {
      if (status === '已交班') return this.$t('boss.shifts.closed')
      if (status === '进行中') return this.$t('boss.shifts.ongoing')
      return status
    },
    payName(k) {
      return PAY_NAMES[k] ? this.$t('boss.shifts.' + PAY_NAMES[k]) : k
    },
    diffText(v) {
      const n = Math.round((Number(v) || 0) * 100) / 100
      return (n >= 0 ? '+' : '-') + '¥' + formatMoney(Math.abs(n))
    },
    fmtRange(r) {
      const open = (r.openedAt || '').substring(11, 16)
      const close = r.closedAt ? (r.closedAt.substring(5, 16)) : this.$t('boss.shifts.inProgress')
      return `${open} ~ ${close}`
    },
    switchTab(key) {
      this.activeTab = key
      this.refresh()
    },
    refresh() {
      this.page = 1
      this.loaded = false
      this.error = ''
      this.load()
    },
    loadMore() {
      if (this.loading || !this.hasMore) return
      this.page += 1
      this.load(true)
    },
    async load(append = false) {
      this.loading = true
      try {
        const opts = { page: this.page, pageSize: 10 }
        if (this.activeTab === '已交班' || this.activeTab === '进行中') opts.status = this.activeTab
        if (this.activeTab === '__diff__') opts.onlyDiff = true
        const d = await boss.shiftList(opts)
        this.list = append ? this.list.concat(d.list || []) : (d.list || [])
        this.total = d.total || 0
        this.pages = d.pages || 1
        this.summary = d.summary || {}
        this.scope = d.scope || 'shop'
        this.shopName = d.shopName || ''
        this.loaded = true
      } catch (e) {
        this.error = (e && e.message) || this.$t('boss.shifts.loadFailed')
      } finally {
        this.loading = false
      }
    },
    async openDetail(r) {
      try {
        uni.showLoading({ title: this.$t('boss.shifts.loading') })
        const d = await boss.shiftDetail(r.id)
        this.detail = d
      } catch (e) {
        /* request 层已 toast */
      } finally {
        uni.hideLoading()
      }
    },
    closeDetail() {
      this.detail = null
    },
    /** 远程打印交班单（服务端直连门店网络小票机） */
    async printShift() {
      if (this.printing || !this.detail) return
      this.printing = true
      try {
        const res = await boss.shiftPrint({ id: this.detail.id })
        uni.showToast({ title: this.$t('boss.shifts.printSent', { printer: (res.printer && res.printer.name) || this.$t('boss.shifts.printerFallback') }), icon: 'none' })
      } catch (e) {
        /* 失败提示已由 request 层统一弹出 */
      } finally {
        this.printing = false
      }
    }
  }
}
</script>

<style scoped>
.shift-page {
  min-height: 100vh;
  background: #F4F6FA;
  display: flex;
  flex-direction: column;
}

/* 导航栏 */
.nb {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 16px;
  background: #fff;
}
.nb-btn { width: 34px; height: 34px; display: flex; align-items: center; justify-content: center; }
.nb-title-wrap { flex: 1; text-align: center; }
.nb-title { font-size: 17px; font-weight: 600; color: #1F2937; display: inline-flex; align-items: baseline; gap: 8px; }
.nb-sub { font-size: 12px; color: #8A94A6; font-weight: 400; }
.nb-right { width: 34px; display: flex; justify-content: flex-end; }

.body { flex: 1; }

/* 汇总卡 */
.sum-card {
  display: flex;
  background: #fff;
  margin: 12px 16px;
  border-radius: 12px;
  padding: 16px 0;
}
.sum { flex: 1; text-align: center; }
.sum-num { font-size: 18px; font-weight: 700; color: #1F2937; }
.sum-num.c-blue { color: #2563EB; }
.sum-num.c-red { color: #DC2626; }
.sum-num.c-orange { color: #EA580C; }
.sum-num.c-gray { color: #64748B; }
.sum-label { font-size: 11px; color: #8A94A6; margin-top: 4px; }
.sum-div { width: 1px; background: #F4F6FA; margin: 4px 0; }

/* 筛选 */
.tabs { background: #fff; padding: 0 16px 10px; white-space: nowrap; }
.tabs-inner { display: inline-flex; gap: 8px; }
.tab {
  padding: 6px 14px; border-radius: 14px; background: #F4F6FA;
  font-size: 13px; color: #64748B;
}
.tab.on { background: #2563EB; color: #fff; font-weight: 600; }

/* 骨架 / 空态 */
.skeleton { padding: 0 16px; }
.sk-block { background: #E9EDF3; border-radius: 10px; animation: pulse 1.2s infinite; }
.sk-card { height: 110px; margin-bottom: 12px; }
@keyframes pulse { 0%,100% { opacity: 1; } 50% { opacity: .55; } }
.empty { padding: 60px 30px; text-align: center; display: flex; flex-direction: column; align-items: center; gap: 8px; }
.empty-icon { font-size: 40px; }
.empty-text { font-size: 14px; color: #64748B; }
.empty-sub { font-size: 12px; color: #A0AEC0; line-height: 1.6; }
.retry {
  margin-top: 10px; padding: 8px 28px; font-size: 13px;
  background: #2563EB; color: #fff; border-radius: 8px;
}

/* 记录卡 */
.rec-list { padding: 4px 16px 0; }
.rec-card {
  background: #fff; border-radius: 12px; padding: 14px 16px; margin-bottom: 10px;
}
.rec-top { display: flex; justify-content: space-between; align-items: center; }
.rec-no { display: flex; align-items: baseline; gap: 8px; }
.rec-name { font-size: 15px; font-weight: 600; color: #1F2937; }
.rec-shift { font-size: 11px; color: #8A94A6; }
.rec-status {
  font-size: 11px; padding: 2px 10px; border-radius: 10px; font-weight: 600;
}
.rec-status.done { background: #ECFDF5; color: #059669; }
.rec-status.open { background: #EFF6FF; color: #2563EB; }
.rec-meta {
  display: flex; justify-content: space-between;
  font-size: 11px; color: #8A94A6; margin-top: 6px;
}
.rec-nums { display: flex; margin-top: 10px; padding-top: 10px; border-top: 1px solid #F4F6FA; }
.rn { flex: 1; }
.rn-label { display: block; font-size: 11px; color: #8A94A6; }
.rn-val { display: block; font-size: 14px; font-weight: 600; color: #1F2937; margin-top: 2px; }
.rn-val.c-green { color: #059669; }
.rn-val.c-red { color: #DC2626; }

.more { text-align: center; padding: 12px; font-size: 13px; color: #2563EB; }
.end-tip { text-align: center; padding: 12px; font-size: 11px; color: #A0AEC0; }

/* 详情抽屉 */
.drawer-mask {
  position: fixed; inset: 0; background: rgba(15, 23, 42, .5);
  z-index: 100; display: flex; align-items: flex-end;
}
.drawer {
  width: 100%; max-height: 85vh; background: #F4F6FA;
  border-radius: 16px 16px 0 0; display: flex; flex-direction: column;
}
.dw-head {
  display: flex; justify-content: space-between; align-items: center;
  background: #fff; padding: 14px 16px; border-radius: 16px 16px 0 0;
  border-bottom: 1px solid #F4F6FA;
}
.dw-title { font-size: 15px; font-weight: 600; color: #1F2937; display: flex; align-items: center; gap: 8px; }
.dw-status { font-size: 11px; padding: 2px 10px; border-radius: 10px; font-weight: 600; }
.dw-status.done { background: #ECFDF5; color: #059669; }
.dw-status.open { background: #EFF6FF; color: #2563EB; }
.dw-close { font-size: 16px; color: #8A94A6; padding: 4px 6px; }

.dw-actions { display: flex; align-items: center; gap: 8px; }
.dw-print {
  font-size: 13px; color: #2563EB; background: #EFF5FF;
  padding: 5px 12px; border-radius: 14px; font-weight: 500;
}
.dw-print.printing { color: #8A94A6; background: #F4F6FA; }
.dw-print:active { opacity: 0.7; }
.dw-body { flex: 1; padding: 12px 16px 0; }
.dw-meta {
  display: flex; flex-direction: column; gap: 2px;
  font-size: 12px; color: #64748B; padding: 2px 2px 10px;
}
.dw-remark { color: #B45309; }
.dw-card {
  background: #fff; border-radius: 12px; padding: 14px 16px; margin-bottom: 10px;
}
.dw-card-title { font-size: 14px; font-weight: 600; color: #1F2937; margin-bottom: 10px; }
.dw-row {
  display: flex; justify-content: space-between; align-items: center;
  padding: 5px 0; font-size: 13px; color: #64748B;
}
.dw-row b { font-size: 13px; color: #1F2937; font-weight: 600; text-align: right; }
.dw-row.big { padding-top: 9px; border-top: 1px dashed #F4F6FA; margin-top: 5px; }
.dw-row.big b { font-size: 15px; font-weight: 700; }
.dw-row .c-red { color: #DC2626; }
.dw-row .c-green { color: #059669; }
.dw-row .c-blue { color: #2563EB; }
.dw-sep { height: 1px; background: #F4F6FA; margin: 7px 0; }
.dw-bottom-space { height: 20px; }

.bottom-space { height: 20px; }
</style>
