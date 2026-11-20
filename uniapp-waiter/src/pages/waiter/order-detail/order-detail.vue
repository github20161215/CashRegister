<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <view class="col">
        <text class="title">{{ $t('waiter.orderDetail.title', { table: tableNo }) }}</text>
        <text class="sub">{{ $t('waiter.orderDetail.summary', { time: order.openTime, qty: order.qtyCount || 0, amount: money(orderAmount) }) }}</text>
      </view>
      <view class="row right">
        <view class="tag tag-orange big">{{ $t('waiter.orderDetail.kitchenPreparing') }}</view>
        <view class="add-link" @click="goAddMore">{{ $t('waiter.orderDetail.addDishes') }}</view>
      </view>
    </view>

    <scroll-view scroll-y class="list">
      <view v-for="it in items" :key="it.id" class="item-row" :class="{ returned: it.effQty <= 0 }">
        <view class="it-icon" :style="{ background: it.effQty > 0 ? iconBg(it.name) : '#F1F4F9' }">
          <text v-if="it.effQty <= 0" class="it-trash">🗑</text>
          <view v-else class="it-ball" :style="{ background: iconColor(it.name) }"></view>
        </view>
        <view class="it-info">
          <text class="it-name" :class="{ lineThrough: it.effQty <= 0 }">{{ it.name }}</text>
          <text class="it-state" v-if="it.effQty <= 0">
            {{ $t('waiter.orderDetail.returnedState', { time: timeText, qty: it.returnQty, user: user.name, reason: returnReason }) }}
          </text>
          <text class="it-state" v-else-if="it.servedQty > 0">{{ $t('waiter.orderDetail.servedState', { time: it.servedTime || timeText }) }}</text>
          <text class="it-state" v-else>{{ $t('waiter.orderDetail.makingState', { time: order.openTime }) }}</text>
        </view>
        <text class="it-qty">× {{ it.effQty }}</text>
        <view class="it-actions" v-if="it.effQty > 0">
          <view class="mini-btn blue" @click="addOne(it)">{{ $t('waiter.orderDetail.addOne') }}</view>
          <view class="mini-btn" :class="canReturn(it) ? 'red' : 'gray'" @click="doReturn(it)">
            {{ canReturn(it) ? $t('waiter.orderDetail.returnDish') : $t('waiter.orderDetail.cannotReturn') }}
          </view>
        </view>
        <view v-else class="it-actions">
          <view class="tag tag-red">{{ $t('waiter.orderDetail.returnedTag') }}</view>
        </view>
      </view>

      <view class="notice">
        <text class="notice-ico">⚠️</text>
        <text class="notice-text">{{ $t('waiter.orderDetail.notice') }}</text>
      </view>
    </scroll-view>

    <view class="footer">
      <view class="col">
        <text class="f-label">{{ $t('waiter.orderDetail.receivable') }}<text v-if="returnedTotal > 0">{{ $t('waiter.orderDetail.returnedSummary', { count: returnedItemCount, amount: money(returnedTotal) }) }}</text></text>
        <text class="f-amount">¥{{ money(orderAmount) }}</text>
      </view>
      <view class="row" style="gap: 14px;">
        <view class="btn-ghost f-btn" @click="printAddMenu"><text>{{ $t('waiter.orderDetail.printAddMenu') }}</text></view>
        <!-- 服务员端结账预留隐藏：当前统一到收银台 / 吧台结账，恢复见 common/features.js -->
        <view v-if="checkoutEnabled" class="btn-primary f-btn" @click="goCheckout"><text>{{ $t('waiter.orderDetail.checkout') }}</text></view>
      </view>
    </view>
  </view>
</template>

