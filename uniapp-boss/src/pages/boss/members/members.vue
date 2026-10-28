<template>
  <view class="members-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.members.title') }}</text>
      <view class="nav-right"></view>
    </view>

    <!-- 搜索框 -->
    <view class="search-wrap">
      <view class="search-box">
        <lsf-icon name="search" :size="16" />
        <input
          class="search-ipt"
          v-model="keyword"
          :placeholder="$t('boss.members.searchPlaceholder')"
          confirm-type="search"
          @confirm="reload"
        />
        <lsf-icon v-if="keyword" name="close" :size="14" @click="clearKeyword" />
      </view>
    </view>

    <scroll-view class="body" scroll-y @scrolltolower="loadMore">
      <!-- 统计双卡 -->
      <view class="stat-cards">
        <view class="sc-item">
          <text class="sc-label">{{ $t('boss.members.total') }}</text>
          <text class="sc-val">{{ stats.members }}</text>
          <text class="sc-sub green">{{ $t('boss.members.newThisMonth', { count: stats.newThisMonth }) }}</text>
        </view>
        <view class="sc-item">
          <text class="sc-label">{{ $t('boss.members.balanceTotal') }}</text>
          <text class="sc-val blue">¥{{ fmtShort(stats.balanceTotal) }}</text>
          <text class="sc-sub">{{ $t('boss.members.consumedPct', { percent: stats.usedPct }) }}</text>
        </view>
      </view>

      <!-- 筛选 tab -->
      <scroll-view class="tabs" scroll-x>
        <view class="tabs-inner">
          <view
            v-for="t in tabs" :key="t.key"
            class="t-item" :class="{ active: tab === t.key }"
            @click="switchTab(t.key)"
          >
            <text>{{ $t('boss.members.' + t.nameKey) }}</text>
          </view>
        </view>
      </scroll-view>

      <!-- 会员列表 -->
      <view class="m-card" v-for="m in list" :key="m.id" @click="goDetail(m)">
        <view class="avatar" :class="avatarCls(m.level)">{{ (m.name || '?').slice(0, 1) }}</view>
        <view class="m-mid">
          <view class="m-name-row">
            <text class="m-name">{{ m.name }}</text>
            <view class="m-level" :class="levelCls(m.level)">{{ levelLabel(m.level) }}</view>
          </view>
          <text class="m-sub">{{ maskPhone(m.phone) }} · {{ $t('boss.members.consumeCount', { count: m.consumeCount }) }}</text>
        </view>
        <view class="m-right">
          <text class="m-balance">¥{{ fmtShort(m.balance) }}</text>
          <text class="m-balance-label">{{ $t('boss.members.balance') }}</text>
        </view>
      </view>

      <view class="empty" v-if="!loading && list.length === 0">
        <lsf-icon name="member" :size="42" />
        <text class="empty-text">{{ $t('boss.members.empty') }}</text>
      </view>
      <view class="load-more" v-if="loading"><text>{{ $t('boss.members.loading') }}</text></view>
      <view class="load-more" v-else-if="!hasMore && list.length > 0"><text>{{ $t('boss.members.noMore') }}</text></view>

      <!-- 提示条 -->
      <view class="notice">
        <lsf-icon name="warn" :size="14" />
        <text class="notice-txt">{{ $t('boss.members.notice') }}</text>
      </view>

      <view class="bottom-pad"></view>
    </scroll-view>
  </view>
</template>

<script>
import { boss } from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      keyword: '',
      tab: 'all',
      tabs: [
        { key: 'all', nameKey: 'all' },
        { key: 'stored', nameKey: 'stored' },
        { key: 'new', nameKey: 'new' },
        { key: 'sleep', nameKey: 'sleep' }
      ],
      stats: { members: 0, newThisMonth: 0, balanceTotal: 0, usedPct: 0 },
      list: [],
      page: 1,
      pages: 1,
      hasMore: false,
      loading: false
    }
  },
  onLoad() {
    this.reload()
  },
  onShow() {
    if (this._dirty) {
      this._dirty = false
      this.reload()
    }
  },
  methods: {
    goBack() { goBackOr('/pages/boss/dashboard/dashboard') },
    clearKeyword() {
      this.keyword = ''
      this.reload()
    },
    switchTab(k) {
      if (this.tab === k) return
      this.tab = k
      this.reload()
    },
    // 手机号全站明文（2026-10-04 起脱敏下线）
    maskPhone(p) {
      return String(p || '') || '—'
    },
    levelCls(l) {
      return l === '铂金' ? 'v4' : (l === '黄金' ? 'v3' : (l === '白银' ? 'v2' : 'v1'))
    },
    levelLabel(level) {
      const keys = { 铂金: 'levelPlatinum', 黄金: 'levelGold', 白银: 'levelSilver' }
      return keys[level] ? this.$t('boss.members.' + keys[level]) : (level || this.$t('boss.members.levelRegular'))
    },
    avatarCls(l) {
      return this.levelCls(l)
    },
    fmtShort(n) {
      return Number(n || 0).toLocaleString(this.$i18n.locale || 'en-US', { maximumFractionDigits: 2 })
    },
    async reload() {
      this.page = 1
      this.list = []
      await this.fetchPage()
    },
    async loadMore() {
      if (this.loading || !this.hasMore) return
      this.page += 1
      await this.fetchPage()
    },
    async fetchPage() {
      this.loading = true
      try {
        const res = await boss.memberList({ keyword: this.keyword, tab: this.tab, page: this.page, pageSize: 10 })
        this.stats = res.stats || this.stats
        this.pages = res.pages || 1
        this.hasMore = this.page < this.pages
        this.list = this.page === 1 ? (res.list || []) : this.list.concat(res.list || [])
      } catch (e) { /* request 层已 toast */ }
      this.loading = false
    },
    goDetail(m) {
      uni.navigateTo({ url: '/pages/boss/member-detail/member-detail?id=' + m.id })
    }
  }
}
</script>

