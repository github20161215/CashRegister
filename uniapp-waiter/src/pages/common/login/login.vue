<template>
  <view class="login-page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <!-- 左侧品牌区 -->
    <view class="brand-panel">
      <view class="brand-header">
        <view class="brand-logo">
          <text class="logo-char">{{ $t('waiter.login.brandName').slice(0, 1) }}</text>
          <view class="logo-dot"></view>
        </view>
        <view class="brand-title">
          <text class="brand-name">{{ $t('waiter.login.brandName') }}</text>
          <text class="brand-sub">{{ $t('nav.waiter') }}</text>
        </view>
      </view>
      <view class="brand-body">
        <text class="brand-big">{{ $t('waiter.login.brandBig') }}</text>
        <text class="brand-line">{{ $t('waiter.login.subtitleSync') }}</text>
        <text class="brand-line">{{ $t('waiter.login.subtitleAllInOne') }}</text>
      </view>
      <view class="brand-feats">
        <view class="feat"><text class="feat-check">✓</text><text>{{ $t('waiter.login.featureSync') }}</text></view>
        <view class="feat"><text class="feat-check">✓</text><text>{{ $t('waiter.login.featureBalance') }}</text></view>
        <view class="feat"><text class="feat-check">✓</text><text>{{ $t('waiter.login.featurePrint') }}</text></view>
      </view>
      <view class="brand-foot">
        <text>{{ $t('waiter.login.deviceShop', { device: deviceName, shop: shopName || $t('waiter.common.shop') }) }}</text>
      </view>
    </view>

    <!-- 右侧登录区 -->
    <view class="form-panel">
      <view class="form-inner">
        <view class="locale-row">
          <locale-picker compact />
        </view>
        <text class="form-title">{{ $t('waiter.login.chooseEmployee') }}</text>
        <text class="form-sub">{{ $t('waiter.login.chooseEmployeeHelp') }}</text>

        <scroll-view scroll-x class="staff-scroll" :class="{ shake: shakeStaff }" v-if="staffList.length">
          <view class="staff-row">
            <view
              v-for="s in staffList"
              :key="s.employeeNo"
              class="staff-card"
              :class="{ active: isSelected(s) }"
              @click="selectStaff(s)"
            >
              <view v-if="isSelected(s)" class="staff-check"><text>✓</text></view>
              <view class="avatar" :style="{ background: avatarColor(s.name) }">{{ s.name ? s.name[0] : '?' }}</view>
              <text class="staff-name">{{ s.name }}</text>
              <text class="staff-no">{{ s.employeeNo }}</text>
            </view>
          </view>
        </scroll-view>
        <view v-else-if="!loadErrorKey" class="staff-empty"><text>{{ $t('waiter.login.loadingEmployees') }}</text></view>
        <view v-else class="staff-empty" @click="reload">
          <text>{{ $t(loadErrorKey) }}</text>
          <text class="staff-retry">{{ $t('waiter.common.clickRetry') }}</text>
        </view>

        <text class="field-label">{{ $t('waiter.login.passwordLabel') }}{{ selected ? '（' + selected.name + '）' : '' }}</text>
        <view class="pwd-box" :class="{ shake: shakePwd, disabled: !selected }">
          <text class="pwd-icon">🔒</text>
          <input
            ref="pwdInput"
            class="pwd-input"
            v-model="password"
            :password="!showPwd"
            :focus="pwdFocus"
            :disabled="!selected"
            :placeholder="selected ? $t('waiter.login.passwordPlaceholder') : $t('waiter.login.selectEmployeePlaceholder')"
            @confirm="handleLogin"
          />
          <text class="pwd-toggle" @click="toggleShow">{{ showPwd ? $t('waiter.login.hide') : $t('waiter.login.show') }}</text>
        </view>

        <view class="remember-row" @click="remember = !remember">
          <view class="checkbox" :class="{ checked: remember }"><text v-if="remember">✓</text></view>
          <text class="remember-text">{{ $t('waiter.login.rememberEmployee') }}</text>
        </view>

        <view class="login-actions">
          <view class="btn-card" @click="handleCardLogin">
            <text>{{ $t('waiter.login.cardLogin') }}</text>
          </view>
          <view class="btn-login" :class="{ loading }" @click="handleLogin">
            <text>{{ loading ? $t('waiter.login.loggingIn') : $t('waiter.login.startShift') }}</text>
          </view>
        </view>

        <!-- 连不上收银服务时的应急入口：改后端地址 -->
        <view class="server-link" @click="goServerAddr">
          <text>{{ $t('waiter.login.serverHelp') }}</text>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { auth, shop } from '@/api/index.js'
