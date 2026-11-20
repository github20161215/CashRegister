<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <!-- 顶部 -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <view class="col">
        <text class="title">{{ $t('waiter.ordering.tableTitle', { table: tableNo, people }) }}</text>
        <text class="sub">{{ $t('waiter.ordering.orderedSummary', { qty: orderQty, amount: money(orderAmount), minutes: durationMin }) }}</text>
      </view>
      <view class="row right">
        <view class="tag tag-green big">{{ $t('waiter.ordering.dining') }}</view>
        <view class="transfer-btn" @click="goOrderDetail">{{ $t('waiter.ordering.orderedDishes') }}</view>
        <view class="transfer-btn" @click="goTransfer">{{ $t('waiter.ordering.transfer') }}</view>
      </view>
    </view>

    <view class="main">
      <!-- 左：分类 -->
      <scroll-view scroll-y class="cats">
        <view v-for="c in categories" :key="c.name"
              class="cat" :class="{ active: currentCat === c.name }"
              @click="currentCat = c.name">
          <text class="cat-name">{{ c.name }}</text>
          <text class="cat-cnt">{{ c.count }}</text>
        </view>
      </scroll-view>

      <!-- 中：菜品列表 -->
      <scroll-view scroll-y class="goods">
        <view v-for="g in filteredGoods" :key="g.id"
              class="gcard" :class="{ soldout: g.soldout }"
              @click="openDetail(g)">
          <view class="gicon" :style="{ background: iconBg(g.name) }">
            <image v-if="g.image" class="gthumb" :src="imgUrl(g.image)" mode="aspectFill" />
            <view v-else class="gicon-ball" :style="{ background: iconColor(g.name) }"></view>
          </view>
          <view class="ginfo">
            <view class="row">
              <text class="gname ellipsis">{{ g.name }}</text>
              <view v-if="isSignature(g)" class="tag tag-orange">{{ $t('waiter.common.signature') }}</view>
              <view v-if="g.soldout" class="tag tag-gray">{{ $t('waiter.common.soldOut') }}</view>
            </view>
            <text class="gdesc ellipsis">{{ goodsDesc(g) }}</text>
            <view class="row" v-if="!g.soldout">
              <text class="gprice">¥{{ money(g.price) }}</text>
              <view class="gadd" @click.stop="quickAdd(g)">＋</view>
            </view>
            <text v-else class="gsoldout-tip">{{ $t('waiter.ordering.todaySoldOut') }}</text>
          </view>
        </view>
        <view v-if="!filteredGoods.length" class="empty"><text>{{ $t('waiter.ordering.emptyCategory') }}</text></view>
      </scroll-view>

      <!-- 右：已点菜品 -->
      <view class="ordered">
        <view class="row od-head">
          <text class="od-title">{{ $t('waiter.ordering.orderedTitle') }}</text>
          <text class="od-clear" @click="clearCart">{{ $t('waiter.ordering.clear') }}</text>
        </view>
        <text class="od-sub">{{ $t('waiter.ordering.orderedCount', { count: cartQty }) }}</text>
        <scroll-view scroll-y class="od-list">
          <view v-for="(c, i) in cart" :key="i" class="od-item">
            <text class="od-name ellipsis">{{ c.name }}</text>
            <text class="od-spec ellipsis" v-if="c.spec">{{ c.spec }}</text>
            <view class="od-ctrl">
              <view class="od-btn" @click="cartMinus(i)">−</view>
              <text class="od-qty">{{ c.qty }}</text>
              <view class="od-btn plus" @click="cartPlus(i)">＋</view>
            </view>
          </view>
          <view v-if="!cart.length" class="od-empty"><text>{{ $t('waiter.ordering.emptyCart') }}</text></view>
        </scroll-view>
        <view class="od-foot">
          <view class="col">
            <text class="od-total-label">{{ $t('waiter.ordering.total') }}</text>
            <text class="od-total">¥{{ money(cartTotal) }}</text>
          </view>
          <view class="od-submit" :class="{ disabled: !cart.length }" @click="goConfirm">
            <text>{{ $t('waiter.ordering.submitOrder') }}</text>
          </view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { goods, table } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'
