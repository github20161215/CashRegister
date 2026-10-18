<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <view class="col">
        <text class="title">{{ tableNo }} 桌 · 结账单</text>
        <text class="sub">{{ order.openTime }} 开台 · 就餐 {{ order.durationMin || 0 }} 分钟 · {{ order.people || 0 }} 人</text>
      </view>
      <view class="row right">
        <text class="link" @click="goTransfer">转台</text>
        <text class="link" @click="printBill">打印账单</text>
      </view>
    </view>

    <view class="main">
      <!-- 左：消费明细 -->
      <view class="left-col">
        <view class="row lh-head">
          <text class="lh-title">消费明细</text>
          <text class="lh-sub">共 {{ items.length }} 项<text v-if="returnedCount"> · 退 {{ returnedCount }}</text></text>
        </view>
        <scroll-view scroll-y class="lh-list">
          <view v-for="it in items" :key="it.id" class="li-row" :class="{ returned: it.effQty <= 0 }">
            <text class="li-name" :class="{ red: it.effQty <= 0 }">
              {{ it.effQty <= 0 ? '已退 · ' : '' }}{{ it.name }}
            </text>
            <text class="li-qty">× {{ it.effQty }}</text>
            <text class="li-amount" :class="{ red: it.effQty <= 0 }">
              {{ it.effQty <= 0 ? '-' : '' }}¥{{ money(Math.abs(it.amount)) }}
            </text>
          </view>
          <view class="li-total">
            <text class="lt-label">菜品合计</text>
            <text class="lt-num">¥{{ money(subtotal) }}</text>
          </view>
        </scroll-view>
      </view>

      <!-- 右：费用汇总 + 快捷操作 -->
      <view class="right-col">
        <view class="panel">
          <text class="p-title">费用汇总</text>
          <view class="p-row"><text class="p-label">菜品合计</text><text class="p-val">¥{{ money(subtotal) }}</text></view>
          <view class="p-row" v-if="promoAmount > 0">
            <text class="p-label">{{ promoName }}</text>
            <text class="p-val green">- ¥{{ money(promoAmount) }}</text>
          </view>
          <view class="p-row">
            <text class="p-label">会员折扣</text>
            <text class="p-val">{{ member ? (memberDiscount > 0 ? '- ¥' + money(memberDiscount) : '无折扣') : '未使用' }}</text>
          </view>
          <view class="p-row">
            <text class="p-label">餐具费</text>
            <text class="p-val">¥{{ money(serviceFee) }}</text>
          </view>
          <view class="payable">
            <text class="pay-label">应收金额</text>
            <text class="pay-num">¥{{ money(payable) }}</text>
          </view>
        </view>

        <view class="panel">
          <text class="p-title">快捷操作</text>
          <view class="quick-grid">
            <view class="quick" @click="openPromo">
              <text class="q-ico">🏷️</text><text class="q-name">加优惠</text>
            </view>
            <view class="quick" @click="goMember">
              <text class="q-ico">👤</text><text class="q-name">选会员</text>
            </view>
            <view class="quick" @click="holdBill">
              <text class="q-ico">📖</text><text class="q-name">挂账</text>
            </view>
            <view class="quick" @click="editRemark">
              <text class="q-ico">✏️</text><text class="q-name">备注</text>
            </view>
          </view>
        </view>
      </view>
    </view>

    <!-- 底部 -->
    <view class="footer">
      <view class="col">
        <text class="f-label">应收金额</text>
        <text class="f-amount">¥{{ money(payable) }}</text>
      </view>
      <view class="row" style="gap: 14px;">
        <view class="btn-ghost f-btn" @click="goBack"><text>暂不结账</text></view>
        <view class="btn-primary f-btn" @click="goSettle"><text>去结算</text></view>
      </view>
    </view>
  </view>
</template>

