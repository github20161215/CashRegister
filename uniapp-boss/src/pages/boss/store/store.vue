<template>
  <view class="store-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view v-if="canBack" class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">
          <text>{{ $t('boss.store.title') }}</text>
          <text v-if="user.name" class="nb-sub">{{ roleLabel(user.role) }} · {{ user.name }}</text>
        </view>
      </view>
      <view class="nb-right">
        <view class="nb-btn" @click="refresh">
          <lsf-icon name="refresh" :size="20" />
        </view>
        <view class="nb-btn" @click="handleLogout">
          <lsf-icon name="exit" :size="21" />
        </view>
      </view>
    </view>

    <!-- ============ 内容 ============ -->
    <view class="body">
      <!-- 加载中 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-line" style="width: 30%"></view>
        <view class="sk-block sk-list"></view>
        <view class="sk-block sk-line" style="width: 24%"></view>
        <view class="sk-block sk-list"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.store.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="refresh">
          <text>{{ $t('boss.store.reload') }}</text>
        </view>
      </view>

      <template v-else>
        <!-- 门店信息卡 -->
        <view class="shop-card">
          <view class="shop-row">
            <view class="shop-logo">
              <lsf-icon name="store" :size="23" />
            </view>
            <view class="shop-main">
              <view class="shop-name">{{ shop.shopName || $t('boss.store.unnamed') }}</view>
              <view class="shop-code">
                <text>{{ $t('boss.store.shopCode', { code: shop.shopCode || '—' }) }}</text>
                <text v-if="scope === 'all'" class="mini-tag amber">{{ $t('boss.store.allScope') }}</text>
              </view>
            </view>
            <view class="tag" :class="shop.status === '营业中' ? 'green' : 'gray'">
              <text>{{ statusLabel(shop.status) }}</text>
            </view>
            <view v-if="canEditShop" class="shop-edit" @click="openEdit">
              <text>{{ $t('boss.store.edit') || '编辑' }}</text>
            </view>
          </view>
          <view class="shop-addr">
            <lsf-icon name="shop" :size="14" />
            <text class="shop-addr-txt">{{ shop.address || $t('boss.store.addressEmpty') }}</text>
          </view>
          <view v-if="shop.businessHours || shop.phone" class="shop-meta">
            <text v-if="shop.businessHours" class="shop-meta-item">
              <lsf-icon name="clock" :size="13" />
              <text class="shop-meta-txt">{{ shop.businessHours }}</text>
            </text>
            <text v-if="shop.phone" class="shop-meta-item">
              <lsf-icon name="phone" :size="13" />
              <text class="shop-meta-txt">{{ shop.phone }}</text>
            </text>
          </view>
        </view>

        <!-- 操作日志查询（顶部入口，紧贴门店卡下方） -->
        <view class="log-entry" @click="goLogs">
          <view class="le-ic">
            <lsf-icon name="log" :size="19" />
          </view>
          <view class="le-main">
            <view class="le-title">{{ $t('boss.store.logTitle') }}</view>
            <view class="le-sub">
              {{ scope === 'all' ? $t('boss.store.logAllHelp') : $t('boss.store.logShopHelp') }}
            </view>
          </view>
          <view class="le-arrow">
            <lsf-icon name="chev" :size="16" />
          </view>
        </view>

        <!-- 老板账号管理（仅全部门店范围可见） -->
        <view v-if="scope === 'all'" class="log-entry" @click="goAccounts">
          <view class="le-ic le-ic-boss">
            <lsf-icon name="user" :size="19" />
          </view>
          <view class="le-main">
            <view class="le-title">{{ $t('boss.store.accountsTitle') }}</view>
            <view class="le-sub">{{ $t('boss.store.accountsHelp') }}</view>
          </view>
          <view class="le-arrow">
            <lsf-icon name="chev" :size="16" />
          </view>
        </view>

        <!-- 分组管理入口（数据来自后端） -->
        <view v-for="g in groups" :key="g.title" class="group">
          <view class="grp-t">{{ groupLabel(g.title) }}</view>
          <view class="card list">
            <view
              v-for="it in g.items"
              :key="it.key"
              class="li"
              @click="onEntry(it)"
            >
              <view class="lic" :style="licStyle(it.key)">
                <lsf-icon :name="it.icon" :size="19" />
              </view>
              <view class="li-main">
                <view class="lt">{{ entryText(it, 'title') }}</view>
                <view class="ls">{{ entryText(it, 'desc') }}</view>
              </view>
              <view class="rt">
                <text class="rt-txt">{{ rightText(it) }}</text>
                <lsf-icon name="chev" :size="16" />
              </view>
            </view>
          </view>
        </view>

        <!-- 数据概览 -->
        <view class="group">
          <view class="grp-t">{{ scope === 'all' ? $t('boss.store.dataAll') : $t('boss.store.dataShop') }}</view>
          <view class="card stats">
            <view class="stat">
              <view class="stat-num">{{ stats.tableCount || 0 }}</view>
              <view class="stat-label">{{ $t('boss.store.tables') }}</view>
            </view>
            <view class="stat">
              <view class="stat-num">{{ stats.dishCount || 0 }}</view>
              <view class="stat-label">{{ $t('boss.store.dishes') }}</view>
            </view>
            <view class="stat">
              <view class="stat-num">{{ stats.memberCount || 0 }}</view>
              <view class="stat-label">{{ $t('boss.store.members') }}</view>
            </view>
            <view class="stat">
              <view class="stat-num">{{ stats.staffCount || 0 }}</view>
              <view class="stat-label">{{ $t('boss.store.staff') }}</view>
            </view>
          </view>
        </view>

        <view class="ver">{{ $t('boss.store.footer') }}</view>
      </template>
    </view>

    <!-- 编辑门店资料：名称/地址/电话/营业时间/业态 -->
    <view v-if="editOpen" class="edit-mask" @click.self="closeEdit">
      <view class="edit-panel">
        <view class="edit-title">{{ $t('boss.store.editTitle') }}</view>
        <view class="edit-row">
          <text class="edit-label">{{ $t('boss.store.shopName') }}</text>
          <input v-model="editForm.shopName" class="edit-input" :placeholder="$t('boss.store.shopNamePlaceholder')" />
        </view>
        <view class="edit-row">
          <text class="edit-label">{{ $t('boss.store.address') }}</text>
          <input v-model="editForm.address" class="edit-input" :placeholder="$t('boss.store.addressPlaceholder')" />
        </view>
        <view class="edit-row">
          <text class="edit-label">{{ $t('boss.store.phone') }}</text>
          <input v-model="editForm.phone" class="edit-input" :placeholder="$t('boss.store.phonePlaceholder')" />
        </view>
        <view class="edit-row">
          <text class="edit-label">{{ $t('boss.store.businessHours') }}</text>
          <input v-model="editForm.businessHours" class="edit-input" :placeholder="$t('boss.store.businessHoursPlaceholder')" />
        </view>
        <view class="edit-row">
          <text class="edit-label">{{ $t('boss.store.businessType') }}</text>
          <input v-model="editForm.businessType" class="edit-input" :placeholder="$t('boss.store.businessTypePlaceholder')" />
        </view>
        <view class="edit-actions">
          <button class="edit-btn ghost" :disabled="saving" @click="closeEdit">{{ $t('boss.store.cancel') }}</button>
          <button class="edit-btn primary" :disabled="saving" @click="saveShop">
            {{ saving ? $t('boss.store.saving') : $t('boss.store.save') }}
          </button>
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

