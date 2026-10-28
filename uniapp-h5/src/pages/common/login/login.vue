<template>
  <view class="page">
    <!-- 深色头部 -->
    <view class="masthead">
      <view class="in">
        <view class="statusbar"></view>
        <view class="backrow" @click="goBack">‹ {{ $t('common.back') }}</view>
        <view class="mlogo">👤</view>
        <view class="mtitle">{{ $t('customer.memberLoginTitle') }}</view>
        <view class="msub">{{ $t('customer.memberLoginSubtitle') }}</view>
      </view>
    </view>

    <view class="body">
      <view class="fl">{{ $t('customer.phone') }}</view>
      <view class="inp" :class="{ focus: focusing === 'phone' }">
        <text class="ii">📱</text>
        <input
          class="ipt"
          type="number"
          v-model="phone"
          maxlength="11"
          :placeholder="$t('customer.phonePlaceholder')"
          @focus="focusing = 'phone'"
          @blur="focusing = ''"
        />
      </view>

      <view class="fl mt16">{{ $t('customer.smsCode') }}</view>
      <view class="inp" :class="{ focus: focusing === 'code' }">
        <text class="ii">🛡</text>
        <input
          class="ipt"
          type="number"
          v-model="code"
          maxlength="6"
          :placeholder="$t('customer.codePlaceholder')"
          @focus="focusing = 'code'"
          @blur="focusing = ''"
        />
        <text class="act" :class="{ off: counting > 0 || phone.length !== 11 }" @click="sendCode">
          {{ counting > 0 ? $t('customer.resendIn', { seconds: counting }) : $t('customer.getCode') }}
        </text>
      </view>
      <view v-if="devCode" class="devtip">{{ $t('customer.devAutoFill', { code: devCode }) }}</view>

      <view class="btn-orange" :class="{ off: loading }" style="margin-top: 22px; height: 50px; border-radius: 14px;" @click="doLogin">
        {{ loading ? $t('customer.loggingIn') : $t('customer.loginAndContinue') }}
      </view>
      <view class="skip" @click="skip">{{ $t('customer.skipLogin') }}</view>

      <view class="card mt" style="margin-top: 20px;">
        <view class="btitle">{{ $t('customer.memberBenefits') }}</view>
        <view class="li">
          <view class="lic">💰</view>
          <view class="grow">
            <view class="lt">{{ $t('customer.balanceDeduction') }}</view>
            <view class="ls">{{ $t('customer.balanceDesc') }}</view>
          </view>
        </view>
        <view class="li">
          <view class="lic">⭐</view>
          <view class="grow">
            <view class="lt">{{ $t('customer.pointsAccumulation') }}</view>
            <view class="ls">{{ $t('customer.pointsDesc') }}</view>
          </view>
        </view>
        <view class="li" style="border-bottom: 0;">
          <view class="lic">🏷</view>
          <view class="grow">
            <view class="lt">{{ $t('customer.memberPricing') }}</view>
            <view class="ls">{{ $t('customer.memberPricingDesc') }}</view>
          </view>
        </view>
      </view>

      <view class="agr">{{ $t('customer.memberAgreement') }}</view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { member as memberApi } from '@/api/index.js'

