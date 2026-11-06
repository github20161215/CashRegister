<template>
  <view class="page">
    <view class="statusbar"></view>
    <view class="navbar">
      <text class="back" @click="goBack">‹</text>
      <h1>{{ $t('customer.cartTitle') }}</h1>
      <text v-if="st.cart.length" class="rt" @click="clearAll">{{ $t('customer.clear') }}</text>
    </view>

    <scroll-view scroll-y class="body">
      <view class="card" style="padding: 4px 16px;" v-if="st.cart.length">
        <view v-for="(it, i) in st.cart" :key="i" class="crow">
          <view class="grow">
            <view class="cnm">{{ it.name }}</view>
            <view class="cdesc" v-if="it.spec || it.remark">{{ [it.spec, it.remark].filter(Boolean).join(' · ') }}</view>
            <view class="cdesc" v-else>{{ $t('customer.regular') }}</view>
            <view class="crowfoot">
              <view class="cprice"><text class="cy">¥</text><text class="cv">{{ it.price.toFixed(2) }}</text></view>
              <view class="stepper">
                <text class="sp" @click="changeQty(i, -1)">−</text>
                <text class="num">{{ it.qty }}</text>
                <text class="sp plus" @click="changeQty(i, 1)">+</text>
              </view>
            </view>
          </view>
        </view>
      </view>
      <view v-else class="empty">
        <text style="font-size: 40px;">🛒</text>
        <view class="dim" style="margin-top: 12px;">{{ $t('customer.cartEmpty') }}</view>
        <view class="btn-orange" style="width: 160px; margin: 18px auto 0; height: 44px;" @click="goMenu">{{ $t('customer.goOrder') }}</view>
      </view>

      <!-- 已下单菜品（只读）：旧菜已在订单里，禁止放进本次购物车 -->
      <view class="card mt" v-if="st.orderedItems.length" style="padding:12px 16px;">
        <view class="between" style="margin-bottom:6px;">
          <text style="font-size:13px;font-weight:600;color:#0F172A;">{{ $t('customer.itemList', { count: st.orderedItems.length }) }}</text>
          <text class="dim">{{ st.orderedItems.length }}</text>
        </view>
        <view v-for="it in st.orderedItems" :key="it.id" style="padding:7px 0;border-top:1px solid #F6F7FA;">
          <view class="between">
            <text style="font-size:13px;color:#0F172A;">{{ it.name }}</text>
            <text style="font-size:13px;color:#EA580C;font-weight:600;">×{{ it.effQty }}</text>
          </view>
          <view v-if="it.spec || it.itemNote" class="dim" style="margin-top:2px;">{{ [it.spec, it.itemNote].filter(Boolean).join(' · ') }}</view>
          <view v-if="it.returnQty > 0 || it.refundedQty > 0" style="font-size:11px;color:#DC2626;margin-top:2px;">
            {{ $t('kds.work.returnedQty', { count: it.returnQty + it.refundedQty }) }}
          </view>
        </view>
      </view>

      <view class="card mt" v-if="st.cart.length">
        <view class="kv"><text class="k">{{ $t('customer.subtotal') }}</text><text class="v">¥{{ st.subtotal.toFixed(2) }}</text></view>
        <view class="kv" v-if="promo.discount > 0">
          <text class="k">{{ promo.name }}</text>
          <text class="v" style="color: #EA580C;">− ¥{{ promo.discount.toFixed(2) }}</text>
        </view>
        <view class="kv" style="border-bottom: 0; padding-bottom: 0;">
          <text class="k">{{ $t('customer.total') }}</text>
          <text class="v total">¥{{ payableText }}</text>
        </view>
      </view>

      <view class="hint mt" style="margin: 12px 0 20px;" v-if="st.cart.length">
        <text class="ico">ⓘ</text>
        <view>{{ $t('customer.syncHint') }}</view>
      </view>
    </scroll-view>

    <view class="foot" v-if="st.cart.length">
      <view class="amt">
        <view class="k">{{ $t('customer.totalItems', { count: st.cartCount }) }}</view>
        <view class="v">¥{{ payableText }}</view>
      </view>
      <view class="cartgo" @click="goSettle">
        {{ st.isOpen ? $t('customer.checkout') : $t('customer.resting') }}
      </view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { goods as goodsApi } from '@/api/index.js'

