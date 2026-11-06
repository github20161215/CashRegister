<template>
  <view class="page">
    <view class="statusbar"></view>
    <view class="navbar">
      <text class="back" @click="goMenu">‹</text>
      <h1>{{ $t('customer.orderDetail') }}</h1>
      <text class="rt" @click="goSync">{{ $t('customer.syncStatus') }}</text>
    </view>

    <scroll-view scroll-y class="body" v-if="d">
      <!-- 成功头部 -->
      <view class="succ">
        <view class="ring">✓</view>
        <view class="succ-t">{{ headTitle }}</view>
        <view class="succ-p">
          {{ $t('customer.orderSyncedKitchen') }}&#10;{{ $t('customer.deliveredToTable', { table: d.tableNo }) }}
        </view>
      </view>

      <!-- 取餐号 -->
      <view class="card" style="background: linear-gradient(150deg, #FFF7ED, #FEF0E1); border-color: #FBD9B5;" v-if="d.pickupNo">
        <view class="between">
          <view>
            <view style="font-size: 12px; color: #B45309;">{{ $t('customer.pickupNo') }}</view>
            <view class="tknum" style="margin-top: 6px;">{{ d.pickupNo }}</view>
          </view>
          <view style="text-align: right;">
            <view style="font-size: 12px; color: #B45309;">{{ $t('customer.currentStatus') }}</view>
            <view style="font-size: 17px; font-weight: 600; color: #C2410C; margin-top: 8px;">{{ pickupText }}</view>
          </view>
        </view>
      </view>

      <!-- 订单进度 -->
      <view class="card mt">
        <view class="ctitle">{{ $t('customer.orderProgress') }}</view>
        <view class="timeline">
          <view class="tlrow on">
            <text class="dot"></text>
            <view class="tt">{{ $t('customer.orderSubmitted') }}</view>
            <view class="td">{{ d.createdAt }} · {{ $t('customer.syncedCashier') }}</view>
          </view>
          <view class="tlrow" :class="{ on: step >= 1, dim: step < 1 }">
            <text class="dot"></text>
            <view class="tt">{{ $t('customer.kitchenAccepted') }}</view>
            <view class="td">{{ step >= 1 ? $t('customer.kitchenPrinted') : $t('customer.waitingKitchen') }}</view>
          </view>
          <view class="tlrow" :class="{ on: step >= 2, dim: step < 2 }">
            <text class="dot"></text>
            <view class="tt">{{ $t('customer.readyCall') }}</view>
            <view class="td">{{ step >= 2 ? $t('customer.watchPickup') : $t('customer.servedAfterReady') }}</view>
          </view>
          <view class="tlrow" :class="{ on: step >= 3, dim: step < 3 }">
            <text class="dot"></text>
            <view class="tt">{{ $t('customer.servedPicked') }}</view>
            <view class="td">{{ $t('customer.serveToTable', { table: d.tableNo }) }}</view>
          </view>
        </view>
      </view>

      <!-- 订单信息 -->
      <view class="card mt">
        <view class="ctitle">{{ $t('customer.orderInfo') }}</view>
        <view style="margin-top: 4px;">
          <view class="kv"><text class="k">{{ $t('customer.orderNo') }}</text><text class="v">#{{ d.orderNo }}</text></view>
          <view class="kv"><text class="k">{{ $t('customer.diningMethod') }}</text><text class="v">{{ $t('customer.dineIn') }} · {{ d.tableNo }} {{ $t('customer.table') }} · {{ d.people }} {{ $t('customer.people') }}</text></view>
          <view class="kv"><text class="k">{{ $t('customer.paymentMethod') }}</text><text class="v">{{ payText }}</text></view>
          <view class="kv" v-if="d.memberName"><text class="k">{{ $t('customer.memberLabel') }}</text><text class="v">{{ d.memberName }}{{ d.settleStatus === '已结账' ? '' : '（' + $t('customer.pendingPayment') + '）' }}</text></view>
          <view class="kv" style="border-bottom: 0;">
            <text class="k">{{ $t('customer.paidAmount') }}</text>
            <text class="v" style="color: #EA580C; font-size: 15px; font-weight: 700;">¥{{ (d.payable != null ? d.payable : d.amount).toFixed(2) }}</text>
          </view>
        </view>
      </view>

      <!-- 菜品清单 -->
      <view class="card mt">
        <view class="ctitle">{{ $t('customer.itemList', { count: d.items.length }) }}</view>
        <view class="kv" v-for="(it, i) in d.items" :key="i">
          <text class="k">{{ it.name }}<text v-if="it.isGift" class="tag tag-orange" style="margin-left: 5px;">{{ $t('customer.gift') }}</text><text v-if="it.itemNote" class="dim" style="margin-left: 6px;">· {{ it.itemNote }}</text></text>
          <text class="v">× {{ it.qty }}<text style="margin-left: 8px;" :class="{ dim: it.isGift }">{{ it.isGift ? $t('customer.gift') : '¥' + it.price.toFixed(2) }}</text></text>
        </view>
      </view>

      <view class="hint" style="margin: 12px 0 20px;">
        <text class="ico">ⓘ</text>
        <view>{{ $t('customer.addMoreHint') }}</view>
      </view>
    </scroll-view>
    <view v-else class="loading">{{ loadError || $t('customer.orderLoading') }}</view>

    <view class="foot">
      <view class="btn-ghost" @click="goSync">{{ $t('customer.syncStatus') }}</view>
      <view class="cartgo" style="width: 140px;" @click="goMenu">{{ $t('customer.continueAdd') }}</view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { order as orderApi } from '@/api/index.js'

