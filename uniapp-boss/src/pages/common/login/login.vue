<template>
  <view class="login-page">
    <!-- ============ 品牌区 ============ -->
    <view class="hero">
      <view class="hero-glow"></view>
      <view class="hero-inner">
        <view class="brand">
          <view class="brand-logo">{{ $t('boss.login.brandName').slice(0, 1) }}</view>
          <view class="brand-text">
            <view class="brand-name">{{ $t('boss.login.brandName') }}</view>
            <view class="brand-en">LISHOUFU</view>
          </view>
        </view>
        <view class="hero-title">{{ $t('boss.login.heroTitle') }}</view>
        <view class="hero-sub">{{ $t('boss.login.heroSub1') }}</view>
        <view class="hero-sub">{{ $t('boss.login.heroSub2') }}</view>
      </view>
    </view>

    <!-- ============ 表单区 ============ -->
    <view class="panel">
      <view class="locale-row">
        <locale-picker compact />
      </view>
      <!-- 登录方式切换 -->
      <view class="tabs">
        <view class="tab" :class="{ on: mode === 'pwd' }" @click="switchMode('pwd')">
          <text>{{ $t('boss.login.passwordLogin') }}</text>
        </view>
        <view class="tab" :class="{ on: mode === 'sms' }" @click="switchMode('sms')">
          <text>{{ $t('boss.login.smsLogin') }}</text>
        </view>
      </view>

      <!-- 手机号 -->
      <view class="fl">{{ $t('boss.login.phone') }}</view>
      <view class="inp" :class="{ focus: focus === 'phone' }">
        <lsf-icon name="phone" :size="19" />
        <input
          class="ipt"
          type="number"
          maxlength="11"
          v-model="phone"
          :placeholder="$t('boss.login.phonePlaceholder')"
          placeholder-class="ph"
          @focus="focus = 'phone'"
          @blur="focus = ''"
        />
      </view>

      <!-- 密码 -->
      <template v-if="mode === 'pwd'">
        <view class="fl mt16">{{ $t('boss.login.password') }}</view>
        <view class="inp" :class="{ focus: focus === 'pwd' }">
          <lsf-icon name="lock" :size="19" />
          <input
            class="ipt"
            :password="!showPwd"
            v-model="password"
            :placeholder="$t('boss.login.passwordPlaceholder')"
            placeholder-class="ph"
            @focus="focus = 'pwd'"
            @blur="focus = ''"
            @confirm="handleLogin"
          />
          <view class="act" @click="showPwd = !showPwd">
            <lsf-icon name="eye" :size="18" />
          </view>
        </view>
      </template>

      <!-- 验证码 -->
      <template v-else>
        <view class="fl mt16">{{ $t('boss.login.smsCode') }}</view>
        <view class="inp" :class="{ focus: focus === 'code' }">
          <lsf-icon name="shield" :size="19" />
          <input
            class="ipt"
            type="number"
            maxlength="6"
            v-model="code"
            :placeholder="$t('boss.login.codePlaceholder')"
            placeholder-class="ph"
            @focus="focus = 'code'"
            @blur="focus = ''"
            @confirm="handleLogin"
          />
          <view class="act" :class="{ dim: countdown > 0 }" @click="handleSendCode">
            <text>{{ countdown > 0 ? $t('boss.login.resendIn', { seconds: countdown }) : $t('boss.login.getCode') }}</text>
          </view>
        </view>
        <view v-if="devCode" class="dev-tip">
          <lsf-icon name="warn" :size="14" />
          <text class="dev-tip-txt">{{ $t('boss.login.devCodeTip', { code: devCode }) }}</text>
        </view>
      </template>

      <!-- 登录按钮 -->
      <view class="btn" :class="{ dim: submitting }" @click="handleLogin">
        <text>{{ submitting ? $t('boss.login.loggingIn') : $t('boss.login.login') }}</text>
      </view>

      <!-- 协议 -->
      <view class="agree" @click="agreed = !agreed">
        <view class="agree-box" :class="{ on: agreed }">
          <lsf-icon v-if="agreed" name="check" :size="11" :stroke="3" />
        </view>
        <text class="agree-txt">{{ $t('boss.login.agreementPrefix') }}</text>
        <text class="agree-lk">{{ $t('boss.login.userAgreement') }}</text>
        <text class="agree-lk">{{ $t('boss.login.privacyPolicy') }}</text>
      </view>

      <!-- 上次登录（仅展示，不提供切换门店） -->
      <view v-if="lastShopName" class="last">
        <view class="last-label">{{ $t('boss.login.lastLogin') }}</view>
        <view class="last-shop">
          <text class="last-name">{{ lastShopName }}</text>
          <text class="last-code" v-if="lastShopCode">{{ $t('boss.login.shopCode', { code: lastShopCode }) }}</text>
        </view>
      </view>

      <!-- 底部 -->
      <view class="foot">
        <view class="foot-link" @click="switchMode(mode === 'pwd' ? 'sms' : 'pwd')">
          <text>{{ mode === 'pwd' ? $t('boss.login.switchToSms') : $t('boss.login.switchToPassword') }}</text>
        </view>
        <!-- 连不上收银服务时的应急入口：改后端地址 -->
        <view class="foot-link" @click="goServerAddr">
          <text>{{ $t('boss.login.cannotConnect') }}</text>
        </view>
        <view class="ver">{{ $t('boss.login.version') }}</view>
      </view>
    </view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import storage from '@/utils/storage.js'