export default {
  data() {
    return { promo: { name: '', discount: 0 } }
  },
  computed: {
    st() { return useOrderStore() },
    payableText() {
      return Math.max(0, this.st.subtotal - this.promo.discount).toFixed(2)
    }
  },
  onLoad() {
    this.refreshPromo()
    if (this.st.orderId) this.st.loadOrderedItems()
  },
  onShow() {
    if (this.st.orderId) this.st.loadOrderedItems()
  },
  methods: {
    changeQty(i, d) {
      this.st.changeQty(i, d)
    },
    clearAll() {
      uni.showModal({
        title: this.$t('customer.clearCartTitle'),
        content: this.$t('customer.clearCartConfirm'),
        confirmColor: '#EA580C',
        success: (r) => { if (r.confirm) this.st.clearCart() }
      })
    },
    async refreshPromo() {
      if (!this.st.cart.length) return
      try {
        const res = await goodsApi.promoMatch({
          items: this.st.cart.map(i => ({
            productId: i.productId, name: i.name, category: i.category, price: i.price, qty: i.qty
          })),
          memberId: this.st.member ? this.st.member.id : 0
        })
        if (res && res.success && res.data) {
          const matched = (res.data.matched || []).filter(m => Number(m.amount) > 0)
          if (matched.length) {
            this.promo = { name: matched[0].name, discount: Number(matched[0].amount) || 0 }
          } else {
            this.promo = { name: '', discount: 0 }
          }
        }
      } catch (e) { /* ignore */ }
    },
    goMenu() {
      const pages = getCurrentPages()
      if (pages.length > 1) uni.navigateBack()
      else uni.redirectTo({ url: '/pages/h5/menu/menu' })
    },
    goSettle() {
      if (!this.st.isOpen) {
        uni.navigateTo({ url: '/pages/h5/closed/closed' })
        return
      }
      uni.navigateTo({ url: '/pages/h5/settlement/settlement' })
    },
    goBack() {
      const pages = getCurrentPages()
      if (pages.length > 1) uni.navigateBack()
      else uni.redirectTo({ url: '/pages/h5/menu/menu' })
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; height: 100vh; background: #F6F7FA; }
.statusbar { height: 24px; background: #fff; }
.body { flex: 1; min-height: 0; padding: 14px 16px 0; box-sizing: border-box; }
.crow { display: flex; gap: 11px; padding: 14px 0; border-bottom: 1px solid #EEF1F6; }
.crow:last-child { border-bottom: 0; }
.cnm { font-size: 14px; font-weight: 500; color: #0F172A; }
.cdesc { font-size: 11.5px; color: #8A94A6; margin-top: 3px; }
.crowfoot { display: flex; align-items: center; margin-top: 8px; }
.cprice { display: flex; align-items: baseline; gap: 2px; }
.cprice .cy { font-size: 12px; color: #EA580C; font-weight: 600; }
.cprice .cv { font-size: 16px; font-weight: 700; color: #EA580C; font-variant-numeric: tabular-nums; }
.crowfoot .stepper { margin-left: auto; }

.empty { text-align: center; padding: 80px 0 0; }

.kv { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid #F1F5F9; font-size: 13.5px; }
.kv:last-child { border-bottom: 0; }
.kv .k { color: #8A94A6; font-weight: 400; }
.kv .v { color: #0F172A; font-variant-numeric: tabular-nums; }
.kv .v.total { font-weight: 700; font-size: 15px; }

.foot {
  flex: 0 0 auto;
  background: #fff;
  border-top: 1px solid #E8EDF5;
  padding: 11px 16px 20px;
  display: flex; align-items: center; gap: 12px;
}
.amt .k { font-size: 11.5px; color: #8A94A6; }
.amt .v { font-size: 21px; font-weight: 700; letter-spacing: -0.7px; font-variant-numeric: tabular-nums; color: #0F172A; }
.cartgo {
  width: 150px; height: 46px;
  border-radius: 23px;
  margin-left: auto;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 15.5px; font-weight: 600;
  flex: 0 0 auto;
}
</style>
