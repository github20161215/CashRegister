<template>
  <view class="perm-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <text class="nb-title">{{ $t('boss.permissions.title') }}</text>
      </view>
      <view class="nb-right" @click="save">
        <text class="save-btn" :class="{ dim: saving }">{{ $t('boss.staff.save') }}</text>
      </view>
    </view>

    <scroll-view class="body" scroll-y>
      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-block sk-chips"></view>
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.permissions.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="load"><text>{{ $t('boss.permissions.reload') }}</text></view>
      </view>

      <template v-else>
        <!-- ============ 角色 tabs ============ -->
        <scroll-view class="chips" scroll-x :show-scrollbar="false">
          <view
            v-for="r in roles"
            :key="r.id"
            class="chip"
            :class="{ on: curId === r.id }"
            @click="switchRole(r)"
          >{{ roleLabel(r.name) }}<text v-if="r.shopCode" class="chip-shop"> · {{ r.shopCode }}</text></view>
        </scroll-view>

        <!-- ============ 计数 + 全选 ============ -->
        <view class="count-line">
          <text class="count">{{ $t('boss.permissions.count', { total: totalItems, checked: checkedCount }) }}</text>
          <text class="all-btn" @click="toggleAll">{{ $t('boss.permissions.selectAll') }}</text>
        </view>

        <!-- ============ 权限分组 ============ -->
        <view v-for="(items, group) in catalog" :key="group" class="group-sec">
          <view class="group-title">{{ permissionGroupLabel(group) }}</view>
          <view class="card">
            <view
              v-for="(label, key) in items"
              :key="key"
              class="p-row"
              :class="{ split: !isFirst(items, key) }"
              @click="flip(key)"
            >
              <view class="cb" :class="{ on: checked[key] }">
                <lsf-icon v-if="checked[key]" name="check" :size="13" />
              </view>
              <text class="p-label">{{ permissionLabel(key, label) }}</text>
            </view>
          </view>
        </view>

        <view class="tip">
          <lsf-icon name="shield" :size="13" />
          <text>{{ $t('boss.permissions.tip') }}</text>
        </view>
      </template>
    </scroll-view>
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
      saving: false,
      roles: [],
      catalog: {},
      // 每个角色的勾选状态：{ 角色id: { key: 0|1 } }
      permMap: {},
      curId: 0,
      dirty: false
    }
  },
  computed: {
    checked() {
      return this.permMap[this.curId] || {}
    },
    curRole() {
      return this.roles.find(r => r.id === this.curId) || null
    },
    totalItems() {
      let n = 0
      Object.values(this.catalog).forEach(items => { n += Object.keys(items).length })
      return n
    },
    checkedCount() {
      return Object.values(this.checked).filter(v => v).length
    }
  },
  onLoad(query) {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
    this.presetRoleId = query && query.roleId ? parseInt(query.roleId, 10) : 0
    this.presetRole = query && query.role ? decodeURIComponent(query.role) : ''
  },
  onShow() {
    if (storage.token.get() && !this.loaded) this.load()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/staff/staff') },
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
    permissionGroupLabel(group) {
      const keys = {
        营业数据: 'groupRevenue',
        订单与结账: 'groupOrders',
        会员与营销: 'groupMembers',
        商品与库存: 'groupInventory',
        系统操作: 'groupSystem'
      }
      return keys[group] ? this.$t('boss.permissions.' + keys[group]) : group
    },
    permissionLabel(key, label) {
      const keys = {
        view_report: 'viewReport',
        export_recon: 'exportRecon',
        view_cost: 'viewCost',
        view_shift: 'viewShift',
        open_order: 'openOrder',
        checkout: 'checkout',
        refund: 'refund',
        discount: 'discount',
        hold_order: 'holdOrder',
        member_edit: 'memberEdit',
        member_recharge: 'memberRecharge',
        member_balance: 'memberBalance',
        coupon_verify: 'couponVerify',
        gift: 'gift',
        soldout: 'soldout',
        price_change: 'priceChange',
        do_shift: 'doShift',
        view_log: 'viewLog'
      }
      return keys[key] ? this.$t('boss.permissions.' + keys[key]) : label
    },

    async load() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const data = await boss.rolePerm()
        this.catalog = data.catalog || {}
        const map = {}
        this.roles = (data.roles || []).map(r => {
          map[r.id] = Object.assign({}, r.permissions || {})
          return {
            id: r.id,
            name: r.name,
            shopCode: r.shopCode || '',
            isSystem: !!r.isSystem
          }
        })
        this.permMap = map
        const byId = this.roles.find(r => r.id === this.presetRoleId)
        const byName = this.presetRole ? this.roles.find(r => r.name === this.presetRole) : null
        this.curId = (byId || byName || this.roles[0] || {}).id || 0
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.permissions.networkError')
      } finally {
        this.loading = false
      }
    },

    isFirst(items, key) {
      return Object.keys(items)[0] === key
    },

    switchRole(r) {
      if (this.curId === r.id) return
      if (this.dirty) {
        uni.showToast({ title: this.$t('boss.permissions.unsaved'), icon: 'none' })
        return
      }
      this.curId = r.id
    },

    flip(key) {
      const m = this.permMap[this.curId] || {}
      this.$set(this.permMap, this.curId, Object.assign({}, m, { [key]: m[key] ? 0 : 1 }))
      this.dirty = true
    },

    toggleAll() {
      const all = this.checkedCount === this.totalItems
      const next = {}
      Object.values(this.catalog).forEach(items => {
        Object.keys(items).forEach(k => { next[k] = all ? 0 : 1 })
      })
      this.$set(this.permMap, this.curId, next)
      this.dirty = true
    },

    async save() {
      if (this.saving || !this.curRole) return
      this.saving = true
      try {
        await boss.rolePermSave(this.curRole.name, this.permMap[this.curId] || {}, this.curId)
        this.dirty = false
        uni.showToast({ title: this.$t('boss.permissions.saved'), icon: 'success' })
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.permissions.saveFailed'), icon: 'none' })
      } finally {
        this.saving = false
      }
    }
  }
}
</script>