import storage from '@/utils/storage.js'
import LocalePicker from '@/components/locale-picker.vue'

export default {
  components: { LocalePicker },
  data() {
    return {
      staffList: [],
      selected: null,
      password: '',
      showPwd: false,
      remember: true,
      loading: false,
      shopName: '',
      deviceName: 'PAD-01',
      pwdFocus: false,   // 密码框聚焦（点工号后自动聚焦）
      shakePwd: false,   // 未输密码提示抖动
      shakeStaff: false, // 未选工号提示抖动
      loadErrorKey: ''
    }
  },
  onLoad() {
    this.reload()
  },
  methods: {
    reload() {
      this.loadErrorKey = ''
      const config = uni.getStorageSync('app_config') || {}
      this.deviceName = config.deviceName || 'PAD-01'
      const savedNo = storage.get('remember_employee_no')
      const user = storage.user.get()
      this.loadStaff(savedNo, user)
    },
    isSelected(s) {
      return !!(this.selected && s && this.selected.employeeNo === s.employeeNo)
    },
    async loadStaff(savedNo, user) {
      try {
        const res = await auth.staffList()
        const list = (res && res.data) || []
        // staff-roster 已只含「正常」状态员工，无需再按 status 过滤
        this.staffList = list
        // 恢复上次工号（不自动聚焦，避免一进页面就弹键盘）
        const no = savedNo || (user && user.employeeNo) || ''
        if (no) {
          const hit = this.staffList.find(s => s.employeeNo === no)
          if (hit) this.selected = hit
        }
        if (!this.staffList.length) this.loadErrorKey = 'waiter.login.noEmployees'
      } catch (e) {
        console.error('加载员工失败', e)
        this.loadErrorKey = 'waiter.login.loadEmployeesFailed'
      }
      // 店铺名（PAD 绑定机器码后由后端返回）
      try {
        const info = await shop.info()
        const name = info && (info.shopName || info.shop_name || (info.shop && (info.shop.shopName || info.shop.name)))
        if (name) {
          this.shopName = name
          uni.setStorageSync('shop_name', name)
        }
      } catch (e) { /* 未绑定/无网络时用默认店名 */ }
    },
    selectStaff(s) {
      const changed = !this.isSelected(s)
      this.selected = s
      if (changed) this.password = ''
      this.focusPwd()
    },
    // 聚焦密码框：先置 false 再置 true，保证重复点击也能重新聚焦
    focusPwd() {
      this.pwdFocus = false
      this.$nextTick(() => { this.pwdFocus = true })
    },
    toggleShow() {
      if (!this.selected) return
      this.showPwd = !this.showPwd
      this.focusPwd()
    },
    avatarColor(name) {
      const colors = ['#2563EB', '#0D9488', '#EA580C', '#7C3AED', '#DC2626', '#0891B2']
      const i = (name || '?').charCodeAt(0) % colors.length
      return colors[i]
    },
    // 连不上收银服务时的应急入口：改后端地址
    goServerAddr() {
      uni.navigateTo({ url: '/pages/server-addr/server-addr' })
    },
    async handleLogin() {
      if (this.loading) return
      if (!this.selected) {
        uni.showToast({ title: this.$t('waiter.login.selectEmployeeToast'), icon: 'none' })
        this.shakeStaff = true
        setTimeout(() => { this.shakeStaff = false }, 400)
        return
      }
      if (!this.password) {
        uni.showToast({ title: this.$t('waiter.login.enterPassword'), icon: 'none' })
        this.shakePwd = true
        setTimeout(() => { this.shakePwd = false }, 400)
        this.focusPwd()
        return
      }
      this.loading = true
      try {
        const res = await auth.login({
          employeeNo: this.selected.employeeNo,
          password: this.password
        })
        this.loading = false
        if (res && res.success) {
          storage.user.set({
            employeeNo: res.employeeNo,
            name: res.name,
            role: res.role,
            shopCode: res.shopCode || '',
            token: res.token || ''   // 会话令牌：请求层自动以 Bearer 头携带
          })
          if (this.remember) storage.set('remember_employee_no', res.employeeNo)
          else storage.remove('remember_employee_no')
          uni.showToast({ title: this.$t('waiter.login.welcomeBack', { name: res.name }), icon: 'success' })
          setTimeout(() => this.goHome(), 700)
        } else {
          // 密码错误 / 账号停用 / 锁定等后端明确提示
          uni.showToast({ title: (res && res.message) || this.$t('waiter.login.loginFailedRetry'), icon: 'none' })
          this.password = ''
          this.focusPwd()
        }
      } catch (e) {
        this.loading = false
        uni.showToast({ title: this.$t('waiter.login.cannotConnect'), icon: 'none' })
      }
    },
    goHome() {
      const url = '/pages/waiter/table-overview/table-overview'
      uni.reLaunch({
        url,
        fail: () => {
          // H5 兜底：reLaunch 异常时直接改 hash
          if (typeof window !== 'undefined' && window.location) {
            window.location.hash = '#' + url
          }
        }
      })
    },
    handleCardLogin() {
      uni.showToast({ title: this.$t('waiter.login.nfcPrompt'), icon: 'none' })
    }
  }
}
</script>

