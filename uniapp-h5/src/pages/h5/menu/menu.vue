<template>
  <view class="page">
    <!-- 顶部店铺条 -->
    <view class="shopbar">
      <view class="statusbar"></view>
      <view class="shoprow">
        <view class="shoplogo sm">🏪</view>
        <view class="grow">
          <view class="shopname">{{ st.shopName || $t('customer.scanOrder') }}</view>
          <view class="shopmeta">{{ $t('customer.dineIn') }} · {{ st.tableNo }} {{ $t('customer.table') }} · {{ st.tablePeople }} {{ $t('customer.people') }}</view>
        </view>
        <view class="coupon-btn" @click="openCoupons">
            <text class="cb-t">🎫</text>
        </view>
        <text class="tag tag-orange">{{ $t('customer.dineIn') }}</text>
      </view>
    </view>

    <!-- 已下单菜品（只读）：再次扫码时展示旧菜，绝不回填购物车 -->
    <view v-if="st.orderedItems.length" style="margin:10px 12px 0;padding:10px 12px;background:#fff;border:1px solid #EDF1F7;border-radius:12px;">
      <view style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
        <text style="font-size:13px;font-weight:600;color:#0F172A;">{{ $t('customer.itemList', { count: st.orderedItems.length }) }}</text>
        <text style="font-size:11px;color:#8A94A6;">{{ st.orderedItems.length }}</text>
      </view>
      <view v-for="it in st.orderedItems" :key="it.id" style="padding:5px 0;border-top:1px solid #F6F7FA;">
        <view style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
          <text style="font-size:13px;color:#0F172A;">{{ it.name }}</text>
          <text style="font-size:13px;color:#EA580C;font-weight:600;">×{{ it.effQty }}</text>
        </view>
        <view v-if="it.spec || it.itemNote" style="font-size:11px;color:#8A94A6;margin-top:2px;">
          {{ [it.spec, it.itemNote].filter(Boolean).join(' · ') }}
        </view>
        <view v-if="it.returnQty > 0 || it.refundedQty > 0" style="font-size:11px;color:#DC2626;margin-top:2px;">
          {{ $t('kds.work.returnedQty', { count: it.returnQty + it.refundedQty }) }}
        </view>
      </view>
    </view>

    <!-- 分类 + 菜品 -->
    <view class="main" v-if="st.categories.length">
      <scroll-view scroll-y class="catnav">
        <view
          v-for="(c, i) in st.categories"
          :key="c.name"
          class="ci"
          :class="{ on: i === activeCat }"
          @click="switchCat(i)"
        >
          {{ c.name }}<text class="cnt">{{ c.list.length }}</text>
        </view>
      </scroll-view>
      <scroll-view scroll-y class="dishlist">
        <view class="dishhead">
          {{ st.categories[activeCat] && st.categories[activeCat].name }}
          <text class="dhsub">{{ $t('customer.categoryCount', { count: st.categories[activeCat] ? st.categories[activeCat].list.length : 0 }) }}</text>
        </view>
        <view
          v-for="g in st.categories[activeCat].list"
          :key="g.id"
          class="dishrow"
          :class="{ off: g.soldout }"
          @click="openDish(g)"
        >
          <view class="dimg" :style="g.image ? 'background-image:url(' + g.image + ')' : ''">
            <text v-if="!g.image">🍽</text>
            <view v-if="g.soldout" class="soldmark">{{ $t('customer.soldout') }}</view>
          </view>
          <view class="grow">
            <view class="dnm">
              {{ g.name }}
              <text v-if="g.lowStock" class="tag tag-amber" style="margin-left: 4px; font-size: 10px; padding: 1px 6px;">{{ $t('customer.lowStock', { qty: g.stockQty }) }}</text>
            </view>
            <view class="dsold">{{ $t('customer.monthlySales', { qty: g.sales }) }}</view>
            <view class="price-row">
              <view class="dprice">
                <text class="y">¥</text><text class="v">{{ g.price }}</text>
                <text v-if="g.origPrice != null && g.origPrice > g.price" class="orig">¥{{ g.origPrice }}</text>
                <text v-if="st.member && g.memberPrice != null" class="tag tag-orange" style="margin-left: 6px;">{{ $t('customer.memberPrice', { price: g.memberPrice }) }}</text>
              </view>
              <view class="dadd" :class="{ plain: inCart(g.id) }" @click.stop="quickAdd(g)">
                <text class="plus">+</text>
                <view v-if="qtyOf(g.id)" class="badge">{{ qtyOf(g.id) }}</view>
              </view>
            </view>
          </view>
        </view>
        <view style="height: 20px;"></view>
      </scroll-view>
    </view>
    <view v-else class="loading">{{ $t('customer.menuLoading') }}</view>

    <!-- 购物车条 -->
    <view class="cartbar">
      <view class="cartbubble" @click="goCart">
        🛒
        <view v-if="st.cartCount" class="cbadge">{{ st.cartCount }}</view>
      </view>
      <view class="cartsum grow">
        <view class="csumv">¥{{ subtotalText }}</view>
        <view class="csumk">{{ promoHint }}</view>
      </view>
      <view class="cartgo" :class="{ off: !st.cartCount }" @click="goSettle">
        {{ st.isOpen ? $t('customer.checkout') : $t('customer.resting') }}
      </view>
    </view>

    <!-- 领券中心浮层 -->
    <view v-if="showCoupons" class="cp-mask" @click="showCoupons = false">
      <view class="cp-panel" @click.stop>
        <view class="cp-head">
          <text class="cp-title">{{ $t('customer.couponCenter') }}</text>
          <text class="cp-close" @click="showCoupons = false">×</text>
        </view>
        <scroll-view scroll-y class="cp-body">
          <view v-if="!coupons.length" class="cp-empty">{{ $t('customer.noCoupons') }}</view>
          <view v-for="c in coupons" :key="c.promoId" class="cp-item">
            <view class="cpi-left">
              <view class="cpi-amt"><text class="y">¥</text><text class="v">{{ c.amount }}</text></view>
              <text class="cpi-gate">{{ c.minConsume > 0 ? $t('customer.minSpend', { amount: c.minConsume }) : $t('customer.noThreshold') }}</text>
            </view>
            <view class="cpi-mid">
              <text class="cpi-name">{{ c.name }}</text>
              <text class="cpi-sub">{{ c.expireText }}</text>
            </view>
            <view
              class="cpi-btn"
              :class="{ done: c.claimed != null && c.claimed >= c.perLimit }"
              @click="claim(c)"
            >{{ c.claimed != null && c.claimed >= c.perLimit ? $t('customer.claimed') : $t('customer.claim') }}</view>
          </view>
          <view v-if="!st.member && coupons.length" class="cp-login-tip">{{ $t('customer.loginToClaim') }}</view>
        </scroll-view>
      </view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { goods as goodsApi } from '@/api/index.js'