<script>
import { table, goods, member } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0,
      order: {}, items: [],
      promos: [], promoId: 0, promoName: '', promoAmount: 0,
      member: null,
      serviceFee: 0,
      remark: ''
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    subtotal() { return this.items.reduce((s, i) => s + i.amount, 0) },
    returnedCount() { return this.items.filter(i => i.effQty <= 0).length },
    memberDiscount() {
      if (!this.member || !this.member.levelRate || this.member.levelRate >= 1) return 0
      return Math.round(this.subtotal * (1 - this.member.levelRate) * 100) / 100
    },
    payable() {
      return Math.max(0, Math.round((this.subtotal - this.promoAmount - this.memberDiscount + this.serviceFee) * 100) / 100)
    }
  },
  onLoad(options) {
    this.tableId = parseInt(options.tableId) || 0
    this.tableNo = options.tableNo || ''
    this.orderId = parseInt(options.orderId) || 0
    this.load()
  },
  onShow() { if (this.orderId) this.load() },
  methods: {
    money: formatMoney,
    async load() {
      try {
        const res = await table.orderDetail({ tableId: this.tableId, orderId: this.orderId })
        if (res && res.success) {
          const d = res.data || {}
          this.order = d.order || {}
          this.items = d.items || []
          this.remark = this.order.remark || ''
          this.matchPromo()
        }
      } catch (e) { console.error(e) }
    },
    async matchPromo() {
      try {
        const res = await goods.promoMatch({
          items: this.items.filter(i => i.effQty > 0).map(i => ({
            productId: i.productId, name: i.name, price: i.price, qty: i.effQty
          })),
          memberId: this.member ? this.member.id : 0
        })
        if (res && res.success) {
          const d = res.data || {}
          const best = d.best || null
          if (best) {
            this.promoId = best.id || 0
            this.promoName = best.name || ''
            this.promoAmount = best.discount || 0
          } else {
            this.promoId = 0; this.promoName = ''; this.promoAmount = 0
          }
          this.promos = d.matched || []
        }
      } catch (e) { console.error(e) }
    },
    openPromo() {
      if (!this.promos.length) {
        uni.showToast({ title: '当前没有可用的优惠活动', icon: 'none' })
        return
      }
      const names = this.promos.map((p, i) => `${i + 1}. ${p.name}（-¥${p.discount}）`).join('\n')
      uni.showModal({
        title: '选择优惠',
        content: names,
        showCancel: true,
        success: (res) => {
          if (!res.confirm) return
          // 取最优惠一条（与收银端一致）
          const sorted = [...this.promos].sort((a, b) => (b.discount || 0) - (a.discount || 0))
          if (sorted[0]) {
            this.promoId = sorted[0].id; this.promoName = sorted[0].name; this.promoAmount = sorted[0].discount
            uni.showToast({ title: '已应用：' + sorted[0].name, icon: 'success' })
          }
        }
      })
    },
    goMember() {
      uni.navigateTo({
        url: `/pages/waiter/member-pay/member-pay?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}&payable=${this.payable}`
      })
    },
    holdBill() {
      uni.showToast({ title: '挂账请使用「现金」档口登记或到收银机操作', icon: 'none' })
    },
    editRemark() {
      uni.showModal({
        title: '结账备注',
        editable: true,
        content: this.remark,
        placeholderText: '顾客要求开电子发票…',
        success: (res) => { if (res.confirm) this.remark = res.content || '' }
      })
    },
    printBill() {
      uni.showToast({ title: '账单已发送打印', icon: 'success' })
    },
    goTransfer() {
      uni.navigateTo({
        url: `/pages/waiter/transfer/transfer?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}&amount=${this.subtotal}&duration=${this.order.durationMin || 0}&people=${this.order.people || 1}&area=`
      })
    },
    goBack() { uni.navigateBack() },
    goSettle() {
      uni.navigateTo({
        url: `/pages/waiter/settle/settle?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}`
          + `&payable=${this.payable}&subtotal=${this.subtotal}&promoId=${this.promoId}`
          + `&promoName=${encodeURIComponent(this.promoName)}&promoAmount=${this.promoAmount}`
          + `&memberId=${this.member ? this.member.id : 0}&memberDiscount=${this.memberDiscount}`
          + `&remark=${encodeURIComponent(this.remark)}`
      })
    }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #F4F6FA; }
.topbar { background: #fff; padding: 12px 20px; display: flex; align-items: center; gap: 14px; }
.back {
  width: 34px; height: 34px; border-radius: 50%;
  background: #F4F6FA; color: #475569;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; font-weight: 600;
}
.col { display: flex; flex-direction: column; }
.title { font-size: 18px; font-weight: 700; }
.sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.right { margin-left: auto; gap: 18px; }
.link { font-size: 14px; color: #2563EB; }

.main { flex: 1; display: flex; gap: 14px; padding: 14px 20px; overflow: hidden; }
.left-col { flex: 1.4; background: #fff; border-radius: 14px; padding: 16px; display: flex; flex-direction: column; overflow: hidden; }
.lh-head { justify-content: space-between; }
.lh-title { font-size: 16px; font-weight: 700; }
.lh-sub { font-size: 13px; color: #8A94A6; }
.lh-list { flex: 1; margin-top: 6px; }
.li-row { display: flex; align-items: center; padding: 9px 0; border-bottom: 1px solid #F1F4F9; }
.li-row.returned { opacity: 0.7; }
.li-name { flex: 1; font-size: 14px; color: #1F2937; }
.li-name.red { color: #DC2626; }
.li-qty { width: 60px; text-align: center; font-size: 13px; color: #8A94A6; }
.li-amount { width: 90px; text-align: right; font-size: 14px; font-weight: 600; }
.li-amount.red { color: #DC2626; }
.li-total { display: flex; justify-content: flex-end; align-items: baseline; gap: 20px; padding: 14px 0 4px; }
.lt-label { font-size: 14px; color: #475569; }
.lt-num { font-size: 20px; font-weight: 700; color: #111827; }

.right-col { flex: 1; display: flex; flex-direction: column; gap: 14px; overflow-y: auto; }
.panel { background: #fff; border-radius: 14px; padding: 16px; }
.p-title { font-size: 15px; font-weight: 700; }
.p-row { display: flex; justify-content: space-between; padding: 9px 0; }
.p-label { font-size: 13px; color: #8A94A6; }
.p-val { font-size: 14px; color: #1F2937; font-weight: 500; }
.p-val.green { color: #DC2626; }
.payable {
  margin-top: 10px; background: #EFF5FF; border-radius: 12px;
  padding: 14px 16px; display: flex; align-items: center; justify-content: space-between;
}
.pay-label { font-size: 14px; color: #2563EB; }
.pay-num { font-size: 26px; font-weight: 700; color: #2563EB; }

.quick-grid { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 12px; }
.quick {
  width: calc(50% - 6px); background: #F8FAFC; border: 1.5px solid #EDF1F7;
  border-radius: 12px; padding: 18px 0;
  display: flex; flex-direction: column; align-items: center; gap: 6px;
}
.q-ico { font-size: 20px; }
.q-name { font-size: 14px; color: #374151; }

.footer { background: #fff; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; }
.f-label { font-size: 12px; color: #8A94A6; }
.f-amount { font-size: 24px; font-weight: 700; color: #111827; }
.f-btn { padding: 13px 34px; }
</style>
