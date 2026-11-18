<template>
  <view class="cat-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.category.title') }}</text>
      <view class="nav-plus" @click="newCat">
        <lsf-icon name="plus" :size="20" color="#1F2430" />
      </view>
    </view>

    <!-- 提示 -->
    <view class="tip-bar">
      <lsf-icon name="doc" :size="14" color="#2563EB" />
      <text class="tip-text">{{ $t('boss.category.tip') }}</text>
    </view>

    <!-- 分类列表 -->
    <view class="sec-label">{{ $t('boss.category.section') }}</view>
    <view class="cat-list">
      <view class="cat-card" v-for="(c, idx) in list" :key="c.id" :class="{ hidden: c.status === 0 }">
        <view class="drag-handle">
          <text class="arr" @click="move(idx, -1)">↑</text>
          <text class="arr" @click="move(idx, 1)">↓</text>
        </view>
        <view class="cat-icon" :class="{ dim: c.status === 0 }">
          <lsf-icon name="home" :size="18" color="#2563EB" />
        </view>
        <view class="cat-info" @click="editCat(c)">
          <text class="cat-name">{{ c.name }}</text>
          <text class="cat-n">{{ $t('boss.category.goodsCount', { count: c.goods }) }}</text>
        </view>
        <text class="cat-status" :class="{ off: c.status === 0 }" @click="toggleHidden(c)">
          {{ c.status === 1 ? $t('boss.category.listed') : $t('boss.category.hidden') }}
        </text>
        <view class="cat-edit" @click="editCat(c)">
          <lsf-icon name="doc" :size="16" color="#8A94A6" />
        </view>
      </view>
      <view class="empty" v-if="!loading && list.length === 0">
        <text class="empty-text">{{ $t('boss.category.empty') }}</text>
      </view>
    </view>

    <!-- 回收站 -->
    <view class="trash-card" @click="openTrash">
      <view class="trash-l">
        <text class="trash-name">{{ $t('boss.category.trash') }}</text>
        <text class="trash-sub">{{ $t('boss.category.trashHelp') }}</text>
      </view>
      <view class="trash-badge" v-if="trashCount > 0">{{ trashCount }}</view>
      <lsf-icon name="arrow-right" :size="14" color="#C7CFDE" />
    </view>

    <!-- 编辑弹窗 -->
    <view class="mask" v-if="showEdit" @click="showEdit = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ editId ? $t('boss.category.editTitle') : $t('boss.category.addTitle') }}</text>
        <input class="modal-ipt" v-model="editName" :placeholder="$t('boss.category.namePlaceholder')" placeholder-class="ph" maxlength="10" />
        <view class="modal-acts">
          <view class="m-btn ghost" v-if="editId" @click="delCat">{{ $t('boss.category.delete') }}</view>
          <view class="m-btn ghost" @click="showEdit = false">{{ $t('boss.category.cancel') }}</view>
          <view class="m-btn primary" @click="saveCat">{{ $t('boss.category.save') }}</view>
        </view>
      </view>
    </view>

    <!-- 回收站弹窗 -->
    <view class="mask" v-if="showTrash" @click="showTrash = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ $t('boss.category.trashTitle') }}</text>
        <view class="trash-list">
          <view class="trash-row" v-for="t in trashList" :key="t.id">
            <view class="trash-info">
              <text class="t-name">{{ t.name }}</text>
              <text class="t-time">{{ $t('boss.category.deletedAt', { date: t.deletedAt }) }}</text>
            </view>
            <view class="t-act" @click="restoreCat(t.id)">{{ $t('boss.category.restore') }}</view>
            <view class="t-act danger" @click="purgeCat(t.id)">{{ $t('boss.category.purge') }}</view>
          </view>
          <view class="empty" v-if="trashList.length === 0">
            <text class="empty-text">{{ $t('boss.category.trashEmpty') }}</text>
          </view>
        </view>
        <view class="modal-acts">
          <view class="m-btn primary" @click="showTrash = false">{{ $t('boss.category.close') }}</view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * 分类管理（设计稿 19-菜品分类管理）
 * 数据：boss-category-list / boss-category-save(save/order/trash-list/restore/purge) / boss-category-toggle
 */
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      list: [],
      trashCount: 0,
      loading: false,
      showEdit: false,
      editId: 0,
      editName: '',
      showTrash: false,
      trashList: []
    }
  },
  onLoad() {
  },
  onShow() {
    this.load()
  },
  onNavigationBarButtonTap() {
    this.newCat()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/goods/goods') },
    newCat() {
      this.editId = 0
      this.editName = ''
      this.showEdit = true
    },
    load() {
      this.loading = true
      boss.categoryList()
        .then((res) => {
          this.list = res.list || []
          this.trashCount = res.trashCount || 0
        })
        .catch(() => uni.showToast({ title: this.$t('boss.category.loadFailed'), icon: 'none' }))
        .finally(() => { this.loading = false })
    },
    move(idx, dir) {
      const to = idx + dir
      if (to < 0 || to >= this.list.length) return
      const arr = this.list.slice()
      const tmp = arr[idx]
      arr[idx] = arr[to]
      arr[to] = tmp
      this.list = arr
      boss.categorySave({ action: 'order', ids: arr.map((c) => c.id) })
        .then(() => uni.showToast({ title: this.$t('boss.category.orderSaved'), icon: 'none' }))
        .catch(() => uni.showToast({ title: this.$t('boss.category.saveFailed'), icon: 'none' }))
    },
    toggleHidden(c) {
      boss.categoryToggle(c.id, c.status === 0)
        .then(() => {
          c.status = c.status === 0 ? 1 : 0
          uni.showToast({ title: c.status === 1 ? this.$t('boss.category.listed') : this.$t('boss.category.hidden'), icon: 'none' })
        })
        .catch(() => uni.showToast({ title: this.$t('boss.category.operationFailed'), icon: 'none' }))
    },
    editCat(c) {
      this.editId = c.id
      this.editName = c.name
      this.showEdit = true
    },
    saveCat() {
      const name = String(this.editName || '').trim()
      if (!name) return uni.showToast({ title: this.$t('boss.category.missingName'), icon: 'none' })
      boss.categorySave({ id: this.editId, name })
        .then(() => {
          this.showEdit = false
          uni.showToast({ title: this.$t('boss.category.saved'), icon: 'none' })
          this.load()
        })
        .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.category.saveFailed'), icon: 'none' }))
    },
    delCat() {
      uni.showModal({
        title: this.$t('boss.category.deleteTitle'),
        content: this.$t('boss.category.deleteConfirm', { name: this.editName }),
        confirmColor: '#E5484D',
        success: (r) => {
          if (!r.confirm) return
          boss.categorySave({ action: 'trash', id: this.editId })
            .then(() => {
              this.showEdit = false
              uni.showToast({ title: this.$t('boss.category.saved'), icon: 'none' })
              this.load()
            })
            .catch((e) => {
              // 有菜品的分类由后端拒绝，原样展示具体原因（如：还有 N 个菜品）
              uni.showToast({ title: (e && e.message) || this.$t('boss.category.operationFailed'), icon: 'none' })
            })
        }
      })
    },
    openTrash() {
      boss.categorySave({ action: 'trash-list' })
        .then((res) => {
          this.trashList = res.list || []
          this.showTrash = true
        })
        .catch(() => uni.showToast({ title: this.$t('boss.category.loadFailed'), icon: 'none' }))
    },
    restoreCat(id) {
      boss.categorySave({ action: 'restore', id })
        .then(() => {
          uni.showToast({ title: this.$t('boss.category.restored'), icon: 'none' })
          this.openTrash()
          this.load()
        })
        .catch(() => uni.showToast({ title: this.$t('boss.category.operationFailed'), icon: 'none' }))
    },
    purgeCat(id) {
      boss.categorySave({ action: 'purge', id })
        .then(() => {
          uni.showToast({ title: this.$t('boss.category.purged'), icon: 'none' })
          this.openTrash()
          this.load()
        })
        .catch(() => uni.showToast({ title: this.$t('boss.category.operationFailed'), icon: 'none' }))
    }
  }
}
</script>

