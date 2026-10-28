<template>
  <view class="login-page">
    <!-- 左侧品牌区 -->
    <view class="brand-side">
      <view class="brand-top">
        <view class="logo-badge">
          <text class="logo-icon">🖥</text>
        <text class="logo-text">{{ $t('kds.work.brand') }}</text>
        </view>
      </view>
      <view class="brand-main">
        <view class="brand-title">{{ $t('kds.brandTitle') }}<text class="brand-line2">{{ $t('kds.brandSlogan') }}</text></view>
        <view class="brand-sub">{{ $t('kds.brandSubtitle') }}</view>
        <view class="brand-points">
          <view class="bp-item"><text class="bp-ico">🍳</text><text>{{ $t('kds.featureDispatch') }}</text></view>
          <view class="bp-item"><text class="bp-ico">🔊</text><text>{{ $t('kds.featureVoice') }}</text></view>
          <view class="bp-item"><text class="bp-ico">🔀</text><text>{{ $t('kds.featureBatch') }}</text></view>
          <view class="bp-item"><text class="bp-ico">🖨</text><text>{{ $t('kds.featurePrint') }}</text></view>
        </view>
      </view>
      <view class="brand-foot">{{ $t('kds.downloadVersion') }}</view>
    </view>

    <!-- 右侧表单区 -->
    <view class="form-side">
      <view class="form-box">
        <view class="locale-row">
          <locale-picker compact />
        </view>
        <view class="form-title">{{ $t('kds.loginTitle') }}</view>
        <view class="form-sub">{{ $t('kds.loginSubtitle') }}</view>

        <view class="field-label">{{ $t('kds.account') }}</view>
        <view class="input-wrap" :class="{ focus: focusIdx === 0 }">
          <text class="in-ico">👤</text>
          <input class="in-input" type="number" v-model="phone" :placeholder="$t('kds.phonePlaceholder')"
            placeholder-class="ph" @focus="onPhoneFocus" @blur="focusIdx = -1" />
          <text class="switch-link" v-if="remember && phone">{{ $t('kds.switchAccount') }}</text>
        </view>

        <view class="field-label">{{ $t('kds.password') }}</view>
        <view class="input-wrap" :class="{ focus: focusIdx === 1 }">
          <text class="in-ico">🔒</text>
          <input class="in-input" :password="!showPwd" v-model="password" :placeholder="$t('kds.passwordPlaceholder')"
            placeholder-class="ph" @focus="focusIdx = 1" @blur="focusIdx = -1" />
          <text class="eye" @click="showPwd = !showPwd">{{ showPwd ? '🙈' : '👁' }}</text>
        </view>

        <view class="row-between">
          <view class="remember" @click="remember = !remember">
            <view class="switch" :class="{ on: remember }"><view class="dot"></view></view>
            <text>{{ $t('kds.rememberAccount') }}</text>
          </view>
          <text class="forgot" @click="onForgot">{{ $t('kds.forgotPassword') }}</text>
        </view>

        <button class="kds-btn kds-btn-primary login-btn" :loading="loading" @click="doLogin">
          ✓ {{ $t('kds.login') }}
        </button>

        <view class="wifi-tip">
          <text class="wt-ico">📶</text>
          <text>{{ $t('kds.networkTip') }}</text>
        </view>

        <view class="manual-btn" @click="goManual">
          <text class="mb-ico">🔗</text>
          <text>{{ $t('kds.manualConnect') }}</text>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import api from '@/utils/api.js'
import storage from '@/utils/storage.js'
import LocalePicker from '@/components/locale-picker.vue'

export default {
  components: { LocalePicker },
  data() {
    return {
      phone: '',
      password: '',
      remember: true,
      showPwd: false,
      loading: false,
      focusIdx: -1
    }
  },
  onLoad() {
    const saved = uni.getStorageSync('kds_saved_phone') || ''
    if (saved) {
      this.phone = saved
      this.remember = true
    }
    // 已登录且设备配置有效 → 直接进工作台
    if (storage.token.get() && storage.device.get()) {
      uni.reLaunch({ url: '/pages/work/work' })
    }
  },
  methods: {
    /** 记忆账号时也不锁输入框：聚焦即进入编辑态，可直接改账号 */
    onPhoneFocus() {
      this.focusIdx = 0
      this.remember = false
    },
    switchAccount() {
      this.remember = false
      this.phone = ''
      this.password = ''
    },
    onForgot() {
      uni.showModal({
        title: this.$t('kds.forgotTitle'),
        content: this.$t('kds.forgotHelp'),
        showCancel: false
      })
    },
    goManual() {
      uni.navigateTo({ url: '/pages/connect/connect' })
    },
    async doLogin() {
      if (this.loading) return
      const phone = String(this.phone).replace(/\D/g, '')
      if (!/^1[3-9]\d{9}$/.test(phone)) {
        uni.showToast({ title: this.$t('kds.invalidPhone'), icon: 'none' })
        return
      }
      if (!this.password) {
        uni.showToast({ title: this.$t('kds.passwordRequired'), icon: 'none' })
        return
      }
      this.loading = true
      try {
        const res = await api.login(phone, this.password)
        storage.token.set(res.token)
        storage.device.set(res.device)
        storage.shop.set(res.shop)
        storage.user.set(res.user)
        if (this.remember) uni.setStorageSync('kds_saved_phone', phone)
        else uni.removeStorageSync('kds_saved_phone')
        // 已配置工作模式 → 直接进工作台；否则先选模式
        if (res.device && res.device.modes && res.device.modes.length) {
          uni.reLaunch({ url: '/pages/work/work' })
        } else {
          uni.reLaunch({ url: '/pages/mode/mode' })
        }
      } catch (e) {
        // 错误提示由 request 层统一弹出
      } finally {
        this.loading = false
      }
    }
  }
}
</script>

