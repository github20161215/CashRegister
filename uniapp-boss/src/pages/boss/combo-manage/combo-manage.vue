<template>
  <view class="combo-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.combo.manageTitle') }}</text>
      <view class="nav-plus" @click="addCombo">
        <lsf-icon name="plus" :size="20" color="#1F2430" />
      </view>
    </view>

    <!-- tab -->
    <view class="tab-bar">
      <view
        v-for="t in tabs"
        :key="t.key"
        class="tab-chip"
        :class="{ active: currentTab === t.key }"
        @click="currentTab = t.key"
      >
        <text>{{ $t('boss.combo.' + t.nameKey) }}</text>
        <text class="t-n">{{ t.count }}</text>
      </view>
    </view>

    <!-- 套餐列表 -->
    <scroll-view class="combo-list" scroll-y>
      <view class="combo-card" v-for="c in filtered" :key="c.id" :class="{ dim: !c.status }" @click="openEdit(c)">
        <view class="c-top">
          <view class="c-img">
            <lsf-icon name="home" :size="24" color="#B9C3D8" />
          </view>
          <view class="c-info">
            <view class="c-name-row">
              <text class="c-name">{{ c.name }}</text>
              <text class="c-status" :class="{ off: !c.status }">{{ c.status ? $t('boss.combo.onSale') : $t('boss.combo.offShelf') }}</text>
            </view>
            <text class="c-summary">{{ summary(c) }}</text>
            <view class="c-price-row">
              <text class="c-price">¥{{ fmt(c.price) }}</text>
              <text class="c-orig" v-if="c.origPrice">{{ $t('boss.combo.originalPrice', { amount: fmt(c.origPrice) }) }}</text>
              <text class="c-save" v-if="c.save">{{ $t('boss.combo.saveAmount', { amount: fmt(c.save) }) }}</text>
            </view>
          </view>
        </view>
        <view class="c-bottom">
          <text class="c-sales">{{ $t('boss.combo.monthlySales', { count: c.sales }) }}{{ c.timeDesc ? ' · ' + c.timeDesc : '' }}</text>
          <view class="c-edit">
            <text>{{ $t('boss.combo.edit') }}</text>
            <lsf-icon name="arrow-right" :size="11" color="#2563EB" />
          </view>
        </view>
      </view>

      <view class="empty" v-if="!loading && filtered.length === 0">
        <text class="empty-icon">🍱</text>
        <text class="empty-text">{{ $t('boss.combo.empty') }}</text>
      </view>
      <view class="bottom-pad" />
    </scroll-view>
  </view>
</template>

<script>
/**
 * 套餐管理（设计稿 21-套餐管理）
 * 数据：boss-combo-list；编辑跳 combo-edit 页
 */
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      currentTab: 'all',
      list: [],
      loading: false
    }
  },
  computed: {
    tabs() {
      const total = this.list.length
      const on = this.list.filter((c) => c.status).length
      return [
        { key: 'all', nameKey: 'all', count: total },
        { key: 'on', nameKey: 'onSale', count: on },
        { key: 'off', nameKey: 'offShelf', count: total - on }
      ]
    },
    filtered() {
      if (this.currentTab === 'on') return this.list.filter((c) => c.status)
      if (this.currentTab === 'off') return this.list.filter((c) => !c.status)
      return this.list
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
  onNavigationBarButtonTap() {
    this.addCombo()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/goods/goods') },
    addCombo() {
      uni.showToast({ title: this.$t('boss.combo.templateOnly'), icon: 'none' })
    },
    fmt(v) {
      const n = Number(v || 0)
      return n % 1 === 0 ? String(n) : n.toFixed(2)
    },
    summary(c) {
      let s = c.summary || ''
      if (c.summaryMore > 0) s += this.$t('boss.combo.moreTypes', { count: c.summaryMore + 2 })
      return s
    },
    load(done) {
      this.loading = true
      boss.comboList()
        .then((res) => { this.list = res.list || [] })
        .catch(() => uni.showToast({ title: this.$t('boss.combo.loadFailed'), icon: 'none' }))
        .finally(() => {
          this.loading = false
          if (done) done()
        })
    },
    openEdit(c) {
      uni.navigateTo({ url: '/pages/boss/combo-edit/combo-edit?id=' + c.id })
    }
  }
}
</script>

<style scoped>
.combo-page {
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
  flex-shrink: 0;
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
.tab-bar {
  display: flex;
  gap: 8px;
  padding: 12px;
  flex-shrink: 0;
}
.tab-chip {
  display: flex;
  align-items: center;
  gap: 5px;
  padding: 8px 16px;
  border-radius: 18px;
  background: #fff;
  font-size: 13px;
  color: #3d4452;
}
.tab-chip.active {
  background: #2563eb;
  color: #fff;
}
.t-n {
  font-size: 11px;
  opacity: 0.75;
}
.combo-list {
  flex: 1;
  padding: 0 12px;
}
.combo-card {
  background: #fff;
  border-radius: 12px;
  padding: 14px;
  margin-bottom: 10px;
}
.combo-card.dim {
  opacity: 0.6;
}
.c-top {
  display: flex;
  gap: 12px;
}
.c-img {
  width: 56px;
  height: 56px;
  border-radius: 10px;
  background: #eef1f8;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.c-info {
  flex: 1;
  min-width: 0;
}
.c-name-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.c-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.c-status {
  flex-shrink: 0;
  padding: 2px 9px;
  border-radius: 6px;
  font-size: 11px;
  color: #1c9a5e;
  background: #e5f6ee;
}
.c-status.off {
  color: #8a94a6;
  background: #f0f2f7;
}
.c-summary {
  display: block;
  margin-top: 4px;
  font-size: 12px;
  color: #8a94a6;
  overflow: hidden;
  text-overflow: ellipsis;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}
.c-price-row {
  display: flex;
  align-items: baseline;
  gap: 7px;
  margin-top: 6px;
}
.c-price {
  font-size: 18px;
  font-weight: 700;
  color: #e5484d;
}
.c-orig {
  font-size: 11px;
  color: #a8b0c0;
  text-decoration: line-through;
}
.c-save {
  padding: 1px 7px;
  border-radius: 4px;
  font-size: 10px;
  color: #c47d10;
  background: #fdf3e0;
}
.c-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 12px;
  padding-top: 10px;
  border-top: 1px solid #f0f2f7;
}
.c-sales {
  font-size: 12px;
  color: #8a94a6;
}
.c-edit {
  display: flex;
  align-items: center;
  gap: 3px;
  font-size: 13px;
  color: #2563eb;
}
.empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 60px 0;
  gap: 8px;
}
.empty-icon {
  font-size: 36px;
}
.empty-text {
  font-size: 13px;
  color: #a8b0c0;
}
.bottom-pad {
  height: 20px;
}
</style>
