<template>
  <view class="settings-page">
    <!-- ============ 顶部账号卡 ============ -->
    <view class="me-card">
      <view class="avatar">
        <lsf-icon name="user" :size="26" />
      </view>
      <view class="me-info">
        <text class="me-name">{{ userName }}</text>
        <text class="me-sub">{{ userRole }} · {{ userPhone }}</text>
      </view>
    </view>

    <view class="group">
      <text class="group-title">{{ $t('common.language') }}</text>
      <locale-picker />
    </view>

    <!-- ============ 管理入口 ============ -->
    <view class="group">
      <text class="group-title">店铺管理</text>
      <view class="cell" v-for="m in shopMenus" :key="m.path" @click="nav(m.path)">
        <view class="cell-icon">
          <lsf-icon :name="m.icon" :size="19" />
        </view>
        <text class="cell-name">{{ m.name }}</text>
        <lsf-icon name="chev" :size="13" class="cell-chev" />
      </view>
    </view>

    <view class="group">
      <text class="group-title">运营工具</text>
      <view class="cell" v-for="m in opMenus" :key="m.path" @click="nav(m.path)">
        <view class="cell-icon c2">
          <lsf-icon :name="m.icon" :size="19" />
        </view>
        <text class="cell-name">{{ m.name }}</text>
        <lsf-icon name="chev" :size="13" class="cell-chev" />
      </view>
    </view>

    <!-- ============ 退出登录 ============ -->
    <view class="logout-btn" @click="doLogout">
      <lsf-icon name="exit" :size="18" />
      <text>退出登录</text>
    </view>

    <view class="copyright">
      <text>立收富 · 老板助手 v1.0</text>
    </view>

    <view class="tab-space"></view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import storage from '@/utils/storage.js'
import LocalePicker from '@/components/locale-picker.vue'

export default {
  components: { LocalePicker },
  data() {
    return {
      userName: '老板',
      userRole: '',
      userPhone: '',
      shopMenus: [
        { name: '员工管理',   icon: 'staff',  path: '/pages/boss/staff/staff' },
        { name: '门店管理',   icon: 'store',  path: '/pages/boss/store/store' },
        { name: '门店列表',   icon: 'shop',   path: '/pages/boss/shops/shops' },
        { name: '授权中心',   icon: 'shield', path: '/pages/boss/license/license' },
        { name: '结账方式',   icon: 'pay',    path: '/pages/boss/pay-methods/pay-methods' },
        { name: '老板账号',   icon: 'user',   path: '/pages/boss/accounts/accounts' }
      ],
      opMenus: [
        { name: '营销活动',   icon: 'star',   path: '/pages/boss/promos/promos' },
        { name: '扫码点餐',   icon: 'qr',     path: '/pages/boss/dine-setting/dine-setting' },
        { name: '加料设置',   icon: 'add-c',  path: '/pages/boss/addon/addon' },
        { name: '多语言翻译', icon: 'book',   path: '/pages/boss/i18n/i18n' },
        { name: '交班记录',   icon: 'book',   path: '/pages/boss/shift-records/shift-records' },
        { name: '桌台管理',   icon: 'table',  path: '/pages/boss/table-manage/table-manage' },
        { name: '会员管理',   icon: 'member', path: '/pages/boss/members/members' },
        { name: '操作日志',   icon: 'log',    path: '/pages/boss/logs/logs' }
      ]
    }
  },
  onLoad() {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
    const user = storage.user.get()
    if (user) {
      this.userName = user.name || '老板'
      this.userRole = user.role || ''
      this.userPhone = user.phone || ''
    }
  },
  methods: {
    nav(path) {
      if (!path) {
        uni.showToast({ title: '功能开发中', icon: 'none' })
        return
      }
      uni.navigateTo({ url: path })
    },
    /** 退出登录（与 store.vue 同口径：接口失败也本地清理） */
    doLogout() {
      uni.showModal({
        title: '退出登录',
        content: '确定要退出当前账号吗？',
        confirmColor: '#2563EB',
        success: async ({ confirm }) => {
          if (!confirm) return
          try {
            await boss.logout()
          } catch (e) {
            // 令牌可能已失效，忽略即可，本地照常清理
          }
          storage.token.remove()
          storage.user.remove()
          storage.remove('shop_info')
          uni.reLaunch({ url: '/pages/common/login/login' })
        }
      })
    }
  }
}
</script>

<style scoped>
.settings-page {
  min-height: 100vh;
  background: #F4F6FA;
}

/* ===== 账号卡 ===== */
.me-card {
  display: flex;
  align-items: center;
  background: #fff;
  padding: 52px 18px 18px;
}

.avatar {
  width: 52px;
  height: 52px;
  border-radius: 50%;
  background: #EFF5FF;
  color: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.me-info {
  margin-left: 13px;
  display: flex;
  flex-direction: column;
}

.me-name {
  font-size: 19px;
  font-weight: 700;
  color: #1F2937;
}

.me-sub {
  font-size: 13px;
  color: #8A94A6;
  margin-top: 4px;
}

/* ===== 分组 ===== */
.group {
  margin: 14px 16px 0;
}

.group-title {
  display: block;
  font-size: 12px;
  color: #8A94A6;
  margin: 0 4px 8px;
}

.cell {
  display: flex;
  align-items: center;
  background: #fff;
  padding: 14px 14px;
  margin-bottom: 1px;
}

.cell:first-of-type {
  border-radius: 14px 14px 0 0;
}

.cell:last-of-type {
  border-radius: 0 0 14px 14px;
  margin-bottom: 0;
}

.cell:only-of-type {
  border-radius: 14px;
}

.cell:active {
  background: #F7F9FC;
}

.cell-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: #EFF5FF;
  color: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.cell-icon.c2 {
  background: #F0FDFA;
  color: #0D9488;
}

.cell-name {
  font-size: 15px;
  color: #1F2937;
  margin-left: 12px;
}

.cell-chev {
  color: #C3CBD9;
  margin-left: auto;
}

/* ===== 退出登录 ===== */
.logout-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  margin: 20px 16px 0;
  padding: 14px 0;
  border-radius: 14px;
  background: #fff;
  color: #DC2626;
  font-size: 15px;
  font-weight: 500;
}

.logout-btn:active {
  background: #FEF2F2;
}

.copyright {
  text-align: center;
  margin-top: 22px;
  font-size: 12px;
  color: #B0B9C8;
}

.tab-space {
  height: calc(24px + constant(safe-area-inset-bottom));
  height: calc(24px + env(safe-area-inset-bottom));
}
</style>