export default {
  data() {
    return {
      activeCat: 0,
      promoHint: '',
      promoDiscount: 0,
      promoTimer: null,
      showCoupons: false,
      coupons: []
    }
  },
  computed: {
    st() { return useOrderStore() },
    subtotalText() {
      return this.st.subtotal.toFixed(2)
    }
  },
  onLoad() {
    this.st.restoreMember()
    this.promoHint = this.$t('customer.cartEmptyPrompt')
    this.boot()
  },
  onShow() {
    // 从详情/购物车回来时，菜单数量徽标随 store 自动更新；顺手刷新只读的已下单菜品
    if (this.st.orderId) this.st.loadOrderedItems()
  },
  methods: {
    async boot() {
      try { await this.st.loadMenu() } catch (e) { /* ignore */ }
      this.refreshPromo()
    },
    // ===== 领券中心 =====
    async openCoupons() {
      this.showCoupons = true
      const phone = (this.st.member && this.st.member.phone) || ''
      try {
        const res = await goodsApi.promoCoupons({ phone })
        if (res && res.success) this.coupons = res.data.list || []
      } catch (e) { /* ignore */ }
    },
    async claim(c) {
      if (!this.st.member) {
        uni.navigateTo({ url: '/pages/common/login/login' })
        return
      }
      if (c.claimed != null && c.claimed >= c.perLimit) return
      try {
        const res = await goodsApi.claimCoupon({ phone: this.st.member.phone, promoId: c.promoId })
        if (res && res.success) {
          uni.showToast({ title: this.$t('customer.claimSuccess'), icon: 'none' })
          c.claimed = (c.claimed || 0) + 1
        } else {
          uni.showToast({ title: (res && res.message) || this.$t('customer.claimFailed'), icon: 'none' })
        }
      } catch (e) { /* ignore */ }
    },
    switchCat(i) {
      this.activeCat = i
    },
    // 角标按菜品累加（同一菜品的不同规格组合各占一行，总数要加起来）
    qtyOf(productId) {
      return this.st.qtyOf(productId)
    },
    inCart(productId) {
      return this.st.qtyOf(productId) > 0
    },
    quickAdd(g) {
      if (g.soldout) {
        uni.showToast({ title: '「' + g.name + '」' + this.$t('customer.soldout'), icon: 'none' })
        return
      }
      // 带规格 / 加料的菜品必须先进详情页选，否则会被服务端必选校验拦回
      if ((g.specGroups && g.specGroups.length) || (g.addonGroups && g.addonGroups.length)) {
        this.openDish(g)
        return
      }
      this.st.addCart({ id: g.id, name: g.name, category: g.category, price: g.price, memberPrice: g.memberPrice, memberDiscount: g.memberDiscount })
      uni.showToast({ title: this.$t('customer.addedToCart', { name: g.name }), icon: 'none', duration: 800 })
      this.refreshPromo()
    },
    openDish(g) {
      uni.navigateTo({ url: '/pages/h5/dish/dish?productId=' + g.id })
    },
    goCart() {
      if (!this.st.cartCount) return
      uni.navigateTo({ url: '/pages/h5/cart/cart' })
    },
    goSettle() {
      if (!this.st.isOpen) {
        uni.navigateTo({ url: '/pages/h5/closed/closed' })
        return
      }
      if (!this.st.cartCount) {
        uni.showToast({ title: this.$t('customer.chooseDishes'), icon: 'none' })
        return
      }
      uni.navigateTo({ url: '/pages/h5/settlement/settlement' })
    },
    /** 优惠实时匹配（防抖 400ms），用于购物车条提示与折扣 */
    refreshPromo() {
      if (this.promoTimer) clearTimeout(this.promoTimer)
      this.promoTimer = setTimeout(async () => {
        if (!this.st.cart.length) {
          this.promoHint = this.$t('customer.cartEmptyPrompt')
          this.promoDiscount = 0
          return
        }
        try {
          const res = await goodsApi.promoMatch({
            items: this.st.cart.map(i => ({
              productId: i.productId, name: i.name, category: i.category, price: i.price, qty: i.qty
            })),
            memberId: this.st.member ? this.st.member.id : 0
          })
          if (res && res.success && res.data) {
            const d = res.data
            this.promoDiscount = Number(d.discount) || 0
            const matched = (d.matched || []).filter(m => Number(m.amount) > 0)
            if (matched.length) {
              const best = matched[0]
              this.promoHint = '已享 ' + best.name + ' · 已减 ¥' + Number(best.amount).toFixed(2)
            } else if (d.hints && d.hints.length) {
              this.promoHint = d.hints[0].tip || d.hints[0].ruleText || ''
            } else {
              this.promoHint = this.$t('customer.selectedCount', { count: this.st.cartCount })
            }
          }
        } catch (e) { /* 优惠接口失败不阻塞点餐 */ }
      }, 400)
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; height: 100vh; background: #fff; }
.statusbar { height: 24px; }
.shopbar { flex: 0 0 auto; background: #fff; border-bottom: 1px solid #E8EDF5; }
.shoprow { padding: 0 16px 11px; display: flex; align-items: center; gap: 10px; }
.shoplogo.sm { width: 34px; height: 34px; border-radius: 10px; font-size: 16px; }
.shopname { font-size: 15px; font-weight: 600; color: #0F172A; }
.shopmeta { font-size: 11.5px; color: #8A94A6; margin-top: 2px; }

.main { flex: 1; display: flex; min-height: 0; }
.catnav { width: 88px; flex: 0 0 auto; background: #F1F3F7; height: 100%; }
.ci {
  padding: 16px 8px;
  font-size: 13px;
  color: #475569;
  text-align: center;
  position: relative;
  line-height: 1.35;
}
.ci.on { background: #fff; color: #0F172A; font-weight: 600; }
.ci.on::before {
  content: "";
  position: absolute;
  left: 0; top: 50%;
  transform: translateY(-50%);
  width: 3.5px; height: 17px;
  border-radius: 0 3px 3px 0;
  background: #F97316;
}
.cnt { display: block; font-size: 10.5px; color: #A3ADBD; margin-top: 3px; font-weight: 400; }
.ci.on .cnt { color: #C2410C; }

.dishlist { flex: 1; min-width: 0; padding: 0 14px; background: #fff; height: 100%; box-sizing: border-box; }
.dishhead { padding: 13px 0 9px; font-size: 13px; font-weight: 600; color: #0F172A; }
.dhsub { font-weight: 400; font-size: 11.5px; color: #A3ADBD; margin-left: 4px; }

.dishrow { display: flex; gap: 11px; padding: 14px 0; border-bottom: 1px solid #EEF1F6; }
.dishrow.off { opacity: 0.55; }
.dimg {
  width: 82px; height: 82px;
  border-radius: 13px;
  flex: 0 0 auto;
  display: flex; align-items: center; justify-content: center;
  color: #9FB2CC;
  background: linear-gradient(140deg, #EEF2F9, #DCE6F4);
  background-size: cover;
  background-position: center;
  font-size: 26px;
  position: relative;
}
.soldmark {
  position: absolute;
  inset: 0;
  background: rgba(255,255,255,0.72);
  color: #64748B;
  font-size: 12px;
  display: flex; align-items: center; justify-content: center;
  border-radius: 13px;
}
.dnm { font-size: 14.5px; font-weight: 500; color: #0F172A; line-height: 1.35; }
.dsold { font-size: 11px; color: #A3ADBD; margin-top: 5px; }
.price-row { display: flex; align-items: flex-end; margin-top: 7px; }
.dprice { display: flex; align-items: baseline; gap: 3px; }
.dprice .y { font-size: 12px; color: #EA580C; font-weight: 600; }
.dprice .v { font-size: 18px; font-weight: 700; font-style: normal; color: #EA580C; letter-spacing: -0.5px; font-variant-numeric: tabular-nums; }
.dprice .orig { font-size: 11.5px; color: #A3ADBD; text-decoration: line-through; margin-left: 3px; }
.dadd {
  margin-left: auto;
  align-self: flex-end;
  width: 29px; height: 29px;
  border-radius: 50%;
  background: #F97316;
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  flex: 0 0 auto;
  position: relative;
}
.dadd.plain { background: #fff; border: 1.5px solid #F97316; }
.dadd .plus { font-size: 18px; line-height: 18px; font-weight: 500; }
.badge {
  position: absolute;
  right: -4px; top: -5px;
  min-width: 17px; height: 17px;
  border-radius: 99px;
  background: #0B1220;
  color: #fff;
  font-size: 10.5px;
  font-weight: 600;
  display: flex; align-items: center; justify-content: center;
  padding: 0 4px;
  box-sizing: border-box;
}

.loading { flex: 1; display: flex; align-items: center; justify-content: center; color: #8A94A6; font-size: 14px; }

.cartbar {
  flex: 0 0 auto;
  background: #fff;
  border-top: 1px solid #E8EDF5;
  padding: 11px 16px 20px;
  display: flex; align-items: center; gap: 12px;
}
.cartbubble {
  width: 44px; height: 44px;
  border-radius: 50%;
  background: #0B1220;
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  position: relative;
  flex: 0 0 auto;
  font-size: 19px;
}
.cbadge {
  position: absolute;
  right: -3px; top: -3px;
  min-width: 18px; height: 18px;
  border-radius: 99px;
  background: #F97316;
  color: #fff;
  font-size: 11px;
  font-style: normal;
  font-weight: 600;
  display: flex; align-items: center; justify-content: center;
  padding: 0 4px;
  box-sizing: border-box;
}
.cartsum .csumv { font-size: 20px; font-weight: 700; letter-spacing: -0.6px; color: #0F172A; font-variant-numeric: tabular-nums; }
.cartsum .csumk { font-size: 11px; color: #8A94A6; margin-top: 1px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 170px; }
.cartgo {
  width: 118px; height: 46px;
  border-radius: 23px;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 15.5px;
  font-weight: 600;
  flex: 0 0 auto;
}
.cartgo.off { background: #E2E8F0; color: #94A3B8; }

/* ===== 券按钮 ===== */
.coupon-btn {
  width: 30px; height: 30px; border-radius: 50%;
  background: linear-gradient(135deg, #F97316, #FB923C);
  display: flex; align-items: center; justify-content: center;
  margin-right: 10px; box-shadow: 0 2px 6px rgba(249,115,22,.35);
}
.coupon-btn:active { transform: scale(.92); }
.cb-t { color: #FFFFFF; font-size: 13px; font-weight: 600; }

/* ===== 领券中心浮层 ===== */
.cp-mask {
  position: fixed; inset: 0; background: rgba(15,23,42,.55);
  z-index: 99; display: flex; align-items: flex-end;
}
.cp-panel {
  width: 100%; max-height: 72vh; background: #FFFFFF;
  border-radius: 18px 18px 0 0; display: flex; flex-direction: column;
  padding-bottom: env(safe-area-inset-bottom);
}
.cp-head {
  display: flex; align-items: center; justify-content: space-between;
  padding: 16px 18px 10px; border-bottom: 1px solid #F1F5F9;
}
.cp-title { font-size: 16px; font-weight: 600; color: #1F2937; }
.cp-close { font-size: 24px; color: #94A3B8; line-height: 1; padding: 0 4px; }
.cp-body { max-height: 56vh; padding: 12px 16px; box-sizing: border-box; }
.cp-empty { text-align: center; color: #94A3B8; font-size: 14px; padding: 40px 0; }
.cp-item {
  display: flex; align-items: center; gap: 12px;
  background: linear-gradient(90deg, #FFF7ED 0%, #FFFFFF 60%);
  border: 1px solid #FED7AA; border-radius: 12px;
  padding: 12px; margin-bottom: 10px;
}
.cpi-left {
  width: 76px; text-align: center; color: #EA580C;
  border-right: 1px dashed #FDBA74; padding-right: 10px; flex: 0 0 auto;
}
.cpi-amt .y { font-size: 13px; font-weight: 600; }
.cpi-amt .v { font-size: 26px; font-weight: 700; }
.cpi-gate { display: block; font-size: 10px; color: #C2410C; margin-top: 2px; }
.cpi-mid { flex: 1; min-width: 0; }
.cpi-name { display: block; font-size: 14px; font-weight: 600; color: #1F2937; }
.cpi-sub { display: block; font-size: 11px; color: #9CA3AF; margin-top: 3px; }
.cpi-btn {
  flex: 0 0 auto; background: #F97316; color: #FFFFFF;
  font-size: 13px; font-weight: 600; padding: 7px 14px; border-radius: 16px;
}
.cpi-btn:active { opacity: .85; }
.cpi-btn.done { background: #E2E8F0; color: #94A3B8; }
.cp-login-tip { text-align: center; font-size: 12px; color: #94A3B8; padding: 6px 0 10px; }
</style>