import LsfIcon from '@/components/lsf-icon/lsf-icon.vue'
import LocalePicker from '@/components/locale-picker.vue'

export default {
  components: { LsfIcon, LocalePicker },
  data() {
    return {
      mode: 'pwd',          // pwd=密码登录（默认） / sms=验证码登录
      phone: '',
      password: '',
      code: '',
      showPwd: false,
      focus: '',
      agreed: true,
      submitting: false,
      countdown: 0,
      timer: null,
      devCode: '',
      lastShopName: '',
      lastShopCode: ''
    }
  },
  onLoad() {
    // 记住上次的登录方式与手机号
    this.mode = storage.get('boss_login_mode', 'pwd') || 'pwd'
    this.phone = storage.get('boss_phone', '') || ''
    const shop = storage.get('shop_info')
    if (shop && shop.shopName) {
      this.lastShopName = shop.shopName
      this.lastShopCode = shop.shopCode ? String(shop.shopCode) : ''
    }
  },
  onUnload() {
    this.clearTimer()
  },
  methods: {
    // 连不上收银服务时的应急入口：改后端地址
    goServerAddr() {
      uni.navigateTo({ url: '/pages/server-addr/server-addr' })
    },
    switchMode(m) {
      if (this.mode === m) return
      this.mode = m
      this.focus = ''
      storage.set('boss_login_mode', m)
    },

    toast(msg) {
      uni.showToast({ title: msg, icon: 'none' })
    },

    clearTimer() {
      if (this.timer) {
        clearInterval(this.timer)
        this.timer = null
      }
    },

    /** 发送验证码 */
    async handleSendCode() {
      if (this.countdown > 0) return
      if (!/^1[3-9]\d{9}$/.test(this.phone)) {
        this.toast(this.$t('boss.login.invalidPhone'))
        return
      }
      try {
        const res = await boss.sendSmsCode(this.phone)
        this.devCode = (res && res.devCode) || ''
        this.toast(this.$t('boss.login.codeSent'))
        this.startCountdown(60)
      } catch (e) {
        // 后端限流时返回 retryAfter，用它校准倒计时
        if (e && e.retryAfter) {
          this.startCountdown(Number(e.retryAfter))
        }
      }
    },

    startCountdown(sec) {
      this.clearTimer()
      this.countdown = sec
      this.timer = setInterval(() => {
        this.countdown -= 1
        if (this.countdown <= 0) {
          this.clearTimer()
          this.countdown = 0
        }
      }, 1000)
    },

    promptPassword(title, placeholder) {
      return new Promise((resolve) => {
        uni.showModal({
          title,
          editable: true,
          placeholderText: placeholder,
          confirmText: this.$t('common.confirm'),
          cancelText: this.$t('common.cancel'),
          success: (res) => resolve(res.confirm ? String(res.content || '').trim() : null),
          fail: () => resolve(null)
        })
      })
    },

    async forcePasswordChange() {
      let oldPassword = this.password
      if (!oldPassword) {
        oldPassword = await this.promptPassword(
          this.$t('boss.login.mustChangeTitle'),
          this.$t('boss.login.mustChangeOldPlaceholder')
        )
        if (oldPassword === null) {
          this.toast(this.$t('boss.login.mustChangeCancelled'))
          return false
        }
      }
      if (!oldPassword) {
        this.toast(this.$t('boss.login.passwordRequired'))
        return false
      }

      const newPassword = await this.promptPassword(
        this.$t('boss.login.mustChangeTitle'),
        this.$t('boss.login.mustChangeNewPlaceholder')
      )
      if (newPassword === null) {
        this.toast(this.$t('boss.login.mustChangeCancelled'))
        return false
      }
      if (newPassword.length < 6 || newPassword.length > 20) {
        this.toast(this.$t('boss.login.mustChangeNewRange'))
        return false
      }
      if (newPassword === oldPassword) {
        this.toast(this.$t('boss.login.mustChangeSame'))
        return false
      }

      try {
        await boss.changePassword(oldPassword, newPassword)
        this.password = newPassword
        const user = storage.user.get() || {}
        user.mustChangePassword = false
        storage.user.set(user)
        uni.showToast({ title: this.$t('boss.login.loginSuccess'), icon: 'success' })
        setTimeout(() => {
          uni.reLaunch({ url: '/pages/boss/dashboard/dashboard' })
        }, 600)
        return true
      } catch (e) {
        this.toast(this.$t('boss.login.mustChangeFailed'))
        return false
      }
    },

    /** 提交登录 */
    async handleLogin() {
      if (this.submitting) return
      if (!/^1[3-9]\d{9}$/.test(this.phone)) {
        this.toast(this.$t('boss.login.invalidPhone'))
        return
      }
      if (this.mode === 'pwd' && !this.password) {
        this.toast(this.$t('boss.login.passwordRequired'))
        return
      }
      if (this.mode === 'sms' && !/^\d{6}$/.test(this.code)) {
        this.toast(this.$t('boss.login.codeSix'))
        return
      }
      if (!this.agreed) {
        this.toast(this.$t('boss.login.agreementRequired'))
        return
      }

      this.submitting = true
      try {
        const res = this.mode === 'pwd'
          ? await boss.login(this.phone, this.password)
          : await boss.smsLogin(this.phone, this.code)

        // 保存登录态
        storage.token.set(res.token)
        storage.user.set(res.user || {})
        if (res.shop) storage.set('shop_info', res.shop)
        storage.set('boss_phone', this.phone)
        storage.set('boss_login_mode', this.mode)

        if (res.mustChangePassword) {
          await this.forcePasswordChange()
          return
        }

        uni.showToast({ title: this.$t('boss.login.loginSuccess'), icon: 'success' })
        setTimeout(() => {
          uni.reLaunch({ url: '/pages/boss/dashboard/dashboard' })
        }, 600)
      } catch (e) {
        // 失败提示已由 request 层统一弹出（如账号锁定、密码错误等）
        if (e && e.locked) {
          this.password = ''
          this.code = ''
        }
      } finally {
        this.submitting = false
      }
    }
  }
}
</script>

