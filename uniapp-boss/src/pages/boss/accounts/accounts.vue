<template>
  <view class="acc-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">
          <text>{{ $t('boss.accounts.title') }}</text>
          <text v-if="total" class="nb-sub">{{ $t('boss.accounts.accountCount', { count: total }) }}</text>
        </view>
      </view>
      <view class="nb-right">
        <view class="nb-btn" @click="openForm()">
          <lsf-icon name="plus" :size="21" />
        </view>
      </view>
    </view>

    <!-- ============ 内容 ============ -->
    <scroll-view class="body" scroll-y>
      <view class="tip">
        <lsf-icon name="shield" :size="13" />
        <text>{{ $t('boss.accounts.tip') }}</text>
      </view>

      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.accounts.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="loadList">
          <text>{{ $t('boss.accounts.reload') }}</text>
        </view>
      </view>

      <!-- 空态 -->
      <view v-else-if="!list.length" class="empty">
        <view class="empty-ic blue"><lsf-icon name="user" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.accounts.emptyTitle') }}</view>
        <view class="empty-sub">{{ $t('boss.accounts.emptyHelp') }}</view>
      </view>

      <!-- 账号卡片 -->
      <view v-for="it in list" :key="it.id" class="acc" :class="{ off: it.status !== '启用' }">
        <view class="acc-top">
          <view class="av">{{ it.name.charAt(0) }}</view>
          <view class="who">
            <view class="who-line">
              <text class="who-name">{{ it.name }}</text>
              <text class="role-tag">{{ roleLabel(it.role) }}</text>
              <text v-if="it.locked" class="lock-tag">{{ $t('boss.accounts.locked') }}</text>
            </view>
            <view class="who-sub">
              <text class="mono">{{ it.employeeNo }}</text>
              <text class="dot">·</text>
              <text>{{ it.phone }}</text>
            </view>
          </view>
          <text class="st" :class="it.status === '启用' ? 'on' : 'off'">{{ statusLabel(it.status) }}</text>
        </view>

        <view class="acc-mid">
          <view v-if="it.shopName" class="mid-item">
            <lsf-icon name="shop" :size="12" />
            <text>{{ it.shopName }}</text>
          </view>
          <view class="mid-item">
            <lsf-icon name="clock" :size="12" />
            <text>{{ it.lastLogin ? $t('boss.accounts.recentLogin', { time: it.lastLogin }) : $t('boss.accounts.neverLogin') }}</text>
          </view>
        </view>

        <view class="acc-foot">
          <view class="ft-btn" @click="openForm(it)">
            <lsf-icon name="gear" :size="13" />
            <text>{{ $t('boss.accounts.edit') }}</text>
          </view>
          <view class="ft-btn" @click="resetPwd(it)">
            <lsf-icon name="lock" :size="13" />
            <text>{{ $t('boss.accounts.resetPassword') }}</text>
          </view>
          <view class="ft-btn" :class="{ danger: it.status === '启用' }" @click="toggle(it)">
            <lsf-icon :name="it.status === '启用' ? 'close' : 'check'" :size="13" />
            <text>{{ it.status === '启用' ? $t('boss.accounts.disable') : $t('boss.accounts.enable') }}</text>
          </view>
        </view>
      </view>
    </scroll-view>

    <!-- ============ 新增 / 编辑弹层 ============ -->
    <view v-if="form.show" class="mask" @click.self="closeForm">
      <view class="dlg">
        <view class="dlg-title">{{ form.id ? $t('boss.accounts.editTitle') : $t('boss.accounts.addTitle') }}</view>

        <view class="fl">{{ $t('boss.accounts.name') }}</view>
        <input class="ipt" v-model="form.name" maxlength="12" :placeholder="$t('boss.accounts.namePlaceholder')" placeholder-class="ph" />

        <view class="fl">{{ $t('boss.accounts.phone') }}</view>
        <input class="ipt" v-model="form.phone" type="number" maxlength="11" :placeholder="$t('boss.accounts.phonePlaceholder')" placeholder-class="ph" />

        <view class="fl">
          {{ form.id ? $t('boss.accounts.newPasswordHint') : $t('boss.accounts.initialPassword') }}
        </view>
        <view class="pwd-wrap">
          <input class="ipt" v-model="form.password" :password="!form.showPwd" maxlength="20" :placeholder="$t('boss.accounts.passwordPlaceholder')" placeholder-class="ph" />
          <view class="eye" @click="form.showPwd = !form.showPwd">
            <lsf-icon name="eye" :size="17" />
          </view>
        </view>

        <view class="dlg-btns">
          <view class="dbtn ghost" @click="closeForm">{{ $t('boss.accounts.cancel') }}</view>
          <view class="dbtn main" :class="{ dim: form.saving }" @click="save">
            <text>{{ form.saving ? $t('boss.accounts.saving') : $t('boss.accounts.save') }}</text>
          </view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import storage from '@/utils/storage.js'
