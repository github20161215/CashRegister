<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <view class="topbar">
      <view class="back" @click="goBack">‹</view>
      <text class="title">{{ $t('waiter.transfer.title') }}</text>
      <text class="right-hint" @click="toggleMode">{{ mode === 'move' ? $t('waiter.transfer.toMerge') : $t('waiter.transfer.toMove') }}</text>
    </view>

    <view class="main">
      <!-- 左：当前桌台 -->
      <view class="left-col">
        <text class="sec-title">{{ $t('waiter.transfer.currentTable') }}</text>
        <view class="cur-card">
          <view class="row" style="justify-content: space-between;">
            <text class="cur-no">{{ tableNo }}</text>
            <view class="tag tag-blue">{{ $t('waiter.transfer.dining') }}</view>
          </view>
          <text class="cur-sub">{{ $t('waiter.transfer.currentMeta', { area, people }) }}</text>
          <view class="cur-row"><text class="cl">{{ $t('waiter.transfer.orderedAmount') }}</text><text class="cv">¥{{ money(amount) }}</text></view>
          <view class="cur-row"><text class="cl">{{ $t('waiter.transfer.duration') }}</text><text class="cv">{{ $t('waiter.common.minutes', { count: duration }) }}</text></view>
        </view>

        <text class="sec-title">{{ $t('waiter.transfer.instructions') }}</text>
        <view class="tip-card">
          <text class="tip-blue">{{ $t('waiter.transfer.moveTip') }}</text>
          <text class="tip-blue strong">{{ $t('waiter.transfer.mergeTip') }}</text>
        </view>

        <text class="sec-title">{{ $t('waiter.transfer.targetTable') }}</text>
        <view class="target-card" :class="{ none: !target }">
          <template v-if="target">
            <view class="row" style="justify-content: space-between;">
              <text class="tg-no">{{ $t('waiter.transfer.targetMeta', { table: target.tableNo, people: target.people }) }}</text>
              <view class="tag tag-green">{{ $t('waiter.transfer.free') }}</view>
            </view>
            <text class="tg-sub">{{ $t('waiter.transfer.capacity', { area: target.area, people: target.people }) }}</text>
          </template>
          <text v-else class="tg-none">{{ $t('waiter.transfer.chooseTarget') }}</text>
        </view>
      </view>

      <!-- 右：可选桌台 -->
      <view class="right-col">
        <view class="row" style="justify-content: space-between;">
          <text class="sec-title">{{ $t('waiter.transfer.availableTables') }}</text>
          <text class="hint">{{ $t('waiter.transfer.availableHint') }}</text>
        </view>
        <scroll-view scroll-y class="grid">
          <view class="grid-inner">
            <view v-for="t in freeTables" :key="t.id"
                  class="cell" :class="{ chosen: target && target.id === t.id }"
                  @click="choose(t)">
              <text class="cell-no">{{ t.tableNo }}</text>
              <text class="cell-sub">{{ $t('waiter.transfer.cellMeta', { people: t.people }) }}</text>
            </view>
          </view>
          <view v-if="!freeTables.length" class="empty"><text>{{ $t('waiter.transfer.none') }}</text></view>
        </scroll-view>
      </view>
    </view>

    <!-- 底部 -->
    <view class="footer">
      <text class="flow">{{ target ? $t(mode === 'move' ? 'waiter.transfer.flowMove' : 'waiter.transfer.flowMerge', { from: tableNo, to: target.tableNo }) : $t('waiter.transfer.flowNone', { from: tableNo }) }}</text>
      <view class="row" style="gap: 14px;">
        <view class="btn-ghost f-btn" @click="toggleMode"><text>{{ mode === 'move' ? $t('waiter.transfer.merge') : $t('waiter.transfer.move') }}</text></view>
        <view class="btn-primary f-btn" :class="{ disabled: !target || submitting }" @click="confirm">
          <text>{{ submitting ? $t('waiter.transfer.processing') : (mode === 'move' ? $t('waiter.transfer.confirmMove') : $t('waiter.transfer.confirmMerge')) }}</text>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { table } from '@/api/index.js'
import { formatMoney } from '@/utils/money.js'