export default {
  data() {
    return {
      phone: '',
      code: '',
      focusing: '',
      counting: 0,
      countTimer: null,
      devCode: '',
      loading: false,
      from: ''
    }
  },
  computed: {
    st() { return useOrderStore() }
  },
  onLoad(query) {
    this.from = (query && query.from) || ''
    // 已登录 → 直接返回
    if (this.st.member) {
      this.goBack()
    }
  },
  onUnload() {
    if (this.countTimer) clearInterval(this.countTimer)
  },
  methods: {
    async sendCode() {
      if (this.counting > 0) return
      if (!/^1[3-9]\d{9}$/.test(this.phone)) {
        uni.showToast({ title: this.$t('customer.invalidPhone'), icon: 'none' })
        return
      }
      try {
        const res = await memberApi.sendCode({ phone: this.phone })
        if (res && res.success) {
          const d = (res && res.data) || {}
          // 与后端约定：未接短信网关时 devMode=true + devCode 直接回传（老板端同款机制）
          if (d.devMode && d.devCode) {
            this.devCode = d.devCode
            this.code = d.devCode
          } else {
            uni.showToast({ title: this.$t('customer.codeSent'), icon: 'success' })
          }
          this.counting = 60
          this.countTimer = setInterval(() => {
            this.counting -= 1
            if (this.counting <= 0) clearInterval(this.countTimer)
          }, 1000)
        } else {
          uni.showToast({ title: (res && res.message) || this.$t('customer.sendFailed'), icon: 'none' })
        }
      } catch (e) { /* request 层已 toast */ }
    },
    async doLogin() {
      if (this.loading) return
      if (!/^1[3-9]\d{9}$/.test(this.phone)) {
        uni.showToast({ title: this.$t('customer.invalidPhone'), icon: 'none' })
        return
      }
      if (this.code.length !== 6) {
        uni.showToast({ title: this.$t('customer.codeSix'), icon: 'none' })
        return
      }
      this.loading = true
      try {
        const res = await memberApi.login({ phone: this.phone, code: this.code })
        this.loading = false
        if (res && res.success && res.data) {
          this.st.setMember(res.data)
          uni.showToast({ title: this.$t('customer.welcomeBack', { name: res.data.name }), icon: 'success' })
          setTimeout(() => this.goBack(), 700)
        } else {
          uni.showToast({ title: (res && res.message) || this.$t('customer.loginFailed'), icon: 'none' })
        }
      } catch (e) {
        this.loading = false
      }
    },
    skip() {
      this.goBack()
    },
    goBack() {
      const pages = getCurrentPages()
      if (pages.length > 1) uni.navigateBack()
      else uni.redirectTo({ url: this.from || '/pages/h5/menu/menu' })
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; min-height: 100vh; background: #F6F7FA; }
.masthead {
  flex: 0 0 auto;
  background: linear-gradient(150deg, #1E3A8A, #0B1220 62%);
  color: #fff;
  padding: 0 0 34px;
}
.masthead .in { padding: 0 20px; }
.statusbar { height: 26px; }
.backrow { padding: 10px 0 0; font-size: 14px; color: rgba(255,255,255,0.75); }
.mlogo {
  width: 48px; height: 48px;
  border-radius: 15px;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  display: flex; align-items: center; justify-content: center;
  color: #fff;
  font-size: 24px;
  margin-top: 18px;
}
.mtitle { font-size: 23px; font-weight: 600; letter-spacing: -0.4px; margin-top: 20px; }
.msub { font-size: 13px; color: rgba(255,255,255,0.6); margin-top: 9px; line-height: 1.65; }

.body { flex: 1; padding: 0 20px; }
.fl { font-size: 12.5px; color: #8A94A6; margin: 22px 0 7px 3px; }
.mt16 { margin-top: 16px; }
.inp {
  height: 50px;
  border-radius: 13px;
  background: #fff;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 0 15px;
  border: 1.5px solid #E8EDF5;
}
.inp.focus { border-color: #F97316; }
.inp .ii { font-size: 16px; color: #EA580C; }
.ipt { flex: 1; font-size: 15px; color: #0F172A; }
.act { font-size: 13px; color: #EA580C; font-weight: 500; }
.act.off { color: #B6C0CE; }
.devtip {
  margin-top: 10px;
  background: #EFF5FF;
  border: 1px solid #D3E2FD;
  color: #1D4ED8;
  border-radius: 10px;
  padding: 9px 12px;
  font-size: 12px;
}
.skip { text-align: center; margin-top: 15px; font-size: 12.5px; color: #8A94A6; }

.btitle { font-size: 13px; font-weight: 600; color: #0F172A; margin-bottom: 6px; }
.li { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid #F1F5F9; }
.lic {
  width: 36px; height: 36px;
  border-radius: 11px;
  background: #FFF1E4;
  color: #EA580C;
  display: flex; align-items: center; justify-content: center;
  font-size: 16px;
  flex: 0 0 auto;
}
.lt { font-size: 14px; color: #0F172A; }
.ls { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.agr { text-align: center; margin: 22px 0 26px; font-size: 11px; color: #B6C0CE; }
</style>