import LsfIcon from '@/components/lsf-icon/lsf-icon.vue'
import { goBackOr } from '@/utils/nav.js'

export default {
  components: { LsfIcon },
  data() {
    return {
      loading: false,
      loaded: false,
      error: '',
      list: [],
      total: 0,
      callerNo: '',
      form: {
        show: false,
        saving: false,
        id: 0,
        name: '',
        phone: '',
        password: '',
        showPwd: false
      }
    }
  },
  onLoad() {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
    this.loadList()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/settings/settings') },
    roleLabel(role) {
      const keys = {
        老板: 'boss.login.heroTitle',
        店长: 'staff.roleManager',
        收银员: 'staff.roleCashier',
        服务员: 'staff.roleWaiter',
        后厨: 'staff.roleKitchen',
        经理: 'staff.roleManager2',
        区域经理: 'staff.roleAreaManager'
      }
      if (role === '老板') return this.$t('boss.login.heroTitle')
      return keys[role] ? this.$t('boss.' + keys[role]) : role
    },
    statusLabel(status) {
      return status === '启用' ? this.$t('boss.accounts.enabled') : this.$t('boss.accounts.disabled')
    },

    async loadList() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const data = await boss.accountList()
        this.list = data.list || []
        this.total = data.total || 0
        this.callerNo = (data.caller && data.caller.employeeNo) || ''
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return // request 层已跳登录
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.accounts.networkError')
      } finally {
        this.loading = false
      }
    },

    /** 打开新增 / 编辑表单 */
    openForm(acc) {
      this.form = {
        show: true,
        saving: false,
        id: acc ? acc.id : 0,
        name: acc ? acc.name : '',
        phone: '',
        password: '',
        showPwd: false
      }
    },

    closeForm() {
      this.form.show = false
    },

    /** 保存（新增或编辑） */
    async save() {
      if (this.form.saving) return
      const name = this.form.name.trim()
      const phone = this.form.phone.trim()
      const password = this.form.password
      if (!name) {
        uni.showToast({ title: this.$t('boss.accounts.enterName'), icon: 'none' })
        return
      }
      if (!/^1[3-9]\d{9}$/.test(phone)) {
        uni.showToast({ title: this.$t('boss.accounts.invalidPhone'), icon: 'none' })
        return
      }
      if (this.form.id === 0 && password.length < 6) {
        uni.showToast({ title: this.$t('boss.accounts.initialPasswordLength'), icon: 'none' })
        return
      }
      if (this.form.id > 0 && password && password.length < 6) {
        uni.showToast({ title: this.$t('boss.accounts.newPasswordLength'), icon: 'none' })
        return
      }

      this.form.saving = true
      try {
        const res = await boss.accountSave({
          id: this.form.id,
          name,
          phone,
          password,
          status: '正常'
        })
        uni.showToast({ title: res.employeeNo ? this.$t('boss.accounts.created', { employeeNo: res.employeeNo }) : this.$t('boss.accounts.saved'), icon: 'none' })
        this.closeForm()
        this.loadList()
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.accounts.saveFailed'), icon: 'none' })
      } finally {
        this.form.saving = false
      }
    },

    /** 重置密码（输入新密码后直接保存） */
    resetPwd(it) {
      uni.showModal({
        title: this.$t('boss.accounts.resetTitle', { name: it.name }),
        editable: true,
        placeholderText: this.$t('boss.accounts.resetPlaceholder'),
        success: async (res) => {
          if (!res.confirm) return
          const pwd = (res.content || '').trim()
          if (pwd.length < 6) {
            uni.showToast({ title: this.$t('boss.accounts.passwordLength'), icon: 'none' })
            return
          }
          try {
            await boss.accountSave({ id: it.id, name: it.name, phone: '', password: pwd, status: it.status })
            uni.showToast({ title: this.$t('boss.accounts.passwordReset'), icon: 'none' })
          } catch (e) {
            if (e && e.code === 401) return
            uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.accounts.resetFailed'), icon: 'none' })
          }
        }
      })
    },

    /** 启用 / 停用 */
    toggle(it) {
      const to = it.status === '启用' ? '停用' : '启用'
      const action = to === '停用' ? this.$t('boss.accounts.disableAccount') : this.$t('boss.accounts.enableAccount')
      uni.showModal({
        title: action,
        content: this.$t('boss.accounts.toggleConfirm', { action, name: it.name, employeeNo: it.employeeNo })
          + (to === '停用' ? this.$t('boss.accounts.disableLoginHelp') : ''),
        success: async (res) => {
          if (!res.confirm) return
          try {
            await boss.accountToggle(it.id, to)
            uni.showToast({ title: this.$t('boss.accounts.toggled', { action }), icon: 'none' })
            this.loadList()
          } catch (e) {
            if (e && e.code === 401) return
            uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.accounts.operationFailed'), icon: 'none' })
          }
        }
      })
    }
  }
}
</script>

