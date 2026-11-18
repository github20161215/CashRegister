<template>
  <view class="goods-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.goods.title') }}</text>
      <view class="nav-links">
        <view class="nav-link" @click="openCategoryManage">
          <text>{{ $t('boss.goods.categoryManagement') }}</text>
        </view>
        <view class="nav-link" @click="openComboManage">
          <text>{{ $t('boss.goods.comboManagement') }}</text>
        </view>
      </view>
      <view class="nav-plus" @click="addGoods">
        <lsf-icon name="plus" :size="20" color="#1F2430" />
      </view>
    </view>

    <!-- 搜索 -->
    <view class="search-bar">
      <lsf-icon name="search" :size="16" color="#8A94A6" />
      <input
        class="search-ipt"
        v-model="keyword"
        :placeholder="$t('boss.goods.searchPlaceholder')"
        placeholder-class="ph"
        confirm-type="search"
        @confirm="load"
      />
      <view class="search-clear" v-if="keyword" @click="clearSearch">✕</view>
    </view>

    <!-- 分类 tab -->
    <scroll-view class="cat-bar" scroll-x>
      <view
        v-for="tab in tabs"
        :key="tab.name"
        class="cat-chip"
        :class="{ active: currentCat === tab.name }"
        @click="selectCat(tab.name)"
      >
        <text class="cat-name">{{ categoryName(tab.name) }}</text>
        <text class="cat-n">{{ tab.count }}</text>
      </view>
    </scroll-view>

    <!-- 统计行 -->
    <view class="stat-row">
      <text class="stat-text">{{ $t('boss.goods.stats', { total: stats.total, onShelf: stats.onShelf }) }}</text>
      <view class="stat-actions">
        <view class="batch-link" @click="openSpecManage">
          <text>{{ $t('boss.goods.specManagement') }}</text>
          <lsf-icon name="arrow-right" :size="12" color="#2563EB" />
        </view>
        <view class="batch-link" @click="toggleBatchMode">
          <text>{{ batchMode ? $t('boss.goods.finish') : $t('boss.goods.batchManagement') }}</text>
          <lsf-icon v-if="!batchMode" name="arrow-right" :size="12" color="#2563EB" />
        </view>
      </view>
    </view>

    <!-- 菜品列表 -->
    <scroll-view class="goods-list" scroll-y>
      <view
        class="goods-card"
        v-for="g in list"
        :key="g.id"
        :class="{ dim: g.soldout === 1 }"
        @click="openEdit(g)"
      >
        <!-- 批量勾选 -->
        <view class="check" v-if="batchMode" :class="{ on: checked.indexOf(g.id) >= 0 }" @click.stop="toggleCheck(g.id)">
          <text v-if="checked.indexOf(g.id) >= 0">✓</text>
        </view>

        <view class="g-img" :class="{ empty: !g.image }">
          <image v-if="g.image" :src="imgUrl(g.image)" mode="aspectFill" />
          <lsf-icon v-else name="home" :size="26" color="#C7CFDE" />
        </view>

        <view class="g-info">
          <view class="g-name-row">
            <text class="g-name">{{ g.name }}</text>
            <text class="g-tag" v-if="g.tag">{{ g.tag }}</text>
            <text class="g-tag gray" v-else-if="g.soldout === 1">{{ $t('boss.goods.soldOut') }}</text>
          </view>
          <text class="g-meta">{{ $t('boss.goods.monthlySold', { category: g.category, count: g.sales }) }}</text>
          <view class="g-price-row">
            <text class="g-price">¥{{ fmt(g.price) }}</text>
            <text class="g-orig" v-if="g.origPrice">¥{{ fmt(g.origPrice) }}</text>
          </view>
        </view>

        <switch
          class="g-switch"
          :checked="g.soldout === 0"
          color="#2563EB"
          @change="onToggle(g, $event)"
        />
      </view>

      <view class="empty" v-if="!loading && list.length === 0">
        <text class="empty-icon">🍜</text>
        <text class="empty-text">{{ $t('boss.goods.empty') }}</text>
      </view>
      <view class="bottom-pad" />
    </scroll-view>

    <!-- 批量操作条 -->
    <view class="batch-bar" v-if="batchMode">
      <text class="batch-n">{{ $t('boss.goods.selectedCount', { count: checked.length }) }}</text>
      <view class="batch-acts">
        <view class="b-act" @click="batchOp('on')">{{ $t('boss.goods.onShelf') }}</view>
        <view class="b-act" @click="batchOp('off')">{{ $t('boss.goods.offShelf') }}</view>
        <view class="b-act danger" @click="batchOp('delete')">{{ $t('boss.goods.delete') }}</view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * 菜品管理（老板端，设计稿 17-菜品管理）
 * 数据：tblgoods/boss-goods-list + boss-goods-save(toggle/batch/delete)
 */
