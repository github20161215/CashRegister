<template>
  <view class="page">
    <view class="statusbar"></view>
    <view class="navbar">
      <text class="back" @click="goBack">‹</text>
      <h1>{{ $t('customer.confirmOrder') }}</h1>
      <text class="rt"></text>
    </view>

    <scroll-view scroll-y class="body">
      <!-- 桌台 -->
      <view class="card" style="padding: 14px 16px;">
        <view class="row" style="gap: 11px;">
          <view class="avat">🪑</view>
          <view class="grow">
            <view class="tt">{{ $t('customer.dineIn') }} · {{ st.tableNo }} {{ $t('customer.table') }}</view>
            <view class="dim" style="margin-top: 3px;">{{ st.tablePeople }} {{ $t('customer.people') }} · {{ $t('customer.directServe') }}</view>
          </view>
        </view>
      </view>

      <!-- 菜品明细 -->
      <view class="card mt" style="padding: 14px 16px;" @click="goCart">
        <view class="between">
          <text style="font-size: 14px; font-weight: 500; color: #0F172A;">{{ $t('customer.itemsDetail') }}</text>
          <text class="dim">{{ $t('customer.selectedSummary', { count: st.cartCount, amount: st.subtotal.toFixed(2) }) }} ›</text>
        </view>
      </view>

      <!-- 优惠 -->
      <view class="card mt">
        <view class="kv">
          <text class="k">{{ $t('customer.subtotal') }}</text><text class="v">¥{{ st.subtotal.toFixed(2) }}</text>
        </view>
        <view class="kv" v-if="bestPromo">
          <text class="k">{{ bestPromo.name }}</text>
          <text class="v" style="color: #EA580C;">− ¥{{ promoDiscount.toFixed(2) }}</text>
        </view>
        <view class="kv" v-if="memberDiscount > 0">
          <text class="k">{{ $t('customer.memberDiscountLabel', { level: st.member.level, rate: (st.member.levelRate * 10).toFixed(1) }) }}</text>
          <text class="v" style="color: #EA580C;">− ¥{{ memberDiscount.toFixed(2) }}</text>
        </view>
        <view class="kv" v-if="!bestPromo && memberDiscount <= 0" style="border-bottom: 0;">
          <text class="k">{{ $t('customer.activityDiscount') }}</text>
          <text class="v dim">{{ $t('customer.noDiscount') }}</text>
        </view>
        <view class="kv" style="border-bottom: 0; padding-bottom: 0;" v-if="bestPromo || memberDiscount > 0">
          <text class="k">{{ $t('customer.afterDiscount') }}</text>
          <text class="v total" style="font-weight: 700;">¥{{ payable.toFixed(2) }}</text>
        </view>
      </view>

      <!-- 会员 -->
      <view class="card mt" v-if="!st.member" @click="goLogin">
        <view class="row" style="gap: 11px;">
          <view class="avat">👤</view>
          <view class="grow">
            <view style="font-size: 14.5px; font-weight: 500; color: #0F172A;">{{ $t('customer.loginMember') }}</view>
            <view class="dim" style="margin-top: 3px;">{{ $t('customer.loginMemberHint') }}</view>
          </view>
          <text class="chev">›</text>
        </view>
      </view>
      <view class="card mt" v-else>
        <view class="between">
          <view class="row" style="gap: 11px;">
            <view class="avat">👤</view>
            <view>
              <view style="font-size: 14.5px; font-weight: 500; color: #0F172A;">{{ st.member.name }} · {{ st.member.level }}</view>
              <view class="dim" style="margin-top: 3px;">{{ $t('customer.balancePoints', { balance: st.member.balance.toFixed(2), points: st.member.points }) }}</view>
            </view>
          </view>
          <view class="switch" :class="{ on: st.useBalance }" @click="toggleBalance">
            <text class="dot"></text>
          </view>
        </view>
      </view>

      <!-- 支付方式 -->
      <view class="grp-t">{{ $t('customer.paymentMethod') }}</view>
      <view class="card" style="padding: 2px 16px;">
        <view class="li" :class="{ dis: !balanceOk }" @click="pickPay('会员余额')">
          <view class="lic">💳</view>
          <view class="grow">
            <view class="lt">{{ $t('customer.memberBalance') }}</view>
            <view class="ls" v-if="st.member">{{ $t('customer.balancePoints', { balance: st.member.balance.toFixed(2), points: st.member.points }) }}</view>
            <view class="ls" v-else>{{ $t('customer.availableAfterLogin') }}</view>
          </view>
          <view class="radio" :class="{ on: payMethod === '会员余额' && balanceOk }">
            <text v-if="payMethod === '会员余额' && balanceOk" class="rdot">✓</text>
          </view>
        </view>
        <view class="li" @click="pickPay('微信支付')">
          <view class="lic green">💬</view>
          <view class="grow">
            <view class="lt">{{ $t('customer.wechatPay') }}</view>
            <view class="ls">{{ $t('customer.onlinePaymentUnavailable') }}</view>
          </view>
          <view class="radio" :class="{ on: payMethod === '微信支付' }">
            <text v-if="payMethod === '微信支付'" class="rdot">✓</text>
          </view>
        </view>
        <view class="li" style="border-bottom: 0;" @click="pickPay('支付宝')">
          <view class="lic green">🅰</view>
          <view class="grow">
            <view class="lt">{{ $t('customer.alipay') }}</view>
            <view class="ls">{{ $t('customer.onlinePaymentUnavailable') }}</view>
          </view>
          <view class="radio" :class="{ on: payMethod === '支付宝' }">
            <text v-if="payMethod === '支付宝'" class="rdot">✓</text>
          </view>
        </view>
      </view>

      <view class="hint blue" style="margin: 12px 0 20px;">
        <text class="ico">ⓘ</text>
        <view>{{ $t('customer.paymentHint') }}</view>
      </view>
    </scroll-view>

    <view class="foot">
      <view class="amt">
        <view class="k">{{ payableK }}</view>
        <view class="v orange">¥{{ payableText }}</view>
      </view>
      <view class="cartgo" :class="{ off: submitting }" style="width: 142px;" @click="submitOrder">
        {{ submitting ? $t('customer.submitting') : $t('customer.submitOrder') }}
      </view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { goods as goodsApi, order as orderApi, pay as payApi } from '@/api/index.js'
