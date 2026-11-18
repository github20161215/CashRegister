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

    <!-- B5-14：预约详情 / 预约开台 / 取消预约 / 返回 -->
    <view v-if="resvModal" class="modal-mask" @click.self="closeReservation">
      <view class="resv-modal">
        <view class="resv-head">
          <text class="resv-title">{{ $t('waiter.tables.reservationDetailTitle') }}</text>
          <text class="resv-close" @click="closeReservation">×</text>
        </view>
        <view class="resv-grid">
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationNo') }}</text><text class="rv">{{ resvModal.depositNo || '—' }}</text></view>
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationCustomer') }}</text><text class="rv">{{ resvModal.customerName || '—' }}</text></view>
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationPhone') }}</text><text class="rv">{{ resvModal.phoneMasked || '—' }}</text></view>
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationGuests') }}</text><text class="rv">{{ $t('waiter.common.people', { count: resvModal.guestCount }) }}</text></view>
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationTime') }}</text><text class="rv">{{ reservationTimeText }}</text></view>
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationTable') }}</text><text class="rv">{{ resvModal.area }} · {{ resvModal.tableNo }}</text></view>
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationDeposit') }}</text><text class="rv">¥{{ money(resvModal.depositAmount) }}</text></view>
          <view class="resv-item"><text class="rl">{{ $t('waiter.tables.reservationStatus') }}</text><text class="rv">{{ reservationStatusText }}</text></view>
        </view>

        <view v-if="resvAction === 'cancel' && resvModal.depositAmount > 0" class="dest-box">
          <text class="dest-title">{{ $t('waiter.tables.reservationDepositDest') }}</text>
          <text class="dest-hint">{{ $t('waiter.tables.reservationCancelHint') }}</text>
          <view class="dest-list">
            <view v-for="d in depositDestOptions" :key="d.key" class="dest-opt"
                  :class="{ active: depositDest === d.key }" @click="depositDest = d.key">{{ d.label }}</view>
          </view>
        </view>
        <view v-if="resvAction === 'detail'" class="resv-note">{{ $t('waiter.tables.reservationGuestInherited') }}</view>

        <view class="resv-actions">
          <view v-if="resvAction === 'detail' && resvModal.canOpen" class="rbtn primary" @click="openReservation">{{ $t('waiter.tables.reservationOpen') }}</view>
          <view v-if="resvAction === 'detail' && resvModal.canCancel" class="rbtn danger" @click="startCancelReservation">{{ $t('waiter.tables.reservationCancel') }}</view>
          <view v-if="resvAction === 'cancel'" class="rbtn danger"
                :class="{ disabled: resvModal.depositAmount > 0 && !depositDest }" @click="confirmCancel">{{ $t('waiter.tables.reservationCancel') }}</view>
          <view class="rbtn" @click="closeReservation">{{ $t('waiter.tables.reservationReturn') }}</view>
        </view>
      </view>
    </view>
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
      timer: null,
      resvModal: null,
      resvAction: 'detail',
      depositDest: '',
      pendingKey: '',
      pendingKind: ''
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
    },
    reservationTimeText() {
      const r = this.resvModal || {}
      const date = r.bookDate || String(r.startAt || '').slice(0, 10)
      const time = r.bookTime || String(r.startAt || '').slice(11, 16)
      return [date, time].filter(Boolean).join(' ') || '—'
    },
    reservationStatusText() {
      const r = this.resvModal || {}
      const map = {
        pending: 'statusPending',
        verified: 'statusVerified',
        canceled: 'statusCancelled',
        expired: 'statusExpired'
      }
      const key = map[r.statusCode]
      return key ? this.$t('waiter.tables.' + key) : (r.status || '—')
    },
    depositDestOptions() {
      const list = [
        { key: '原路退回', nameKey: 'depositDestOriginal' },
        { key: '转门店储值', nameKey: 'depositDestStore' },
        { key: '违约金没收', nameKey: 'depositDestForfeit' }
      ]
      return list.map(d => ({ key: d.key, label: this.$t('waiter.tables.' + d.nameKey) }))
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
    /** 同一用户动作复用同一 clientActionId；网络重试由后端返回首次结果 */
    keyFor(kind) {
      if (this.pendingKind !== kind || !this.pendingKey) {
        this.pendingKind = kind
        this.pendingKey = 'waiter_' + Date.now().toString(36) + '_' + Math.random().toString(16).slice(2, 10)
      }
      return this.pendingKey
    },
    clearKey() {
      this.pendingKey = ''
      this.pendingKind = ''
    },
    navigateToOrdering(t, data, fallbackPeople) {
      const d = data || {}
      const tId = d.tableId || t.id
      const tNo = d.tableNo || t.tableNo
      const area = d.area || t.area
      const people = d.people || fallbackPeople || t.people
      const orderId = d.orderId || 0
      uni.navigateTo({
        url: `/pages/waiter/ordering/ordering?tableId=${tId}&tableNo=${encodeURIComponent(tNo)}&orderId=${orderId}&area=${encodeURIComponent(area)}&people=${people}`
      })
    },
    async openIdleTable(t, people) {
      const kind = 'open:' + t.id
      try {
        const r = await table.open({
          tableId: t.id, mode: 'walkin', people, clientActionId: this.keyFor(kind)
        })
        if (r && r.success) {
          this.clearKey()
          this.navigateToOrdering(t, r.data, people)
          return
        }
        if (r && r.data && r.data.requiresChoice) {
          // 空闲桌仍有未占桌的预约（查询兜底命中）→ 切到预约详情三选一。
          this.clearKey()
          await this.loadReservation(t)
          return
        }
        uni.showToast({ title: (r && r.message) || this.$t('waiter.tables.openFailed'), icon: 'none' })
      } catch (e) { /* toast 由请求层处理 */ }
    },
    async loadReservation(t) {
      try {
        const r = await table.reservationDetail({
          reservationId: t.reservationId || 0, tableId: t.id
        })
        if (r && r.success && r.data) {
          this.resvModal = r.data
          this.resvAction = 'detail'
          this.depositDest = ''
        } else {
          uni.showToast({ title: (r && r.message) || this.$t('waiter.tables.reservationLoadFailed'), icon: 'none' })
        }
      } catch (e) { /* toast 由请求层处理 */ }
    },
    closeReservation() {
      // 返回只关闭弹层，不发起任何写操作。
      this.resvModal = null
      this.resvAction = 'detail'
      this.depositDest = ''
    },
    async openReservation() {
      const m = this.resvModal
      if (!m) return
      if (!m.canOpen) {
        uni.showToast({ title: this.$t('waiter.tables.reservationNoLongerValid'), icon: 'none' })
        return
      }
      const kind = 'resvopen:' + m.tableId
      const openData = {
        tableId: m.tableId, mode: 'reservation',
        clientActionId: this.keyFor(kind)
      }
      // 预约人数为 0 时由后端沿用桌台人数；显式 0 会被 1-99 校验拒绝。
      if (Number(m.guestCount) > 0) openData.people = Number(m.guestCount)
      try {
        const r = await table.open(openData)
        if (r && r.success) {
          this.clearKey()
          this.closeReservation()
          uni.showToast({ title: this.$t('waiter.tables.reservationOpenSuccess'), icon: 'success' })
          this.navigateToOrdering(m, r.data, m.guestCount)
          this.load()
        } else {
          uni.showToast({ title: (r && r.message) || this.$t('waiter.tables.openFailed'), icon: 'none' })
          if (r && r.data && r.data.requiresChoice) await this.loadReservation(m)
        }
      } catch (e) { /* toast 由请求层处理 */ }
    },
    startCancelReservation() {
      const m = this.resvModal
      if (!m) return
      if (!m.canCancel) {
        uni.showToast({ title: this.$t('waiter.tables.reservationNoLongerValid'), icon: 'none' })
        return
      }
      if (m.depositAmount > 0) {
        // 有订金必须先选去向，不能静默取消。
        this.resvAction = 'cancel'
        this.depositDest = ''
        return
      }
      uni.showModal({
        title: this.$t('waiter.tables.reservationCancelTitle'),
        content: this.$t('waiter.tables.reservationCancelConfirm'),
        success: async (res) => {
          if (res.confirm) await this.cancelReservation('')
        }
      })
    },
    async confirmCancel() {
      const m = this.resvModal
      if (!m) return
      if (m.depositAmount > 0 && !this.depositDest) {
        uni.showToast({ title: this.$t('waiter.tables.reservationDepositRequired'), icon: 'none' })
        return
      }
      const dest = m.depositAmount > 0 ? this.depositDest : ''
      uni.showModal({
        title: this.$t('waiter.tables.reservationCancelTitle'),
        content: this.$t('waiter.tables.reservationCancelConfirm'),
        success: async (res) => {
          if (res.confirm) await this.cancelReservation(dest)
        }
      })
    },
    async cancelReservation(depositDest) {
      const m = this.resvModal
      if (!m) return
      const kind = 'cancel:' + m.id
      try {
        const r = await table.open({
          tableId: m.tableId,
          mode: 'cancel',
          depositDest: depositDest || '',
          cancelReason: this.$t('waiter.tables.reservationCancel'),
          clientActionId: this.keyFor(kind)
        })
        if (r && r.success) {
          this.clearKey()
          this.closeReservation()
          uni.showToast({ title: this.$t('waiter.tables.reservationCancelSuccess'), icon: 'success' })
          this.load()
        } else {
          uni.showToast({ title: (r && r.message) || this.$t('waiter.tables.reservationCancelFailed'), icon: 'none' })
        }
      } catch (e) { /* toast 由请求层处理 */ }
    },
    async handleTableClick(t) {
      if (t.state === 'idle') {
        // 开台：输入 1-99 的整数人数
        uni.showModal({
          title: this.$t('waiter.tables.openTitle', { table: t.tableNo }),
          editable: true,
          content: String(t.people || 4),
          placeholderText: this.$t('waiter.tables.enterPeople'),
          success: async (res) => {
            if (!res.confirm) return
            const people = Number(String(res.content || '').trim())
            if (!Number.isInteger(people) || people < 1 || people > 99) {
              uni.showToast({ title: this.$t('waiter.tables.peopleRange'), icon: 'none' })
              return
            }
            await this.openIdleTable(t, people)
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
        await this.loadReservation(t)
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

/* B5-14 预约详情弹层 */
.modal-mask {
  position: fixed; inset: 0; z-index: 50;
  background: rgba(15, 23, 42, .45);
  display: flex; align-items: center; justify-content: center;
}
.resv-modal {
  width: 560px; max-width: calc(100vw - 48px);
  max-height: calc(100vh - 64px); overflow-y: auto;
  background: #fff; border-radius: 16px; padding: 20px 22px;
  box-shadow: 0 20px 60px rgba(15, 23, 42, .25);
}
.resv-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; }
.resv-title { font-size: 18px; font-weight: 700; color: #111827; }
.resv-close { font-size: 22px; color: #94A3B8; padding: 0 4px; }
.resv-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 18px; }
.resv-item { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; padding: 8px 0; border-bottom: 1px dashed #E2E8F0; }
.resv-item .rl { font-size: 13px; color: #64748B; }
.resv-item .rv { font-size: 14px; color: #111827; font-weight: 600; text-align: right; }
.resv-note { margin-top: 12px; font-size: 12px; color: #7C3AED; background: #FAF5FF; border-radius: 8px; padding: 9px 12px; }
.dest-box { margin-top: 14px; background: #FFF7ED; border: 1px solid #FED7AA; border-radius: 10px; padding: 12px; }
.dest-title { font-size: 14px; font-weight: 700; color: #9A3412; }
.dest-hint { display: block; font-size: 12px; color: #C2410C; margin-top: 4px; }
.dest-list { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.dest-opt { padding: 7px 12px; border-radius: 8px; background: #fff; border: 1px solid #FDBA74; font-size: 13px; color: #9A3412; }
.dest-opt.active { background: #EA580C; border-color: #EA580C; color: #fff; }
.resv-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px; flex-wrap: wrap; }
.rbtn { padding: 9px 16px; border-radius: 9px; background: #F1F5F9; color: #334155; font-size: 14px; font-weight: 600; }
.rbtn.primary { background: #2563EB; color: #fff; }
.rbtn.danger { background: #FEF2F2; color: #B91C1C; }
.rbtn.disabled { opacity: .45; }
</style>