import boss from '@/api/boss.js'
import { imgUrl as resolveImgUrl } from '@/api/request.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      keyword: '',
      tabs: [],
      currentCat: '全部',
      stats: { total: 0, onShelf: 0 },
      list: [],
      loading: false,
      batchMode: false,
      checked: []
    }
  },
  onLoad() {
  },
  onShow() {
    this.load()
  },
  onPullDownRefresh() {
    this.load(() => uni.stopPullDownRefresh())
  },
  methods: {
    fmt(v) {
      const n = Number(v || 0)
      return n % 1 === 0 ? String(n) : n.toFixed(2).replace(/0$/, '')
    },
    categoryName(name) {
      return name === '全部' ? this.$t('boss.orders.all') : name
    },
    imgUrl(p) {
      // 后端只回相对路径（uploads/products/...），统一交给公共方法补后端基址
      return resolveImgUrl(p)
    },
    selectCat(name) {
      this.currentCat = name
      this.load()
    },
    clearSearch() {
      this.keyword = ''
      this.load()
    },
    openSpecManage() {
      uni.navigateTo({ url: '/pages/boss/spec-manage/spec-manage' })
    },
    openCategoryManage() {
      uni.navigateTo({ url: '/pages/boss/category-manage/category-manage' })
    },
    openComboManage() {
      uni.navigateTo({ url: '/pages/boss/combo-manage/combo-manage' })
    },
    load(done) {
      this.loading = true
      boss.goodsList({ category: this.currentCat === '全部' ? '' : this.currentCat, keyword: this.keyword.trim() })
        .then((res) => {
          this.list = res.list || []
          this.tabs = res.tabs || []
          this.stats = res.stats || { total: 0, onShelf: 0 }
        })
        .catch(() => uni.showToast({ title: this.$t('boss.goods.loadFailed'), icon: 'none' }))
        .finally(() => {
          this.loading = false
          if (done) done()
        })
    },
    toggleBatchMode() {
      this.batchMode = !this.batchMode
      this.checked = []
    },
    toggleCheck(id) {
      const i = this.checked.indexOf(id)
      if (i >= 0) this.checked.splice(i, 1)
      else this.checked.push(id)
    },
    onToggle(g, e) {
      const on = e.detail.value
      boss.goodsSave({ action: 'toggle', id: g.id, on })
        .then(() => {
          g.soldout = on ? 0 : 1
          uni.showToast({ title: on ? this.$t('boss.goods.listed') : this.$t('boss.goods.unlisted'), icon: 'none' })
        })
        .catch(() => {
          g.soldout = on ? 1 : 0
          uni.showToast({ title: this.$t('boss.goods.operationFailed'), icon: 'none' })
        })
    },
    batchOp(op) {
      if (!this.checked.length) {
        return uni.showToast({ title: this.$t('boss.goods.selectDishes'), icon: 'none' })
      }
      if (op === 'delete') {
        uni.showModal({
          title: this.$t('boss.goods.deleteTitle'),
          content: this.$t('boss.goods.deleteConfirm', { count: this.checked.length }),
          confirmColor: '#E5484D',
          success: (r) => {
            if (r.confirm) this.doBatch(op)
          }
        })
        return
      }
      this.doBatch(op)
    },
    doBatch(op) {
      const ids = this.checked.slice()
      const req = op === 'delete'
        ? Promise.all(ids.map((id) => boss.goodsSave({ action: 'delete', id })))
        : boss.goodsSave({ action: 'batch', ids, op })
      req.then(() => {
        uni.showToast({ title: this.$t('boss.goods.operationSuccess'), icon: 'none' })
        this.checked = []
        this.load()
      }).catch(() => uni.showToast({ title: this.$t('boss.goods.operationFailed'), icon: 'none' }))
    },
    openEdit(g) {
      if (this.batchMode) {
        this.toggleCheck(g.id)
        return
      }
      uni.navigateTo({ url: '/pages/boss/goods-edit/goods-edit?id=' + g.id })
    },
    addGoods() {
      uni.navigateTo({ url: '/pages/boss/goods-edit/goods-edit' })
    },
    goBack() { goBackOr('/pages/boss/dashboard/dashboard') }
  }
}
</script>