import { imgUrl } from '@/api/request.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0, area: '', people: 1,
      categories: [],
      currentCat: '',
      goodsList: [],
      cart: [],
      orderQty: 0, orderAmount: 0, durationMin: 0,
      orderRemark: ''
    }
  },
  computed: {
    filteredGoods() {
      if (!this.currentCat) return this.goodsList
      return this.goodsList.filter(g => g.category === this.currentCat)
    },
    cartQty() { return this.cart.reduce((s, c) => s + c.qty, 0) },
    cartTotal() { return this.cart.reduce((s, c) => s + c.price * c.qty, 0) }
  },
  onLoad(options) {
    this.tableId = parseInt(options.tableId) || 0
    this.tableNo = options.tableNo || ''
    this.orderId = parseInt(options.orderId) || 0
    this.area = decodeURIComponent(options.area || '')
    this.people = parseInt(options.people) || 1
    this.loadMenu()
    this.loadOrder()
  },
  onShow() {
    // 从确认页/详情页回来后刷新已点
    if (this.orderId) this.loadOrder()
  },
  methods: {
    imgUrl,
    money: formatMoney,
    async loadMenu() {
      try {
        const res = await goods.posMenu()
        this.goodsList = (res && res.data) || []
        // 分类聚合
        const map = {}
        this.goodsList.forEach(g => {
          const cat = g.category || this.$t('waiter.common.uncategorized')
          map[cat] = (map[cat] || 0) + 1
        })
        this.categories = Object.keys(map).map(name => ({ name, count: map[name] }))
        if (this.categories.length) this.currentCat = this.categories[0].name
      } catch (e) { console.error(e) }
    },
    async loadOrder() {
      if (!this.orderId) return
      try {
        const res = await table.orderDetail({ tableId: this.tableId, orderId: this.orderId })
        if (res && res.success) {
          const d = res.data || {}
          this.orderQty = (d.order && d.order.qtyCount) || 0
          this.orderAmount = (d.order && d.order.orderedAmount) || 0
          this.durationMin = (d.order && d.order.durationMin) || 0
          this.orderRemark = (d.order && d.order.remark) || ''
        }
      } catch (e) { console.error(e) }
    },
    goodsDesc(g) {
      const parts = []
      if (g.lowStock) parts.push(this.$t('waiter.common.lowStock'))
      if (g.useStock) parts.push(this.$t('waiter.common.stockQty', { count: g.stockQty }))
      parts.push(this.$t('waiter.common.monthlySales', { count: g.sales || 0 }))
      return parts.join(' · ')
    },
    isSignature(g) {
      return !!(g.isSignature || g.signature || String(g.name || '').indexOf(this.$t('waiter.common.signature')) >= 0 || String(g.name || '').indexOf('招牌') >= 0)
    },
    iconBg(name) {
      const bgs = ['#FEF3E2', '#FDE8E8', '#E8F5EE', '#EEF2FF', '#F3E8FF']
      return bgs[(name || '?').charCodeAt(0) % bgs.length]
    },
    iconColor(name) {
      const cs = ['#F59E0B', '#EF4444', '#10B981', '#6366F1', '#A855F7']
      return cs[(name || '?').charCodeAt(0) % cs.length]
    },
    /**
     * 购物车分组键：同一「菜品 + SKU 组合 + 规格项 + 加料项 + 做法备注」才合并成一行。
     * 以前只比对 spec 文本，导致「大份」和「大份 + 加蛋」文本相近就串成一行，加料被吃掉。
     */
    cartKey(c) {
      const ids = (c.specItemIds || []).slice().sort((a, b) => a - b).join(',')
      const aids = (c.addonItemIds || []).slice().sort((a, b) => a - b).join(',')
      return [c.id, c.skuId || 0, ids, aids, c.specExtra || ''].join('|')
    },
    /** 该菜品是否配了规格组 / 加料组（有就必须先选再入单） */
    hasPick(g) {
      return !!((g.specGroups && g.specGroups.length) || (g.addonGroups && g.addonGroups.length))
    },
    quickAdd(g) {
      // 带规格 / 加料的菜品先进详情页选，避免下单后被服务端必选校验拦回来
      if (this.hasPick(g)) { this.openDetail(g); return }
      const key = this.cartKey({ id: g.id, specExtra: '' })
      const hit = this.cart.find(c => this.cartKey(c) === key)
      if (hit) hit.qty += 1
      else this.cart.push({
        id: g.id, name: g.name, price: g.price, qty: 1, spec: '', specExtra: '',
        specItemIds: [], addonItemIds: [], skuId: 0, skuName: '', category: g.category
      })
    },
    // 菜品详情页（规格/加料/口味/备注）回填购物车
    quickAddSpec(item) {
      const key = this.cartKey(item)
      const hit = this.cart.find(c => this.cartKey(c) === key)
      if (hit) hit.qty += item.qty
      else this.cart.push(item)
    },
    cartPlus(i) { this.cart[i].qty += 1 },
    cartMinus(i) {
      this.cart[i].qty -= 1
      if (this.cart[i].qty <= 0) this.cart.splice(i, 1)
    },
    clearCart() {
      if (!this.cart.length) return
      uni.showModal({
        title: this.$t('waiter.ordering.clearTitle'),
        content: this.$t('waiter.ordering.clearConfirm'),
        success: (res) => { if (res.confirm) this.cart = [] }
      })
    },
    openDetail(g) {
      if (g.soldout) {
        uni.showToast({ title: this.$t('waiter.ordering.soldOutToast', { name: g.name }), icon: 'none' })
        return
      }
      // 菜品现在带规格组 / 加料组 / SKU 列表，整对象塞 URL 容易超限，改为「ID + 菜单缓存」
      try { uni.setStorageSync('waiter_menu_cache', this.goodsList) } catch (e) { /* 忽略 */ }
      uni.navigateTo({
        url: `/pages/waiter/goods-detail/goods-detail?id=${g.id}`
      })
    },
    goTransfer() {
      uni.navigateTo({
        url: `/pages/waiter/transfer/transfer?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}&amount=${this.orderAmount}&duration=${this.durationMin}&people=${this.people}&area=${encodeURIComponent(this.area)}`
      })
    },
    goOrderDetail() {
      if (!this.orderId) {
        uni.showToast({ title: this.$t('waiter.ordering.noOrderRecord'), icon: 'none' })
        return
      }
      uni.navigateTo({
        url: `/pages/waiter/order-detail/order-detail?tableId=${this.tableId}&tableNo=${this.tableNo}&orderId=${this.orderId}`
      })
    },
    goBack() { uni.navigateBack() },
    goConfirm() {
      if (!this.cart.length) return
      uni.setStorageSync('order_confirm_payload', {
        tableId: this.tableId, tableNo: this.tableNo, orderId: this.orderId,
        area: this.area, people: this.people,
        items: JSON.parse(JSON.stringify(this.cart)),
        remark: ''
      })
      uni.navigateTo({ url: '/pages/waiter/order-confirm/order-confirm' })
    }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #F4F6FA; }

.topbar {
  background: #fff; padding: 12px 20px;
  display: flex; align-items: center; gap: 14px;
}
.back {
  width: 34px; height: 34px; border-radius: 50%;
  background: #F4F6FA; color: #475569;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; font-weight: 600;
}
.col { display: flex; flex-direction: column; }
.title { font-size: 18px; font-weight: 700; color: #111827; }
.sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.right { margin-left: auto; gap: 12px; }
.tag.big { font-size: 13px; padding: 5px 12px; }
.transfer-btn {
  padding: 8px 16px; border: 1.5px solid #E1E6EF; border-radius: 10px;
  font-size: 14px; color: #2563EB; background: #fff;
}

.main { flex: 1; display: flex; overflow: hidden; }

/* 左分类 */
.cats { width: 130px; background: #F7F9FC; flex: none; }
.cat {
  padding: 18px 16px; display: flex; flex-direction: column;
  border-left: 3px solid transparent;
}
.cat.active { background: #fff; border-left-color: #2563EB; }
.cat-name { font-size: 15px; color: #475569; font-weight: 600; }
.cat.active .cat-name { color: #2563EB; }
.cat-cnt { font-size: 12px; color: #B0BAC9; margin-top: 4px; }

/* 中菜品 */
.goods { flex: 1; background: #fff; padding: 10px 18px; box-sizing: border-box; }
.gcard {
  display: flex; gap: 14px; padding: 14px 0;
  border-bottom: 1px solid #F1F4F9;
}
.gcard.soldout { opacity: 0.55; }
.gicon {
  width: 52px; height: 52px; border-radius: 50%; flex: none;
  display: flex; align-items: center; justify-content: center;
  overflow: hidden;
}
.gthumb { width: 100%; height: 100%; border-radius: 50%; }
.gicon-ball { width: 22px; height: 22px; border-radius: 50%; }
.ginfo { flex: 1; display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.gname { font-size: 15px; font-weight: 600; color: #111827; margin-right: 8px; }
.gdesc { font-size: 12px; color: #8A94A6; }
.gprice { font-size: 16px; font-weight: 700; color: #DC2626; margin-right: auto; }
.gadd {
  width: 26px; height: 26px; border-radius: 50%;
  background: #2563EB; color: #fff; font-size: 16px;
  display: flex; align-items: center; justify-content: center;
}
.gsoldout-tip { font-size: 12px; color: #B0BAC9; }
.empty { padding: 60px 0; text-align: center; color: #8A94A6; font-size: 14px; }

/* 右已点 */
.ordered {
  width: 280px; flex: none; height: 100%; min-height: 0;
  background: #F7F9FC;
  display: flex; flex-direction: column; padding: 16px;
  box-sizing: border-box; overflow: hidden;
}
/* 固定头部：标题 / 清空 / 已点数量 */
.od-head { flex: none; justify-content: space-between; gap: 8px; }
.od-title { font-size: 16px; font-weight: 700; color: #111827; white-space: nowrap; }
.od-clear { flex: none; font-size: 13px; color: #8A94A6; }
.od-sub { flex: none; font-size: 12px; color: #B0BAC9; margin-top: 4px; }
/* 可滚动中部：只在剩余高度内滚动，内容再多也不撑高面板 */
.od-list { flex: 1 1 auto; min-height: 0; margin-top: 10px; overflow: hidden; }
/* #ifdef H5 */
/* uni-app H5 的 scroll-view 外层需要 height:0 + flex:1 才能限制在剩余高度内 */
.od-list { height: 0; }
/* #endif */
.od-item {
  background: #fff; border-radius: 10px; padding: 10px 12px; margin-bottom: 8px;
  display: flex; flex-direction: column; min-width: 0;
}
.od-name { display: block; max-width: 100%; font-size: 14px; font-weight: 600; color: #1F2937; }
.od-spec { display: block; max-width: 100%; font-size: 12px; color: #8A94A6; margin-top: 2px; }
.od-ctrl { flex: none; display: flex; align-items: center; gap: 10px; margin-top: 8px; }
.od-btn {
  width: 24px; height: 24px; border-radius: 50%;
  border: 1.5px solid #CBD5E1; color: #64748B; font-size: 14px;
  display: flex; align-items: center; justify-content: center;
}
.od-btn.plus { background: #2563EB; border-color: #2563EB; color: #fff; }
.od-qty { font-size: 14px; font-weight: 600; min-width: 20px; text-align: center; }
.od-empty { padding: 50px 0; text-align: center; color: #B0BAC9; font-size: 13px; white-space: pre-line; line-height: 1.8; }
/* 固定底部：合计 + 下单按钮始终可见 */
.od-foot {
  flex: none; flex-shrink: 0;
  border-top: 1px solid #E9EEF5; padding-top: 12px;
  padding-bottom: env(safe-area-inset-bottom);
  display: flex; align-items: center; justify-content: space-between; gap: 12px;
}
.od-total-label { font-size: 12px; color: #8A94A6; }
.od-total { font-size: 20px; font-weight: 700; color: #111827; white-space: nowrap; }
.od-submit {
  flex: none; white-space: nowrap;
  background: linear-gradient(135deg, #2563EB, #1D4ED8); color: #fff;
  border-radius: 12px; padding: 12px 34px; font-size: 16px; font-weight: 600;
}
.od-submit.disabled { opacity: 0.45; }
</style>