<style scoped>
/* ===================== 页面 ===================== */
.acc-page {
  min-height: 100vh;
  background: #F4F6FA;
  display: flex;
  flex-direction: column;
}

/* ===================== 导航栏 ===================== */
.nb {
  display: flex;
  align-items: center;
  padding: 10px 14px;
  padding-top: calc(10px + env(safe-area-inset-top));
  background: #fff;
  border-bottom: 1px solid #EEF2F8;
}

.nb-btn {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #0F172A;
  flex: 0 0 auto;
}

.nb-title-wrap {
  flex: 1;
  min-width: 0;
  display: flex;
  justify-content: center;
}

.nb-title {
  display: flex;
  align-items: baseline;
  gap: 8px;
  font-size: 16px;
  font-weight: 600;
  color: #0F172A;
}

.nb-sub {
  font-size: 11.5px;
  color: #8A94A6;
  font-weight: 400;
}

.nb-right {
  min-width: 34px;
  display: flex;
  justify-content: flex-end;
}

/* ===================== 内容 ===================== */
.body {
  flex: 1;
  min-height: 0;
  padding: 14px 16px 30px;
  box-sizing: border-box;
}

.tip {
  display: flex;
  align-items: flex-start;
  gap: 7px;
  background: #EFF6FF;
  border: 1px solid #D7E8FF;
  border-radius: 11px;
  padding: 10px 13px;
  font-size: 12px;
  color: #1D4ED8;
  line-height: 1.55;
}

.tip .lsf-icon {
  margin-top: 1.5px;
  flex: 0 0 auto;
}