export default {
  data() {
    return {
      orderId: 0,
      d: null,
      loadError: ''
    }
  },
  computed: {
    st() { return useOrderStore() },
    headTitle() {
      if (!this.d) return ''
      return this.d.settleStatus === '已结账'
        ? this.$t('customer.successPaidTitle')
        : this.$t('customer.successUnpaidTitle')
    },
    pickupText() {
      const map = {
        '制作中': this.$t('customer.pickupMaking'),
        '待叫号': this.$t('customer.waitingCall'),
        '已叫号': this.$t('customer.calling'),
        '已取餐': this.$t('customer.pickedUp')
      }
      return map[this.d.pickupStatus] || this.d.pickupStatus || '—'
    },
    step() {
      if (!this.d) return 0
      const s = this.d.pickupStatus
      if (s === '已取餐' || s === '已叫号') return 2
      if (s === '制作中' || s === '待叫号') return 1
      return 0
    },
    payText() {
      if (!this.d) return ''
      const pays = this.d.payments || []
      if (this.d.settleStatus === '已结账') {
        const m = this.d.payMethod || (pays.length ? pays[pays.length - 1].method : '')
        return (m || this.$t('customer.paid')) + (pays.length
          ? '（' + this.$t('customer.paidReceived', { amount: this.d.received.toFixed(2) }) + '）'
          : '')
      }
      return this.$t('customer.pendingPayCounter')
    }
  },
  onLoad(query) {
    this.orderId = Number(query.orderId) || (this.st.lastSubmit && this.st.lastSubmit.orderId) || 0
    this.load()
  },
  onShow() {
    if (this.orderId) this.load()
  },
  methods: {
    async load() {
      if (!this.orderId) {
        this.loadError = this.$t('customer.missingOrder')
        return
      }
      try {
        const res = await orderApi.status({ orderId: this.orderId })
        if (res && res.success) {
          this.d = res.data
        } else {
          this.loadError = (res && res.message) || this.$t('customer.orderMissing')
        }
      } catch (e) {
        this.loadError = this.$t('customer.loadFailedRefresh')
      }
    },
    goMenu() {
      uni.redirectTo({ url: '/pages/h5/menu/menu' })
    },
    goSync() {
      uni.navigateTo({ url: '/pages/h5/sync/sync?orderId=' + this.orderId })
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; height: 100vh; background: #F6F7FA; }
.statusbar { height: 24px; background: #fff; }
.body { flex: 1; min-height: 0; padding: 0 16px; box-sizing: border-box; }
.loading { flex: 1; display: flex; align-items: center; justify-content: center; color: #8A94A6; }

.succ { display: flex; flex-direction: column; align-items: center; padding: 34px 0 24px; }
.ring {
  width: 66px; height: 66px;
  border-radius: 50%;
  background: #E7F8F1;
  color: #059669;
  display: flex; align-items: center; justify-content: center;
  font-size: 30px;
  font-weight: 700;
}
.succ-t { font-size: 19px; font-weight: 600; color: #0F172A; margin-top: 16px; letter-spacing: -0.3px; }
.succ-p { font-size: 12.5px; color: #8A94A6; margin-top: 8px; text-align: center; line-height: 1.6; }

.tknum { font-size: 34px; font-weight: 700; letter-spacing: -1.4px; color: #EA580C; font-variant-numeric: tabular-nums; line-height: 1; }

.ctitle { font-size: 13px; font-weight: 600; color: #0F172A; }
.timeline { position: relative; padding-left: 20px; margin-top: 14px; }
.timeline::before {
  content: "";
  position: absolute;
  left: 4px; top: 8px; bottom: 10px;
  width: 1.5px;
  background: #EDF1F7;
}
.tlrow { position: relative; padding: 0 0 16px; }
.tlrow:last-child { padding-bottom: 0; }
.tlrow .dot {
  position: absolute; left: -20px; top: 4px;
  width: 9px; height: 9px;
  border-radius: 50%;
  background: #D6DEEA;
  border: 2px solid #fff;
  box-sizing: border-box;
}
.tlrow.on .dot { background: #F97316; }
.tlrow .tt { font-size: 13.5px; color: #0F172A; }
.tlrow .td { font-size: 11.5px; color: #8A94A6; margin-top: 3px; }
.tlrow.dim .tt { color: #94A3B8; }

.kv { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid #F1F5F9; font-size: 13.5px; }
.kv:last-child { border-bottom: 0; }
.kv .k { color: #8A94A6; font-weight: 400; }
.kv .v { color: #0F172A; font-variant-numeric: tabular-nums; }

.foot {
  flex: 0 0 auto;
  background: #fff;
  border-top: 1px solid #E8EDF5;
  padding: 11px 16px 20px;
  display: flex; align-items: center; gap: 12px;
}
.btn-ghost {
  flex: 1;
  height: 46px;
  background: #F4F6FA;
  border-radius: 12px;
  display: flex; align-items: center; justify-content: center;
  font-size: 15px;
  color: #475569;
}
.cartgo {
  width: 140px; height: 46px;
  border-radius: 23px;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 15.5px; font-weight: 600;
  flex: 0 0 auto;
}
</style>