// 各入口图标的配色（与设计稿一致）
const ICON_THEME = {
  members: { background: '#E7F8F1', color: '#059669' },
  promos: { background: '#FEF2E7', color: '#C2410C' },
  'scan-setting': { background: '#F3EEFE', color: '#7C3AED' },
  'table-qr': { background: '#F3EEFE', color: '#7C3AED' },
  dishes: { background: '#F1F5F9', color: '#475569' },
  staff: { background: '#F1F5F9', color: '#475569' }
}

export default {
  components: { LsfIcon },
  data() {
    return {
      loading: false,
      loaded: false,
      error: '',
      shop: {},
      user: {},
      stats: {},
      groups: [],
      scope: 'shop',
      canBack: false,
      editOpen: false,
      saving: false,
      editForm: {
        shopName: '',
        address: '',
        phone: '',
        businessHours: '',
        businessType: ''
      }
    }
  },
  computed: {
    canEditShop() {
      const role = (this.user && this.user.role) || ''
      return ['老板', '店长', '管理员', 'owner', 'manager', 'admin'].includes(role)
    }
  },
  onLoad() {
    // 本地登录态先渲染出来，避免白屏
    const u = storage.user.get()
    if (u) this.user = u
    const s = storage.get('shop_info')
    if (s) this.shop = s

    const pages = getCurrentPages()
    this.canBack = pages.length > 1
  },
  onShow() {
    this.loadShopInfo()
  },
  methods: {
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
      if (status === '营业中') return this.$t('boss.store.statusOpen')
      if (status === '待启用') return this.$t('boss.store.statusPending')
      return status || '—'
    },
    groupLabel(title) {
      const keys = {
        门店与桌台: 'groupShopTables',
        营销: 'groupMarketing',
        扫码点餐: 'groupScan',
        菜品与权限: 'groupProductsPermissions'
      }
      return keys[title] ? this.$t('boss.store.' + keys[title]) : title
    },
    entryText(item, field) {
      const keys = {
        shops: 'Shops',
        tables: 'Tables',
        payments: 'Payments',
        addons: 'Addons',
        members: 'Members',
        promos: 'Promos',
        'scan-setting': 'Scan',
        'table-qr': 'TableQr',
        dishes: 'Dishes',
        staff: 'Staff'
      }
      const key = keys[item.key]
      if (!key) return item[field]
      return this.$t(`boss.store.entry${key}${field === 'desc' ? 'Desc' : ''}`)
    },
    rightText(item) {
      const s = String(item.right || '')
      let m
      if ((m = s.match(/^(\d+) 家 · (\d+) 家营业中$/))) return this.$t('boss.store.rightShops', { shops: m[1], open: m[2] })
      if ((m = s.match(/^(\d+) 区 · (\d+) 桌$/))) return this.$t('boss.store.rightTables', { areas: m[1], tables: m[2] })
      if ((m = s.match(/^(\d+) 种$/))) return this.$t('boss.store.rightCountKinds', { count: m[1] })
      if ((m = s.match(/^(\d+) 组 · (\d+) 项$/))) return this.$t('boss.store.rightCountGroups', { groups: m[1], items: m[2] })
      if ((m = s.match(/^(\d+) 人$/))) return this.$t('boss.store.rightCountMembers', { count: m[1] })
      if ((m = s.match(/^(\d+) 个进行中$/))) return this.$t('boss.store.rightPromos', { count: m[1] })
      if ((m = s.match(/^(\d+) 张$/))) return this.$t('boss.store.rightQr', { count: m[1] })
      if ((m = s.match(/^(\d+) 个菜品 · (\d+) 个分类$/))) return this.$t('boss.store.rightDishes', { dishes: m[1], categories: m[2] })
      if ((m = s.match(/^(\d+) 个账号$/))) return this.$t('boss.store.rightAccounts', { count: m[1] })
      const exact = {
        已启用: 'rightEnabled',
        未启用: 'rightDisabled',
        暂无门店: 'noShops',
        暂无桌台: 'noTables',
        未配置: 'notConfiguredShort',
        暂无会员: 'noMembers',
        暂无活动: 'noPromos',
        暂无菜品: 'noDishes',
        暂无账号: 'noAccounts'
      }
      return exact[s] ? this.$t('boss.store.' + exact[s]) : s
    },
    licStyle(key) {
      return ICON_THEME[key] || {}
    },

    goBack() { goBackOr('/pages/boss/settings/settings') },

    async refresh() {
      if (this.loading) return
      await this.loadShopInfo(true)
      if (!this.error) uni.showToast({ title: this.$t('boss.store.refreshed'), icon: 'none' })
    },

    /** 拉取门店管理页数据 */
    async loadShopInfo(force = false) {
      if (this.loading) return
      // 未登录直接回登录页
      if (!storage.token.get()) {
        uni.reLaunch({ url: '/pages/common/login/login' })
        return
      }

      this.loading = true
      this.error = ''
      try {
        const data = await boss.shopInfo()
        this.shop = data.shop || {}
        this.user = data.user || {}
        this.stats = data.stats || {}
        this.groups = data.groups || []
        // all = 老板（全部门店） / shop = 店长等（仅本店）
        this.scope = (data.stats && data.stats.scope) || (data.user && data.user.scope) || 'shop'
        this.loaded = true
        // 同步本地，供登录页「上次登录」与其它页面使用
        storage.set('shop_info', this.shop)
        storage.user.set(this.user)
      } catch (e) {
        if (e && e.code === 401) return   // 已由 request 层跳登录
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.store.networkError')
        if (this.loaded && force) {
          uni.showToast({ title: this.error, icon: 'none' })
        }
      } finally {
        this.loading = false
      }
    },

    /** 跳转操作日志查询页 */
    goLogs() {
      uni.navigateTo({ url: '/pages/boss/logs/logs' })
    },

    /** 跳转老板账号管理页 */
    goAccounts() {
      uni.navigateTo({ url: '/pages/boss/accounts/accounts' })
    },

    /** 点击管理入口 */
    onEntry(item) {
      if (!item.ready) {
        uni.showToast({ title: this.$t('boss.store.notConfigured', { name: this.entryText(item, 'title') }), icon: 'none' })
        return
      }
      // 门店管理：门店列表（营业状态、店铺信息、生成绑定码）
      if (item.key === 'shops') {
        uni.navigateTo({ url: '/pages/boss/shops/shops' })
        return
      }
      // 桌台管理：桌台点餐页（状态总览、开台、预订、并台、换台）
      if (item.key === 'tables') {
        uni.navigateTo({ url: '/pages/boss/tables/tables' })
        return
      }
      uni.showToast({ title: this.$t('boss.store.pagePending', { name: this.entryText(item, 'title') }), icon: 'none' })
    },

    /** 打开门店资料编辑 */
    openEdit() {
      this.editForm = {
        shopName: this.shop.shopName || '',
        address: this.shop.address || '',
        phone: this.shop.phone || '',
        businessHours: this.shop.businessHours || '',
        businessType: this.shop.businessType || ''
      }
      this.editOpen = true
    },

    closeEdit() {
      if (this.saving) return
      this.editOpen = false
    },

    /** 保存门店资料：写当前登录账号的 shop_code，收银/点餐宝/H5 读同一行自动同步 */
    async saveShop() {
      if (this.saving) return
      if (!String(this.editForm.shopName || '').trim()) {
        uni.showToast({ title: this.$t('boss.store.nameRequired'), icon: 'none' })
        return
      }
      this.saving = true
      try {
        const res = await boss.shopSave(this.editForm)
        const shop = (res && res.shop) || {}
        this.shop = { ...this.shop, ...shop }
        storage.set('shop_info', this.shop)
        this.editOpen = false
        uni.showToast({ title: this.$t('boss.store.saveSuccess'), icon: 'none' })
        // 重新拉取看板/统计，确认作用域与门店资料一致
        this.loadShopInfo(true)
      } catch (e) {
        uni.showToast({
          title: this.$t('boss.store.saveFailed') + (e && e.message ? '：' + e.message : ''),
          icon: 'none'
        })
      } finally {
        this.saving = false
      }
    },

    /** 退出登录 */
    handleLogout() {
      uni.showModal({
        title: this.$t('boss.store.logout'),
        content: this.$t('boss.store.logoutConfirm'),
        confirmColor: '#2563EB',
        success: async (res) => {
          if (!res.confirm) return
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
.store-page {
  min-height: 100vh;
  background: #F4F6FA;
  display: flex;
  flex-direction: column;
}

/* ===================== 导航栏 ===================== */
.nb {
  flex: 0 0 auto;
  height: 50px;
  display: flex;
  align-items: center;
  gap: 8px;
  padding-left: 14px;
  padding-right: 14px;
  padding-top: 6px;
  padding-top: calc(6px + env(safe-area-inset-top));
  background: #fff;
  box-sizing: content-box;
}

.nb-btn {
  width: 30px;
  height: 30px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #0F172A;
  flex: 0 0 auto;
}

.nb-title-wrap {
  flex: 1;
  min-width: 0;
}

.nb-title {
  display: flex;
  align-items: baseline;
  gap: 8px;
  font-size: 17px;
  font-weight: 600;
  letter-spacing: -0.3px;
  color: #0F172A;
}

.nb-sub {
  font-size: 12px;
  color: #8A94A6;
  font-weight: 400;
}

.nb-right {
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 6px;
  color: #475569;
}

/* ===================== 内容区 ===================== */
.body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  overflow-x: hidden;
  padding-top: 14px;
  padding-left: 16px;
  padding-right: 16px;
  padding-bottom: 20px;
  padding-bottom: calc(20px + env(safe-area-inset-bottom));
  box-sizing: border-box;
}

/* 门店卡 */
.shop-card {
  background: linear-gradient(160deg, #F5F9FF, #EFF5FF);
  border: 1px solid #CFE0FB;
  border-radius: 14px;
  padding: 16px;
}

.shop-row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.shop-logo {
  width: 46px;
  height: 46px;
  border-radius: 14px;
  background: #2563EB;
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}

.shop-main {
  flex: 1;
  min-width: 0;
}

.shop-name {
  font-size: 16px;
  font-weight: 600;
  color: #0F172A;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.shop-code {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 3px;
}

.mini-tag {
  display: inline-block;
  margin-left: 6px;
  font-size: 10px;
  line-height: 1;
  padding: 3px 5px;
  border-radius: 5px;
  font-weight: 500;
}

.mini-tag.amber {
  background: #FEF3C7;
  color: #B45309;
}

.tag {
  flex: 0 0 auto;
  font-size: 11px;
  border-radius: 6px;
  padding: 2.5px 8px;
  font-weight: 500;
  white-space: nowrap;
}

.tag.green {
  background: #E7F8F1;
  color: #059669;
}

.tag.gray {
  background: #F1F5F9;
  color: #64748B;
}

.shop-edit {
  flex: 0 0 auto;
  margin-left: 8px;
  padding: 4px 10px;
  border-radius: 8px;
  border: 1px solid #BFD3F5;
  background: #fff;
  color: #2563EB;
  font-size: 12px;
  line-height: 1.2;
}

/* ===================== 编辑门店资料弹窗 ===================== */
.edit-mask {
  position: fixed;
  inset: 0;
  z-index: 900;
  background: rgba(15, 23, 42, 0.42);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.edit-panel {
  width: 100%;
  max-width: 420px;
  background: #fff;
  border-radius: 16px;
  padding: 18px 18px 16px;
  box-sizing: border-box;
}

.edit-title {
  font-size: 16px;
  font-weight: 600;
  color: #0F172A;
  margin-bottom: 14px;
}

.edit-row {
  margin-bottom: 12px;
}

.edit-label {
  display: block;
  font-size: 12.5px;
  color: #64748B;
  margin-bottom: 6px;
}

.edit-input {
  width: 100%;
  height: 38px;
  border: 1px solid #E2E8F0;
  border-radius: 9px;
  padding: 0 11px;
  font-size: 14px;
  color: #0F172A;
  background: #F8FAFC;
  box-sizing: border-box;
}

.edit-actions {
  display: flex;
  gap: 10px;
  margin-top: 16px;
}

.edit-btn {
  flex: 1;
  height: 40px;
  border-radius: 10px;
  font-size: 14px;
  line-height: 40px;
  padding: 0;
  border: 0;
}

.edit-btn.ghost {
  background: #F1F5F9;
  color: #475569;
}

.edit-btn.primary {
  background: #2563EB;
  color: #fff;
}

.edit-btn[disabled] {
  opacity: 0.55;
}

.shop-addr {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 14px;
  padding-top: 13px;
  border-top: 1px solid #DCE8FB;
  color: #8A94A6;
  font-size: 12.5px;
}

.shop-addr-txt {
  flex: 1;
  color: #475569;
  line-height: 1.5;
}

.shop-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 18px;
  margin-top: 9px;
}

.shop-meta-item {
  display: flex;
  align-items: center;
  gap: 5px;
  color: #8A94A6;
}

.shop-meta-txt {
  font-size: 12.5px;
  color: #475569;
}

/* 操作日志查询入口 */
.log-entry {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-top: 12px;
  padding: 13px 15px;
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
}

.le-ic {
  width: 36px;
  height: 36px;
  border-radius: 11px;
  background: #F3EEFE;
  color: #7C3AED;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}

.le-ic-boss {
  background: #E8F2FF;
  color: #2563EB;
}

.le-main {
  flex: 1;
  min-width: 0;
}

.le-title {
  font-size: 14.5px;
  color: #0F172A;
}

.le-sub {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 2px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.le-arrow {
  color: #B6C0CE;
  flex: 0 0 auto;
}

/* 分组 */
.group {
  margin-top: 4px;
}

.grp-t {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 18px 0 9px 4px;
  font-weight: 500;
}

.card {
  background: #fff;
  border-radius: 14px;
  border: 1px solid #E8EDF5;
}

.list {
  padding: 2px 16px;
}

.li {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px 0;
  border-bottom: 1px solid #F1F5F9;
}

.li:last-child {
  border-bottom: 0;
}

.lic {
  width: 36px;
  height: 36px;
  border-radius: 11px;
  background: #EFF5FF;
  color: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}

.li-main {
  flex: 1;
  min-width: 0;
}

.lt {
  font-size: 14.5px;
  color: #0F172A;
}

.ls {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 2px;
}

.rt {
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 6px;
  color: #B6C0CE;
  flex: 0 0 auto;
}

.rt-txt {
  font-size: 13px;
  color: #8A94A6;
}

/* 数据概览 */
.stats {
  display: flex;
  padding: 16px 8px;
}

.stat {
  flex: 1;
  text-align: center;
}

.stat-num {
  font-size: 19px;
  font-weight: 600;
  color: #0F172A;
  font-variant-numeric: tabular-nums;
}

.stat-label {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 4px;
}

.ver {
  text-align: center;
  font-size: 11px;
  color: #B6C0CE;
  margin: 22px 0 6px;
}

/* ===================== 骨架屏 / 空态 ===================== */
.skeleton {
  padding-top: 4px;
}

.sk-block {
  background: linear-gradient(90deg, #ECEFF4, #F6F8FB, #ECEFF4);
  border-radius: 12px;
  margin-bottom: 12px;
}

.sk-card {
  height: 118px;
}

.sk-line {
  height: 12px;
  border-radius: 6px;
  margin: 18px 0 10px 4px;
}

.sk-list {
  height: 190px;
}

.empty {
  padding: 70px 20px 0;
  text-align: center;
}

.empty-ic {
  width: 60px;
  height: 60px;
  margin: 0 auto 14px;
  border-radius: 50%;
  background: #FEF2E7;
  color: #C2410C;
  display: flex;
  align-items: center;
  justify-content: center;
}

.empty-title {
  font-size: 15px;
  color: #0F172A;
  font-weight: 600;
}

.empty-sub {
  font-size: 12.5px;
  color: #8A94A6;
  margin-top: 7px;
  line-height: 1.6;
}

.empty-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 40px;
  padding: 0 26px;
  margin-top: 20px;
  border-radius: 11px;
  background: #2563EB;
  color: #fff;
  font-size: 14px;
  font-weight: 500;
}
</style>