<style scoped>
.goods-page {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: #f5f6fa;
}
.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 16px 12px;
  background: #fff;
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
.nav-links {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-right: 4px;
}
.nav-link {
  padding: 5px 8px;
  border-radius: 12px;
  background: #eaf0fe;
  color: #2563eb;
  font-size: 11px;
  line-height: 1;
  white-space: nowrap;
}
.nav-plus {
  width: 34px;
  height: 34px;
  display: flex;
  align-items: center;
  justify-content: flex-end;
}
.search-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 10px 12px 0;
  padding: 9px 12px;
  background: #fff;
  border-radius: 10px;
}
.search-ipt {
  flex: 1;
  font-size: 14px;
  color: #1f2430;
}
.ph {
  color: #a8b0c0;
}
.search-clear {
  width: 18px;
  height: 18px;
  line-height: 18px;
  text-align: center;
  border-radius: 50%;
  background: #e8ebf2;
  color: #8a94a6;
  font-size: 10px;
}
.cat-bar {
  white-space: nowrap;
  padding: 10px 12px 2px;
  flex-shrink: 0;
}
.cat-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  margin-right: 8px;
  padding: 7px 14px;
  border-radius: 18px;
  background: #fff;
  font-size: 13px;
  color: #3d4452;
}
.cat-chip.active {
  background: #2563eb;
  color: #fff;
}
.cat-n {
  font-size: 11px;
  opacity: 0.7;
}
.stat-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 8px 16px;
  flex-shrink: 0;
}
.stat-text {
  font-size: 12px;
  color: #8a94a6;
}
.stat-actions {
  display: flex;
  align-items: center;
  gap: 14px;
  flex: none;
}
.batch-link {
  display: flex;
  align-items: center;
  gap: 2px;
  font-size: 13px;
  color: #2563eb;
}
.goods-list {
  flex: 1;
  margin: 0 12px;
  background: #fff;
  border-radius: 12px;
  overflow: hidden;
}
.goods-card {
  display: flex;
  align-items: center;
  padding: 14px 14px 14px 6px;
  border-bottom: 1px solid #f0f2f7;
}
.goods-card:last-child {
  border-bottom: none;
}
.goods-card.dim .g-name,
.goods-card.dim .g-price {
  color: #a8b0c0;
}
.check {
  width: 20px;
  height: 20px;
  margin: 0 8px;
  border: 1.5px solid #c7cfde;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  color: #fff;
  flex-shrink: 0;
}
.check.on {
  background: #2563eb;
  border-color: #2563eb;
}
.g-img {
  width: 56px;
  height: 56px;
  border-radius: 10px;
  overflow: hidden;
  background: #eef1f8;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.g-img.empty {
  border: 1px dashed #d5dbe8;
}
.g-info {
  flex: 1;
  min-width: 0;
  margin: 0 10px;
}
.g-name-row {
  display: flex;
  align-items: center;
  gap: 6px;
}
.g-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 150px;
}
.g-tag {
  flex-shrink: 0;
  padding: 1px 7px;
  border-radius: 4px;
  font-size: 10px;
  color: #2563eb;
  background: #eaf0fe;
}
.g-tag.gray {
  color: #8a94a6;
  background: #f0f2f7;
}
.g-meta {
  display: block;
  margin-top: 3px;
  font-size: 12px;
  color: #8a94a6;
}
.g-price-row {
  display: flex;
  align-items: baseline;
  gap: 6px;
  margin-top: 4px;
}
.g-price {
  font-size: 17px;
  font-weight: 700;
  color: #e5484d;
}
.g-orig {
  font-size: 11px;
  color: #a8b0c0;
  text-decoration: line-through;
}
.g-switch {
  transform: scale(0.85);
}
.empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 60px 0;
  color: #a8b0c0;
}
.empty-icon {
  font-size: 40px;
  margin-bottom: 10px;
}
.empty-text {
  font-size: 13px;
}
.bottom-pad {
  height: 70px;
}
.batch-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 16px calc(10px + env(safe-area-inset-bottom));
  background: #fff;
  box-shadow: 0 -4px 16px rgba(31, 36, 48, 0.08);
  z-index: 20;
}
.batch-n {
  font-size: 13px;
  color: #3d4452;
}
.batch-acts {
  display: flex;
  gap: 10px;
}
.b-act {
  padding: 8px 18px;
  border-radius: 18px;
  background: #2563eb;
  color: #fff;
  font-size: 13px;
}
.b-act.danger {
  background: #fff;
  color: #e5484d;
  border: 1px solid #e5484d;
}
</style>
