<template>
  <view class="addon-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.addon.title') }}</text>
      <view class="nav-plus" @click="newGroup">
        <lsf-icon name="plus" :size="20" color="#1F2430" />
      </view>
    </view>

    <view class="addon-list">
      <view class="addon-card" v-for="g in list" :key="g.id" @click="editGroup(g)">
        <view class="ah-row">
          <view class="ah-l">
            <text class="addon-name">{{ g.name }}</text>
            <text class="addon-badge" :class="g.multi ? 'blue' : 'orange'">
              {{ g.multi ? $t('boss.addon.multi') : $t('boss.addon.requiredOne') }}
            </text>
          </view>
          <text class="ah-relate">{{ $t('boss.addon.relation', { count: g.relate }) }}</text>
        </view>

        <view class="tag-row">
          <text class="a-tag" v-for="it in g.items" :key="it.id">
            {{ it.name }}{{ it.price > 0 ? ' +' + fmt(it.price) : '' }}
          </text>
          <text class="a-tag add" @click.stop="addItem(g)">＋ {{ $t('boss.addon.add') }}</text>
        </view>
      </view>

      <view class="empty" v-if="!loading && list.length === 0">
        <text class="empty-icon">🥣</text>
        <text class="empty-text">{{ $t('boss.addon.empty') }}</text>
      </view>
    </view>

    <!-- 底部提示 -->
    <view class="warn-bar" v-if="list.length">
      <text class="warn-text">{{ $t('boss.addon.warn') }}</text>
    </view>

    <!-- 编辑弹窗 -->
    <view class="mask" v-if="showEdit" @click="showEdit = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ editId ? $t('boss.addon.editTitle') : $t('boss.addon.addTitle') }}</text>
        <view class="m-row">
          <text class="m-label">{{ $t('boss.addon.groupName') }}</text>
          <input class="m-ipt" v-model="editForm.name" :placeholder="$t('boss.addon.groupPlaceholder')" placeholder-class="ph" maxlength="10" />
        </view>
        <view class="m-row">
          <view class="m-label-col">
            <text class="m-label">{{ $t('boss.addon.required') }}</text>
            <text class="m-sub">{{ $t('boss.addon.requiredHelp') }}</text>
          </view>
          <switch :checked="editForm.required" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (editForm.required = e.detail.value)" />
        </view>
        <view class="m-row">
          <view class="m-label-col">
            <text class="m-label">{{ $t('boss.addon.multi') }}</text>
            <text class="m-sub">{{ $t('boss.addon.multiHelp') }}</text>
          </view>
          <switch :checked="editForm.multi" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (editForm.multi = e.detail.value)" />
        </view>

        <view class="m-label" style="margin: 10px 0 6px">{{ $t('boss.addon.itemsTitle') }}</view>
        <view class="m-item" v-for="(it, i) in editForm.items" :key="i">
          <input class="m-item-name" v-model="it.name" :placeholder="$t('boss.addon.itemName')" placeholder-class="ph" maxlength="10" />
          <input class="m-item-price" type="digit" v-model="it.price" :placeholder="$t('boss.addon.price')" placeholder-class="ph" />
          <text class="m-item-del" @click="editForm.items.splice(i, 1)">✕</text>
        </view>
        <view class="m-add" @click="editForm.items.push({ name: '', price: '0' })">＋ {{ $t('boss.addon.addItem') }}</view>

        <view class="m-del" v-if="editId" @click="delGroup">{{ $t('boss.addon.deleteGroup') }}</view>
        <view class="modal-acts">
          <view class="m-btn ghost" @click="showEdit = false">{{ $t('boss.addon.cancel') }}</view>
          <view class="m-btn primary" @click="saveGroup">{{ $t('boss.addon.save') }}</view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * 加料设置（设计稿 14-加料设置）
 * 数据：boss-addon-list / boss-addon-save
 * 分组与价格同步收银机点餐页 / 点餐宝 / H5（顾客端显示为「选规格」可选项）
 */
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      list: [],
      loading: false,
      showEdit: false,
      editId: 0,
      editForm: { name: '', required: false, multi: true, items: [] }
    }
  },
  onShow() {
    this.load()
  },
  onNavigationBarButtonTap() {
    this.newGroup()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/settings/settings') },
    newGroup() {
      this.editId = 0
      this.editForm = { name: '', required: false, multi: true, items: [{ name: '', price: '0' }] }
      this.showEdit = true
    },
    fmt(v) {
      const n = Number(v || 0)
      return n % 1 === 0 ? String(n) : n.toFixed(2)
    },
    load() {
      this.loading = true
      boss.addonList()
        .then((res) => { this.list = res.list || [] })
        .catch(() => uni.showToast({ title: this.$t('boss.addon.loadFailed'), icon: 'none' }))
        .finally(() => { this.loading = false })
    },
    editGroup(g) {
      this.editId = g.id
      this.editForm = {
        name: g.name,
        required: !!g.required,
        multi: !!g.multi,
        items: (g.items || []).map((it) => ({ name: it.name, price: String(it.price) }))
      }
      this.showEdit = true
    },
    addItem(g) {
      this.editGroup(g)
      this.editForm.items.push({ name: '', price: '0' })
    },
    saveGroup() {
      const name = String(this.editForm.name || '').trim()
      if (!name) return uni.showToast({ title: this.$t('boss.addon.groupNameRequired'), icon: 'none' })
      const items = (this.editForm.items || []).filter((it) => String(it.name || '').trim())
      if (!items.length) return uni.showToast({ title: this.$t('boss.addon.itemRequired'), icon: 'none' })
      boss.addonSave({
        id: this.editId,
        name,
        required: !!this.editForm.required,
        multi: !!this.editForm.multi,
        items: items.map((it) => ({ name: String(it.name).trim(), price: parseFloat(it.price) || 0 }))
      })
        .then(() => {
          this.showEdit = false
          uni.showToast({ title: this.$t('boss.addon.saved'), icon: 'none' })
          this.load()
        })
        .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.addon.saveFailed'), icon: 'none' }))
    },
    delGroup() {
      uni.showModal({
        title: this.$t('boss.addon.deleteTitle'),
        content: this.$t('boss.addon.deleteConfirm', { name: this.editForm.name }),
        confirmColor: '#E5484D',
        success: (r) => {
          if (!r.confirm) return
          boss.addonSave({ action: 'delete', id: this.editId })
            .then(() => {
              this.showEdit = false
              uni.showToast({ title: this.$t('boss.addon.deleted'), icon: 'none' })
              this.load()
            })
            .catch(() => uni.showToast({ title: this.$t('boss.addon.deleteFailed'), icon: 'none' }))
        }
      })
    }
  }
}
</script>