import IdempotencyCore from '@/common/idempotency.js'

export default {
  data() {
    return {
      payMethod: '会员余额',
      promoList: [],
      gifts: [],
      submitting: false,
      submitActionId: '',  // 本次下单动作的幂等键（C33-01）：失败重试原样重发，成功后换新
      submitFingerprint: '' // 对应载荷指纹；购物车/备注变化时强制换新 ID
    }
  },
  computed: {
    st() { return useOrderStore() },
    /** 最优活动让利（收款落库只取一条，与收银机口径一致） */
    bestPromo() {
      return this.promoList.length ? this.promoList[0] : null
    },
    promoDiscount() {
      return this.bestPromo ? (Number(this.bestPromo.amount) || 0) : 0
    },
    /** 会员等级折扣预估（复刻服务端 computeMemberDiscount 口径） */
    memberDiscount() {
      if (!this.st.member || !this.st.member.levelRate || this.st.member.levelRate >= 0.9999) return 0
      const rate = this.st.member.levelRate
      let full = 0
      let pay = 0
      for (const i of this.st.cart) {
        full += i.price * i.qty
        if (i.mPrice != null && i.mPrice > 0 && i.mPrice < i.price) {
          pay += i.mPrice * i.qty
        } else if (i.mDiscount) {
          pay += Math.round(i.price * rate * 100) / 100 * i.qty
        } else {
          pay += i.price * i.qty
        }
      }
      return Math.max(0, Math.round((full - pay) * 100) / 100)
    },
    payable() {
      return Math.max(0, Math.round((this.st.subtotal - this.promoDiscount - this.memberDiscount) * 100) / 100)
    },
    payableText() { return this.payable.toFixed(2) },
    payableK() {
      if (this.st.member && this.st.useBalance && this.payMethod === '会员余额') return this.$t('customer.amountDueWithBalance')
      return this.$t('customer.amountDue')
    },
    balanceOk() {
      if (!this.st.member) return false
      return this.st.member.balance >= this.payable
    }
  },
  onLoad() {
    this.refreshPromo()
  },
  methods: {
    /** 客户端动作幂等键（C33-01）：端前缀 qr_ + uuid；同一次动作重试必须原样重发 */
    newActionId() {
      const rand = () => Math.random().toString(16).slice(2, 10)
      return 'qr_' + Date.now().toString(16) + '-' + rand() + '-' + rand() + '-' + rand()
    },
    async refreshPromo() {
      try {
        const res = await goodsApi.promoMatch({
          items: this.st.cart.map(i => ({
            productId: i.productId, name: i.name, category: i.category, price: i.price, qty: i.qty
          })),
          memberId: this.st.member ? this.st.member.id : 0
        })
        if (res && res.success && res.data) {
          // matched 已按让利额降序，取最优一条
          this.promoList = (res.data.matched || []).filter(m => Number(m.amount) > 0)
          this.gifts = res.data.gifts || []
        }
      } catch (e) { /* 优惠失败不阻塞下单 */ }
    },
    toggleBalance() {
      if (!this.st.member) return
      this.st.useBalance = !this.st.useBalance
      if (!this.st.useBalance && this.payMethod === '会员余额') {
        this.payMethod = '微信支付'
      }
    },
    pickPay(m) {
      if (m === '会员余额') {
        if (!this.st.member) {
          this.goLogin()
          return
        }
        if (!this.balanceOk) {
          uni.showToast({ title: this.$t('customer.balanceInsufficientOffline'), icon: 'none' })
          return
        }
        if (!this.st.useBalance) this.st.useBalance = true
      }
      this.payMethod = m
    },
    goLogin() {
      uni.navigateTo({ url: '/pages/common/login/login?from=' + encodeURIComponent('/pages/h5/settlement/settlement') })
    },
    goCart() {
      const pages = getCurrentPages()
      if (pages.length > 1) uni.navigateBack()
      else uni.redirectTo({ url: '/pages/h5/cart/cart' })
    },
    async submitOrder() {
      if (this.submitting) return
      if (!this.st.isOpen) {
        uni.navigateTo({ url: '/pages/h5/closed/closed' })
        return
      }
      if (!this.st.orderId) {
        const r = await this.st.ensureOrder()
        if (!r.ok) {
          uni.showToast({ title: r.message || this.$t('customer.openFailed'), icon: 'none' })
          return
        }
      }
      if (this.payMethod === '会员余额' && this.st.member && !this.balanceOk) {
        uni.showToast({ title: this.$t('customer.balanceInsufficient'), icon: 'none' })
        return
      }
      this.submitting = true
      try {
        // 组装菜品：已选 + 活动赠品（isGift，服务端复核数量）
        // 规格 / 加料 / SKU 只上送 ID，金额一律由服务端重算（前端价不采信）
        const items = this.st.cart.map(i => ({
          productId: i.productId, qty: i.qty, spec: i.spec || '',
          remark: i.remark || '',
          specItemIds: i.specItemIds || [],
          addonItemIds: i.addonItemIds || [],
          skuId: i.skuId || 0
        }))
        for (const g of this.gifts) {
          items.push({ productId: g.productId, qty: g.giftQty, spec: '', isGift: true })
        }
        const payload = {
          orderId: this.st.orderId,
          items,
          remark: '',
        }
        const fingerprint = JSON.stringify(payload)
        if (this.submitFingerprint && this.submitFingerprint !== fingerprint) this.submitActionId = ''
        this.submitFingerprint = fingerprint
        const res = await orderApi.submit({
          ...payload,
          // 幂等键：同一次下单动作（含失败重试）复用同一 ID；同一 ID 只对应同一载荷
          clientActionId: this.submitActionId || (this.submitActionId = this.newActionId())
        })
        if (!(res && res.success)) {
          this.submitting = false
          // 明确响应（业务失败）＝本次动作终结：清掉幂等键，否则同一 ID 会带着旧载荷
          // 反复 400（E_ACTION_CONFLICT）把页面卡死。保留条件统一走四端共用纯函数
          // shouldKeepClientActionId（C41-04）：E_ACTION_IN_FLIGHT（409 并发在途）保留，
          // 退避重试必须原样复用同一 ID；网络异常走 catch，同样保留
          if (!res || !IdempotencyCore.shouldKeepClientActionId(0, res.code, false)) {
            this.submitActionId = ''
            this.submitFingerprint = ''
          }
          uni.showToast({ title: (res && res.message) || this.$t('customer.orderFailed'), icon: 'none' })
          return
        }
        this.submitActionId = ''   // 本次动作已终结，下次下单用新 ID
        this.submitFingerprint = ''
        // 下单响应刷新支付凭据（后端按订单惰性签发，同一订单 key 不变）
        if (res.data && res.data.orderKey) this.st.orderKey = String(res.data.orderKey)

        // 会员余额支付：实时扣款，收清自动结账
        //   服务端首笔收款会按会员等级权威重算折扣 → 预估不符时用报错里的「剩余应收」真值重试一次
        let payResult = null
        let paidAmount = this.payable
        if (this.payMethod === '会员余额' && this.st.member && this.st.useBalance) {
          // 纯余额支付口径（与收银机一致）：amount=现金/扫码部分(0)，balanceUsed=余额抵扣全额
          const payOnce = (amt) => payApi.orderPay({
            orderId: this.st.orderId,
            orderKey: this.st.orderKey || '',   // 支付凭据：后端校验 orderId+orderKey 成对
            method: '会员余额',
            amount: 0,
            memberId: this.st.member.id,
            memberName: this.st.member.name,
            balanceUsed: amt,
            promoId: this.bestPromo ? this.bestPromo.id : 0,
            promoName: this.bestPromo ? this.bestPromo.name : '',
            promoAmount: this.promoDiscount
          })
          try {
            payResult = await payOnce(this.payable)
            if (!(payResult && payResult.success)) {
              const m = (payResult && payResult.message) || ''
              const hit = m.match(/剩余应收\s*¥?\s*([\d.]+)/)
              if (hit) {
                paidAmount = Math.round(parseFloat(hit[1]) * 100) / 100
                payResult = await payOnce(paidAmount)
              }
            }
          } catch (e) { payResult = null }
          // 扣减本地显示的余额
          if (payResult && payResult.success) {
            this.st.member.balance = Math.round((this.st.member.balance - paidAmount) * 100) / 100
            this.st.setMember(this.st.member)
          }
        }

        this.submitting = false
        // 清空购物车并记录本次下单
        this.st.lastSubmit = {
          orderId: this.st.orderId,
          count: this.st.cartCount,
          amount: this.payable,
          payMethod: this.payMethod,
          paid: !!(payResult && payResult.success)
        }
        this.st.clearCart()
        await this.st.loadOrderedItems()
        this.st.refreshTable()
        uni.redirectTo({ url: '/pages/h5/order-success/order-success?orderId=' + this.st.orderId })
      } catch (e) {
        this.submitting = false
        // 幂等键保留条件（C40-03/C41-04，四端统一纯函数 shouldKeepClientActionId）：
        //   ① 网络异常/超时（无 statusCode → st=0 按 networkError 处理）；
        //   ② HTTP 5xx（服务端临时故障，同 ID 原样重发）；
        //   ③ 409 E_ACTION_IN_FLIGHT（并发在途，退避重试原样复用）。
        // 仅「确定不可重试的 4xx」清键；HTTP 200 且 success:false 的业务失败在上方分支处理。
        const body = (e && e.data) || {}
        const st = e && e.statusCode ? Number(e.statusCode) : 0
        if (!IdempotencyCore.shouldKeepClientActionId(st, body.code, st === 0)) {
          this.submitActionId = ''
          this.submitFingerprint = ''
        }
      }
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
.avat {
  width: 38px; height: 38px;
  border-radius: 12px;
  background: #FFF1E4;
  color: #EA580C;
  display: flex; align-items: center; justify-content: center;
  font-size: 17px;
  flex: 0 0 auto;
}
.tt { font-size: 15px; font-weight: 600; color: #0F172A; }
.chev { font-size: 18px; color: #B6C0CE; }
.kv { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid #F1F5F9; font-size: 13.5px; }
.kv .k { color: #8A94A6; font-weight: 400; }
.kv .v { color: #0F172A; font-variant-numeric: tabular-nums; }

.switch {
  width: 46px; height: 27px;
  border-radius: 99px;
  background: #DDE3EC;
  position: relative;
  flex: 0 0 auto;
}
.switch .dot {
  position: absolute; top: 3px; left: 3px;
  width: 21px; height: 21px;
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 1px 3px rgba(16,24,40,0.22);
}
.switch.on { background: #F97316; }
.switch.on .dot { left: 22px; }

.grp-t { font-size: 12.5px; color: #8A94A6; margin: 18px 0 9px 4px; font-weight: 500; }
.li { display: flex; align-items: center; gap: 12px; padding: 11px 0; border-bottom: 1px solid #F1F5F9; }
.li.dis { opacity: 0.55; }
.lic {
  width: 36px; height: 36px;
  border-radius: 11px;
  background: #FFF1E4;
  color: #EA580C;
  display: flex; align-items: center; justify-content: center;
  font-size: 16px;
  flex: 0 0 auto;
}
.lic.green { background: #E7F8F1; color: #059669; }
.lt { font-size: 14px; color: #0F172A; }
.ls { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.radio {
  width: 20px; height: 20px;
  border-radius: 50%;
  border: 1.6px solid #CBD5E1;
  display: flex; align-items: center; justify-content: center;
  flex: 0 0 auto;
  box-sizing: border-box;
}
.radio.on { background: #F97316; border-color: #F97316; }
.rdot { color: #fff; font-size: 11px; font-weight: 700; }

.foot {
  flex: 0 0 auto;
  background: #fff;
  border-top: 1px solid #E8EDF5;
  padding: 11px 16px 20px;
  display: flex; align-items: center; gap: 12px;
}
.amt .k { font-size: 11.5px; color: #8A94A6; }
.amt .v { font-size: 21px; font-weight: 700; letter-spacing: -0.7px; font-variant-numeric: tabular-nums; }
.amt .v.orange { color: #EA580C; }
.cartgo {
  width: 142px; height: 46px;
  border-radius: 23px;
  margin-left: auto;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 15.5px; font-weight: 600;
  flex: 0 0 auto;
}
.cartgo.off { background: #E2E8F0; color: #94A3B8; }
</style>
