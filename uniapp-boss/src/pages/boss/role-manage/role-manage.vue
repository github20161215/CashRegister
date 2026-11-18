<template>
  <view class="role-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.roles.title') }}</text>
      <view class="nav-plus" @click="openCreate">
        <lsf-icon name="plus" :size="20" color="#1F2430" />
      </view>
    </view>

    <view class="tip-bar">
      <lsf-icon name="shield" :size="14" color="#2563EB" />
      <text class="tip-text">{{ $t('boss.roles.tip') }}</text>
    </view>

    <view class="role-list">
      <view class="role-card" v-for="r in list" :key="r.id">
        <view class="r-top">
          <view class="r-name-row">
            <text class="r-name">{{ r.name }}</text>
            <text class="r-badge" :class="{ system: r.isSystem }">
              {{ r.isSystem ? $t('boss.roles.builtIn') : $t('boss.roles.custom') }}
            </text>
            <text class="r-badge all" v-if="r.allPermissions">{{ $t('boss.roles.allPermissions') }}</text>
          </view>
          <text class="r-meta" v-if="r.allPermissions">
            {{ $t('boss.roles.staffCount', { count: r.staffCount }) }} · {{ $t('cashier.staff.allStores') }}
          </text>
          <text class="r-meta" v-else>
            {{ $t('boss.roles.staffCount', { count: r.staffCount }) }} ·
            {{ $t('boss.permissions.count', { total: permTotal, checked: r.checked }) }}
          </text>
        </view>
        <view class="r-acts">
          <view class="r-act" v-if="r.canEdit" @click="openPerm(r)">{{ $t('boss.roles.permissions') }}</view>
          <view class="r-act" v-if="r.canRename" @click="openRename(r)">{{ $t('boss.roles.rename') }}</view>
          <view class="r-act" v-if="!r.allPermissions" @click="openCopy(r)">{{ $t('boss.roles.copy') }}</view>
          <view class="r-act danger" v-if="r.canDelete" @click="removeRole(r)">{{ $t('boss.roles.delete') }}</view>
        </view>
      </view>

      <view class="empty" v-if="!loading && list.length === 0">
        <text class="empty-text">{{ $t('boss.roles.empty') }}</text>
      </view>
    </view>

    <!-- 新增 / 重命名 / 复制 -->
    <view class="mask" v-if="showName" @click="showName = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ nameTitle }}</text>
        <input
          class="modal-ipt"
          v-model="nameInput"
          maxlength="40"
          :placeholder="$t('boss.roles.namePlaceholder')"
          placeholder-class="ph"
        />
        <view class="modal-acts">
          <view class="m-btn ghost" @click="showName = false">{{ $t('boss.roles.cancel') }}</view>
          <view class="m-btn primary" :class="{ dim: saving }" @click="saveName">{{ $t('boss.roles.save') }}</view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * 角色管理（B5-05）
 * 新增 / 重命名 / 复制 / 删除自定义角色；内置角色可改权限但不可重命名、不可删除。
 * 数据：boss-role-list / boss-role-save / boss-role-delete
 */
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      list: [],
      permTotal: 0,
      loading: false,
      showName: false,
      mode: 'create',
      target: null,
      nameInput: '',
      saving: false
    }
  },
  computed: {
    nameTitle() {
      if (this.mode === 'rename') return this.$t('boss.roles.renameTitle')
      if (this.mode === 'copy') return this.$t('boss.roles.copyTitle')
      return this.$t('boss.roles.addTitle')
    }
  },
  onShow() {
    this.load()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/staff/staff') },
    load() {
      this.loading = true
      boss.roleList()
        .then((res) => {
          this.list = res.roles || []
          let total = 0
          Object.values(res.catalog || {}).forEach((items) => { total += Object.keys(items || {}).length })
          this.permTotal = total
        })
        .catch(() => uni.showToast({ title: this.$t('boss.roles.loadFailed'), icon: 'none' }))
        .finally(() => { this.loading = false })
    },
    openCreate() {
      this.mode = 'create'
      this.target = null
      this.nameInput = ''
      this.showName = true
    },
    openRename(r) {
      this.mode = 'rename'
      this.target = r
      this.nameInput = r.name
      this.showName = true
    },
    openCopy(r) {
      this.mode = 'copy'
      this.target = r
      this.nameInput = r.name + ' (' + this.$t('boss.roles.copy') + ')'
      this.showName = true
    },
    openPerm(r) {
      uni.navigateTo({
        url: '/pages/boss/staff-perm/staff-perm?roleId=' + r.id + '&role=' + encodeURIComponent(r.name)
      })
    },
    saveName() {
      const name = String(this.nameInput || '').trim()
      if (!name) return uni.showToast({ title: this.$t('boss.roles.nameRequired'), icon: 'none' })
      if (this.saving) return
      this.saving = true
      let req
      if (this.mode === 'create') req = boss.roleSave({ action: 'create', name })
      else if (this.mode === 'rename') req = boss.roleSave({ action: 'update', id: this.target.id, name })
      else req = boss.roleSave({ action: 'copy', id: this.target.id, name })
      req.then(() => {
        this.showName = false
        uni.showToast({
          title: this.mode === 'create'
            ? this.$t('boss.roles.created')
            : (this.mode === 'copy' ? this.$t('boss.roles.copied') : this.$t('boss.roles.saved')),
          icon: 'none'
        })
        this.load()
      })
        .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.roles.saveFailed'), icon: 'none' }))
        .finally(() => { this.saving = false })
    },
    removeRole(r) {
      uni.showModal({
        title: this.$t('boss.roles.deleteTitle'),
        content: this.$t('boss.roles.deleteConfirm', { name: r.name }),
        confirmColor: '#E5484D',
        success: (res) => {
          if (!res.confirm) return
          boss.roleDelete(r.id)
            .then(() => {
              uni.showToast({ title: this.$t('boss.roles.deleted'), icon: 'none' })
              this.load()
            })
            // 仍有员工使用时后端返回具体人数，原样展示
            .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.roles.deleteFailed'), icon: 'none' }))
        }
      })
    }
  }
}
</script>