<style scoped>
.addon-page {
  min-height: 100vh;
  background: #f5f6fa;
  padding: 0 12px 70px;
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
.addon-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.addon-card {
  background: #fff;
  border-radius: 12px;
  padding: 14px;
}
.ah-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}
.ah-l {
  display: flex;
  align-items: center;
  gap: 8px;
}
.addon-name {
  font-size: 16px;
  font-weight: 600;
  color: #1f2430;
}
.addon-badge {
  padding: 2px 8px;
  border-radius: 5px;
  font-size: 10px;
}
.addon-badge.orange {
  color: #c47d10;
  background: #fdf3e0;
}
.addon-badge.blue {
  color: #2563eb;
  background: #eaf0fe;
}
.ah-relate {
  font-size: 11px;
  color: #a8b0c0;
}
.tag-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.a-tag {
  padding: 8px 14px;
  border-radius: 8px;
  background: #f7f8fc;
  border: 1px solid #eef1f6;
  font-size: 13px;
  color: #3d4452;
}
.a-tag.add {
  color: #2563eb;
  background: #eaf0fe;
  border-color: #d8e2fd;
}
.empty {
  padding: 60px 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}
.empty-icon {
  font-size: 36px;
}
.empty-text {
  font-size: 13px;
  color: #a8b0c0;
}
.warn-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 10px 16px calc(10px + env(safe-area-inset-bottom));
  background: #fdf9e8;
}
.warn-text {
  font-size: 11px;
  line-height: 16px;
  color: #c47d10;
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
  width: 320px;
  max-height: 80vh;
  overflow-y: auto;
  background: #fff;
  border-radius: 14px;
  padding: 18px 16px 14px;
}
.modal-title {
  display: block;
  font-size: 16px;
  font-weight: 600;
  color: #1f2430;
  text-align: center;
  margin-bottom: 12px;
}
.m-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 44px;
  border-bottom: 1px solid #f0f2f7;
}
.m-label {
  font-size: 14px;
  color: #1f2430;
}
.m-label-col {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.m-sub {
  font-size: 11px;
  color: #a8b0c0;
}
.m-ipt {
  flex: 1;
  margin-left: 12px;
  height: 34px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 14px;
  text-align: right;
}
.m-item {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}
.m-item-name {
  flex: 1;
  height: 36px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 13px;
}
.m-item-price {
  width: 80px;
  height: 36px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 13px;
}
.m-item-del {
  width: 24px;
  height: 24px;
  line-height: 24px;
  text-align: center;
  border-radius: 50%;
  background: #fdeeee;
  color: #e5484d;
  font-size: 10px;
}
.m-add {
  padding: 9px 0;
  text-align: center;
  border: 1px dashed #c7cfde;
  border-radius: 8px;
  font-size: 13px;
  color: #2563eb;
  margin-bottom: 10px;
}
.m-del {
  text-align: center;
  font-size: 13px;
  color: #e5484d;
  padding: 8px 0 2px;
}
.modal-acts {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}
.m-btn {
  min-width: 76px;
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
.ph {
  color: #a8b0c0;
}
</style>