<style scoped>
/* ===================== 页面 ===================== */
.login-page {
  min-height: 100vh;
  background: #fff;
  display: flex;
  flex-direction: column;
}

/* ===================== 品牌区 ===================== */
.hero {
  position: relative;
  flex: 0 0 auto;
  background: #0B1220;
  padding-top: 26px;
  padding-left: 26px;
  padding-right: 26px;
  padding-bottom: 52px;
  padding-top: calc(26px + env(safe-area-inset-top));
  overflow: hidden;
}

.hero-glow {
  position: absolute;
  right: -60px;
  top: -70px;
  width: 200px;
  height: 200px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(37, 99, 235, 0.62), transparent 68%);
}

.hero-inner {
  position: relative;
}

.brand {
  display: flex;
  align-items: center;
  gap: 11px;
}

.brand-logo {
  width: 44px;
  height: 44px;
  border-radius: 13px;
  background: linear-gradient(135deg, #3B82F6, #1D4ED8);
  display: flex;
  align-items: center;
  justify-content: center;
  color: #fff;
  font-size: 19px;
  font-weight: 700;
  letter-spacing: -1px;
}

.brand-name {
  color: #fff;
  font-size: 17px;
  font-weight: 600;
  letter-spacing: 0.5px;
}

.brand-en {
  color: rgba(255, 255, 255, 0.48);
  font-size: 10.5px;
  letter-spacing: 1.8px;
  margin-top: 1px;
}

.hero-title {
  color: #fff;
  font-size: 23px;
  font-weight: 600;
  letter-spacing: -0.4px;
  margin-top: 26px;
}

.hero-sub {
  color: rgba(255, 255, 255, 0.58);
  font-size: 13px;
  line-height: 1.65;
  margin-top: 9px;
}

/* ===================== 表单区 ===================== */
.panel {
  flex: 1;
  min-height: 0;
  background: #fff;
  margin-top: -24px;
  border-radius: 22px 22px 0 0;
  padding: 38px 26px 0;
  display: flex;
  flex-direction: column;
  box-sizing: border-box;
  overflow-x: hidden;
}

/* 登录方式切换 */
.locale-row {
  display: flex;
  justify-content: flex-end;
  margin-bottom: 12px;
}

.tabs {
  display: flex;
  gap: 22px;
  margin-bottom: 20px;
  border-bottom: 1px solid #F1F5F9;
}

.tab {
  position: relative;
  padding: 0 2px 11px;
  font-size: 15px;
  color: #8A94A6;
  transition: color 0.15s;
}

.tab.on {
  color: #0F172A;
  font-weight: 600;
}

.tab.on::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: -1px;
  height: 2.5px;
  border-radius: 2px;
  background: #2563EB;
}