<style scoped>
.role-page {
  min-height: 100vh;
  background: #f5f6fa;
  padding: 0 12px 30px;
}
.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 4px 12px;
}
.nav-back {
  width: 34px;
  height: 34px;
  display: flex;
  align-items: center;
}
.nav-title {
  flex: 1;
  font-size: 17px;
  font-weight: 600;
  color: #0f172a;
}
.nav-plus {
  width: 34px;
  height: 34px;
  display: flex;
  align-items: center;
  justify-content: flex-end;
}
.tip-bar {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px 12px;
  border-radius: 10px;
  background: #eaf0fe;
}
.tip-text {
  font-size: 12px;
  line-height: 18px;
  color: #2563eb;
}
.role-list {
  margin-top: 12px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.role-card {
  background: #fff;
  border-radius: 12px;
  padding: 14px 12px;
}
.r-top {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.r-name-row {
  display: flex;
  align-items: center;
  gap: 8px;
}
.r-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.r-badge {
  padding: 2px 8px;
  border-radius: 8px;
  background: #e5f6ee;
  color: #1c9a5e;
  font-size: 10px;
}
.r-badge.system {
  background: #eaf0fe;
  color: #2563eb;
}
.r-badge.all {
  background: #fff4e5;
  color: #b45309;
}
.r-meta {
  font-size: 12px;
  color: #8a94a6;
}
.r-acts {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 12px;
  padding-top: 10px;
  border-top: 1px solid #f0f2f7;
}
.r-act {
  padding: 5px 12px;
  border-radius: 14px;
  background: #eaf0fe;
  color: #2563eb;
  font-size: 12px;
}
.r-act.danger {
  background: #fdeeee;
  color: #e5484d;
}
.empty {
  padding: 50px 0;
  text-align: center;
}
.empty-text {
  font-size: 13px;
  color: #a8b0c0;
}
.mask {
  position: fixed;
  inset: 0;
  background: rgba(31, 36, 48, 0.45);
  z-index: 30;
  display: flex;
  align-items: center;
  justify-content: center;
}
.modal {
  width: 300px;
  background: #fff;
  border-radius: 14px;
  padding: 20px 16px 14px;
  display: flex;
  flex-direction: column;
}
.modal-title {
  font-size: 16px;
  font-weight: 600;
  color: #1f2430;
  text-align: center;
  margin-bottom: 14px;
}
.modal-ipt {
  height: 42px;
  padding: 0 12px;
  border-radius: 10px;
  background: #f5f6fa;
  font-size: 14px;
  color: #1f2430;
  margin-bottom: 16px;
}
.ph {
  color: #a8b0c0;
}
.modal-acts {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}
.m-btn {
  min-width: 72px;
  height: 36px;
  line-height: 36px;
  text-align: center;
  border-radius: 18px;
  font-size: 13px;
  padding: 0 14px;
}
.m-btn.ghost {
  background: #f0f2f7;
  color: #3d4452;
}
.m-btn.primary {
  background: #2563eb;
  color: #fff;
}
.m-btn.dim {
  opacity: 0.5;
}
</style>