export default {
  data() {
    return {
      tableId: 0, tableNo: '', orderId: 0,
      area: '', people: 1, amount: 0, duration: 0,
      mode: 'move',       // move=换台 merge=并台
      target: null,
      allTables: [],
      submitting: false
    }
  },
  computed: {
    freeTables() {
      return this.allTables.filter(t =>
        t.state === 'idle' && t.id !== this.tableId && t.tableNo !== '0000')
    }
  },
  onLoad(options) {
    this.tableId = parseInt(options.tableId) || 0
    this.tableNo = options.tableNo || ''
    this.orderId = parseInt(options.orderId) || 0
    this.area = decodeURIComponent(options.area || '')
    this.people = parseInt(options.people) || 1
    this.amount = parseFloat(options.amount) || 0
    this.duration = parseInt(options.duration) || 0
    this.loadTables()
  },
  methods: {
    money: formatMoney,
    async loadTables() {
      try {
        const res = await table.list()
        if (res && res.success) this.allTables = (res.data && res.data.list) || []
      } catch (e) { console.error(e) }
    },
    choose(t) { this.target = t },
    toggleMode() {
      this.mode = this.mode === 'move' ? 'merge' : 'move'
    },
    goBack() { uni.navigateBack() },
    confirm() {
      if (!this.target || this.submitting) return
      const verb = this.mode === 'move' ? this.$t('waiter.transfer.move') : this.$t('waiter.transfer.merge')
      uni.showModal({
        title: verb,
        content: this.$t('waiter.transfer.confirmContent', { from: this.tableNo, action: verb, to: this.target.tableNo }),
        success: async (res) => {
          if (!res.confirm) return
          this.submitting = true
          try {
            const api = this.mode === 'move' ? table.move : table.merge
            const r = await api({ fromId: this.tableId, toId: this.target.id })
            this.submitting = false
            if (r.success) {
              uni.showToast({ title: r.message || this.$t('waiter.transfer.success', { action: verb }), icon: 'success' })
              setTimeout(() => uni.navigateBack({ delta: 2 }), 900)
            } else {
              uni.showToast({ title: r.message || this.$t('waiter.transfer.failed', { action: verb }), icon: 'none' })
            }
          } catch (e) { this.submitting = false }
        }
      })
    }
  }
}
</script>

<style scoped>
.page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #F4F6FA; }
.topbar { background: #fff; padding: 12px 20px; display: flex; align-items: center; gap: 14px; }
.back {
  width: 34px; height: 34px; border-radius: 50%;
  background: #F4F6FA; color: #475569;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; font-weight: 600;
}
.title { font-size: 18px; font-weight: 700; }
.right-hint { margin-left: auto; font-size: 14px; color: #2563EB; }

.main { flex: 1; display: flex; gap: 14px; padding: 14px 20px; overflow: hidden; }
.left-col { width: 320px; flex: none; display: flex; flex-direction: column; overflow-y: auto; }
.sec-title { font-size: 15px; font-weight: 700; color: #111827; margin: 6px 0 10px; }
.cur-card { background: #fff; border-radius: 14px; padding: 18px; }
.cur-no { font-size: 26px; font-weight: 700; color: #2563EB; }
.cur-sub { font-size: 13px; color: #8A94A6; margin-top: 6px; }
.cur-row { display: flex; justify-content: space-between; margin-top: 12px; }
.cl { font-size: 13px; color: #8A94A6; }
.cv { font-size: 14px; font-weight: 600; color: #1F2937; }

.tip-card { background: #EFF5FF; border-radius: 12px; padding: 14px 16px; }
.tip-blue { font-size: 13px; color: #1E50A0; line-height: 1.7; }
.tip-blue.strong { font-weight: 700; margin-top: 8px; }

.target-card { background: #fff; border-radius: 14px; padding: 18px; min-height: 96px; }
.target-card.none { border: 1.5px dashed #D9E1EC; display: flex; align-items: center; justify-content: center; }
.tg-no { font-size: 19px; font-weight: 700; color: #111827; }
.tg-sub { font-size: 13px; color: #8A94A6; margin-top: 6px; }
.tg-none { font-size: 14px; color: #B0BAC9; }

.right-col { flex: 1; background: #fff; border-radius: 14px; padding: 16px; display: flex; flex-direction: column; overflow: hidden; }
.hint { font-size: 12px; color: #B0BAC9; }
.grid { flex: 1; margin-top: 10px; }
.grid-inner { display: flex; flex-wrap: wrap; gap: 12px; }
.cell {
  width: calc(20% - 10px); min-height: 76px;
  border: 1.5px solid #E1E6EF; border-radius: 12px;
  display: flex; flex-direction: column; align-items: center; justify-content: center;
  box-sizing: border-box;
}
.cell.chosen { border-color: #2563EB; background: #EFF5FF; }
.cell-no { font-size: 17px; font-weight: 700; color: #111827; }
.cell-sub { font-size: 12px; color: #8A94A6; margin-top: 4px; }
.empty { padding: 50px 0; text-align: center; color: #8A94A6; font-size: 14px; }

.footer { background: #fff; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; }
.flow { font-size: 13px; color: #64748B; }
.f-btn { padding: 13px 34px; }
.btn-primary.disabled { opacity: 0.55; }
</style>