<style scoped>
.locale-row { display: flex; justify-content: flex-end; margin-bottom: 14px; }
.login-page {
  display: flex; width: 100vw; height: 100vh; overflow: hidden;
}
.brand-side {
  width: 40%; min-width: 380px; height: 100%;
  background: linear-gradient(160deg, #0B1220 0%, #101B33 55%, #0E2148 100%);
  color: #fff; display: flex; flex-direction: column;
  padding: 34px 38px; box-sizing: border-box; position: relative;
}
.brand-top { display: flex; }
.logo-badge { display: flex; align-items: center; gap: 10px; }
.logo-badge .logo-icon {
  width: 38px; height: 38px; border-radius: 11px; background: #2563EB;
  display: flex; align-items: center; justify-content: center; font-size: 20px;
}
.logo-text { font-size: 19px; font-weight: 700; }
.brand-main { flex: 1; display: flex; flex-direction: column; justify-content: center; }
.brand-title { font-size: 34px; font-weight: 800; line-height: 1.35; }
.brand-line2 { display: block; }
.brand-sub { margin-top: 14px; font-size: 14px; color: #9CA9C4; }
.brand-points { margin-top: 34px; display: flex; flex-direction: column; gap: 16px; }
.bp-item { display: flex; align-items: center; gap: 12px; font-size: 14px; color: #C6CFE2; }
.bp-item .bp-ico {
  width: 34px; height: 34px; border-radius: 9px; background: rgba(37, 99, 235, 0.22);
  display: flex; align-items: center; justify-content: center; font-size: 16px; flex: none;
}
.brand-foot { font-size: 12px; color: #5B6B8C; }

.form-side { flex: 1; display: flex; align-items: center; justify-content: center; background: #fff; }
.form-box { width: 400px; max-width: 86%; }
.form-title { font-size: 26px; font-weight: 800; color: #111827; }
.form-sub { margin-top: 8px; font-size: 13px; color: #6B7280; margin-bottom: 26px; }
.field-label { font-size: 13px; color: #374151; margin: 16px 0 8px; }
.input-wrap {
  display: flex; align-items: center; gap: 10px; height: 52px;
  border: 1.5px solid #E5E7EB; border-radius: 13px; padding: 0 14px; background: #fff;
}
.input-wrap.focus { border-color: #2563EB; box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12); }
.in-ico { font-size: 16px; color: #9CA3AF; }
.in-input { flex: 1; height: 100%; font-size: 15px; color: #111827; }
.ph { color: #B4BCC9; }
.switch-link { font-size: 13px; color: #2563EB; flex: none; }
.eye { font-size: 15px; }
.row-between { display: flex; align-items: center; justify-content: space-between; margin-top: 18px; }
.remember { display: flex; align-items: center; gap: 8px; font-size: 14px; color: #374151; }
.switch {
  width: 40px; height: 22px; border-radius: 11px; background: #D1D5DB;
  position: relative; transition: background 0.2s;
}
.switch.on { background: #2563EB; }
.switch .dot {
  position: absolute; top: 2px; left: 2px; width: 18px; height: 18px;
  border-radius: 50%; background: #fff; transition: left 0.2s;
}
.switch.on .dot { left: 20px; }
.forgot { font-size: 13px; color: #2563EB; }
.login-btn { width: 100%; height: 52px; margin-top: 24px; font-size: 16px; }
.wifi-tip {
  margin-top: 20px; background: #EFF4FF; border-radius: 12px;
  padding: 12px 14px; display: flex; gap: 10px; font-size: 12.5px; color: #3B5CA8; line-height: 1.6;
}
.wt-ico { flex: none; }
.manual-btn {
  margin-top: 14px; height: 46px; border-radius: 12px; background: #F3F4F6;
  display: flex; align-items: center; justify-content: center; gap: 8px;
  font-size: 14px; color: #2563EB; font-weight: 600;
}
.mb-ico { font-size: 15px; }
</style>
