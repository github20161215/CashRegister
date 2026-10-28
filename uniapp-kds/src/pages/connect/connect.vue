<template>
  <view class="connect-page">
    <view class="nav">
      <text class="nav-back" @click="goBack">‹</text>
      <text class="nav-title">{{ $t('kds.connectTitle') }}</text>
      <text class="nav-status" :class="state === 'ok' ? 'st-ok' : 'st-no'">{{ state === 'ok' ? $t('kds.connected') : $t('kds.disconnected') }}</text>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 手动输入 -->
      <view class="hero">
        <view class="hero-ico">🔗</view>
        <view class="hero-title">{{ $t('kds.manualIpTitle') }}</view>
        <view class="hero-sub">{{ $t('kds.manualIpHelp') }}</view>
      </view>

      <view class="ip-row">
        <view class="ip-label">{{ $t('kds.ipAddress') }}</view>
        <view class="ip-input-wrap" :class="{ focus: focusIp }">
          <input class="ip-input" v-model="ip" :placeholder="$t('kds.ipPlaceholder')"
            placeholder-class="ph" @focus="focusIp = true" @blur="focusIp = false" />
        </view>
        <button class="kds-btn kds-btn-primary conn-btn" :loading="connecting" @click="doConnect">
          ⟳ {{ $t('kds.connect') }}
        </button>
      </view>

      <!-- 连接成功 -->
      <view class="ok-card" v-if="state === 'ok'">
        <text class="ok-ico">✓</text>
        <view class="ok-main">
          <view class="ok-title">{{ $t('kds.connectionSuccess', { shop: shopName }) }}</view>
          <view class="ok-sub">{{ $t('kds.connectionHelp') }}</view>
        </view>
        <button class="kds-btn kds-btn-primary ok-btn" @click="goNext">{{ $t('kds.enterKds') }}</button>
      </view>

      <!-- 三步指引 -->
      <view class="steps">
        <view class="step-card">
          <view class="step-no">1</view>
          <view class="step-title">{{ $t('kds.step1Title') }}</view>
          <view class="step-sub">{{ $t('kds.step1Help') }}</view>
        </view>
        <view class="step-card">
          <view class="step-no">2</view>
          <view class="step-title">{{ $t('kds.step2Title') }}</view>
          <view class="step-sub">{{ $t('kds.step2Help') }}</view>
        </view>
        <view class="step-card">
          <view class="step-no">3</view>
          <view class="step-title">{{ $t('kds.step3Title') }}</view>
          <view class="step-sub">{{ $t('kds.step3Help') }}</view>
        </view>
      </view>

      <view class="warn-tip">
        <text class="warn-ico">⚠️</text>
        <text>{{ $t('kds.versionWarning') }}</text>
      </view>
      <view class="danger-tip">
        <text class="warn-ico">⚠️</text>
        <text>{{ $t('kds.firewallWarning') }}</text>
      </view>

      <view class="adv-link" @click="goAdvanced">
        <text>{{ $t('kds.advancedAddress') }}</text>
      </view>
    </scroll-view>
  </view>
</template>

<script>
import api from '@/utils/api.js'
import storage from '@/utils/storage.js'

export default {
  data() {
    return {
      ip: '',
      connecting: false,
      state: 'idle',
      shopName: '',
      focusIp: false
    }
  },
  onLoad() {
    const saved = storage.getManualBase()
    if (saved) {
      const m = saved.match(/^https?:\/\/([^:/]+)(?::\d+)?$/)
      if (m) this.ip = m[1]
    }
  },
  methods: {
    goBack() {
      if (getCurrentPages().length > 1) {
        uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/login/login' }) })
      } else {
        uni.reLaunch({ url: '/pages/login/login' })
      }
    },
    goAdvanced() { uni.navigateTo({ url: '/pages/server-addr/server-addr' }) },
    async doConnect() {
      if (this.connecting) return
      const ip = String(this.ip).trim()
      if (!/^(\d{1,3}\.){3}\d{1,3}$/.test(ip) && !/^[a-zA-Z][\w.-]*$/.test(ip)) {
        uni.showToast({ title: this.$t('kds.invalidIp'), icon: 'none' })
        return
      }
      this.connecting = true
      this.state = 'idle'
      try {
        const base = 'http://' + ip + ':8081'
        const res = await api.ping(base)
        storage.setManualBase(base)
        this.shopName = res.shop || this.$t('kds.shop')
        this.state = 'ok'
        uni.showToast({ title: this.$t('kds.connected'), icon: 'none' })
      } catch (e) {
        this.state = 'fail'
        uni.showModal({
          title: this.$t('kds.connectionFailed'),
          content: this.$t('kds.connectionFailedHelp'),
          showCancel: false
        })
      } finally {
        this.connecting = false
      }
    },
    goNext() {
      // 已登录 → 直接进工作台；否则先登录
      if (storage.token.get() && storage.device.get()) {
        const d = storage.device.get()
        if (d && d.modes && d.modes.length) uni.reLaunch({ url: '/pages/work/work' })
        else uni.reLaunch({ url: '/pages/mode/mode' })
      } else {
        uni.reLaunch({ url: '/pages/login/login' })
      }
    }
  }
}
</script>

