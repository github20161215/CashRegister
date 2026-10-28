<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <text class="title">{{ $t('waiter.paySuccess.title') }}</text>
      <view class="sync-tag"><view class="sync-dot"></view><text>{{ $t('waiter.paySuccess.syncedCashier') }}</text></view>
    </view>

    <view class="main">
      <!-- 左：结果 -->
      <view class="left-col">
        <view class="success-row">
          <view class="ok-ball"><text class="ok-check">✓</text></view>
          <view class="col" style="margin-left: 16px;">
            <text class="ok-title">{{ $t('waiter.paySuccess.success') }}</text>
            <text class="ok-sub">{{ $t('waiter.paySuccess.summary', { table: tableNo, time: doneTime, name: user.name, employeeNo: user.employeeNo }) }}</text>
          </view>
        </view>

        <view class="amount-row">
          <view class="amt-card">
            <text class="amt-label">{{ $t('waiter.paySuccess.due') }}</text>
            <text class="amt-num">¥{{ money(payable) }}</text>
          </view>
          <view class="amt-card">
            <text class="amt-label">{{ $t('waiter.paySuccess.received') }}</text>
            <text class="amt-num green">¥{{ money(received) }}</text>
          </view>
          <view class="amt-card">
            <text class="amt-label">{{ $t('waiter.paySuccess.change') }}</text>
            <text class="amt-num muted">¥{{ money(change) }}</text>
          </view>
        </view>

        <text class="sec-title">{{ $t('waiter.paySuccess.printSync') }}</text>
        <view class="result-panel">
          <view class="r-row">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.written') }}</text>
              <text class="r-sub">{{ $t('waiter.paySuccess.writtenHelp', { orderId }) }}</text>
            </view>
          </view>
          <view class="r-row">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.frontPrinted') }}</text>
              <text class="r-sub">{{ $t('waiter.paySuccess.frontPrintedHelp', { time: doneTime }) }}</text>
            </view>
          </view>
          <view class="r-row">
            <view class="r-ico wait"><text>⏱</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.kitchenTicket') }}</text>
              <text class="r-sub">{{ $t('waiter.paySuccess.kitchenQueuedHelp') }}</text>
            </view>
            <view class="tag tag-orange">{{ $t('waiter.paySuccess.queued') }}</view>
          </view>
          <view class="r-row" v-if="memberName">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">{{ $t('waiter.paySuccess.memberDeducted') }}</text>
              <text class="r-sub">{{ $t('waiter.paySuccess.memberDeductedHelp', { name: memberName, amount: money(balanceUsed) }) }}</text>
            </view>
          </view>
        </view>
      </view>

      <!-- 右：小票预览 -->
      <view class="right-col">
        <text class="sec-title">{{ $t('waiter.paySuccess.preview') }}</text>
        <view class="receipt">
          <text class="rc-shop">{{ shopName }}</text>
          <text class="rc-type">{{ $t('waiter.paySuccess.billType') }}</text>
          <view class="rc-line"></view>
          <view class="rc-row"><text>{{ $t('waiter.paySuccess.table', { table: tableNo }) }}</text><text>{{ $t('waiter.paySuccess.people', { count: people }) }}</text></view>
          <view class="rc-row"><text>{{ $t('waiter.paySuccess.time', { time: doneTime }) }}</text></view>
          <view class="rc-line"></view>
          <view class="rc-row" v-for="(it, i) in items" :key="i">
            <text class="ellipsis" style="flex:1;">{{ it.name }}<text v-if="it.returnQty">{{ $t('waiter.paySuccess.returnedSuffix', { count: it.returnQty }) }}</text></text>
            <text>{{ it.effQty }}  {{ money(it.amount) }}</text>
          </view>
          <view class="rc-line"></view>
          <view class="rc-row"><text>{{ $t('waiter.paySuccess.total') }}</text><text>{{ money(subtotal) }}</text></view>
          <view class="rc-row" v-if="promoAmount > 0"><text>{{ $t('waiter.paySuccess.discount') }}</text><text>-{{ money(promoAmount) }}</text></view>
          <view class="rc-row strong"><text>{{ $t('waiter.paySuccess.dueShort') }}</text><text>{{ money(payable) }}</text></view>
          <view class="rc-row"><text>{{ methodLabel }}</text><text>{{ money(received) }}</text></view>
          <view class="rc-line"></view>
          <text class="rc-footer">{{ $t('waiter.paySuccess.thanks') }}</text>
        </view>

        <view class="row" style="gap: 14px; margin-top: 16px;">
          <view class="btn-ghost reprint" @click="reprint"><text>{{ $t('waiter.paySuccess.reprint') }}</text></view>
          <view class="btn-primary reprint" @click="backToTables"><text>{{ $t('waiter.paySuccess.backTables') }}</text></view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { table } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0, people: 2,
      payable: 0, received: 0, change: 0,
      subtotal: 0, promoAmount: 0,
      method: '', memberName: '', balanceUsed: 0,
      items: [],
      doneTime: ''
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    shopName() { return uni.getStorageSync('shop_name') || this.$t('waiter.common.shop') },
    methodLabel() {
      const keys = {
        微信支付: 'waiter.settle.wechat',
        微信: 'waiter.settle.wechat',
        支付宝: 'waiter.settle.alipay',
        现金: 'waiter.settle.cash',
        银行卡: 'waiter.settle.bank',
        会员结账: 'waiter.memberPay.checkoutMethod',
        扫码支付: 'waiter.settle.scanPay'
      }
      return this.method ? (keys[this.method] ? this.$t(keys[this.method]) : this.method) : this.$t('waiter.paySuccess.defaultMethod')
    }
  },
  onLoad(options) {
    this.tableId = parseInt(options.tableId) || 0
    this.tableNo = options.tableNo || ''
    this.orderId = parseInt(options.orderId) || 0
    this.payable = parseFloat(options.payable) || 0
    this.received = parseFloat(options.received) || 0
    this.change = parseFloat(options.change) || 0
    this.method = decodeURIComponent(options.method || '')
    this.memberName = decodeURIComponent(options.memberName || '')
    this.balanceUsed = parseFloat(options.balanceUsed) || 0
    const d = new Date()
    const p = n => String(n).padStart(2, '0')
    this.doneTime = `${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`
    this.loadDetail()
  },
  methods: {
    money: formatMoney,
    async loadDetail() {
      try {
        const res = await table.orderDetail({ tableId: this.tableId, orderId: this.orderId })
        if (res && res.success) {
          const d = res.data || {}
          this.items = d.items || []
          this.subtotal = this.items.reduce((s, i) => s + i.amount, 0)
          this.people = (d.order && d.order.people) || 2
          if (d.shopName) uni.setStorageSync('shop_name', d.shopName)
        }
      } catch (e) { console.error(e) }
    },
    reprint() {
      uni.showToast({ title: this.$t('waiter.paySuccess.reprintSent'), icon: 'success' })
    },
    backToTables() {
      uni.reLaunch({ url: '/pages/waiter/table-overview/table-overview' })
    }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #F4F6FA; }
.topbar { background: #fff; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; }
.title { font-size: 18px; font-weight: 700; }
.sync-tag { display: flex; align-items: center; gap: 6px; font-size: 13px; color: #0D9488; }
.sync-dot { width: 8px; height: 8px; border-radius: 50%; background: #10B981; }

.main { flex: 1; display: flex; gap: 16px; padding: 16px 20px; overflow: hidden; }
.left-col { flex: 1.3; display: flex; flex-direction: column; overflow-y: auto; }
.success-row { display: flex; align-items: center; }
.ok-ball {
  width: 54px; height: 54px; border-radius: 50%; background: #D1FAE5;
  display: flex; align-items: center; justify-content: center;
}
.ok-check { color: #10B981; font-size: 26px; font-weight: 700; }
.ok-title { font-size: 22px; font-weight: 700; color: #111827; }
.ok-sub { font-size: 13px; color: #8A94A6; margin-top: 4px; }

.amount-row { display: flex; gap: 14px; margin-top: 20px; }
.amt-card { flex: 1; background: #fff; border-radius: 14px; padding: 16px; }
.amt-label { font-size: 12px; color: #8A94A6; }
.amt-num { display: block; font-size: 22px; font-weight: 700; color: #111827; margin-top: 8px; }
.amt-num.green { color: #10B981; }
.amt-num.muted { color: #B0BAC9; }

.sec-title { font-size: 14px; font-weight: 700; color: #111827; margin: 18px 0 8px; }
.result-panel { background: #fff; border-radius: 14px; padding: 6px 16px; }
.r-row { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid #F1F4F9; }
.r-row:last-child { border-bottom: none; }
.r-ico {
  width: 26px; height: 26px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; font-size: 13px;
}
.r-ico.ok { background: #D1FAE5; color: #10B981; }
.r-ico.wait { background: #FEF3C7; color: #F59E0B; }
.r-name { font-size: 14px; font-weight: 600; }
.r-sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }

.right-col { flex: 1; overflow-y: auto; }
.receipt { background: #fff; border-radius: 14px; padding: 18px 20px; }
.rc-shop { display: block; text-align: center; font-size: 16px; font-weight: 700; }
.rc-type { display: block; text-align: center; font-size: 12px; color: #8A94A6; margin-top: 4px; }
.rc-line { border-top: 1px dashed #E1E6EF; margin: 10px 0; }
.rc-row { display: flex; justify-content: space-between; font-size: 13px; color: #374151; padding: 3px 0; }
.rc-row.strong { font-weight: 700; color: #111827; }
.rc-footer { display: block; text-align: center; font-size: 12px; color: #8A94A6; margin-top: 8px; }
.reprint { flex: 1; height: 48px; }
</style>
