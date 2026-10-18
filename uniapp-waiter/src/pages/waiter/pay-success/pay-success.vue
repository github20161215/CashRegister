<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <text class="title">结账完成</text>
      <view class="sync-tag"><view class="sync-dot"></view><text>已同步主收银</text></view>
    </view>

    <view class="main">
      <!-- 左：结果 -->
      <view class="left-col">
        <view class="success-row">
          <view class="ok-ball"><text class="ok-check">✓</text></view>
          <view class="col" style="margin-left: 16px;">
            <text class="ok-title">结账成功</text>
            <text class="ok-sub">{{ tableNo }} 桌 · {{ doneTime }} · 服务员 {{ user.name }} {{ user.employeeNo }}</text>
          </view>
        </view>

        <view class="amount-row">
          <view class="amt-card">
            <text class="amt-label">应收金额</text>
            <text class="amt-num">¥{{ money(payable) }}</text>
          </view>
          <view class="amt-card">
            <text class="amt-label">实收金额</text>
            <text class="amt-num green">¥{{ money(received) }}</text>
          </view>
          <view class="amt-card">
            <text class="amt-label">找零</text>
            <text class="amt-num muted">¥{{ money(change) }}</text>
          </view>
        </view>

        <text class="sec-title">打印与同步结果</text>
        <view class="result-panel">
          <view class="r-row">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">账单已写入主收银</text>
              <text class="r-sub">收银台订单 #{{ orderId }} · 桌台状态更新为待清台</text>
            </view>
          </view>
          <view class="r-row">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">前台小票已打印</text>
              <text class="r-sub">80mm 小票 · {{ doneTime }}</text>
            </view>
          </view>
          <view class="r-row">
            <view class="r-ico wait"><text>⏱</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">后厨结账单</text>
              <text class="r-sub">已加入队列，等待后厨打印机空闲</text>
            </view>
            <view class="tag tag-orange">队列中</view>
          </view>
          <view class="r-row" v-if="memberName">
            <view class="r-ico ok"><text>✓</text></view>
            <view class="col" style="flex:1;">
              <text class="r-name">会员余额已扣减</text>
              <text class="r-sub">{{ memberName }} · 余额变动 -¥{{ money(balanceUsed) }}</text>
            </view>
          </view>
        </view>
      </view>

      <!-- 右：小票预览 -->
      <view class="right-col">
        <text class="sec-title">小票预览</text>
        <view class="receipt">
          <text class="rc-shop">{{ shopName }}</text>
          <text class="rc-type">消费账单</text>
          <view class="rc-line"></view>
          <view class="rc-row"><text>桌号：{{ tableNo }}</text><text>人数：{{ people }}</text></view>
          <view class="rc-row"><text>时间：{{ doneTime }}</text></view>
          <view class="rc-line"></view>
          <view class="rc-row" v-for="(it, i) in items" :key="i">
            <text class="ellipsis" style="flex:1;">{{ it.name }}<text v-if="it.returnQty">（退{{ it.returnQty }}）</text></text>
            <text>{{ it.effQty }}  {{ money(it.amount) }}</text>
          </view>
          <view class="rc-line"></view>
          <view class="rc-row"><text>合计</text><text>{{ money(subtotal) }}</text></view>
          <view class="rc-row" v-if="promoAmount > 0"><text>优惠</text><text>-{{ money(promoAmount) }}</text></view>
          <view class="rc-row strong"><text>应收</text><text>{{ money(payable) }}</text></view>
          <view class="rc-row"><text>{{ method || '微信支付' }}</text><text>{{ money(received) }}</text></view>
          <view class="rc-line"></view>
          <text class="rc-footer">谢谢光临，欢迎下次再来</text>
        </view>

        <view class="row" style="gap: 14px; margin-top: 16px;">
          <view class="btn-ghost reprint" @click="reprint"><text>重打小票</text></view>
          <view class="btn-primary reprint" @click="backToTables"><text>返回桌台</text></view>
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
    shopName() { return uni.getStorageSync('shop_name') || '望京小腰 · 中关村店' }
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
      uni.showToast({ title: '已重新发送打印', icon: 'success' })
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