<style scoped>
.connect-page { width: 100vw; height: 100vh; background: #F4F6FA; display: flex; flex-direction: column; }
.nav {
  height: 56px; background: #fff; display: flex; align-items: center;
  padding: 0 18px; gap: 12px; flex: none; border-bottom: 1px solid #EEF0F4;
}
.nav-back { font-size: 26px; color: #374151; line-height: 1; padding: 0 6px; }
.nav-title { flex: 1; font-size: 17px; font-weight: 700; color: #111827; }
.nav-status { font-size: 12px; padding: 4px 10px; border-radius: 20px; }
.st-ok { background: #E7F8F1; color: #10B981; }
.st-no { background: #F3F4F6; color: #9CA3AF; }
.body { flex: 1; overflow: hidden; padding: 30px 0 40px; }
.hero { text-align: center; }
.hero-ico {
  width: 64px; height: 64px; margin: 0 auto; border-radius: 18px; background: #EFF4FF;
  display: flex; align-items: center; justify-content: center; font-size: 30px;
}
.hero-title { margin-top: 16px; font-size: 21px; font-weight: 800; color: #111827; }
.hero-sub { margin: 10px auto 0; width: 520px; max-width: 84%; font-size: 13px; color: #6B7280; line-height: 1.7; }
.ip-row { width: 640px; max-width: 88%; margin: 26px auto 0; }
.ip-label { font-size: 13px; color: #374151; margin-bottom: 8px; }
.ip-input-wrap {
  display: flex; align-items: center; gap: 14px;
}
.ip-input {
  flex: 1; height: 54px; border: 1.5px solid #E5E7EB; border-radius: 13px;
  padding: 0 16px; font-size: 16px; background: #fff; box-sizing: border-box;
}
.ip-input-wrap.focus .ip-input { border-color: #2563EB; box-shadow: 0 0 0 3px rgba(37,99,235,.12); }
.conn-btn { width: 130px; height: 54px; font-size: 15px; flex: none; }
.ok-card {
  width: 640px; max-width: 88%; margin: 18px auto 0; background: #E7F8F1;
  border: 1px solid #B9EBD6; border-radius: 14px; padding: 14px 18px;
  display: flex; align-items: center; gap: 14px;
}
.ok-ico { width: 34px; height: 34px; border-radius: 50%; background: #10B981; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 18px; flex: none; }
.ok-main { flex: 1; }
.ok-title { font-size: 15px; font-weight: 700; color: #065F46; }
.ok-sub { font-size: 12.5px; color: #047857; margin-top: 3px; }
.ok-btn { width: 130px; height: 42px; font-size: 14px; flex: none; }
.steps { width: 760px; max-width: 92%; margin: 26px auto 0; display: flex; gap: 14px; }
.step-card { flex: 1; background: #fff; border-radius: 14px; padding: 18px; }
.step-no {
  width: 26px; height: 26px; border-radius: 8px; background: #2563EB; color: #fff;
  display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 700;
}
.step-title { margin-top: 12px; font-size: 15px; font-weight: 700; color: #111827; }
.step-sub { margin-top: 6px; font-size: 12.5px; color: #6B7280; line-height: 1.6; }
.warn-tip, .danger-tip {
  width: 760px; max-width: 92%; margin: 16px auto 0; border-radius: 12px;
  padding: 12px 16px; display: flex; gap: 10px; font-size: 12.5px; line-height: 1.7;
}
.warn-tip { background: #FEF7E0; color: #92700B; border: 1px solid #F5E4A8; }
.danger-tip { background: #FDECEC; color: #B42318; border: 1px solid #F5C6C6; margin-bottom: 0; }
.adv-link { margin-top: 16px; padding: 14px; border-radius: 12px; background: #EEF4FE;
  color: #1D4ED8; font-size: 13px; text-align: center; line-height: 1.6; }
.strong { font-weight: 700; }
.ph { color: #B4BCC9; }
</style>
