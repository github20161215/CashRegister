<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <!-- 顶栏 -->
    <view class="topbar">
      <view class="row">
        <view class="avatar" :style="{ background: avatarColor }">{{ user.name ? user.name[0] : '?' }}</view>
        <view class="col">
          <text class="hello">{{ $t('waiter.tables.hello', { name: user.name, greeting }) }}</text>
          <text class="sub">{{ $t('waiter.tables.syncedWithCashier', { shop: shopName }) }}</text>
        </view>
      </view>
      <view class="row right-tools">
        <view class="sync-tag"><view class="sync-dot"></view><text>{{ $t('waiter.common.synced') }}</text></view>
        <text class="clock">{{ clock }}</text>
        <view class="bell" @click="handleRefresh">🔔</view>
      </view>
    </view>

    <!-- 区域 tabs + 搜桌号 -->
    <view class="filter-bar">
      <scroll-view scroll-x class="area-scroll">
        <view class="area-row">
          <view class="area-tab" :class="{ active: currentArea === '' }" @click="selectArea('')">
            <text>{{ $t('waiter.tables.all') }}</text><text class="cnt">{{ totalCnt }}</text>
          </view>
          <view class="area-tab" v-for="(a, i) in areas" :key="i"
                :class="{ active: currentArea === a }" @click="selectArea(a)">
            <text>{{ a }}</text><text class="cnt">{{ areaCount(a) }}</text>
          </view>
        </view>
      </scroll-view>
      <view class="search-box">
        <text class="search-ico">🔍</text>
        <input class="search-input" v-model="keyword" :placeholder="$t('waiter.tables.searchTable')" />
      </view>
    </view>

    <!-- 桌台网格 -->
    <scroll-view scroll-y class="grid-scroll">
      <view class="grid">
        <view v-for="t in filteredTables" :key="t.id"
              class="tcard"
              :class="stateClass(t.state)"
              @click="handleTableClick(t)">
          <view class="tc-head">
            <text class="tc-no">{{ t.tableNo }}</text>
            <view v-if="t.state === 'dining'" class="tag tag-blue">{{ $t('waiter.tables.dining') }}</view>
            <view v-else-if="t.state === 'cleaning'" class="tag tag-orange">{{ $t('waiter.tables.cleaning') }}</view>
            <view v-else-if="t.state === 'reserved'" class="tag tag-purple">{{ $t('waiter.tables.reserved') }}</view>
            <view v-else-if="t.state === 'hold'" class="tag tag-gray">{{ $t('waiter.tables.hold') }}</view>
          </view>
          <text class="tc-sub">{{ tableSub(t) }}</text>
          <text v-if="t.state === 'dining'" class="tc-amount">¥{{ money(t.amount) }}</text>
          <text v-else-if="t.state === 'reserved'" class="tc-resv">{{ t.reservedTime }} · {{ t.customerName || $t('waiter.tables.reservationFallback') }}</text>
        </view>
      </view>
      <view v-if="!filteredTables.length" class="empty"><text>{{ $t('waiter.tables.noMatches') }}</text></view>
    </scroll-view>
  </view>
</template>

<script>
import { table } from '@/api/index.js'
import storage from '@/utils/storage.js'
import { formatMoney } from '@/utils/money.js'