<style scoped>
.locale-row { display: flex; justify-content: flex-end; margin-bottom: 14px; }
.login-page {
  width: 100vw;
  height: 100vh;
  display: flex;
  background: #fff;
}

/* ===== 左侧品牌区 ===== */
.brand-panel {
  width: 40%;
  background: linear-gradient(160deg, #0B1526 0%, #10203A 55%, #142B4E 100%);
  color: #fff;
  padding: 44px 40px;
  display: flex;
  flex-direction: column;
  box-sizing: border-box;
}
.brand-header { display: flex; align-items: center; gap: 14px; }
.brand-logo {
  width: 52px; height: 52px;
  background: linear-gradient(135deg, #2563EB, #4A9EFF);
  border-radius: 14px;
  display: flex; align-items: center; justify-content: center;
  position: relative;
}
.logo-char { color: #fff; font-size: 26px; font-weight: 700; }
.logo-dot {
  position: absolute; top: 8px; right: 8px;
  width: 9px; height: 9px; background: #FF6B35; border-radius: 2px;
}
.brand-title { display: flex; flex-direction: column; }
.brand-name { font-size: 22px; font-weight: 700; letter-spacing: 2px; }
.brand-sub { font-size: 11px; color: #7C93B5; letter-spacing: 2px; margin-top: 2px; }

.brand-body { margin-top: 70px; }
.brand-big { font-size: 34px; font-weight: 700; line-height: 1.4; white-space: pre-line; }
.brand-line { display: block; font-size: 14px; color: #8FA5C5; margin-top: 14px; }

.brand-feats { margin-top: 48px; }
.feat { display: flex; align-items: center; gap: 10px; margin-top: 14px; font-size: 14px; color: #C6D4E8; }
.feat-check { color: #34D399; font-weight: 700; }

.brand-foot { flex: 1; display: flex; align-items: flex-end; font-size: 12px; color: #5B7195; }

/* ===== 右侧登录区 ===== */
.form-panel { flex: 1; display: flex; align-items: center; justify-content: center; }
.form-inner { width: 78%; max-width: 560px; }
.form-title { font-size: 26px; font-weight: 700; color: #111827; }
.form-sub { display: block; font-size: 14px; color: #8A94A6; margin-top: 8px; }

.staff-scroll { margin-top: 28px; white-space: nowrap; }
.staff-row { display: flex; gap: 14px; }
.staff-card {
  display: inline-flex; flex-direction: column; align-items: center;
  width: 150px; padding: 18px 0 14px;
  border: 1.5px solid #E1E6EF; border-radius: 14px;
  flex: none; position: relative; overflow: hidden;
  transition: border-color .15s, background .15s, box-shadow .15s, transform .15s;
}
/* 选中态：蓝框 + 浅蓝底 + 上浮阴影 + 右上角勾选角标 */
.staff-card.active {
  border-color: #2563EB; background: #EFF5FF;
  box-shadow: 0 8px 18px rgba(37, 99, 235, .18);
  transform: translateY(-2px);
}
.staff-card.active .staff-name { color: #1D4ED8; }
.staff-card.active .staff-no { color: #2563EB; }
.staff-check {
  position: absolute; top: 0; right: 0;
  width: 24px; height: 24px;
  background: #2563EB; color: #fff;
  border-radius: 0 12px 0 12px;
  display: flex; align-items: center; justify-content: center;
  font-size: 13px;
}
.staff-card:active { transform: translateY(0) scale(.98); }
.staff-card.disabled { opacity: 0.45; }
/* 提示抖动 */
@keyframes lsf-shake {
  0%, 100% { transform: translateX(0); }
  25% { transform: translateX(-7px); }
  75% { transform: translateX(7px); }
}
.shake { animation: lsf-shake .34s ease-in-out; }
.avatar {
  width: 44px; height: 44px; border-radius: 12px;
  color: #fff; font-size: 18px; font-weight: 700;
  display: flex; align-items: center; justify-content: center;
}
.staff-name { font-size: 15px; font-weight: 600; margin-top: 10px; }
.staff-no { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.staff-empty { margin-top: 28px; padding: 24px; color: #8A94A6; font-size: 14px; text-align: center; background: #F7F9FC; border-radius: 12px; }
.staff-retry { display: block; margin-top: 8px; color: #2563EB; font-weight: 600; }

.field-label { display: block; font-size: 14px; color: #475569; margin-top: 24px; }
.pwd-box {
  margin-top: 10px; display: flex; align-items: center;
  border: 1.5px solid #2563EB; border-radius: 12px; padding: 4px 16px;
  height: 56px; box-sizing: border-box;
  transition: border-color .15s, background .15s;
}
.pwd-box.disabled { border-color: #E1E6EF; background: #F7F9FC; }
.pwd-box.disabled .pwd-icon { opacity: .5; }
.pwd-icon { font-size: 16px; margin-right: 10px; }
.pwd-input { flex: 1; font-size: 16px; }
.pwd-toggle { color: #2563EB; font-size: 14px; padding-left: 8px; }

.remember-row { display: flex; align-items: center; gap: 8px; margin-top: 16px; }
.checkbox {
  width: 18px; height: 18px; border: 1.5px solid #CBD5E1; border-radius: 4px;
  display: flex; align-items: center; justify-content: center;
  font-size: 12px; color: #fff;
}
.checkbox.checked { background: #2563EB; border-color: #2563EB; }
.remember-text { font-size: 14px; color: #64748B; }

.login-actions { display: flex; gap: 14px; margin-top: 32px; }
.server-link { margin-top: 22px; text-align: center; font-size: 13px; color: #1D4ED8; }
.btn-card {
  flex: 1; height: 56px; background: #F4F6FA; border-radius: 12px;
  display: flex; align-items: center; justify-content: center;
  font-size: 16px; color: #475569;
}
.btn-card:active { background: #E8ECF3; }
.btn-login {
  flex: 2; height: 56px; background: linear-gradient(135deg, #2563EB, #1D4ED8);
  border-radius: 12px; color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 17px; font-weight: 600;
  transition: opacity .15s, transform .15s;
}
.btn-login:active { transform: scale(.985); }
.btn-login.loading { opacity: 0.7; }
</style>