/* 骨架屏 */
.skeleton { margin-top: 14px; }
.sk-block {
  border-radius: 14px;
  background: linear-gradient(90deg, #EDF1F7 25%, #F6F8FB 40%, #EDF1F7 55%);
  background-size: 400% 100%;
  animation: shine 1.3s infinite;
}
.sk-card { height: 118px; margin-bottom: 12px; }
@keyframes shine {
  0% { background-position: 100% 0; }
  100% { background-position: 0 0; }
}

/* 空态 / 失败 */
.empty {
  text-align: center;
  padding: 60px 20px 0;
}
.empty-ic {
  width: 56px;
  height: 56px;
  margin: 0 auto 14px;
  border-radius: 18px;
  background: #F1F5F9;
  color: #B6C0CE;
  display: flex;
  align-items: center;
  justify-content: center;
}
.empty-ic.blue {
  background: #E8F2FF;
  color: #2563EB;
}
.empty-title {
  font-size: 15px;
  color: #0F172A;
  font-weight: 500;
}
.empty-sub {
  font-size: 12.5px;
  color: #8A94A6;
  margin-top: 6px;
}
.empty-btn {
  display: inline-block;
  margin-top: 18px;
  padding: 9px 26px;
  border-radius: 11px;
  background: #2563EB;
  color: #fff;
  font-size: 13.5px;
  font-weight: 500;
}

/* ===================== 账号卡片 ===================== */
.acc {
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 14px 15px 12px;
  margin-top: 12px;
}
.acc.off {
  opacity: 0.72;
}

.acc-top {
  display: flex;
  align-items: center;
  gap: 11px;
}

.av {
  width: 40px;
  height: 40px;
  border-radius: 13px;
  background: linear-gradient(135deg, #3B82F6, #1D4ED8);
  color: #fff;
  font-size: 16px;
  font-weight: 600;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}

.who {
  flex: 1;
  min-width: 0;
}

.who-line {
  display: flex;
  align-items: center;
  gap: 6px;
}

.who-name {
  font-size: 15px;
  font-weight: 600;
  color: #0F172A;
}

.role-tag {
  font-size: 10.5px;
  color: #2563EB;
  background: #E8F2FF;
  border-radius: 4px;
  padding: 1px 6px;
}

.lock-tag {
  font-size: 10.5px;
  color: #D97706;
  background: #FFFBEB;
  border-radius: 4px;
  padding: 1px 6px;
}

.who-sub {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  color: #8A94A6;
  margin-top: 3px;
}

.mono {
  font-family: 'SF Mono', Consolas, monospace;
}

.dot { color: #CBD5E1; }

.st {
  font-size: 11.5px;
  border-radius: 6px;
  padding: 3px 9px;
  flex: 0 0 auto;
}
.st.on {
  color: #16A34A;
  background: #F0FDF4;
}
.st.off {
  color: #94A3B8;
  background: #F1F5F9;
}

.acc-mid {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 16px;
  margin-top: 11px;
  padding-left: 2px;
}

.mid-item {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  color: #64748B;
}

.acc-foot {
  display: flex;
  gap: 9px;
  margin-top: 12px;
  padding-top: 11px;
  border-top: 1px solid #F1F5F9;
}

.ft-btn {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 12.5px;
  color: #2563EB;
  background: #F4F8FF;
  border-radius: 9px;
  padding: 7px 13px;
}
.ft-btn.danger {
  color: #DC2626;
  background: #FEF2F2;
}

/* ===================== 弹层 ===================== */
.mask {
  position: fixed;
  left: 0;
  right: 0;
  top: 0;
  bottom: 0;
  background: rgba(15, 23, 42, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 26px;
  z-index: 99;
}

.dlg {
  width: 100%;
  background: #fff;
  border-radius: 18px;
  padding: 22px 20px 18px;
}

.dlg-title {
  font-size: 16.5px;
  font-weight: 600;
  color: #0F172A;
  text-align: center;
  margin-bottom: 16px;
}

.fl {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 13px 0 7px 3px;
}

.ipt {
  height: 47px;
  border-radius: 12px;
  background: #F6F8FB;
  padding: 0 14px;
  font-size: 15px;
  color: #0F172A;
  width: 100%;
  box-sizing: border-box;
}

.ph { color: #AEB8C6; }

.pwd-wrap {
  position: relative;
}

.pwd-wrap .ipt {
  padding-right: 46px;
}

.eye {
  position: absolute;
  right: 14px;
  top: 50%;
  transform: translateY(-50%);
  color: #8A94A6;
}

.dlg-btns {
  display: flex;
  gap: 11px;
  margin-top: 22px;
}

.dbtn {
  flex: 1;
  height: 46px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 15px;
  font-weight: 600;
}
.dbtn.ghost {
  background: #F1F5F9;
  color: #475569;
}
.dbtn.main {
  background: #2563EB;
  color: #fff;
}
.dbtn.main.dim {
  opacity: 0.65;
}
</style>