export default {
  data() {
    return {
      user: {},
      shopName: '',
      clock: '',
      areas: [],
      tables: [],
      summary: {},
      currentArea: '',
      keyword: '',
      timer: null
    }
  },
  computed: {
    greeting() {
      const h = new Date().getHours()
      if (h < 11) return this.$t('waiter.tables.morning')
      if (h < 14) return this.$t('waiter.tables.noon')
      if (h < 18) return this.$t('waiter.tables.afternoon')
      return this.$t('waiter.tables.evening')
    },
    avatarColor() {
      const colors = ['#2563EB', '#0D9488', '#EA580C', '#7C3AED']
      const i = (this.user.name || '?').charCodeAt(0) % colors.length
      return colors[i]
    },
    totalCnt() {
      return this.tables.filter(t => t.state !== 'disabled').length
    },
    filteredTables() {
      let list = this.tables.filter(t => t.state !== 'disabled')
      if (this.currentArea) list = list.filter(t => t.area === this.currentArea)
      const kw = this.keyword.trim().toUpperCase()
      if (kw) list = list.filter(t => t.tableNo.toUpperCase().indexOf(kw) > -1)
      return list
    }
  },
  onLoad() {
    this.user = storage.user.get() || {}
    this.shopName = uni.getStorageSync('shop_name') || this.$t('waiter.common.shop')
    this.load()
    this.clock = this.nowText()
    this.timer = setInterval(() => { this.clock = this.nowText() }, 30000)
  },
  onUnload() { if (this.timer) clearInterval(this.timer) },
  onShow() { if (this.tables.length) this.load() },
  methods: {
    money: formatMoney,
    nowText() {
      const d = new Date()
      return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')
    },
    async load() {
      try {
        const res = await table.list()
        if (res && res.success) {
          const d = res.data || {}
          this.areas = d.areas || []
          this.tables = d.list || []
          this.summary = d.summary || {}
          const staff = d.staff || []
          const me = staff.find(s => s.employeeNo === this.user.employeeNo)
          if (me && !this.user.role) storage.user.set(Object.assign({}, this.user, { role: me.role }))
        }
      } catch (e) { console.error(e) }
    },
    handleRefresh() {
      this.load()
      uni.showToast({ title: this.$t('waiter.tables.refreshed'), icon: 'success' })
    },
    areaCount(a) {
      return this.tables.filter(t => t.area === a && t.state !== 'disabled').length
    },
    selectArea(a) { this.currentArea = a },
    stateClass(state) {
      return { idle: 'is-idle', dining: 'is-dining', cleaning: 'is-cleaning', reserved: 'is-reserved', hold: 'is-hold' }[state] || 'is-idle'
    },
    tableSub(t) {
      if (t.state === 'dining') {
        const min = t.duration || 0
        return this.$t('waiter.tables.diningMeta', { people: t.people, minutes: min })
      }
      if (t.state === 'cleaning') return this.$t('waiter.tables.cleaningMeta', { people: t.people })
      if (t.state === 'reserved') return this.$t('waiter.tables.reservedMeta', { people: t.people })
      return this.$t('waiter.tables.idleMeta', { people: t.people })
    },
    handleTableClick(t) {
      if (t.state === 'idle') {
        // 开台：输入人数
        uni.showModal({
          title: this.$t('waiter.tables.openTitle', { table: t.tableNo }),
          editable: true,
          content: String(t.people || 4),
          placeholderText: this.$t('waiter.tables.enterPeople'),
          success: async (res) => {
            if (!res.confirm) return
            const people = parseInt(res.content) || t.people || 4
            try {
              const r = await table.open({ tableId: t.id, people })
              if (r.success) {
                uni.navigateTo({
                  url: `/pages/waiter/ordering/ordering?tableId=${t.id}&tableNo=${t.tableNo}&orderId=${(r.data && r.data.orderId) || 0}&area=${encodeURIComponent(t.area)}&people=${people}`
                })
              } else {
                uni.showToast({ title: r.message || this.$t('waiter.tables.openFailed'), icon: 'none' })
              }
            } catch (e) { /* toast 由请求层处理 */ }
          }
        })
      } else if (t.state === 'dining' || t.state === 'hold') {
        uni.navigateTo({
          url: `/pages/waiter/ordering/ordering?tableId=${t.id}&tableNo=${t.tableNo}&orderId=${t.orderId || 0}&area=${encodeURIComponent(t.area)}&people=${t.people}`
        })
      } else if (t.state === 'cleaning') {
        uni.showModal({
          title: this.$t('waiter.tables.cleanTitle'),
          content: this.$t('waiter.tables.cleanConfirm', { table: t.tableNo }),
          success: async (res) => {
            if (!res.confirm) return
            const r = await table.clean({ tableId: t.id })
            if (r.success) { uni.showToast({ title: this.$t('waiter.tables.cleaned'), icon: 'success' }); this.load() }
          }
        })
      } else if (t.state === 'reserved') {
        uni.showToast({ title: this.$t('waiter.tables.reservedAtCashier'), icon: 'none' })
      }
    }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; }

.topbar {
  background: #fff; padding: 14px 24px;
  display: flex; align-items: center; justify-content: space-between;
}
.avatar {
  width: 42px; height: 42px; border-radius: 12px;
  color: #fff; font-size: 18px; font-weight: 700;
  display: flex; align-items: center; justify-content: center;
}
.col { display: flex; flex-direction: column; margin-left: 12px; }
.hello { font-size: 17px; font-weight: 700; color: #111827; }
.sub { font-size: 12px; color: #8A94A6; margin-top: 2px; }
.right-tools { gap: 16px; }
.sync-tag { display: flex; align-items: center; gap: 6px; font-size: 13px; color: #0D9488; }
.sync-dot { width: 8px; height: 8px; border-radius: 50%; background: #10B981; }
.clock { font-size: 15px; color: #475569; font-weight: 600; }
.bell { font-size: 18px; }

.filter-bar {
  display: flex; align-items: center; padding: 12px 24px; gap: 16px;
}
.area-scroll { flex: 1; white-space: nowrap; }
.area-row { display: flex; gap: 10px; }
.area-tab {
  display: inline-flex; align-items: center; gap: 6px;
  background: #fff; border-radius: 18px; padding: 8px 16px;
  font-size: 14px; color: #475569;
  border: 1.5px solid transparent;
}
.area-tab.active { background: #2563EB; color: #fff; }
.area-tab .cnt { font-size: 12px; opacity: 0.8; }
.search-box {
  display: flex; align-items: center; background: #fff;
  border-radius: 18px; padding: 8px 14px; width: 200px;
}
.search-ico { font-size: 13px; margin-right: 8px; }
.search-input { flex: 1; font-size: 14px; }

.grid-scroll { flex: 1; padding: 4px 24px 24px; box-sizing: border-box; }
.grid { display: flex; flex-wrap: wrap; gap: 14px; }
.tcard {
  width: calc(16.66% - 12px);
  min-height: 96px;
  background: #fff; border-radius: 14px; padding: 14px;
  box-sizing: border-box;
  display: flex; flex-direction: column;
  border: 1.5px solid transparent;
}
.tcard.is-idle { background: #fff; }
.tcard.is-dining { background: #EFF5FF; border-color: #BFDBFE; }
.tcard.is-cleaning { background: #FFF7ED; border-color: #FED7AA; }
.tcard.is-reserved { background: #FAF5FF; border-color: #E9D5FF; }
.tcard.is-hold { background: #F8FAFC; border-color: #E2E8F0; }
.tc-head { display: flex; align-items: center; justify-content: space-between; }
.tc-no { font-size: 19px; font-weight: 700; color: #111827; }
.tc-sub { font-size: 12px; color: #8A94A6; margin-top: 8px; }
.tc-amount { font-size: 15px; font-weight: 700; color: #2563EB; margin-top: 6px; }
.tc-resv { font-size: 12px; color: #7C3AED; margin-top: 6px; }
.empty { padding: 80px 0; text-align: center; color: #8A94A6; font-size: 14px; }
</style>