<script>
import { table } from '@/api/index.js'
import { WAITER_CHECKOUT_ENABLED } from '@/common/features.js'
import { formatMoney } from '@/utils/money.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0,
      order: {},
      items: [],
      returnReason: '',
      timeText: '',
      checkoutEnabled: WAITER_CHECKOUT_ENABLED
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    orderAmount() {
      return this.items.reduce((s, i) => s + i.price * i.effQty, 0)
    },
    returnedTotal() {
      return this.items.reduce((s, i) => s + i.price * i.returnQty, 0)
    },
    returnedItemCount() {
      return this.items.filter(i => i.returnQty > 0).length
    }
  },
  onLoad(options) {
    this.tableId = parseInt(options.tableId) || 0
    this.tableNo = options.tableNo || ''
    this.orderId = parseInt(options.orderId) || 0
    this.returnReason = this.$t('waiter.orderDetail.defaultReturnReason')
    this.load()
  },
  onShow() { if (this.orderId) this.load() },
  methods: {
    money: formatMoney,
    iconBg(name) {
      return ['#FEF3E2', '#FDE8E8', '#E8F5EE', '#EEF2FF', '#F3E8FF'][(name || '?').charCodeAt(0) % 5]
    },
    iconColor(name) {
      return ['#F59E0B', '#EF4444', '#10B981', '#6366F1', '#A855F7'][(name || '?').charCodeAt(0) % 5]
    },
    async load() {
      try {
        const res = await table.orderDetail({ tableId: this.tableId, orderId: this.orderId })
        if (res && res.success) {
          const d = res.data || {}
          this.order = d.order || {}
          this.items = d.items || []
          this.timeText = this.order.openTime || ''
        } else {
          uni.showToast({ title: (res && res.message) || this.$t('waiter.orderDetail.loadFailed'), icon: 'none' })
        }
      } catch (e) { console.error(e) }
    },
    canReturn(it) {
      // 已上桌的不可退：可退 = 有效数 - 已上桌数
      return (it.effQty - it.servedQty) > 0
    },
    addOne(it) {
      // 直接 +1 下单（同步走下单接口）
      uni.showLoading({ title: this.$t('waiter.orderDetail.adding') })
      table.orderSubmit({
        orderId: this.orderId,
        items: [{ productId: it.productId, qty: 1, spec: it.spec || '' }],
        remark: ''
      }).then(res => {
        uni.hideLoading()
        if (res.success) {
          uni.showToast({ title: this.$t('waiter.orderDetail.addedOne'), icon: 'success' })
          this.load()
        } else {
          uni.showToast({ title: res.message || this.$t('waiter.orderDetail.addFailed'), icon: 'none' })
        }
      }).catch(() => uni.hideLoading())
    },
    doReturn(it) {
      if (!this.canReturn(it)) {
        uni.showToast({ title: this.$t('waiter.orderDetail.cannotReturnToast'), icon: 'none' })
        return
      }
      const maxQty = it.effQty - it.servedQty
      uni.showModal({
        title: this.$t('waiter.orderDetail.returnTitle'),
        editable: true,
        content: '1',
        placeholderText: this.$t('waiter.orderDetail.returnPlaceholder', { count: maxQty }),
        success: (res) => {
          if (!res.confirm) return
          const qty = parseInt(res.content) || 0
          if (qty <= 0 || qty > maxQty) {
            uni.showToast({ title: this.$t('waiter.orderDetail.invalidQty', { count: maxQty }), icon: 'none' })
            return
          }
          uni.showLoading({ title: this.$t('waiter.orderDetail.returning') })
          table.itemReturn({
            orderId: this.orderId, itemId: it.id, qty,
            reason: this.returnReason
          }).then(r => {
            uni.hideLoading()
            if (r.success) {
              uni.showToast({ title: r.message || this.$t('waiter.orderDetail.returned'), icon: 'success' })
              this.load()
            } else {
              uni.showToast({ title: r.message || this.$t('waiter.orderDetail.returnFailed'), icon: 'none' })
            }
          }).catch(() => uni.hideLoading())
        }
      })
    },
    printAddMenu() {
      uni.showToast({ title: this.$t('waiter.orderDetail.addMenuSent'), icon: 'success' })
    },
    goAddMore() {
      // 回到点餐页继续加菜
      uni.navigateBack()
    },
    goBack() { uni.navigateBack() },
    goCheckout() {
      uni.navigateTo({
        url: `/pages/waiter/checkout/checkout?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}`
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
.right { margin-left: auto; gap: 14px; }
.tag.big { font-size: 13px; padding: 5px 12px; }
.add-link { font-size: 15px; color: #2563EB; font-weight: 600; }

.list { flex: 1; padding: 12px 20px; box-sizing: border-box; }
.item-row {
  background: #fff; border-radius: 12px; padding: 14px 16px;
  display: flex; align-items: center; gap: 14px; margin-bottom: 10px;
}
.item-row.returned { opacity: 0.75; background: #FBFCFE; }
.it-icon { width: 44px; height: 44px; border-radius: 50%; flex: none; display: flex; align-items: center; justify-content: center; }
.it-ball { width: 18px; height: 18px; border-radius: 50%; }
.it-trash { font-size: 16px; opacity: 0.5; }
.it-info { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 3px; }
.it-name { font-size: 15px; font-weight: 600; }
.it-name.lineThrough { text-decoration: line-through; color: #B0BAC9; }
.it-state { font-size: 12px; color: #8A94A6; }
.it-qty { font-size: 14px; color: #475569; font-weight: 600; width: 44px; text-align: center; }
.it-actions { display: flex; gap: 10px; }
.mini-btn {
  padding: 7px 14px; border-radius: 9px; font-size: 13px;
  background: #EEF2F8; color: #94A3B8;
}
.mini-btn.blue { background: #EFF5FF; color: #2563EB; }
.mini-btn.red { background: #FEF2F2; color: #DC2626; }
.mini-btn.gray { }

.notice {
  background: #FFFBEB; border-radius: 12px; padding: 14px 16px;
  display: flex; gap: 10px; align-items: flex-start; margin-top: 4px;
}
.notice-ico { font-size: 14px; }
.notice-text { flex: 1; font-size: 13px; color: #92400E; line-height: 1.6; }

.footer { background: #fff; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; }
.f-label { font-size: 12px; color: #8A94A6; }
.f-amount { font-size: 24px; font-weight: 700; color: #111827; }
.f-btn { padding: 13px 32px; }
</style>
