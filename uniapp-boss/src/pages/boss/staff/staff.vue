<template>
  <view class="staff-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <text class="nb-title">{{ $t('boss.staff.title') }}</text>
      </view>
      <view class="nb-right">
        <view class="nb-link" @click="openRoleManage">{{ $t('boss.staff.roleManage') }}</view>
        <view class="nb-btn" @click="openForm()">
          <lsf-icon name="plus" :size="21" />
        </view>
      </view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-row">
          <view class="sk-block sk-stat"></view>
          <view class="sk-block sk-stat"></view>
          <view class="sk-block sk-stat"></view>
        </view>
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.staff.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="loadList"><text>{{ $t('boss.staff.reload') }}</text></view>
      </view>

      <template v-else>
        <!-- ============ 统计卡 ============ -->
        <view class="stats">
          <view class="stat">
            <text class="stat-num">{{ stats.total }}</text>
            <text class="stat-label">{{ $t('boss.staff.total') }}</text>
          </view>
          <view class="stat">
            <text class="stat-num green">{{ stats.online }}</text>
            <text class="stat-label">{{ $t('boss.staff.online') }}</text>
          </view>
          <view class="stat">
            <text class="stat-num orange">{{ stats.disabled }}</text>
            <text class="stat-label">{{ $t('boss.staff.disabled') }}</text>
          </view>
        </view>

        <!-- ============ 角色筛选 ============ -->
        <scroll-view class="chips" scroll-x :show-scrollbar="false">
          <view class="chip" :class="{ on: filter === '' }" @click="filter = ''">{{ $t('boss.staff.all') }}</view>
          <view
            v-for="r in roles"
            :key="r"
            class="chip"
            :class="{ on: filter === r }"
            @click="filter = filter === r ? '' : r"
          >{{ roleLabel(r) }}</view>
        </scroll-view>

        <!-- ============ 员工列表 ============ -->
        <view v-if="!filteredList.length" class="empty slim">
          <view class="empty-ic blue"><lsf-icon name="staff" :size="26" /></view>
          <view class="empty-title">{{ filter ? $t('boss.staff.emptyRole') : $t('boss.staff.empty') }}</view>
          <view class="empty-sub">{{ $t('boss.staff.emptyHelp') }}</view>
        </view>

        <view class="card">
          <view
            v-for="(it, idx) in filteredList"
            :key="it.id"
            class="row"
            :class="{ split: idx > 0, off: it.status !== '启用' }"
            @click="rowAction(it)"
          >
            <view class="av" :class="avClass(it.role)">{{ it.name.charAt(0) }}</view>
            <view class="who">
              <view class="who-line">
                <text class="who-name">{{ it.name }}</text>
                <text class="role-tag" :class="avClass(it.role)">{{ roleLabel(it.role) }}</text>
                <text v-if="it.status !== '启用'" class="stop-tag">{{ $t('boss.staff.disabled') }}</text>
              </view>
              <view class="who-sub">
                <text class="mono">{{ $t('boss.staff.workNo', { no: it.employeeNo }) }}</text>
                <text v-if="it.phone" class="dot">·</text>
                <text v-if="it.phone">{{ it.phone }}</text>
                <text v-if="it.hasReturnPwd" class="dot">·</text>
                <text v-if="it.hasReturnPwd" class="rp-tag">{{ $t('boss.staff.returnPasswordSet') }}</text>
              </view>
            </view>
            <view class="right">
              <template v-if="it.status === '启用'">
                <view v-if="it.online" class="online"><view class="dot-on"></view><text>{{ $t('boss.staff.onlineLabel') }}</text></view>
                <text v-else class="last-login">{{ lastLoginText(it.lastLoginAt) }}</text>
              </template>
              <lsf-icon v-else name="chev" :size="14" class="chev" />
            </view>
          </view>
        </view>

        <!-- ============ 登录方式 ============ -->
        <view class="sec-title">{{ $t('boss.staff.loginMethods') }}</view>
        <view class="card">
          <view class="lm">
            <view class="lm-ic"><lsf-icon name="lock" :size="17" /></view>
            <view class="lm-txt">
              <text class="lm-name">{{ $t('boss.staff.passwordLogin') }}</text>
              <text class="lm-sub">{{ $t('boss.staff.passwordLoginHelp') }}</text>
            </view>
            <switch
              :checked="lm.password"
              color="#2563EB"
              class="lm-sw"
              @change="onLmChange('password', $event)"
            />
          </view>
          <view class="lm split">
            <view class="lm-ic c2"><lsf-icon name="scan" :size="17" /></view>
            <view class="lm-txt">
              <text class="lm-name">{{ $t('boss.staff.cardLogin') }}</text>
              <text class="lm-sub">{{ $t('boss.staff.cardLoginHelp') }}</text>
            </view>
            <switch
              :checked="lm.card"
              color="#2563EB"
              class="lm-sw"
              @change="onLmChange('card', $event)"
            />
          </view>
        </view>
      </template>
    </scroll-view>

    <!-- ============ 新增 / 编辑弹层 ============ -->
    <view v-if="form.show" class="mask" @click.self="closeForm">
      <view class="dlg">
        <view class="dlg-title">{{ form.id ? $t('boss.staff.editTitle') : $t('boss.staff.addTitle') }}</view>

        <view class="fl">{{ $t('boss.staff.employeeNo') }}</view>
        <input v-if="form.id === 0" class="ipt" v-model="form.employeeNo" maxlength="20"
          :placeholder="$t('boss.staff.employeeNoPlaceholder')" placeholder-class="ph" />
        <input v-else class="ipt" :value="form.employeeNoText" disabled placeholder-class="ph" />
        <view v-if="form.id > 0" style="font-size:12px;color:#98A2B3;margin:6px 0 0">{{ $t('boss.staff.employeeNoImmutable') }}</view>

        <view class="fl">{{ $t('boss.staff.name') }}</view>
        <input class="ipt" v-model="form.name" maxlength="12" :placeholder="$t('boss.staff.namePlaceholder')" placeholder-class="ph" />

        <view class="fl">{{ $t('boss.staff.phone') }}</view>
        <input class="ipt" v-model="form.phone" type="number" maxlength="11" :disabled="form.id > 0"
          :placeholder="form.id ? $t('boss.staff.phoneEditPlaceholder') : $t('boss.staff.phonePlaceholder')" placeholder-class="ph" />

        <view class="fl">{{ $t('boss.staff.role') }}</view>
        <scroll-view class="chips dlg-chips" scroll-x :show-scrollbar="false">
          <view
            v-for="r in roles"
            :key="r"
            class="chip"
            :class="{ on: form.role === r }"
            @click="form.role = r"
          >{{ roleLabel(r) }}</view>
        </scroll-view>

        <view class="fl">{{ form.id ? $t('boss.staff.resetPasswordHint') : $t('boss.staff.initialPassword') }}</view>
        <view class="pwd-wrap">
          <input class="ipt" v-model="form.password" :password="!form.showPwd" maxlength="20"
            :placeholder="$t('boss.staff.passwordPlaceholder')" placeholder-class="ph" />
          <view class="eye" @click="form.showPwd = !form.showPwd">
            <lsf-icon name="eye" :size="17" />
          </view>
        </view>

        <view class="fl">
          {{ $t('boss.staff.returnPassword') }}
          <text class="fl-hint">{{ $t('boss.staff.returnPasswordHelp') }}</text>
        </view>
        <view class="pwd-wrap">
          <input class="ipt" v-model="form.returnPassword" type="number" maxlength="8"
            :placeholder="returnPwdPh" placeholder-class="ph" />
          <view v-if="form.hasReturnPwd && !form.clearReturnPwd" class="clear-pwd" @click="doClearReturnPwd">{{ $t('boss.staff.clear') }}</view>
        </view>
        <view v-if="form.hasReturnPwd && !form.clearReturnPwd" class="fl-tip">{{ $t('boss.staff.hasReturnPassword') }}</view>
        <view v-else-if="form.clearReturnPwd" class="fl-tip warn">{{ $t('boss.staff.clearReturnPassword') }}</view>

        <view class="dlg-btns">
          <view class="dbtn ghost" @click="closeForm">{{ $t('boss.staff.cancel') }}</view>
          <view class="dbtn main" :class="{ dim: form.saving }" @click="save">
            <text>{{ form.saving ? $t('boss.staff.saving') : $t('boss.staff.save') }}</text>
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
      roles: [],
      filter: '',
      stats: { total: 0, online: 0, disabled: 0 },
      lm: { password: true, card: false },
      form: {
        show: false,
        saving: false,
        id: 0,
        employeeNo: '',
        employeeNoText: '',
        name: '',
        phone: '',
        password: '',
        role: '',
        showPwd: false,
        returnPassword: '',
        hasReturnPwd: false,
        clearReturnPwd: false
      }
    }
  },
  computed: {
    filteredList() {
      if (!this.filter) return this.list
      return this.list.filter(it => it.role === this.filter)
    },
    returnPwdPh() {
      if (this.form.hasReturnPwd && !this.form.clearReturnPwd) return this.$t('boss.staff.returnPasswordUnchanged')
      return this.form.id ? this.$t('boss.staff.returnPasswordEdit') : this.$t('boss.staff.returnPasswordOptional')
    }
  },
  onLoad() {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
  },
  onShow() {
    if (storage.token.get()) this.loadList()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/settings/settings') },
    openRoleManage() { uni.navigateTo({ url: '/pages/boss/role-manage/role-manage' }) },

    async loadList() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const data = await boss.staffList()
        this.list = data.list || []
        this.roles = data.roles || []
        this.stats = data.stats || { total: this.list.length, online: 0, disabled: 0 }
        this.lm = Object.assign({ password: true, card: false }, data.loginMethods || {})
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.staff.networkError')
      } finally {
        this.loading = false
      }
    },

    avClass(role) {
      const map = {
        '店长': 'blue',
        '收银员': 'green',
        '服务员': 'orange',
        '后厨': 'purple',
        '经理': 'cyan',
        '区域经理': 'cyan'
      }
      return map[role] || 'blue'
    },
    roleLabel(role) {
      const keys = {
        店长: 'roleManager',
        收银员: 'roleCashier',
        服务员: 'roleWaiter',
        后厨: 'roleKitchen',
        经理: 'roleManager2',
        区域经理: 'roleAreaManager'
      }
      return keys[role] ? this.$t('boss.staff.' + keys[role]) : role
    },

    /** 相对时间：刚刚 / N 分钟前 / N 小时前 / 昨天 / M-D */
    lastLoginText(t) {
      if (!t) return this.$t('boss.staff.neverLogin')
      const d = new Date(String(t).replace(/-/g, '/'))
      if (isNaN(d.getTime())) return t
      const diff = (Date.now() - d.getTime()) / 1000
      if (diff < 60) return this.$t('boss.staff.justNow')
      if (diff < 3600) return this.$t('boss.staff.minutesAgo', { count: Math.floor(diff / 60) })
      if (diff < 86400) return this.$t('boss.staff.hoursAgo', { count: Math.floor(diff / 3600) })
      if (diff < 172800) return this.$t('boss.staff.yesterday')
      return (d.getMonth() + 1) + '-' + d.getDate()
    },

    /** 行点击 → 操作菜单 */
    rowAction(it) {
      const actions = [
        { key: 'edit', label: this.$t('boss.staff.actionEdit') },
        { key: 'reset', label: this.$t('boss.staff.actionReset') },
        { key: 'permissions', label: this.$t('boss.staff.actionPermissions') },
        {
          key: it.status === '启用' ? 'disable' : 'enable',
          label: it.status === '启用' ? this.$t('boss.staff.actionDisable') : this.$t('boss.staff.actionEnable')
        }
      ]
      uni.showActionSheet({
        itemList: actions.map(a => a.label),
        success: ({ tapIndex }) => {
          const action = actions[tapIndex] && actions[tapIndex].key
          if (action === 'edit') this.openForm(it)
          else if (action === 'reset') this.resetPwd(it)
          else if (action === 'permissions') uni.navigateTo({ url: '/pages/boss/staff-perm/staff-perm?role=' + encodeURIComponent(it.role) })
          else this.toggle(it)
        }
      })
    },

    openForm(it) {
      this.form = {
        show: true,
        saving: false,
        id: it ? it.id : 0,
        employeeNo: '',
        employeeNoText: it ? (it.employeeNo || '') : '',
        name: it ? it.name : '',
        phone: '',
        password: '',
        role: it ? it.role : (this.roles[0] || '店长'),
        showPwd: false,
        returnPassword: '',
        hasReturnPwd: !!(it && it.hasReturnPwd),
        clearReturnPwd: false
      }
    },

    doClearReturnPwd() {
      this.form.returnPassword = ''
      this.form.clearReturnPwd = true
    },

    closeForm() {
      this.form.show = false
    },

    async save() {
      if (this.form.saving) return
      const name = this.form.name.trim()
      const phone = this.form.phone.trim()
      const password = this.form.password
      if (!name) {
        uni.showToast({ title: this.$t('boss.staff.enterName'), icon: 'none' })
        return
      }
      if (this.form.id === 0 && !/^1[3-9]\d{9}$/.test(phone)) {
        uni.showToast({ title: this.$t('boss.staff.invalidPhone'), icon: 'none' })
        return
      }
      if (this.form.id > 0 && phone && !/^1[3-9]\d{9}$/.test(phone)) {
        uni.showToast({ title: this.$t('boss.staff.invalidPhone'), icon: 'none' })
        return
      }
      if (this.form.id === 0 && password.length < 6) {
        uni.showToast({ title: this.$t('boss.staff.initialPasswordLength'), icon: 'none' })
        return
      }
      if (this.form.id > 0 && password && password.length < 6) {
        uni.showToast({ title: this.$t('boss.staff.newPasswordLength'), icon: 'none' })
        return
      }
      const returnPwd = (this.form.returnPassword || '').trim()
      if (returnPwd && !/^\d{4,8}$/.test(returnPwd)) {
        uni.showToast({ title: this.$t('boss.staff.returnPasswordInvalid'), icon: 'none' })
        return
      }

      this.form.saving = true
      try {
        const res = await boss.staffSave({
          id: this.form.id,
          employeeNo: this.form.id === 0 ? this.form.employeeNo.trim() : '',
          name,
          phone,
          password,
          returnPassword: returnPwd,
          clearReturnPassword: !!this.form.clearReturnPwd,
          role: this.form.role,
          status: '启用'
        })
        uni.showToast({ title: res.employeeNo ? this.$t('boss.staff.created', { no: res.employeeNo }) : this.$t('boss.staff.saved'), icon: 'none' })
        this.closeForm()
        this.loadList()
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.staff.saveFailed'), icon: 'none' })
      } finally {
        this.form.saving = false
      }
    },

    resetPwd(it) {
      uni.showModal({
        title: this.$t('boss.staff.resetTitle', { name: it.name }),
        editable: true,
        placeholderText: this.$t('boss.staff.resetPlaceholder'),
        success: async (res) => {
          if (!res.confirm) return
          const pwd = (res.content || '').trim()
          if (pwd.length < 6) {
            uni.showToast({ title: this.$t('boss.staff.passwordLength'), icon: 'none' })
            return
          }
          try {
            await boss.staffSave({ id: it.id, name: it.name, phone: '', password: pwd, role: it.role, status: it.status })
            uni.showToast({ title: this.$t('boss.staff.passwordReset'), icon: 'none' })
          } catch (e) {
            if (e && e.code === 401) return
            uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.staff.resetFailed'), icon: 'none' })
          }
        }
      })
    },

    toggle(it) {
      const to = it.status === '启用' ? '停用' : '启用'
      const action = to === '停用' ? this.$t('boss.staff.disableAccount') : this.$t('boss.staff.enableAccount')
      uni.showModal({
        title: action,
        content: this.$t('boss.staff.toggleConfirm', { action, name: it.name, no: it.employeeNo })
          + (to === '停用' ? this.$t('boss.staff.disableLoginHelp') : ''),
        confirmColor: '#2563EB',
        success: async (res) => {
          if (!res.confirm) return
          try {
            await boss.staffToggle(it.id, to)
            uni.showToast({ title: action, icon: 'none' })
            this.loadList()
          } catch (e) {
            if (e && e.code === 401) return
            uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.staff.operationFailed'), icon: 'none' })
          }
        }
      })
    },

    onLmChange(kind, ev) {
      const val = !!(ev && ev.detail && ev.detail.value)
      // 至少保留一种登录方式
      const other = kind === 'password' ? 'card' : 'password'
      if (!val && !this.lm[other]) {
        uni.showToast({ title: this.$t('boss.staff.keepLoginMethod'), icon: 'none' })
        this.lm[kind] = true
        return
      }
      const prev = this.lm[kind]
      this.lm[kind] = val
      boss.loginMethodSave(this.lm.password, this.lm.card).then(() => {
        uni.showToast({ title: this.$t('boss.staff.savedSetting'), icon: 'none' })
      }).catch((e) => {
        if (e && e.code === 401) return
        this.lm[kind] = prev
        uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.staff.saveFailed'), icon: 'none' })
      })
    }
  }
}
</script>

