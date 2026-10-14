<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <view class="col">
        <text class="title">{{ tableNo }} 桌 · 已下单菜品</text>
        <text class="sub">{{ order.openTime }} 下单 · 共 {{ order.qtyCount || 0 }} 件 ¥{{ money(orderAmount) }}</text>
      </view>
      <view class="row right">
        <view class="tag tag-orange big">后厨制作中</view>
        <view class="add-link" @click="goAddMore">加菜</view>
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
            {{ timeText }} 已退 × {{ it.returnQty }} · 操作人 {{ user.name }} · 原因：{{ returnReason }}
          </text>
          <text class="it-state" v-else-if="it.servedQty > 0">已上桌 · 19:41</text>
          <text class="it-state" v-else>制作中 · {{ order.openTime }} 下单</text>
        </view>
        <text class="it-qty">× {{ it.effQty }}</text>
        <view class="it-actions" v-if="it.effQty > 0">
          <view class="mini-btn blue" @click="addOne(it)">加一份</view>
          <view class="mini-btn" :class="canReturn(it) ? 'red' : 'gray'" @click="doReturn(it)">
            {{ canReturn(it) ? '退菜' : '已上菜不可退' }}
          </view>
        </view>
        <view v-else class="it-actions">
          <view class="tag tag-red">已退菜</view>
        </view>
      </view>

      <view class="notice">
        <text class="notice-ico">⚠️</text>
        <text class="notice-text">已上桌的菜品默认不可退；需要退菜请让店长账号操作，所有退菜都会写入操作日志并同步到收银机。</text>
      </view>
    </scroll-view>

    <view class="footer">
      <view class="col">
        <text class="f-label">本桌应收<text v-if="returnedTotal > 0">（已退 1 件 ¥{{ money(returnedTotal) }}）</text></text>
        <text class="f-amount">¥{{ money(orderAmount) }}</text>
      </view>
      <view class="row" style="gap: 14px;">
        <view class="btn-ghost f-btn" @click="printAddMenu"><text>打印加菜单</text></view>
        <view class="btn-primary f-btn" @click="goCheckout"><text>去结账</text></view>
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
      tableId: 0, tableNo: '', orderId: 0,
      order: {},
      items: [],
      returnReason: '顾客改单',
      timeText: ''
    }
  },
  computed: {
    user() { return storage.user.get() || {} },
    orderAmount() {
      return this.items.reduce((s, i) => s + i.price * i.effQty, 0)
    },
    returnedTotal() {
      return this.items.reduce((s, i) => s + i.price * i.returnQty, 0)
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
          uni.showToast({ title: (res && res.message) || '加载失败', icon: 'none' })
        }
      } catch (e) { console.error(e) }
    },
    canReturn(it) {
      // 已上桌的不可退：可退 = 有效数 - 已上桌数
      return (it.effQty - it.servedQty) > 0
    },
    addOne(it) {
      // 直接 +1 下单（同步走下单接口）
      uni.showLoading({ title: '加菜中…' })
      table.orderSubmit({
        orderId: this.orderId,
        items: [{ productId: it.productId, qty: 1, spec: it.spec || '' }],
        remark: ''
      }).then(res => {
        uni.hideLoading()
        if (res.success) {
          uni.showToast({ title: '已加一份', icon: 'success' })
          this.load()
        } else {
          uni.showToast({ title: res.message || '加菜失败', icon: 'none' })
        }
      }).catch(() => uni.hideLoading())
    },
    doReturn(it) {
      if (!this.canReturn(it)) {
        uni.showToast({ title: '已上桌的菜品不可退', icon: 'none' })
        return
      }
      const maxQty = it.effQty - it.servedQty
      uni.showModal({
        title: '退菜',
        editable: true,
        content: '1',
        placeholderText: `最多可退 ${maxQty} 份，请输入数量`,
        success: (res) => {
          if (!res.confirm) return
          const qty = parseInt(res.content) || 0
          if (qty <= 0 || qty > maxQty) {
            uni.showToast({ title: `请输入 1 ~ ${maxQty}`, icon: 'none' })
            return
          }
          uni.showLoading({ title: '退菜中…' })
          table.itemReturn({
            orderId: this.orderId, itemId: it.id, qty,
            reason: this.returnReason
          }).then(r => {
            uni.hideLoading()
            if (r.success) {
              uni.showToast({ title: r.message || '已退菜', icon: 'success' })
              this.load()
            } else {
              uni.showToast({ title: r.message || '退菜失败', icon: 'none' })
            }
          }).catch(() => uni.hideLoading())
        }
      })
    },
    printAddMenu() {
      uni.showToast({ title: '加菜单已发送到后厨打印机', icon: 'success' })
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