.fl {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 0 0 7px 3px;
}

.mt16 {
  margin-top: 16px;
}

.inp {
  height: 50px;
  border-radius: 13px;
  background: #F6F8FB;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 0 15px;
  border: 1.5px solid transparent;
  box-sizing: border-box;
  transition: all 0.15s;
}

.inp.focus {
  background: #fff;
  border-color: #2563EB;
}

.inp .ipt {
  flex: 1 1 0%;
  width: 0;
  min-width: 0;
  height: 100%;
  font-size: 15px;
  color: #0F172A;
  background: transparent;
}

.ph {
  color: #AEB8C6;
}

.inp .act {
  flex: 0 0 auto;
  font-size: 13px;
  color: #2563EB;
  font-weight: 500;
  white-space: nowrap;
}

.inp .act.dim {
  color: #AEB8C6;
  font-weight: 400;
}

.inp .lsf-icon {
  color: #8A94A6;
}

/* 开发模式验证码提示 */
.dev-tip {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin-top: 10px;
  background: #FFFBEB;
  border: 1px solid #FDE9B8;
  border-radius: 11px;
  padding: 10px 13px;
}

.dev-tip .lsf-icon {
  color: #D97706;
  margin-top: 2px;
}

.dev-tip-txt {
  flex: 1;
  font-size: 12px;
  color: #92700C;
  line-height: 1.6;
}

/* 登录按钮 */
.btn {
  height: 50px;
  border-radius: 13px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  font-weight: 600;
  background: #2563EB;
  color: #fff;
  margin-top: 20px;
}

.btn.dim {
  opacity: 0.65;
}

/* 协议 */
.agree {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  margin-top: 15px;
  font-size: 12.5px;
  color: #8A94A6;
  flex-wrap: wrap;
}

.agree-box {
  width: 15px;
  height: 15px;
  border-radius: 50%;
  border: 1.5px solid #CBD5E1;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #fff;
  flex: 0 0 auto;
}

.agree-box.on {
  background: #2563EB;
  border-color: #2563EB;
}

.agree-lk {
  color: #2563EB;
}

/* 上次登录 */
.last {
  margin-top: 20px;
  background: #F8FAFC;
  border: 1px solid #EDF1F7;
  border-radius: 12px;
  padding: 14px 16px;
}

.last-label {
  font-size: 11.5px;
  color: #8A94A6;
}

.last-shop {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 7px;
}

.last-name {
  font-size: 14.5px;
  color: #0F172A;
  font-weight: 500;
}

.last-code {
  font-size: 12.5px;
  color: #8A94A6;
}

/* 底部 */
.foot {
  margin-top: auto;
  text-align: center;
  padding-top: 22px;
  padding-bottom: 24px;
  padding-bottom: calc(24px + env(safe-area-inset-bottom));
}

.foot-link {
  font-size: 13px;
  color: #2563EB;
}

.ver {
  font-size: 11px;
  color: #B6C0CE;
  margin-top: 14px;
}
</style>
