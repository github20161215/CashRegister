<template>
  <view class="work-page">
    <!-- 顶部栏 -->
    <view class="topbar">
      <view class="tb-left">
        <view class="tb-logo">🖥 {{ $t('kds.work.brand') }}</view>
        <view class="tb-tabs">
          <view class="tb-tab" v-for="t in visibleTabs" :key="t.key"
            :class="{ on: tab === t.key }" @click="switchTab(t.key)">
            <text>{{ $t('kds.work.' + t.nameKey) }}</text>
            <text class="tb-badge" :class="{ on: tab === t.key }">{{ tabCounts[t.countKey] || 0 }}</text>
          </view>
        </view>
      </view>
      <view class="tb-right">
        <text class="tb-conn" :class="{ ok: connected }">● {{ connected ? $t('kds.work.connectedToCashier') : $t('kds.work.connectionLost') }}</text>
        <text class="tb-dev">{{ deviceName }}</text>
        <text class="tb-clock">{{ clock }}</text>
        <text class="tb-gear" @click="goSettings">⚙</text>
        <text class="tb-exit" @click="logout">⏻ {{ $t('kds.work.exit') }}</text>
      </view>
    </view>

    <!-- 筛选行 -->
    <view class="filterbar">
      <view class="search-wrap">
        <text class="s-ico">🔍</text>
        <input class="s-input" v-model="keyword" :placeholder="$t('kds.work.searchPlaceholder')" placeholder-class="ph" />
      </view>
      <view class="chips">
        <view class="chip" :class="{ on: filter === 'all' }" @click="filter = 'all'">
          <text>{{ $t('kds.work.all') }} {{ filterCounts.all }}</text>
        </view>
        <view class="chip" :class="{ on: filter === 'call' }" @click="filter = 'call'">
          <text>{{ $t('kds.work.call') }} {{ filterCounts.call }}</text>
        </view>
        <view class="chip" :class="{ on: filter === 'cook' }" @click="filter = 'cook'">
          <text>{{ $t('kds.work.start') }} {{ filterCounts.cookFlag }}</text>
        </view>
        <view class="chip" :class="{ on: filter === 'rush' }" @click="filter = 'rush'">
          <text>{{ $t('kds.work.rush') }} {{ filterCounts.rush }}</text>
        </view>
        <view class="chip" :class="{ on: filter === 'pack' }" @click="filter = 'pack'">
          <text>{{ $t('kds.work.pack') }} {{ filterCounts.pack }}</text>
        </view>
      </view>
      <view class="bulk-print" v-if="tab !== 'done' && filteredCards.length"
        :class="{ busy: printing }" @click="printBatch">
        <text class="bp-ico">🖨</text>
        <text>{{ printing ? $t('kds.work.printing') : $t('kds.work.batchPrintCount', { count: filteredCards.length }) }}</text>
      </view>
      <view class="sort-wrap" @click="toggleSort">
        <text>{{ sortBy === 'time' ? $t('kds.work.sortByTime') : $t('kds.work.sortByTable') }} ↓</text>
      </view>
    </view>

    <!-- 已筛选提示 -->
    <view class="filter-notice" v-if="filter !== 'all'">
      <view class="fn-ico">🔔</view>
      <view class="fn-main">
        <view class="fn-title">{{ $t('kds.work.filteredTitle', { filter: filterName }) }}</view>
        <view class="fn-sub">{{ $t('kds.work.filteredSummary', { count: filteredCards.length, filter: filterName }) }}</view>
      </view>
    </view>

    <!-- 卡片网格 -->
    <scroll-view class="grid-scroll" scroll-y>
      <view class="grid">
        <view class="card" v-for="c in shownCards" :key="c.key"
          :class="[c.level, { done: c.isDone, returned: c.fullyReturned }]" @click="onCardTap(c)">
          <view class="level-bar" v-if="!c.isDone"></view>
          <view class="cd-top">
            <text class="cd-name">{{ c.name }}</text>
            <text class="cd-qty">×{{ c.qty }}</text>
          </view>
          <view class="cd-mid">
            <text class="cd-table">{{ c.tableNo || '—' }}</text>
            <text class="cd-type">{{ orderTypeLabel(c.orderType) }}</text>
            <text class="cd-wait" :class="c.level" v-if="c.isDone">{{ c.doneText }}</text>
            <text class="cd-wait" :class="c.level" v-else>{{ c.waitText }}</text>
          </view>
          <!-- 超时提示：显示已超时多久 / 距超时还有多久 -->
          <view class="cd-over" v-if="!c.isDone && c.overText" :class="c.level">
            <text class="co-ico">⏰</text>
            <text>{{ c.overText }}</text>
          </view>
          <view class="cd-tags" v-if="c.tags.length">
            <text class="cd-tag" v-for="(tg, i) in c.tags" :key="i">{{ tg }}</text>
          </view>
          <view class="cd-note" v-if="c.note">{{ $t('kds.work.notePrefix') }}{{ c.note }}</view>
          <!-- 底栏：整块与划菜隔离，点这里不会触发划菜 -->
          <view class="cd-bottom" @click.stop>
            <view class="cd-flags">
              <text class="flag call" v-if="c.callFlag">{{ $t('kds.work.call') }}</text>
              <text class="flag cook" v-if="c.cookFlag">{{ $t('kds.work.start') }}</text>
              <text class="flag rush" v-if="c.rushFlag">{{ $t('kds.work.rush') }}</text>
              <text class="flag pack" v-if="c.packed">{{ $t('kds.work.pack') }}</text>
              <text class="flag ret" v-if="c.returnQty > 0">{{ $t('kds.work.returnedQty', { count: c.returnQty }) }}</text>
              <text class="flag printed" v-if="isPrinted(c)">{{ $t('kds.work.printed') }}</text>
            </view>
            <view class="cd-actions">
              <text class="cd-print" v-if="!c.isDone" @click.stop="printCard(c)">🖨 {{ $t('kds.work.print') }}</text>
              <text class="cd-detail" @click.stop="openDetail(c)">{{ $t('kds.work.detail') }} ›</text>
              <text class="cd-batch" v-if="!c.isDone && batchMode !== 'none' && c.qty > 1" @click.stop="openBatch(c)">{{ $t('kds.work.changeQty') }}</text>
              <text class="cd-restore" v-if="c.isDone" @click.stop="restoreCard(c)">{{ $t('kds.work.restore') }}</text>
            </view>
          </view>
        </view>
      </view>
      <view class="empty" v-if="!shownCards.length">
        <view class="empty-ico">🍽</view>
        <view class="empty-text">{{ tab === 'done' ? $t('kds.work.emptyDone') : $t('kds.work.emptyPending') }}</view>
      </view>
    </scroll-view>

    <!-- 撤销浮窗 -->
    <view class="undo-toast" v-if="undoInfo">
      <view class="undo-ico">✓</view>
      <view class="undo-main">
        <view class="undo-title">{{ $t('kds.work.undoTitle', { name: undoInfo.name, qty: undoInfo.qty, state: undoInfo.stateText }) }}</view>
      </view>
      <view class="undo-btn" @click="doUndo">↩ {{ $t('kds.work.undo') }}</view>
    </view>

    <!-- 详情弹窗 -->
    <view class="kds-mask" v-if="detail" @click="detail = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">📄 {{ $t('kds.work.detailTitle', { name: detail.name }) }}</view>
        <view class="dt-stats">
          <view class="dt-stat"><view class="ds-label">{{ $t('kds.work.table') }}</view><view class="ds-val">{{ detail.tableNo || '—' }}</view></view>
          <view class="dt-stat"><view class="ds-label">{{ $t('kds.work.orderTime') }}</view><view class="ds-val">{{ detail.orderTimeText }}</view></view>
          <view class="dt-stat"><view class="ds-label">{{ $t('kds.work.waited') }}</view><view class="ds-val hl">{{ detail.waitMin }}:{{ waitSecText }}</view></view>
          <view class="dt-stat"><view class="ds-label">{{ tabName }}</view><view class="ds-val blue">×{{ detail.qty }}</view></view>
        </view>
        <view class="dt-sec" v-if="detailSpecList.length"><view class="dt-label">{{ $t('kds.work.specification') }}</view>
          <view class="dt-tags"><text class="cd-tag on" v-for="(x, i) in detailSpecList" :key="i">{{ x }}</text></view>
        </view>
        <view class="dt-sec" v-if="detailAddonList.length"><view class="dt-label">{{ $t('kds.work.addons') }}</view>
          <view class="dt-tags"><text class="cd-tag addon" v-for="(x, i) in detailAddonList" :key="i">{{ x }}</text></view>
        </view>
        <view class="dt-sec" v-if="detailTasteList.length"><view class="dt-label">{{ $t('kds.work.preparation') }}</view>
          <view class="dt-tags"><text class="cd-tag on" v-for="(x, i) in detailTasteList" :key="i">{{ x }}</text></view>
        </view>
        <view class="dt-sec" v-if="detail.itemNote"><view class="dt-label">{{ $t('kds.work.itemNote') }}</view>
          <view class="dt-note">{{ detail.itemNote }}</view>
        </view>
        <view class="dt-sec" v-if="detail.orderRemark"><view class="dt-label">{{ $t('kds.work.orderNote') }}</view>
          <view class="dt-note">{{ detail.orderRemark }}</view>
        </view>
        <view class="dt-tip" v-if="!detail.isDone">
          <text class="et-ico">ℹ️</text>
          <text>{{ $t('kds.work.itemStatusTip', { status: tabName, qty: detail.qty }) }}</text>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="detail = null">{{ $t('kds.work.close') }}</button>
          <button class="kds-btn kds-btn-print" @click="printFromDetail">🖨 {{ tab === 'done' ? $t('kds.work.printTicket') : $t('kds.work.printStageTicket', { stage: stageCn }) }}</button>
          <button class="kds-btn kds-btn-primary" v-if="!detail.isDone" @click="prepFromDetail">✓ {{ $t('kds.work.processAll', { qty: detail.qty }) }}</button>
        </view>
      </view>
    </view>

    <!-- 分批划菜弹窗 -->
    <view class="kds-mask" v-if="batch" @click="batch = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">👆 {{ $t('kds.work.batchTitle', { name: batch.name }) }}</view>
        <view class="bt-stats">
          <view class="dt-stat"><view class="ds-label">{{ $t('kds.work.table') }}</view><view class="ds-val">{{ batch.tableNo || '—' }}</view></view>
          <view class="dt-stat"><view class="ds-label">{{ $t('kds.work.batchPending') }}</view><view class="ds-val blue">×{{ batch.qty }}</view></view>
          <view class="dt-stat"><view class="ds-label">{{ $t('kds.work.batchThisTime') }}</view><view class="ds-val green">×{{ batchQty }}</view></view>
        </view>
        <view class="bt-stepper">
          <view class="bt-step" @click="batchQty = Math.max(1, batchQty - 1)">−</view>
          <view class="bt-num">{{ batchQty }}<text class="bt-unit">{{ $t('kds.work.portionOf', { count: batch.qty }) }}</text></view>
          <view class="bt-step" @click="batchQty = Math.min(batch.qty, batchQty + 1)">+</view>
        </view>
        <view class="bt-quick">
          <text class="bt-q" v-for="n in batch.qty" :key="n" :class="{ on: batchQty === n }" @click="batchQty = n">×{{ n }}{{ n === batch.qty ? ' ' + $t('kds.work.all') : '' }}</text>
        </view>
        <view class="dt-tip">
          <text class="et-ico">⚠️</text>
          <text>{{ batchQty >= batch.qty ? $t('kds.work.batchTipAdvance', { qty: batchQty }) : $t('kds.work.batchTipStay', { qty: batchQty, tab: tabName, remaining: batch.qty - batchQty }) }}</text>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="batch = null">{{ $t('kds.work.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="doBatchPrep">✓ {{ $t('kds.work.confirmBatch', { qty: batchQty }) }}</button>
        </view>
      </view>
    </view>

    <!-- 退菜通知弹窗 -->
    <view class="kds-mask" v-if="returnAlert" @click="ackReturn('later')">
      <view class="kds-modal ret-modal" @click.stop>
        <view class="ret-title">⚠️ {{ $t('kds.work.returnNotice') }}</view>
        <view class="ret-warn">{{ $t('kds.work.returnWarningBefore') }}<text class="strong">{{ $t('kds.work.stopMaking') }}</text>{{ $t('kds.work.returnWarningAfter') }}</view>
        <view class="ret-card">
          <view class="ret-row-head">
            <text>{{ $t('kds.work.returnOrder', { table: returnAlert.tableNo, orderNo: returnAlert.orderNo }) }}</text>
            <text>{{ $t('kds.work.returnTime', { time: returnAlert.timeText }) }}</text>
          </view>
          <view class="ret-item" v-for="(r, i) in returnAlert.items" :key="i">
            <view class="ri-main">
              <view class="ri-name">{{ r.name }}</view>
              <view class="ri-sub">{{ [r.spec, r.taste, r.addon].filter(Boolean).join(' · ') || $t('kds.work.noSpecTaste') }}</view>
            </view>
            <text class="ri-qty">×{{ r.lastReturnQty || r.returnQty }}</text>
          </view>
        </view>
        <view class="ret-meta">
          <view class="rm-cell"><view class="ds-label">{{ $t('kds.work.returnedBy') }}</view><view class="ds-val">{{ $t('kds.work.cashierStaff') }}</view></view>
          <view class="rm-cell"><view class="ds-label">{{ $t('kds.work.returnReason') }}</view><view class="ds-val">{{ returnAlert.reason || '—' }}</view></view>
          <view class="rm-cell"><view class="ds-label">{{ $t('kds.work.operationDevice') }}</view><view class="ds-val">{{ $t('kds.work.cashierSystem') }}</view></view>
        </view>
        <view class="dt-tip blue">
          <text class="et-ico">ℹ️</text>
          <text>{{ $t('kds.work.returnSettingHelp') }}</text>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="ackReturn('later')">{{ $t('kds.work.later') }}</button>
          <button class="kds-btn kds-btn-danger" @click="ackReturn('ack')">✓ {{ $t('kds.work.stopConfirmed') }}</button>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import api from '@/utils/api.js'
import storage from '@/utils/storage.js'

const TAB_DEFS = [
  { key: 'prep', nameKey: 'tabPrep', countKey: 'prep', stage: 'prep', state: 'pending_prep', stageNameKey: 'completedPrep', revertTo: 'pending_prep' },
  { key: 'cook', nameKey: 'tabCook', countKey: 'cook', stage: 'cook', state: 'pending_cook', stageNameKey: 'completedCook', revertTo: 'pending_cook' },
  { key: 'serve', nameKey: 'tabServe', countKey: 'serve', stage: 'serve', state: 'pending_serve', stageNameKey: 'completedServe', revertTo: 'pending_serve' },
  { key: 'done', nameKey: 'tabDone', countKey: 'done', stage: '', state: 'done', stageNameKey: 'completed', revertTo: '' }
]
const STAGE_KEYS = { prep: 'stagePrep', cook: 'stageCook', serve: 'stageServe' }

/** 后端规格/加料/做法统一按「·」拼接下发，这里拆成独立标签（兼容旧数据的逗号、顿号） */
function splitTags(s) {
  return String(s || '').split(/[·,，、/]/).map((x) => x.trim()).filter(Boolean)
}

export default {
  data() {
    return {
      device: null,
      tab: 'prep',
      counts: {},
      tickets: [],
      keyword: '',
      filter: 'all',
      sortBy: 'time',
      clock: '',
      connected: false,
      detail: null,
      batch: null,
      batchQty: 1,
      returnAlert: null,
      undoInfo: null,
      undoTimer: null,
      pollTimer: null,
      clockTimer: null,
      seenIds: '',
      voiceOn: true,
      printing: false,
      printedIds: {}
    }
  },
  computed: {
    modes() {
      const m = (this.device && this.device.modes) || ['prep', 'cook', 'serve']
      return m
    },
    visibleTabs() {
      return TAB_DEFS.filter((t) => t.key === 'done' || this.modes.indexOf(t.key) >= 0)
    },
    currentTabDef() {
      return TAB_DEFS.find((t) => t.key === this.tab) || TAB_DEFS[0]
    },
    tabName() { return this.$t('kds.work.' + this.currentTabDef.nameKey) },
    batchMode() {
      const confKey = this.tab + 'Conf'
      const conf = (this.device && this.device[confKey]) || {}
      return conf.batch || 'none'
    },
    batchText() {
      const keys = { none: 'batchNone', occasional: 'batchOccasional', frequent: 'batchFrequent' }
      return this.$t('kds.settings.' + (keys[this.batchMode] || keys.none))
    },
    filterName() {
      const keys = { all: 'all', call: 'call', cook: 'start', rush: 'rush', pack: 'pack' }
      return this.$t('kds.work.' + (keys[this.filter] || keys.all))
    },
    // 详情弹窗的规格/加料/做法：后端按「·」拼接下发，拆成独立标签才看得清
    detailSpecList() { return splitTags(this.detail && this.detail.spec) },
    detailAddonList() { return splitTags(this.detail && this.detail.addon) },
    detailTasteList() { return splitTags(this.detail && this.detail.taste) },
    /** 当前页签的票行：整票退完的（剩余量 0）不再进入待处理卡片 */
    tabTickets() {
      const def = this.currentTabDef
      return this.tickets.filter((t) =>
        t.state === def.state && (def.key === 'done' || !t.fullyReturned))
    },
    /** 当前页签完整卡片投影（未应用关键字/筛选，供计数与筛选用同一份数据） */
    tabCards() {
      return this.cardsForTab(this.currentTabDef)
    },
    filteredCards() {
      let rows = this.tabCards
      const kw = String(this.keyword).trim().toLowerCase()
      if (kw) {
        rows = rows.filter((t) =>
          t.name.toLowerCase().indexOf(kw) >= 0 || String(t.tableNo).toLowerCase().indexOf(kw) >= 0)
      }
      if (this.filter === 'call') rows = rows.filter((t) => t.callFlag)
      else if (this.filter === 'cook') rows = rows.filter((t) => t.cookFlag)
      else if (this.filter === 'rush') rows = rows.filter((t) => t.rushFlag)
      else if (this.filter === 'pack') rows = rows.filter((t) => t.packed)
      return rows
    },
    shownCards() {
      return this.filteredCards
    },
    /** 顶部页签数字：每个页签都用各自页签的卡片投影计算，切过去能看到多少就是多少 */
    tabCounts() {
      const out = {}
      for (const def of this.visibleTabs) out[def.countKey] = this.cardsForTab(def).length
      return out
    },
    /** 筛选数字：与当前页签卡片同一份投影，避免后端票行数与合并卡片数不一致 */
    filterCounts() {
      const cards = this.tabCards
      const out = { all: cards.length, call: 0, cookFlag: 0, rush: 0, pack: 0 }
      for (const c of cards) {
        if (c.callFlag) out.call++
        if (c.cookFlag) out.cookFlag++
        if (c.rushFlag) out.rush++
        if (c.packed) out.pack++
      }
      return out
    },
    waitSecText() {
      const t = this.detail
      if (!t) return '00'
      return this.waitTextOf(t).split(':')[1] || '00'
    },
    stageCn() {
      const key = STAGE_KEYS[this.currentTabDef.stage]
      return key ? this.$t('kds.work.' + key) : ''
    },
    printConf() {
      return (this.device && this.device.printConf) || { auto: {}, printerId: 0, copies: 1, stallRoute: true }
    },
    /** 当前环节是否配置了「划菜后自动打印」 */
    autoPrintOn() {
      const key = this.currentTabDef.stage
      if (!key) return false
      return !!(this.printConf.auto && this.printConf.auto[key])
    }
  },
  onLoad() {
    const d = storage.device.get()
    if (!d) { uni.reLaunch({ url: '/pages/login/login' }); return }
    this.device = d
    this.voiceOn = d.voice !== false
    const modes = d.modes && d.modes.length ? d.modes : ['prep', 'cook', 'serve']
    this.tab = modes[0]
    this.clockTimer = setInterval(() => { this.tickClock() }, 1000)
    this.tickClock()
    this.poll()
    this.pollTimer = setInterval(() => this.poll(), 4000)
  },
  onUnload() {
    clearInterval(this.pollTimer)
    clearInterval(this.clockTimer)
  },
  onShow() {
    // 从设置页回来时刷新设备配置
    const d = storage.device.get()
    if (d) this.device = d
  },
  methods: {
    tickClock() {
      const n = new Date()
      const p = (x) => (x < 10 ? '0' + x : '' + x)
      this.clock = p(n.getHours()) + ':' + p(n.getMinutes()) + ':' + p(n.getSeconds())
    },
    switchTab(k) { this.tab = k; this.filter = 'all' },
    toggleSort() { this.sortBy = this.sortBy === 'time' ? 'table' : 'time' },
    goSettings() { uni.navigateTo({ url: '/pages/settings/settings' }) },
    orderTypeLabel(value) {
      const keys = {
        堂食: 'orderTypeDineIn',
        外带: 'orderTypeTakeaway',
        线上: 'orderTypeOnline',
        自取: 'orderTypePickup'
      }
      return keys[value] ? this.$t('kds.work.' + keys[value]) : value
    },
    /** 退出登录：清登录态与设备缓存，回到登录页 */
    logout() {
      const self = this
      uni.showModal({
        title: this.$t('kds.work.logoutTitle'),
        content: this.$t('kds.work.logoutConfirm'),
        confirmText: this.$t('kds.work.exit'),
        cancelText: this.$t('kds.work.cancel'),
        success: (r) => {
          if (!r.confirm) return
          clearInterval(self.pollTimer)
          clearInterval(self.clockTimer)
          try {
            uni.removeStorageSync('kds_token')
            uni.removeStorageSync('kds_device')
            uni.removeStorageSync('kds_user')
            uni.removeStorageSync('kds_shop')
          } catch (e) { /* ignore */ }
          uni.reLaunch({ url: '/pages/login/login' })
        }
      })
    },

    levelOf(t) {
      const t1 = (this.device && this.device.timeout1) || 10
      const t2 = (this.device && this.device.timeout2) || 20
      if (t.waitMin >= t2) return 'lv2'
      if (t.waitMin >= t1) return 'lv1'
      return ''
    },
    /**
     * 超时文案：
     *  - 已过一级超时 → 「已超时 12 分钟」（lv1 黄 / lv2 红）
     *  - 未超时 5 分钟内 → 「距超时 3 分钟」
     *  - 其余 → ''（不显示，避免干扰）
     */
    overTextOf(t) {
      const t1 = (this.device && this.device.timeout1) || 10
      const t2 = (this.device && this.device.timeout2) || 20
      const w = t.waitMin
      if (w >= t2) return this.$t('kds.work.overdueSecond', { count: w - t1 })
      if (w >= t1) return this.$t('kds.work.overdue', { count: w - t1 })
      const left = t1 - w
      if (left <= 5) return this.$t('kds.work.dueIn', { count: left })
      return ''
    },
    waitTextOf(t) {
      const sec = t.waitMin * 60
      const m = Math.floor(sec / 60)
      const s = sec % 60
      return (m < 10 ? '0' + m : m) + ':' + (s < 10 ? '0' + s : s)
    },
    doneStageText(t) {
      const last = t.lastStage || ''
      const key = STAGE_KEYS[last]
      return key ? this.$t('kds.work.' + key) : this.$t('kds.work.completed')
    },
    /** 下单时间：'2026-10-06 15:23:08' → '15:23:08'（今天）/ '10-06 15:23'（往日） */
    fmtOrderTime(s) {
      const raw = String(s || '').trim()
      if (!raw) return '—'
      const m = raw.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/)
      if (!m) return raw
      const now = new Date()
      const today = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0')
      const hm = m[4] + ':' + m[5] + (m[6] ? ':' + m[6] : '')
      if (m[1] + '-' + m[2] + '-' + m[3] === today) return this.$t('kds.work.todayAt', { time: hm })
      return m[2] + '-' + m[3] + ' ' + m[4] + ':' + m[5]
    },
    tagsOf(t) {
      return splitTags(t.spec).concat(splitTags(t.taste), splitTags(t.addon))
    },

    /** 指定页签的卡片投影：票行 → 合并/拆份后的最终卡片 */
    cardsForTab(def) {
      const conf = (this.device && this.device[def.key + 'Conf']) || {}
      const rows = this.tickets.filter((t) =>
        t.state === def.state && (def.key === 'done' || !t.fullyReturned))
      return this.buildCards(rows, def.key === 'done', conf)
    },
    /** 合并相同菜 → 卡片。计数与展示都必须走这里，禁止再各算一套。 */
    buildCards(rows, isDone, conf) {
      const sorted = rows.slice()
      if (this.sortBy === 'table') {
        sorted.sort((a, b) => String(a.tableNo).localeCompare(String(b.tableNo)) || a.orderTime.localeCompare(b.orderTime))
      } else {
        sorted.sort((a, b) => b.waitMin - a.waitMin)
      }
      const mergeSame = conf.mergeSameOrder !== false
      const mergeCross = conf.mergeCrossOrder === true
      const noMerge = (conf.noMergeList || [])

      const cards = []
      const keyMap = {}
      for (const t of sorted) {
        const fiveKey = [t.spec, t.taste, t.addon, t.itemNote, t.packed ? '1' : '0'].join('|')
        const noMergeThis = noMerge.indexOf(t.name) >= 0
        let mergeKey = null
        if (!isDone && !noMergeThis) {
          if (mergeSame && mergeCross) mergeKey = 'x' + t.name + '|' + fiveKey + '|' + t.orderType
          else if (mergeSame) mergeKey = 's' + t.orderId + '|' + t.name + '|' + fiveKey
        }
        if (mergeKey && keyMap[mergeKey]) {
          const card = keyMap[mergeKey]
          card.qty += isDone ? (t.doneQty || t.totalQty) : t.leftQty
          card.ids.push(t.id)
          card.minWait = Math.min(card.minWait, t.waitMin)
          card.rushFlag = card.rushFlag || t.rushFlag
          card.callFlag = card.callFlag || t.callFlag
          card.cookFlag = card.cookFlag || t.cookFlag
          card.returnQty += t.returnQty || 0
          card.lastReturnQty = Math.max(card.lastReturnQty, t.lastReturnQty || 0)
          if (!card.returnReason && t.returnReason) card.returnReason = t.returnReason
        } else {
          const card = {
            key: mergeKey || 'u' + t.id,
            ids: [t.id],
            name: t.name,
            qty: isDone ? (t.doneQty || t.totalQty) : t.leftQty,
            spec: t.spec,
            taste: t.taste,
            addon: t.addon,
            itemNote: t.itemNote,
            orderRemark: t.orderRemark,
            note: t.itemNote || t.orderRemark || '',
            tableNo: t.tableNo,
            orderType: t.orderType,
            packed: t.packed,
            callFlag: t.callFlag,
            cookFlag: t.cookFlag,
            rushFlag: t.rushFlag,
            returned: t.returned,
            returnQty: t.returnQty || 0,
            lastReturnQty: t.lastReturnQty || 0,
            returnReason: t.returnReason || '',
            fullyReturned: t.fullyReturned,
            state: t.state,
            waitMin: t.waitMin,
            minWait: t.waitMin,
            orderTime: t.orderTime,
            orderTimeText: this.fmtOrderTime(t.orderTime),
            isDone,
            doneText: isDone ? this.doneStageText(t) : '',
            level: isDone ? '' : this.levelOf(t),
            overText: isDone ? '' : this.overTextOf(t),
            tags: this.tagsOf(t)
          }
          // 不合并的票按份拆卡：一张票 3 份 → 3 张卡片，每张划 1 份。
          // 只有「未进入合并键」的卡才拆（mergeKey 为空 = 设置里关了合并，或该菜在 noMergeList 里），
          // 已完成页签保持原样，不做拆分。
          if (!mergeKey && !isDone && card.qty > 1) {
            for (let n = 1; n <= card.qty; n++) {
              cards.push(Object.assign({}, card, { key: card.key + '-' + n, qty: 1 }))
            }
          } else {
            cards.push(card)
            if (mergeKey) keyMap[mergeKey] = card
          }
        }
      }
      return cards
    },

    async poll() {
      try {
        const res = await api.poll()
        this.connected = true
        this.counts = res.counts || {}
        const old = this.seenIds
        this.tickets = res.tickets || []
        this.seenIds = this.tickets.map((t) => t.id).join(',')
        // 语音播报：检测到新菜品行
        if (old && this.seenIds !== old && this.voiceOn) {
          const oldSet = old ? old.split(',') : []
          const added = (res.tickets || []).filter((t) => oldSet.indexOf(String(t.id)) < 0)
          if (added.length) this.speak(this.$t('kds.work.voiceNewOrder', { count: added.length }))
        }
        // 退菜通知
        if (res.returns && res.returns.length && !this.returnAlert) {
          if ((this.device && this.device.returnNotify !== false)) {
            this.returnAlert = {
              tableNo: res.returns[0].tableNo,
              orderNo: res.returns[0].orderNo,
              timeText: (res.serverTime || '').slice(11, 19),
              reason: (res.returns.find((r) => r.returnReason) || {}).returnReason || '',
              items: res.returns,
              ids: res.returns.map((r) => r.id)
            }
            if (this.voiceOn) this.speak(this.$t('kds.work.voiceReturn'))
          }
        }
      } catch (e) {
        this.connected = false
      }
    },
    speak(text) {
      // #ifdef H5
      try {
        const synth = window.speechSynthesis
        if (!synth) return
        const u = new SpeechSynthesisUtterance(text)
        u.lang = this.$i18n.locale || 'zh-CN'
        u.volume = ((this.device && this.device.voiceConf && this.device.voiceConf.volume) || 80) / 100
        synth.speak(u)
      } catch (e) { /* 忽略 */
      }
      // #endif
    },

    /**
     * 点卡片主体 = 划菜，但需二次确认（防误触）。
     * 详情请走底栏「详情 ›」按钮，底栏已与划菜区隔离。
     */
    onCardTap(c) {
      if (c.isDone) { this.openDetail(c); return }
      if (c.fullyReturned) { uni.showToast({ title: this.$t('kds.work.returnedNoProcess'), icon: 'none' }); return }
      const self = this
      const stage = this.currentTabDef.stage
      const nextDef = this.nextTabOf(stage)
      const nextName = nextDef ? this.$t('kds.work.' + nextDef.stageNameKey) : this.$t('kds.work.completed')
      uni.showModal({
        title: this.$t('kds.work.confirmPrepTitle'),
        content: this.$t('kds.work.confirmPrepContent', {
          name: c.name,
          qty: c.qty,
          table: c.tableNo || '—',
          from: this.tabName,
          to: nextName
        }),
        confirmText: this.$t('kds.work.confirmPrep'),
        cancelText: this.$t('kds.work.cancel'),
        success: (r) => {
          if (r.confirm) self.doPrep(c.ids, c.qty, c)
        }
      })
    },
    async doPrep(ids, qty, card) {
      const stage = this.currentTabDef.stage
      if (!stage) return
      const shouldPrint = this.autoPrintOn
      try {
        await api.prep(stage, ids.map((id) => ({ id, qty: Math.max(1, Math.round(qty / ids.length)) })))
        const nextDef = this.nextTabOf(stage)
        this.showUndo(
          card ? card.name : '',
          card ? card.qty : qty,
          nextDef ? this.$t('kds.work.' + nextDef.stageNameKey) : this.$t('kds.work.completed')
        )
        this.undoInfo.ids = ids.slice()
        this.detail = null
        // 自动打印：仅对该环节开启时触发（失败不影响划菜）
        if (shouldPrint) {
          this.doPrint(ids.map((id) => ({ id })), stage, true)
        }
        await this.poll()
      } catch (e) { /* toast 已弹 */ }
    },
    nextTabOf(stage) {
      const chain = ['prep', 'cook', 'serve'].filter((m) => this.modes.indexOf(m) >= 0)
      const idx = chain.indexOf(stage)
      if (idx < 0 || idx === chain.length - 1) return null
      return TAB_DEFS.find((t) => t.key === chain[idx + 1])
    },
    showUndo(name, qty, stateText) {
      this.undoInfo = { name, qty, stateText }
      clearTimeout(this.undoTimer)
      this.undoTimer = setTimeout(() => { this.undoInfo = null }, 5000)
    },
    async doUndo() {
      if (!this.undoInfo) return
      const to = this.currentTabDef.revertTo || this.currentTabDef.state
      const ids = []
      // 撤销最近划的卡：按当前 tab 里 done_qty>0 或已完成页签的全部 done 卡不现实；
      // 撤销作用于「本次划菜涉及的行」——简化：回退当前页签中处于下一环节的行由后端校验。
      // 这里用 undoInfo 记录 ids。
      Array.prototype.push.apply(ids, this.undoInfo.ids || [])
      if (!ids.length) { this.undoInfo = null; return }
      try {
        await api.revert(to, ids)
        this.undoInfo = null
        await this.poll()
      } catch (e) { /* ignore */ }
    },

    openDetail(c) { this.detail = c },
    prepFromDetail() { this.doPrep(this.detail.ids, this.detail.qty, this.detail) },

    openBatch(c) {
      this.batch = c
      this.batchQty = c.qty
    },
    async doBatchPrep() {
      const c = this.batch
      if (!c) return
      const stage = this.currentTabDef.stage
      try {
        await api.prep(stage, c.ids.map((id) => ({ id, qty: this.batchQty })))
        const nextDef = this.nextTabOf(stage)
        this.showUndo(
          c.name,
          this.batchQty,
          nextDef ? this.$t('kds.work.' + nextDef.stageNameKey) : this.$t('kds.work.completed')
        )
        this.undoInfo.ids = c.ids.slice()
        this.batch = null
        await this.poll()
      } catch (e) { /* ignore */ }
    },

    /** 已完成卡片恢复 */
    async restoreCard(c) {
      const chain = ['prep', 'cook', 'serve'].filter((m) => this.modes.indexOf(m) >= 0)
      const items = [{ id: c.ids[0], name: c.name }]
      const self = this
      uni.showActionSheet({
        itemList: chain.map((m) => this.$t('kds.work.restoreTo', { stage: this.$t('kds.work.' + STAGE_KEYS[m]) })),
        success: async (res) => {
          const modeKey = chain[res.tapIndex]
          const to = 'pending_' + modeKey
          try {
            await api.revert(to, c.ids)
            uni.showToast({ title: this.$t('kds.work.restored'), icon: 'none' })
            await self.poll()
          } catch (e) { /* ignore */ }
        }
      })
    },

    // ==================== 打印 ====================
    /** 卡片下方快捷打印（打印该卡剩余未划数量） */
    printCard(c) {
      if (c.fullyReturned) { uni.showToast({ title: this.$t('kds.work.returnedNoPrint'), icon: 'none' }); return }
      this.doPrint(c.ids.map((id) => ({ id })), this.currentTabDef.stage || 'prep', false)
    },
    /** 详情弹窗打印 */
    printFromDetail() {
      const c = this.detail
      if (!c) return
      this.doPrint(c.ids.map((id) => ({ id })), this.currentTabDef.stage || 'prep', false)
    },
    /** 顶部批量补打（当前页签全部筛选结果） */
    async printBatch() {
      const rows = this.filteredCards.filter((t) => !t.fullyReturned)
      if (!rows.length) { uni.showToast({ title: this.$t('kds.work.noPrintable'), icon: 'none' }); return }
      const self = this
      uni.showModal({
        title: this.$t('kds.work.batchReprintTitle'),
        content: this.$t('kds.work.batchReprintConfirm', {
          count: rows.length,
          printer: (self.printConf && self.printConf.printerId)
            ? this.$t('kds.work.selectedPrinter')
            : this.$t('kds.work.defaultNetworkPrinter')
        }),
        confirmText: this.$t('kds.work.confirmPrep'),
        cancelText: this.$t('kds.work.cancel'),
        success: (r) => {
          if (!r.confirm) return
          self.doPrint(rows.map((t) => ({ id: t.id })), self.currentTabDef.stage || 'prep', false)
        }
      })
    },
    /**
     * 统一打印调用
     * @param {Array}  items    [{id, qty?}]
     * @param {string} stage    prep|cook|serve
     * @param {boolean} silent  自动打印（失败只轻提示，不弹模态）
     */
    async doPrint(items, stage, silent) {
      if (!items.length || this.printing) return
      this.printing = true
      try {
        const conf = this.printConf || {}
        const res = await api.print(items, {
          stage: stage || 'prep',
          printerId: conf.printerId || 0,
          copies: conf.copies || 1,
          stallRoute: conf.stallRoute !== false
        })
        const ok = res.success || 0
        const total = res.total || 0
        const printer = (res.printer && res.printer.name) || this.$t('kds.work.printer')
        this.markPrinted(items)
        if (ok === total) {
          uni.showToast({ title: this.$t('kds.work.printSentTo', { count: ok, printer }), icon: 'none', duration: 2200 })
        } else {
          const fails = (res.results || []).filter((x) => !x.ok)
          const failures = fails.map((f) => this.$t('kds.work.printFailure', {
            name: f.stallName,
            error: f.error || this.$t('kds.work.failed')
          })).join('; ')
          const msg = this.$t('kds.work.printPartial', { ok, total, failures })
          uni.showToast({ title: msg, icon: 'none', duration: 3200 })
        }
      } catch (e) {
        if (!silent) uni.showToast({ title: (e && e.message) || this.$t('kds.work.printFailed'), icon: 'none', duration: 2600 })
      } finally {
        this.printing = false
        if (this.detail) this.detail = null
      }
    },
    markPrinted(items) {
      const ids = items.map((x) => String(x.id))
      const m = Object.assign({}, this.printedIds)
      ids.forEach((id) => { m[id] = true })
      this.printedIds = m
    },
    /** 卡片是否已打印过（任一票行打过即算） */
    isPrinted(c) {
      for (let i = 0; i < c.ids.length; i++) {
        if (this.printedIds[String(c.ids[i])]) return true
      }
      return false
    },

    async ackReturn(mode) {
      if (mode === 'ack' && this.returnAlert) {
        try { await api.returnAck(this.returnAlert.ids) } catch (e) { /* ignore */ }
      }
      this.returnAlert = null
      this.poll()
    }
  }
}
</script>

<style scoped>
.work-page { width: 100vw; height: 100vh; display: flex; flex-direction: column; background: #EEF1F6; overflow: hidden; }

/* ---------- 顶部栏 ---------- */
.topbar {
  height: 58px; background: #0B1220; color: #fff; flex: none;
  display: flex; align-items: center; justify-content: space-between; padding: 0 16px;
}
.tb-left { display: flex; align-items: center; gap: 20px; }
.tb-logo { font-size: 16px; font-weight: 800; white-space: nowrap; }
.tb-tabs { display: flex; gap: 8px; }
.tb-tab {
  display: flex; align-items: center; gap: 7px; padding: 7px 14px;
  border-radius: 10px; font-size: 14px; color: #93A1BC; background: #141E33;
}
.tb-tab.on { background: #fff; color: #0B1220; font-weight: 700; }
.tb-badge {
  background: #EF4444; color: #fff; border-radius: 9px; font-size: 11px;
  padding: 1px 7px; font-weight: 700;
}
.tb-badge.on { background: #2563EB; }
.tb-right { display: flex; align-items: center; gap: 14px; font-size: 13px; }
.tb-conn { color: #F87171; }
.tb-conn.ok { color: #34D399; }
.tb-dev { color: #C6CFE2; }
.tb-clock { color: #fff; font-weight: 700; font-size: 15px; font-variant-numeric: tabular-nums; }
.tb-gear { font-size: 19px; color: #C6CFE2; padding: 4px; }
.tb-exit {
  font-size: 13px; color: #FCA5A5; padding: 6px 12px;
  border: 1px solid #4B2A2A; border-radius: 8px; background: #2A1618;
}
.tb-exit:active { background: #3D1F22; }

/* ---------- 筛选行 ---------- */
.filterbar {
  height: 52px; background: #fff; flex: none; display: flex; align-items: center;
  gap: 14px; padding: 0 14px; border-bottom: 1px solid #E9EDF3;
}
.search-wrap {
  flex: none; width: 210px; height: 36px; background: #F3F4F6; border-radius: 9px;
  display: flex; align-items: center; gap: 7px; padding: 0 11px;
}
.s-ico { font-size: 13px; color: #9CA3AF; }
.s-input { flex: 1; font-size: 13px; height: 100%; }
.ph { color: #AAB2C0; }
.chips { display: flex; gap: 8px; flex: 1; overflow: hidden; }
.chip {
  padding: 7px 13px; border-radius: 9px; background: #F3F4F6; color: #4B5563;
  font-size: 13px; white-space: nowrap;
}
.chip.on { background: #2563EB; color: #fff; font-weight: 600; }
.sort-wrap { flex: none; font-size: 13px; color: #4B5563; }
.bulk-print {
  flex: none; display: flex; align-items: center; gap: 5px;
  font-size: 12.5px; font-weight: 700; color: #1D4ED8;
  background: #EFF4FF; border: 1px solid #C7D9FF;
  border-radius: 9px; padding: 6px 12px;
}
.bulk-print.busy { opacity: 0.55; }
.bp-ico { font-size: 14px; }

.filter-notice {
  margin: 10px 14px 0; background: #fff; border-radius: 12px; padding: 10px 14px;
  display: flex; align-items: center; gap: 12px; border: 1px solid #E9EDF3;
}
.fn-ico { width: 34px; height: 34px; border-radius: 9px; background: #F5F0FF; display: flex; align-items: center; justify-content: center; font-size: 17px; }
.fn-title { font-size: 14px; font-weight: 700; color: #7C3AED; }
.fn-sub { font-size: 12px; color: #6B7280; margin-top: 2px; }

/* ---------- 网格 ---------- */
.grid-scroll { flex: 1; overflow: hidden; }
.grid {
  display: grid; grid-template-columns: repeat(6, 1fr); gap: 12px; padding: 14px;
}
.card {
  background: #fff; border-radius: 14px; padding: 13px 14px 11px; position: relative;
  box-shadow: 0 1px 3px rgba(16, 24, 40, 0.06); overflow: hidden; min-height: 150px;
  display: flex; flex-direction: column;
}
.card.lv1 { background: #FEFBEA; }
.card.lv1 .level-bar { background: #F59E0B; }
.card.lv2 { background: #FEF1F1; }
.card.lv2 .level-bar { background: #EF4444; }
.level-bar { position: absolute; left: 0; top: 0; bottom: 0; width: 5px; background: transparent; }
.cd-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; padding-left: 6px; }
.cd-name { font-size: 16px; font-weight: 800; color: #111827; flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cd-qty { font-size: 17px; font-weight: 800; color: #2563EB; flex: none; }
.cd-mid { display: flex; align-items: center; gap: 8px; margin-top: 8px; padding-left: 6px; }
.cd-table { background: #F3F4F6; border-radius: 6px; padding: 2px 8px; font-size: 12px; color: #374151; font-weight: 600; }
.cd-type { font-size: 12px; color: #6B7280; }
.cd-wait { margin-left: auto; font-size: 12.5px; color: #9CA3AF; font-variant-numeric: tabular-nums; }
.cd-wait.lv1 { color: #F59E0B; font-weight: 700; }
.cd-wait.lv2 { color: #EF4444; font-weight: 700; }
.cd-over {
  margin: 8px 0 0 6px; align-self: flex-start;
  display: inline-flex; align-items: center; gap: 5px;
  font-size: 12px; font-weight: 700; border-radius: 7px; padding: 4px 10px; white-space: nowrap;
}
.cd-over.lv1 { background: #FEF3E2; color: #B45309; }
.cd-over.lv2 { background: #FDECEC; color: #B42318; }
.cd-over:not(.lv1):not(.lv2) { background: #F1F5FD; color: #5B6B85; }
.co-ico { flex: none; }
.cd-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 9px; padding-left: 6px; }
.cd-tag { background: #F3F4F6; color: #4B5563; border-radius: 6px; padding: 3px 8px; font-size: 11.5px; }
.cd-tag.on { background: #EFF4FF; color: #2563EB; }
.cd-tag.addon { background: #ECFDF5; color: #059669; }
.cd-note {
  margin-top: 8px; font-size: 12px; color: #6B7280; padding-left: 6px;
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.cd-bottom {
  margin-top: auto; display: flex; align-items: center; justify-content: space-between;
  padding: 8px 0 0 6px; gap: 8px;
  border-top: 1px solid #EEF1F6;
}
.cd-flags { display: flex; gap: 5px; flex-wrap: wrap; min-width: 0; }
.flag { font-size: 11px; border-radius: 5px; padding: 2px 7px; font-weight: 600; white-space: nowrap; }
.flag.call { background: #F5F0FF; color: #7C3AED; }
.flag.cook { background: #EFF4FF; color: #2563EB; }
.flag.rush { background: #FDECEC; color: #EF4444; }
.flag.pack { background: #FEF3E2; color: #EA580C; }
.flag.ret { background: #FDECEC; color: #EF4444; }
.flag.printed { background: #ECFDF5; color: #047857; }
.cd-actions { display: flex; gap: 6px; align-items: center; flex: none; }
.cd-print {
  font-size: 12.5px; color: #1D4ED8; font-weight: 700;
  background: #EFF4FF; border-radius: 8px; padding: 7px 12px;
}
.cd-print:active { background: #DCE6FF; }
.cd-detail {
  font-size: 12.5px; color: #2563EB; font-weight: 600;
  background: #F1F5FD; border-radius: 8px; padding: 7px 14px;
}
.cd-detail:active { background: #E2EBFB; }
.cd-batch {
  font-size: 12.5px; color: #047857; font-weight: 700;
  background: #ECFDF5; border-radius: 8px; padding: 7px 12px;
}
.cd-batch:active { background: #D8F7EA; }
.cd-restore { font-size: 12.5px; color: #EA580C; font-weight: 700; padding: 7px 4px; }
.card.done { opacity: 0.82; }

.empty { padding: 90px 0; text-align: center; }
.empty-ico { font-size: 44px; }
.empty-text { margin-top: 12px; color: #9CA3AF; font-size: 14px; }

/* ---------- 撤销浮窗 ---------- */
.undo-toast {
  position: fixed; right: 18px; top: 66px; z-index: 60;
  background: #111827; color: #fff; border-radius: 12px; padding: 11px 14px;
  display: flex; align-items: center; gap: 12px; box-shadow: 0 8px 30px rgba(0,0,0,.35);
}
.undo-ico { width: 24px; height: 24px; border-radius: 50%; background: #10B981; display: flex; align-items: center; justify-content: center; font-size: 13px; flex: none; }
.undo-title { font-size: 13px; }
.undo-btn { background: #fff; color: #111827; border-radius: 9px; padding: 6px 12px; font-size: 13px; font-weight: 700; }

/* ---------- 弹窗 ---------- */
.ret-modal { width: 500px; }
.ret-title { font-size: 17px; font-weight: 800; color: #B42318; margin-bottom: 12px; }
.ret-warn { background: #FDECEC; border-radius: 10px; padding: 11px 14px; font-size: 13px; color: #B42318; line-height: 1.6; }
.strong { font-weight: 800; }
.ret-card { margin-top: 12px; border: 1px solid #E9EDF3; border-radius: 12px; overflow: hidden; }
.ret-row-head {
  display: flex; justify-content: space-between; background: #F8FAFC;
  padding: 9px 14px; font-size: 12px; color: #6B7280;
}
.ret-item { display: flex; align-items: center; padding: 10px 14px; border-top: 1px solid #F3F4F6; }
.ri-main { flex: 1; }
.ri-name { font-size: 15px; font-weight: 700; color: #111827; }
.ri-sub { font-size: 12px; color: #9CA3AF; margin-top: 2px; }
.ri-qty { font-size: 15px; font-weight: 800; color: #EF4444; }
.ret-meta { display: flex; gap: 10px; margin-top: 12px; }
.rm-cell { flex: 1; background: #F8FAFC; border-radius: 10px; padding: 10px 12px; }
.kds-btn-danger { background: #DC2626; color: #fff; }
.kds-btn-print { background: #EFF4FF; color: #1D4ED8; border: 1px solid #C7D9FF; font-weight: 700; }
.dt-tip { margin-top: 14px; background: #EFF4FF; border-radius: 10px; padding: 10px 13px; display: flex; gap: 8px; font-size: 12px; color: #3B5CA8; line-height: 1.6; }
.dt-tip.blue { background: #F0F6FF; }
.et-ico { flex: none; }

.dt-stats, .bt-stats { display: flex; gap: 10px; }
.dt-stat { flex: 1; background: #F8FAFC; border-radius: 10px; padding: 10px 12px; }
.ds-label { font-size: 11.5px; color: #9CA3AF; }
.ds-val { margin-top: 4px; font-size: 15px; font-weight: 800; color: #111827; }
.ds-val.hl { color: #F59E0B; }
.ds-val.blue { color: #2563EB; }
.ds-val.green { color: #059669; }
.dt-sec { margin-top: 14px; }
.dt-label { font-size: 12px; color: #9CA3AF; margin-bottom: 6px; }
.dt-tags { display: flex; flex-wrap: wrap; gap: 7px; }
.dt-note { background: #F8FAFC; border-radius: 9px; padding: 9px 12px; font-size: 13px; color: #374151; }

.bt-stepper {
  margin-top: 16px; background: #F8FAFC; border-radius: 12px;
  display: flex; align-items: center; justify-content: space-between; padding: 12px 14px;
}
.bt-step {
  width: 40px; height: 40px; border-radius: 10px; background: #fff; border: 1px solid #E5E7EB;
  display: flex; align-items: center; justify-content: center; font-size: 20px; color: #374151;
}
.bt-num { font-size: 26px; font-weight: 800; color: #111827; }
.bt-unit { font-size: 12.5px; color: #9CA3AF; font-weight: 400; margin-left: 4px; }
.bt-quick { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }
.bt-q { background: #F3F4F6; color: #374151; border-radius: 8px; padding: 6px 12px; font-size: 13px; }
.bt-q.on { background: #2563EB; color: #fff; font-weight: 700; }

@media (max-width: 1100px) {
  .grid { grid-template-columns: repeat(4, 1fr); }
}
@media (max-width: 760px) {
  .grid { grid-template-columns: repeat(2, 1fr); }
}
</style>
