<template>
  <view class="acc-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">
          <text>老板账号管理</text>
          <text v-if="total" class="nb-sub">{{ total }} 个账号</text>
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
        <text>这类账号只在老板助手中出现，收银端的员工管理看不到它们</text>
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
        <view class="empty-title">账号列表加载失败</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="loadList">
          <text>重新加载</text>
        </view>
      </view>

      <!-- 空态 -->
      <view v-else-if="!list.length" class="empty">
        <view class="empty-ic blue"><lsf-icon name="user" :size="26" /></view>
        <view class="empty-title">暂无老板账号</view>
        <view class="empty-sub">点右上角 + 新增一个</view>
      </view>

      <!-- 账号卡片 -->
      <view v-for="it in list" :key="it.id" class="acc" :class="{ off: it.status !== '启用' }">
        <view class="acc-top">
          <view class="av">{{ it.name.charAt(0) }}</view>
          <view class="who">
            <view class="who-line">
              <text class="who-name">{{ it.name }}</text>
              <text class="role-tag">{{ it.role }}</text>
              <text v-if="it.locked" class="lock-tag">已锁定</text>
            </view>
            <view class="who-sub">
              <text class="mono">{{ it.employeeNo }}</text>
              <text class="dot">·</text>
              <text>{{ it.phone }}</text>
            </view>
          </view>
          <text class="st" :class="it.status === '启用' ? 'on' : 'off'">{{ it.status }}</text>
        </view>

        <view class="acc-mid">
          <view v-if="it.shopName" class="mid-item">
            <lsf-icon name="shop" :size="12" />
            <text>{{ it.shopName }}</text>
          </view>
          <view class="mid-item">
            <lsf-icon name="clock" :size="12" />
            <text>{{ it.lastLogin ? '最近登录 ' + it.lastLogin : '从未登录' }}</text>
          </view>
        </view>

        <view class="acc-foot">
          <view class="ft-btn" @click="openForm(it)">
            <lsf-icon name="gear" :size="13" />
            <text>编辑</text>
          </view>
          <view class="ft-btn" @click="resetPwd(it)">
            <lsf-icon name="lock" :size="13" />
            <text>重置密码</text>
          </view>
          <view class="ft-btn" :class="{ danger: it.status === '启用' }" @click="toggle(it)">
            <lsf-icon :name="it.status === '启用' ? 'close' : 'check'" :size="13" />
            <text>{{ it.status === '启用' ? '停用' : '启用' }}</text>
          </view>
        </view>
      </view>
    </scroll-view>

    <!-- ============ 新增 / 编辑弹层 ============ -->
    <view v-if="form.show" class="mask" @click.self="closeForm">
      <view class="dlg">
        <view class="dlg-title">{{ form.id ? '编辑账号' : '新增老板账号' }}</view>

        <view class="fl">姓名</view>
        <input class="ipt" v-model="form.name" maxlength="12" placeholder="请输入姓名" placeholder-class="ph" />

        <view class="fl">手机号（登录用）</view>
        <input class="ipt" v-model="form.phone" type="number" maxlength="11" placeholder="请输入 11 位手机号" placeholder-class="ph" />

        <view class="fl">
          {{ form.id ? '新密码（留空则不修改）' : '初始密码' }}
        </view>
        <view class="pwd-wrap">
          <input class="ipt" v-model="form.password" :password="!form.showPwd" maxlength="20" placeholder="至少 6 位" placeholder-class="ph" />
          <view class="eye" @click="form.showPwd = !form.showPwd">
            <lsf-icon name="eye" :size="17" />
          </view>
        </view>

        <view class="dlg-btns">
          <view class="dbtn ghost" @click="closeForm">取消</view>
          <view class="dbtn main" :class="{ dim: form.saving }" @click="save">
            <text>{{ form.saving ? '保存中…' : '保 存' }}</text>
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
        this.error = (e && (e.message || e.errMsg)) || '网络异常，请稍后重试'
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
        uni.showToast({ title: '请输入姓名', icon: 'none' })
        return
      }
      if (!/^1[3-9]\d{9}$/.test(phone)) {
        uni.showToast({ title: '请输入正确的手机号', icon: 'none' })
        return
      }
      if (this.form.id === 0 && password.length < 6) {
        uni.showToast({ title: '请设置至少 6 位的初始密码', icon: 'none' })
        return
      }
      if (this.form.id > 0 && password && password.length < 6) {
        uni.showToast({ title: '新密码至少 6 位', icon: 'none' })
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
        uni.showToast({ title: res.employeeNo ? `已创建 ${res.employeeNo}` : '账号已保存', icon: 'none' })
        this.closeForm()
        this.loadList()
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || '保存失败', icon: 'none' })
      } finally {
        this.form.saving = false
      }
    },

    /** 重置密码（输入新密码后直接保存） */
    resetPwd(it) {
      uni.showModal({
        title: `重置「${it.name}」的密码`,
        editable: true,
        placeholderText: '输入至少 6 位新密码',
        success: async (res) => {
          if (!res.confirm) return
          const pwd = (res.content || '').trim()
          if (pwd.length < 6) {
            uni.showToast({ title: '密码至少 6 位', icon: 'none' })
            return
          }
          try {
            await boss.accountSave({ id: it.id, name: it.name, phone: '', password: pwd, status: it.status })
            uni.showToast({ title: '密码已重置', icon: 'none' })
          } catch (e) {
            if (e && e.code === 401) return
            uni.showToast({ title: (e && (e.message || e.errMsg)) || '重置失败', icon: 'none' })
          }
        }
      })
    },

    /** 启用 / 停用 */
    toggle(it) {
      const to = it.status === '启用' ? '停用' : '启用'
      uni.showModal({
        title: `${to}账号`,
        content: `确定要${to}「${it.name}（${it.employeeNo}）」吗？${to === '停用' ? '停用后将无法登录老板助手。' : ''}`,
        success: async (res) => {
          if (!res.confirm) return
          try {
            await boss.accountToggle(it.id, to)
            uni.showToast({ title: `已${to}`, icon: 'none' })
            this.loadList()
          } catch (e) {
            if (e && e.code === 401) return
            uni.showToast({ title: (e && (e.message || e.errMsg)) || '操作失败', icon: 'none' })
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