<style scoped>
.staff-page {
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
.nb-title-wrap { flex: 1; text-align: center; }
.nb-title {
  font-size: 16px;
  font-weight: 600;
  color: #0F172A;
}
.nb-right { min-width: 34px; display: flex; align-items: center; justify-content: flex-end; gap: 6px; }
.nb-link {
  padding: 6px 10px;
  border-radius: 12px;
  background: #eaf0fe;
  color: #2563eb;
  font-size: 12px;
  line-height: 1;
}

/* ===================== 内容 ===================== */
.body {
  flex: 1;
  min-height: 0;
  padding: 14px 16px 34px;
  box-sizing: border-box;
}

/* 骨架屏 */
.skeleton { margin-top: 2px; }
.sk-row { display: flex; gap: 10px; margin-bottom: 14px; }
.sk-block {
  border-radius: 14px;
  background: linear-gradient(90deg, #EDF1F7 25%, #F6F8FB 40%, #EDF1F7 55%);
  background-size: 400% 100%;
  animation: shine 1.3s infinite;
}
.sk-stat { height: 76px; flex: 1; }
.sk-card { height: 118px; margin-bottom: 12px; }
@keyframes shine {
  0% { background-position: 100% 0; }
  100% { background-position: 0 0; }
}

/* 统计卡 */
.stats { display: flex; gap: 10px; }
.stat {
  flex: 1;
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 13px 15px 11px;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.stat-num {
  font-size: 21px;
  font-weight: 700;
  color: #0F172A;
  font-family: 'SF Mono', Consolas, monospace;
}
.stat-num.green { color: #16A34A; }
.stat-num.orange { color: #EA580C; }
.stat-label { font-size: 11.5px; color: #8A94A6; }

/* 角色筛选 chips */
.chips {
  margin-top: 13px;
  white-space: nowrap;
  width: 100%;
}
.chip {
  display: inline-flex;
  align-items: center;
  padding: 7px 15px;
  border-radius: 10px;
  background: #fff;
  border: 1px solid #E8EDF5;
  font-size: 12.5px;
  color: #475569;
  margin-right: 8px;
}
.chip.on {
  background: #2563EB;
  border-color: #2563EB;
  color: #fff;
  font-weight: 500;
}

/* 员工卡片 */
.card {
  margin-top: 12px;
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 2px 15px;
}
.row {
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 13px 0;
}
.row.split { border-top: 1px solid #F1F5F9; }
.row.off { opacity: 0.62; }

.av {
  width: 40px;
  height: 40px;
  border-radius: 13px;
  color: #fff;
  font-size: 16px;
  font-weight: 600;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}
.av.blue { background: linear-gradient(135deg, #3B82F6, #1D4ED8); }
.av.green { background: linear-gradient(135deg, #34D399, #059669); }
.av.orange { background: linear-gradient(135deg, #FBBF24, #D97706); }
.av.purple { background: linear-gradient(135deg, #A78BFA, #7C3AED); }
.av.cyan { background: linear-gradient(135deg, #22D3EE, #0891B2); }

.who { flex: 1; min-width: 0; }
.who-line { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.who-name { font-size: 15px; font-weight: 600; color: #0F172A; }
.role-tag {
  font-size: 10.5px;
  border-radius: 4px;
  padding: 1px 6px;
  background: #E8F2FF;
  color: #2563EB;
}
.role-tag.green { background: #F0FDF4; color: #16A34A; }
.role-tag.orange { background: #FFF7ED; color: #EA580C; }
.role-tag.purple { background: #F5F3FF; color: #7C3AED; }
.role-tag.cyan { background: #ECFEFF; color: #0891B2; }
.stop-tag {
  font-size: 10.5px;
  color: #DC2626;
  background: #FEF2F2;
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
.mono { font-family: 'SF Mono', Consolas, monospace; }
.dot { color: #CBD5E1; }
.rp-tag { color: #16A34A; }

.right {
  flex: 0 0 auto;
  display: flex;
  align-items: center;
}
.online {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  color: #16A34A;
}
.dot-on {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #22C55E;
}
.last-login { font-size: 12px; color: #94A3B8; }
.chev { color: #C4CDD9; }

/* 登录方式 */
.sec-title {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 18px 2px 0;
}
.lm {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 13px 0;
}
.lm.split { border-top: 1px solid #F1F5F9; }
.lm-ic {
  width: 38px;
  height: 38px;
  border-radius: 11px;
  background: #EFF6FF;
  color: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}
.lm-ic.c2 { background: #F0FDF4; color: #16A34A; }
.lm-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
.lm-name { font-size: 14.5px; font-weight: 500; color: #0F172A; }
.lm-sub { font-size: 11.5px; color: #8A94A6; }
.lm-sw { transform: scale(0.82); transform-origin: right center; }

/* 空态 */
.empty { text-align: center; padding: 60px 20px 0; }
.empty.slim { padding: 36px 20px 8px; }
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
.empty-ic.blue { background: #E8F2FF; color: #2563EB; }
.empty-title { font-size: 15px; color: #0F172A; font-weight: 500; }
.empty-sub { font-size: 12.5px; color: #8A94A6; margin-top: 6px; }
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

/* ===================== 弹层 ===================== */
.mask {
  position: fixed;
  left: 0; right: 0; top: 0; bottom: 0;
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
.dlg-chips { margin-top: 2px; }
.fl {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 13px 0 7px 3px;
}
.fl-hint {
  font-size: 11.5px;
  color: #B6C0CE;
  margin-left: 4px;
}
.fl-tip {
  font-size: 11.5px;
  color: #98A2B3;
  margin: 6px 0 0 3px;
}
.fl-tip.warn { color: #EA580C; }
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
.pwd-wrap { position: relative; }
.pwd-wrap .ipt { padding-right: 46px; }
.eye {
  position: absolute;
  right: 14px;
  top: 50%;
  transform: translateY(-50%);
  color: #8A94A6;
}
.clear-pwd {
  position: absolute;
  right: 10px;
  top: 50%;
  transform: translateY(-50%);
  font-size: 12.5px;
  color: #DC2626;
  padding: 5px 6px;
}
.dlg-btns { display: flex; gap: 11px; margin-top: 22px; }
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
.dbtn.ghost { background: #F1F5F9; color: #475569; }
.dbtn.main { background: #2563EB; color: #fff; }
.dbtn.main.dim { opacity: 0.65; }
</style>