<style lang="scss" scoped>
.members-page {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: #F1F5F9;
}

.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 16px 12px;
  background: #fff;
  .nav-back { width: 34px; height: 34px; display: flex; align-items: center; }
  .nav-title { flex: 1; font-size: 17px; font-weight: 600; color: #0F172A; }
  .nav-right { width: 34px; }
}

.search-wrap {
  background: #fff;
  padding: 0 16px 12px;
  .search-box {
    display: flex;
    align-items: center;
    gap: 8px;
    background: #F1F5F9;
    border-radius: 12px;
    padding: 10px 14px;
    color: #94A3B8;
    .search-ipt { flex: 1; font-size: 14px; color: #0F172A; }
  }
}

.body { flex: 1; height: 0; }

/* 统计双卡 */
.stat-cards {
  display: flex;
  gap: 10px;
  margin: 12px 16px 0;
  .sc-item {
    flex: 1;
    background: #fff;
    border-radius: 14px;
    padding: 14px 16px;
    .sc-label { display: block; font-size: 12px; color: #94A3B8; }
    .sc-val {
      display: block;
      margin-top: 6px;
      font-size: 26px;
      font-weight: 700;
      color: #0F172A;
      &.blue { color: #2563EB; }
    }
    .sc-sub {
      display: block;
      margin-top: 4px;
      font-size: 11px;
      color: #94A3B8;
      &.green { color: #059669; }
    }
  }
}

/* 筛选 tab */
.tabs {
  margin-top: 12px;
  padding: 0 16px;
  white-space: nowrap;
  .tabs-inner { display: inline-flex; gap: 8px; }
  .t-item {
    display: inline-block;
    padding: 8px 15px;
    border-radius: 10px;
    background: #fff;
    border: 1px solid #E2E8F0;
    font-size: 13px;
    color: #475569;
    &.active { background: #2563EB; border-color: #2563EB; color: #fff; font-weight: 500; }
  }
}

/* 会员卡 */
.m-card {
  display: flex;
  align-items: center;
  gap: 12px;
  margin: 10px 16px 0;
  background: #fff;
  border-radius: 14px;
  padding: 13px 16px;
  .avatar {
    width: 44px; height: 44px;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-size: 17px; font-weight: 600;
    &.v1 { background: #F1F5F9; color: #64748B; }
    &.v2 { background: #F0F9FF; color: #0284C7; }
    &.v3 { background: #FFFBEB; color: #D97706; }
    &.v4 { background: #FAF5FF; color: #9333EA; }
  }
  .m-mid { flex: 1; }
  .m-name-row { display: flex; align-items: center; gap: 7px; }
  .m-name { font-size: 15px; font-weight: 600; color: #0F172A; }
  .m-level {
    font-size: 10px;
    padding: 2px 7px;
    border-radius: 6px;
    &.v1 { background: #F1F5F9; color: #64748B; }
    &.v2 { background: #F0F9FF; color: #0284C7; }
    &.v3 { background: #FFF7E6; color: #D97706; }
    &.v4 { background: #FAF5FF; color: #9333EA; }
  }
  .m-sub { display: block; margin-top: 4px; font-size: 12px; color: #94A3B8; }
  .m-right { text-align: right; }
  .m-balance { display: block; font-size: 16px; font-weight: 700; color: #2563EB; }
  .m-balance-label { display: block; margin-top: 2px; font-size: 11px; color: #94A3B8; }
}

.empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 50px 0 20px;
  color: #CBD5E1;
  .empty-text { margin-top: 12px; font-size: 13px; color: #94A3B8; }
}

.load-more { text-align: center; padding: 12px 0 2px; font-size: 12px; color: #94A3B8; }

.notice {
  display: flex;
  gap: 8px;
  align-items: flex-start;
  margin: 14px 16px 0;
  background: #FFFBEB;
  border-radius: 12px;
  padding: 12px 14px;
  color: #D97706;
  .notice-txt { flex: 1; font-size: 12px; line-height: 1.6; }
}

.bottom-pad { height: calc(env(safe-area-inset-bottom) + 24px); }
</style>