<style scoped>
.perm-page {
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
.nb-title { font-size: 16px; font-weight: 600; color: #0F172A; }
.nb-right { min-width: 34px; display: flex; justify-content: flex-end; }
.save-btn {
  font-size: 14.5px;
  color: #2563EB;
  font-weight: 500;
  padding: 6px 2px;
}
.save-btn.dim { opacity: 0.5; }

/* ===================== 内容 ===================== */
.body {
  flex: 1;
  min-height: 0;
  padding: 14px 16px 34px;
  box-sizing: border-box;
}

/* 骨架屏 */
.skeleton { margin-top: 2px; }
.sk-block {
  border-radius: 14px;
  background: linear-gradient(90deg, #EDF1F7 25%, #F6F8FB 40%, #EDF1F7 55%);
  background-size: 400% 100%;
  animation: shine 1.3s infinite;
}
.sk-chips { height: 34px; margin-bottom: 14px; border-radius: 10px; }
.sk-card { height: 150px; margin-bottom: 12px; }
@keyframes shine {
  0% { background-position: 100% 0; }
  100% { background-position: 0 0; }
}

/* 角色 chips */
.chips { white-space: nowrap; width: 100%; }
.chip {
  display: inline-flex;
  align-items: center;
  padding: 8px 17px;
  border-radius: 10px;
  background: #fff;
  border: 1px solid #E8EDF5;
  font-size: 13px;
  color: #475569;
  margin-right: 8px;
}
.chip.on {
  background: #2563EB;
  border-color: #2563EB;
  color: #fff;
  font-weight: 500;
}
.chip-shop {
  margin-left: 4px;
  font-size: 10px;
  opacity: 0.65;
}

/* 计数行 */
.count-line {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin: 14px 2px 0;
}
.count { font-size: 12px; color: #8A94A6; }
.all-btn { font-size: 12.5px; color: #2563EB; font-weight: 500; }

/* 分组 */
.group-sec { margin-top: 4px; }
.group-title {
  font-size: 12.5px;
  color: #8A94A6;
  margin: 13px 2px 7px;
}
.card {
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 2px 15px;
}
.p-row {
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 14px 0;
}
.p-row.split { border-top: 1px solid #F1F5F9; }

.cb {
  width: 21px;
  height: 21px;
  border-radius: 7px;
  border: 1.5px solid #CBD5E1;
  background: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  box-sizing: border-box;
}
.cb.on {
  background: #2563EB;
  border-color: #2563EB;
  color: #fff;
}
.p-label { font-size: 14.5px; color: #0F172A; }

/* 提示 */
.tip {
  display: flex;
  align-items: flex-start;
  gap: 7px;
  background: #EFF6FF;
  border: 1px solid #D7E8FF;
  border-radius: 11px;
  padding: 10px 13px;
  margin-top: 16px;
  font-size: 12px;
  color: #1D4ED8;
  line-height: 1.55;
}
.tip .lsf-icon { margin-top: 1.5px; flex: 0 0 auto; }

/* 空态 */
.empty { text-align: center; padding: 60px 20px 0; }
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
</style>