<style scoped>
.cat-page {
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
.sec-label {
  font-size: 12px;
  color: #8a94a6;
  padding: 14px 4px 8px;
}
.cat-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.cat-card {
  display: flex;
  align-items: center;
  background: #fff;
  border-radius: 12px;
  padding: 14px 12px;
}
.cat-card.hidden {
  opacity: 0.65;
}
.drag-handle {
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin-right: 10px;
}
.arr {
  width: 20px;
  height: 16px;
  line-height: 16px;
  text-align: center;
  font-size: 11px;
  color: #a8b0c0;
  background: #f0f2f7;
  border-radius: 4px;
}
.cat-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: #eaf0fe;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-right: 12px;
  flex-shrink: 0;
}
.cat-icon.dim {
  background: #f0f2f7;
}
.cat-info {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.cat-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.cat-n {
  font-size: 12px;
  color: #8a94a6;
}
.cat-status {
  padding: 3px 10px;
  border-radius: 6px;
  font-size: 11px;
  color: #1c9a5e;
  background: #e5f6ee;
  margin-right: 10px;
}
.cat-status.off {
  color: #8a94a6;
  background: #f0f2f7;
}
.cat-edit {
  padding: 6px;
}
.empty {
  padding: 40px 0;
  text-align: center;
}
.empty-text {
  font-size: 13px;
  color: #a8b0c0;
}
.trash-card {
  display: flex;
  align-items: center;
  margin-top: 14px;
  padding: 14px;
  background: #fff;
  border-radius: 12px;
}
.trash-l {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.trash-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.trash-sub {
  font-size: 12px;
  color: #8a94a6;
}
.trash-badge {
  min-width: 18px;
  height: 18px;
  line-height: 18px;
  padding: 0 5px;
  text-align: center;
  border-radius: 9px;
  background: #e5484d;
  color: #fff;
  font-size: 11px;
  margin-right: 6px;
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
  max-height: 70vh;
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
.m-btn.danger {
  background: #fff;
  color: #e5484d;
  border: 1px solid #e5484d;
}
.trash-list {
  max-height: 300px;
  overflow-y: auto;
  margin-bottom: 12px;
}
.trash-row {
  display: flex;
  align-items: center;
  padding: 10px 0;
  border-bottom: 1px solid #f0f2f7;
}
.trash-info {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.t-name {
  font-size: 14px;
  color: #1f2430;
}
.t-time {
  font-size: 11px;
  color: #a8b0c0;
}
.t-act {
  padding: 6px 12px;
  border-radius: 14px;
  background: #eaf0fe;
  color: #2563eb;
  font-size: 12px;
  margin-left: 8px;
}
.t-act.danger {
  background: #fdeeee;
  color: #e5484d;
}
</style>
