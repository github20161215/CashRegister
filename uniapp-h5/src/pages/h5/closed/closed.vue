<template>
  <view class="page">
    <view class="statusbar"></view>

    <scroll-view scroll-y class="body">
      <!-- 店铺 -->
      <view class="card">
        <view class="between">
          <view class="row" style="gap: 10px;">
            <view class="shoplogo">店</view>
            <view>
              <view style="font-size: 15px; font-weight: 600; color: #0F172A;">{{ st.shopName || $t('customer.shopDefault') }}</view>
              <view class="dim" style="margin-top: 2px;">{{ $t('customer.table') }} {{ st.tableNo || '—' }} · {{ $t('customer.scannedIdentified') }}</view>
            </view>
          </view>
          <text class="tag tag-gray">{{ $t('customer.resting') }}</text>
        </view>
      </view>

      <!-- 休息中 -->
      <view class="hero">
        <view class="clock">🕐</view>
        <view class="htitle">{{ $t('customer.closedNow') }}</view>
        <view class="hsub">
          {{ tipText }}<br>
          {{ $t('customer.canBrowseBefore') }}
        </view>
      </view>

      <!-- 营业时间 -->
      <view class="grp-t">{{ $t('customer.businessHours') }}</view>
      <view class="card">
        <view class="kv">
          <text class="k">{{ $t('customer.allDay') }}</text>
          <text class="v">{{ st.hoursText }}</text>
        </view>
        <view class="kv" style="border-bottom: 0;">
          <text class="k">{{ $t('customer.currentTime') }}</text>
          <text class="v">{{ nowText }}<text class="tag tag-orange" style="margin-left: 8px;">{{ $t('customer.outsideHours') }}</text></text>
        </view>
      </view>

      <view style="margin-top: 18px; display: flex; flex-direction: column; gap: 10px; padding-bottom: 20px;">
        <view class="btn-orange" @click="goMenu">🍽 {{ $t('customer.browseFirst') }}</view>
        <view class="btn-orange btn-plain" @click="remind">🔔 {{ $t('customer.openReminder') }}</view>
      </view>

      <view class="hint blue">
        <text class="ico">ⓘ</text>
        <view>{{ $t('customer.closedHint', { hours: st.hoursText }) }}</view>
      </view>
    </scroll-view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'

export default {
  data() {
    return {
      nowText: '',
      timer: null,
      qrToken: ''
    }
  },
  computed: {
    st() { return useOrderStore() },
    tipText() {
      const h = this.st.hoursText || ''
      return h ? this.$t('customer.hoursRange', { hours: h }) : this.$t('customer.storeNotOpen')
    }
  },
  onLoad(query) {
    // 支持直接扫码进入本页；桌台上下文仍由服务端 Session 解析。
    this.qrToken = (query && query.qrToken) || ''
    const bootSession = this.qrToken && !this.st.h5SessionToken
      ? this.st.initializeSession(this.qrToken).catch(() => ({ ok: false }))
      : Promise.resolve({ ok: true })
    // 先确保店铺信息（营业时间）就绪，再做营业判定，避免空数据误判
    const ready = bootSession.then((session) => {
      if (!session.ok) return
      if (!this.st.shopName && this.st.shopCode) return this.st.loadShop(this.st.shopCode).catch(() => {})
      if (!this.st.shopName) return this.st.loadShop().catch(() => {})
      return undefined
    })
    ready.then(() => {
      this.tick()
      this.timer = setInterval(() => this.tick(), 30000)
    })
  },
  onUnload() {
    if (this.timer) clearInterval(this.timer)
  },
  methods: {
    tick() {
      const d = new Date()
      const p = (n) => (n < 10 ? '0' + n : '' + n)
      this.nowText = p(d.getHours()) + ':' + p(d.getMinutes())
      // 恢复营业 → 自动回到落地页重新判定
      if (this.st.isOpen) {
        uni.reLaunch({ url: '/pages/index/index' })
      }
    },
    goMenu() {
      uni.redirectTo({ url: '/pages/h5/menu/menu' })
    },
    remind() {
      try {
        uni.setStorageSync('lsf_h5_open_remind', '1')
        uni.showToast({ title: this.$t('customer.reminderSet'), icon: 'none' })
      } catch (e) { /* ignore */ }
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; height: 100vh; background: #F6F7FA; }
.statusbar { height: 24px; }
.body { flex: 1; min-height: 0; padding: 14px 16px 0; box-sizing: border-box; }

.hero { text-align: center; padding: 30px 0 8px; }
.clock {
  width: 96px; height: 96px;
  margin: 0 auto;
  border-radius: 50%;
  background: #FFF3E8;
  display: flex; align-items: center; justify-content: center;
  color: #EA580C;
  font-size: 44px;
}
.htitle { font-size: 22px; font-weight: 700; color: #0F172A; margin-top: 18px; }
.hsub { font-size: 13.5px; color: #475569; margin-top: 9px; line-height: 1.7; }

.grp-t { font-size: 12.5px; color: #8A94A6; margin: 18px 0 9px 4px; font-weight: 500; }
.kv { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid #F1F5F9; font-size: 13.5px; }
.kv .k { color: #8A94A6; font-weight: 400; }
.kv .v { color: #0F172A; display: flex; align-items: center; }
</style>
