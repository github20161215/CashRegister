<template>
  <view class="promo-page">
    <!-- 自定义导航 -->
    <view class="nav-bar">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <text class="nb-title">优惠活动</text>
      <view class="nb-btn add" @click="openEdit(0)">
        <lsf-icon name="plus" :size="20" />
      </view>
    </view>

    <!-- 状态 tabs -->
    <view class="tabs">
      <view
        v-for="t in tabMeta"
        :key="t.key"
        class="tab"
        :class="{ on: tab === t.key }"
        @click="tab = t.key"
      >
        <text class="tab-name">{{ t.name }}</text>
        <text class="tab-n">{{ counts[t.key] || 0 }}</text>
      </view>
    </view>

    <!-- 活动卡片 -->
    <scroll-view scroll-y class="body">
      <view v-if="loading && !list.length" class="empty">加载中…</view>
      <view v-else-if="!filtered.length" class="empty">暂无{{ tabName }}的活动</view>

      <view
        v-for="p in filtered"
        :key="p.id"
        class="card"
        :class="'tp-' + typeKey(p.ptype)"
        @click="openEdit(p.id)"
      >
        <view class="c-top">
          <text class="c-type" :class="'tg-' + typeKey(p.ptype)">{{ p.ptype }}活动</text>
          <text class="c-status" :class="'st-' + statusKey(p)">{{ statusText(p) }}</text>
        </view>
        <text class="c-name">{{ p.name }}</text>
        <text class="c-sub">{{ p.sub }}</text>
        <view class="c-foot">
          <text class="c-date">{{ p.dateText }}</text>
          <text class="c-stat">
            <template v-if="p.ptype === '优惠券'">已发放 <text class="hl">{{ p.issued }}</text> 张</template>
            <template v-else>已用 <text class="hl">{{ p.usedCount }}</text> 次<template v-if="p.benefitTotal > 0"> · 让利 <text class="hl money">¥{{ fmtMoney(p.benefitTotal) }}</text></template></template>
          </text>
        </view>
        <view v-if="!p.enabled" class="c-draft">未启用</view>
      </view>
      <view class="pad-bottom"></view>
    </scroll-view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'
import { formatMoney } from '@/utils/money.js'

export default {
  data() {
    return {
      tabMeta: [
        { key: 'ongoing',  name: '进行中' },
        { key: 'ended',    name: '已结束' },
        { key: 'upcoming', name: '未开始' }
      ],
      tab: 'ongoing',
      counts: { ongoing: 0, ended: 0, upcoming: 0 },
      list: [],
      loading: false,
      loaded: false
    }
  },
  computed: {
    tabName() {
      const t = this.tabMeta.find(x => x.key === this.tab)
      return t ? t.name : ''
    },
    filtered() {
      const want = { ongoing: '进行中', ended: '已结束', upcoming: '未开始' }[this.tab]
      return this.list.filter(p => p.status === want)
    }
  },
  onShow() {
    if (!this.loaded) this.load()
  },
  methods: {
    goBack() {
      goBackOr('/pages/boss/settings/settings')
    },
    fmtMoney: v => formatMoney(v),
    typeKey(ptype) {
      return { 满减: 'mj', 折扣: 'zk', 优惠券: 'yhq' }[ptype] || 'mj'
    },
    statusKey(p) {
      return { 进行中: 'on', 已结束: 'end', 未开始: 'wait' }[p.status] || 'end'
    },
    statusText(p) {
      if (p.status === '进行中' && !p.enabled) return '已停用'
      return p.status
    },
    async load() {
      if (this.loading) return
      this.loading = true
      try {
        const d = await boss.promoList()
        this.list = d.list || []
        this.counts = { ongoing: 0, ended: 0, upcoming: 0, ...(d.stats || {}) }
        this.loaded = true
      } catch (e) { /* 401 由 request 层处理 */ }
      this.loading = false
    },
    openEdit(id) {
      uni.navigateTo({ url: '/pages/boss/promo-edit/promo-edit?id=' + id })
    }
  }
}
</script>

<style scoped>
.promo-page {
  height: 100vh; display: flex; flex-direction: column;
  background: #F2F4F8;
}
/* 导航 */
.nav-bar {
  display: flex; align-items: center; justify-content: space-between;
  padding: 52px 14px 10px; background: #FFFFFF;
}
.nb-btn {
  width: 36px; height: 36px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
}
.nb-btn:active { background: #EEF1F6; }
.nb-title { font-size: 17px; font-weight: 600; color: #1F2937; }
.nb-btn.add { color: #2563EB; }

/* tabs */
.tabs {
  display: flex; margin: 12px 14px 0; padding: 4px;
  background: #E8EBF2; border-radius: 12px;
}
.tab {
  flex: 1; height: 36px; border-radius: 9px;
  display: flex; align-items: center; justify-content: center; gap: 4px;
}
.tab.on { background: #FFFFFF; box-shadow: 0 1px 4px rgba(0,0,0,.06); }
.tab-name { font-size: 14px; color: #6B7280; }
.tab.on .tab-name { color: #1F2937; font-weight: 600; }
.tab-n { font-size: 13px; color: #9CA3AF; }
.tab.on .tab-n { color: #2563EB; }

/* 卡片 */
.body { flex: 1; min-height: 0; padding: 12px 14px; box-sizing: border-box; }
.card {
  position: relative; background: #FFFFFF; border-radius: 14px;
  padding: 14px 16px; margin-bottom: 12px; overflow: hidden;
}
.card.tp-mj { border-top: 3px solid #F97316; background: linear-gradient(180deg, #FFF7ED 0%, #FFFFFF 30%); }
.card.tp-zk { border-top: 3px solid #10B981; background: linear-gradient(180deg, #ECFDF5 0%, #FFFFFF 30%); }
.card.tp-yhq { border-top: 3px solid #2563EB; background: linear-gradient(180deg, #EFF6FF 0%, #FFFFFF 30%); }
.c-top { display: flex; justify-content: space-between; margin-bottom: 10px; }
.c-type { font-size: 12px; padding: 3px 10px; border-radius: 6px; }
.tg-mj { color: #C2410C; background: #FFEDD5; }
.tg-zk { color: #047857; background: #D1FAE5; }
.tg-yhq { color: #1D4ED8; background: #DBEAFE; }
.c-status { font-size: 12px; padding: 3px 10px; border-radius: 6px; }
.st-on { color: #059669; background: #D1FAE5; }
.st-wait { color: #2563EB; background: #DBEAFE; }
.st-end { color: #6B7280; background: #F3F4F6; }
.c-name { display: block; font-size: 17px; font-weight: 600; color: #111827; }
.c-sub { display: block; font-size: 13px; color: #6B7280; margin-top: 5px; }
.c-foot {
  display: flex; justify-content: space-between; align-items: center;
  margin-top: 12px; padding-top: 10px; border-top: 1px dashed #E5E7EB;
}
.c-date { font-size: 12px; color: #9CA3AF; }
.c-stat { font-size: 12px; color: #6B7280; }
.c-stat .hl { color: #111827; font-weight: 600; }
.c-stat .money { color: #DC2626; }
.c-draft {
  position: absolute; right: -26px; top: 8px; transform: rotate(38deg);
  font-size: 10px; color: #92400E; background: #FDE68A; padding: 2px 30px;
}
.empty { text-align: center; color: #9CA3AF; font-size: 14px; padding: 60px 0; }
.pad-bottom { height: 30px; }
</style>
