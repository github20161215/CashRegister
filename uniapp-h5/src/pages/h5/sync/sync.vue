<template>
  <view class="page">
    <view class="statusbar"></view>
    <view class="navbar">
      <text class="back" @click="goBack">‹</text>
      <h1>{{ $t('customer.syncStatus') }}</h1>
      <text class="rt" @click="reload">{{ $t('customer.refresh') }}</text>
    </view>

    <scroll-view scroll-y class="body" v-if="d">
      <!-- 同步结果 -->
      <view class="card" style="background: linear-gradient(150deg, #FFF7ED, #FEF0E1); border-color: #FBD9B5;">
        <view class="between">
          <view>
            <view style="font-size: 12.5px; color: #B45309;">{{ $t('customer.syncResult') }}</view>
            <view style="font-size: 19px; font-weight: 600; color: #C2410C; margin-top: 7px;">{{ syncTitle }}</view>
          </view>
          <view class="ring">✓</view>
        </view>
        <view style="font-size: 11.5px; color: #B45309; margin-top: 12px; padding-top: 11px; border-top: 1px solid #FBD9B5;">
          {{ $t('customer.orderNoTime', { orderNo: d.orderNo, time: d.createdAt }) }}
        </view>
      </view>

      <!-- 同步明细 -->
      <view class="grp-t">{{ $t('customer.syncDetails') }}</view>
      <view class="synclist">
        <view class="syncrow" v-for="(r, i) in rows" :key="i">
          <view class="sdot" :class="{ wait: r.wait }">{{ r.wait ? '⏳' : '✓' }}</view>
          <view class="grow">
            <view class="stit">{{ r.title }}</view>
            <view class="ssub">{{ r.sub }}</view>
          </view>
          <text class="tm">{{ r.time }}</text>
        </view>
      </view>

      <!-- 同步链路 -->
      <view class="grp-t">{{ $t('customer.orderChain') }}</view>
      <view class="card">
        <view class="kv"><text class="k">H5</text><text class="v"><text class="tag tag-green">{{ $t('customer.online') }}</text></text></view>
        <view class="kv"><text class="k">{{ $t('customer.shopDefault') }}</text><text class="v">{{ st.shopName }}<text class="tag tag-green" style="margin-left: 8px;">{{ $t('customer.connected') }}</text></text></view>
        <view class="kv"><text class="k">{{ $t('customer.tableStatus') }}</text><text class="v">{{ d.tableNo }} {{ $t('customer.table') }} · {{ d.tableStatus || '—' }}</text></view>
        <view class="kv" style="border-bottom: 0;"><text class="k">{{ $t('customer.pickupNo') }}</text><text class="v">{{ d.pickupNo || '—' }} · {{ d.pickupStatus || '—' }}</text></view>
      </view>

      <view class="hint blue" style="margin: 12px 0 20px;">
        <text class="ico">ⓘ</text>
        <view>{{ $t('customer.syncHint') }}</view>
      </view>
    </scroll-view>
    <view v-else class="loading">{{ loadError || $t('common.loading') }}</view>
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
    payable() {
      return this.d ? (this.d.payable != null ? this.d.payable : this.d.amount) : 0
    },
    syncTitle() {
      if (!this.d) return ''
      const ok = this.rows.filter(r => !r.wait).length
      return this.$t('customer.syncSuccessAll', { count: ok })
    },
    rows() {
      if (!this.d) return []
      const paid = this.d.settleStatus === '已结账'
      const list = [
        {
          title: this.$t('customer.itemPriceCheck'),
          sub: this.$t('customer.itemPriceCheckDesc', { count: this.d.items.length }),
          wait: false,
          time: this.hhmm(this.d.createdAt)
        },
        {
          title: this.$t('customer.orderWrite'),
          sub: this.$t('customer.orderWriteDesc', { orderNo: this.d.orderNo }),
          wait: false,
          time: this.hhmm(this.d.createdAt)
        },
        {
          title: this.$t('customer.tableUpdate'),
          sub: this.$t('customer.tableUpdateDesc', { table: this.d.tableNo, status: this.d.tableStatus || this.$t('customer.dineIn') }),
          wait: false,
          time: this.hhmm(this.d.createdAt)
        },
        {
          title: paid ? this.$t('customer.paymentSuccess') : this.$t('customer.paymentProcessing'),
          sub: paid
            ? this.$t('customer.paymentReceivedDesc', { amount: this.d.received.toFixed(2) })
            : this.$t('customer.paymentPendingDesc', { amount: this.payable.toFixed(2) }),
          wait: !paid,
          time: paid ? ((this.d.payments || []).length ? this.hhmm(this.d.payments[this.d.payments.length - 1].paidAt) : '') : this.$t('customer.waitingCall')
        },
        {
          title: this.$t('customer.kitchenPrint'),
          sub: this.$t('customer.kitchenPrintDesc'),
          wait: this.d.pickupStatus === '制作中',
          time: this.d.pickupStatus === '制作中' ? this.$t('customer.processing') : this.$t('customer.completed')
        }
      ]
      return list
    }
  },
  onLoad(query) {
    this.orderId = Number(query.orderId) || (this.st.lastSubmit && this.st.lastSubmit.orderId) || 0
    this.reload()
  },
  methods: {
    hhmm(t) {
      if (!t) return ''
      const m = String(t).match(/(\d{2}:\d{2}):\d{2}/)
      return m ? m[1] : String(t)
    },
    async reload() {
      if (!this.orderId) {
        this.loadError = this.$t('customer.missingOrder')
        return
      }
      try {
        const res = await orderApi.status({ orderId: this.orderId })
        if (res && res.success) this.d = res.data
        else this.loadError = (res && res.message) || this.$t('customer.orderMissing')
      } catch (e) {
        this.loadError = this.$t('customer.loadFailedRefresh')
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
.loading { flex: 1; display: flex; align-items: center; justify-content: center; color: #8A94A6; }

.ring {
  width: 44px; height: 44px;
  border-radius: 50%;
  background: #FEF0E1;
  color: #EA580C;
  display: flex; align-items: center; justify-content: center;
  font-size: 20px;
  font-weight: 700;
  flex: 0 0 auto;
}

.grp-t { font-size: 12.5px; color: #8A94A6; margin: 18px 0 9px 4px; font-weight: 500; }
.synclist { background: #fff; border-radius: 14px; border: 1px solid #E8EDF5; overflow: hidden; }
.syncrow { display: flex; align-items: flex-start; gap: 12px; padding: 15px 16px; border-bottom: 1px solid #F1F5F9; }
.syncrow:last-child { border-bottom: 0; }
.sdot {
  width: 22px; height: 22px;
  border-radius: 50%;
  background: #E7F8F1;
  color: #059669;
  display: flex; align-items: center; justify-content: center;
  font-size: 12px;
  flex: 0 0 auto;
  margin-top: 1px;
}
.sdot.wait { background: #FEF6E4; }
.stit { font-size: 14px; color: #0F172A; }
.ssub { font-size: 11.5px; color: #8A94A6; margin-top: 3px; }
.tm { margin-left: auto; font-size: 11.5px; color: #A3ADBD; font-variant-numeric: tabular-nums; flex: 0 0 auto; }

.kv { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid #F1F5F9; font-size: 13.5px; }
.kv .k { color: #8A94A6; font-weight: 400; }
.kv .v { color: #0F172A; display: flex; align-items: center; }
</style>
