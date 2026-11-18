<template>
  <view class="tb-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">{{ $t('boss.tables.title') }}</view>
        <view class="nb-chips">
          <text class="chip">{{ $t('boss.tables.idle') }} <text class="chip-n">{{ summary.idle || 0 }}</text></text>
          <text class="chip c-blue">{{ $t('boss.tables.dining') }} <text class="chip-n">{{ summary.dining || 0 }}</text></text>
          <text class="chip c-orange">{{ $t('boss.tables.reserved') }} <text class="chip-n">{{ summary.reserved || 0 }}</text></text>
          <text class="chip c-red">{{ $t('boss.tables.cleaning') }} <text class="chip-n">{{ summary.cleaning || 0 }}</text></text>
        </view>
      </view>
      <view class="nb-right">
        <view class="nb-btn" @click="goManage">
          <lsf-icon name="gear" :size="20" />
        </view>
        <view class="nb-btn" @click="refresh">
          <lsf-icon name="refresh" :size="20" />
        </view>
      </view>
    </view>

    <!-- ============ 操作栏 ============ -->
    <view class="ops">
      <view class="op-btn" @click="startAdd">
        <lsf-icon name="plus" :size="14" />
        <text>{{ $t('boss.tables.addTable') }}</text>
      </view>
      <view class="op-btn" :class="{ on: mode === 'merge-src' || mode === 'merge-dst' }" @click="startMerge">
        <lsf-icon name="merge" :size="14" />
        <text>{{ $t('boss.tables.merge') }}</text>
      </view>
      <view class="op-btn" :class="{ on: mode === 'move-src' || mode === 'move-dst' }" @click="startMove">
        <lsf-icon name="swap" :size="14" />
        <text>{{ $t('boss.tables.move') }}</text>
      </view>
      <view class="op-btn primary" :class="{ on: mode === 'reserve' }" @click="startReserve">
        <lsf-icon name="book" :size="14" />
        <text>{{ $t('boss.tables.newReservation') }}</text>
      </view>
    </view>
    <view v-if="modeTip" class="mode-tip" @click="cancelMode">
      {{ modeTip }}
      <text class="mode-cancel">{{ $t('boss.tables.cancel') }}</text>
    </view>

    <!-- ============ 内容 ============ -->
    <scroll-view class="body" scroll-y>
      <!-- 区域页签 + 图例 -->
      <view class="tabs-row">
        <scroll-view class="tabs" scroll-x :show-scrollbar="false">
          <view class="tabs-inner">
            <view
              v-for="a in areas"
              :key="a"
              class="tab"
              :class="{ on: a === activeArea }"
              @click="activeArea = a"
            >
              <text>{{ areaLabel(a) }}</text>
            </view>
          </view>
        </scroll-view>
        <view class="legend">
          <text class="lg"><text class="dot d-gray"></text>{{ $t('boss.tables.legendIdle') }}</text>
          <text class="lg"><text class="dot d-blue"></text>{{ $t('boss.tables.legendDining') }}</text>
          <text class="lg"><text class="dot d-orange"></text>{{ $t('boss.tables.legendReserved') }}</text>
          <text class="lg"><text class="dot d-red"></text>{{ $t('boss.tables.legendCleaning') }}</text>
        </view>
      </view>

      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-grid">
          <view v-for="i in 6" :key="i" class="sk-block sk-card"></view>
        </view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.tables.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="loadTables">
          <text>{{ $t('boss.tables.reload') }}</text>
        </view>
      </view>

      <template v-else>
        <!-- 空态 -->
        <view v-if="!filteredList.length" class="empty">
          <view class="empty-ic blue"><lsf-icon name="table" :size="26" /></view>
          <view class="empty-title">{{ $t('boss.tables.areaEmpty') }}</view>
          <view class="empty-sub">{{ $t('boss.tables.areaEmptyHelp') }}</view>
        </view>

        <!-- 桌台卡片 -->
        <view class="grid">
          <view
            v-for="t in filteredList"
            :key="t.id"
            class="tcard"
            :class="[t.state, { dim: isDimmed(t) }]"
            @click="onTap(t)"
          >
            <view class="tc-top">
              <text class="tc-no">{{ t.tableNo }}</text>
              <text v-if="t.state === 'dining' && t.duration" class="tc-dur">{{ $t('boss.tables.duration', { count: t.duration }) }}</text>
              <text v-else-if="t.state === 'cleaning'" class="tc-dur">{{ $t('boss.tables.justClosed') }}</text>
              <text v-else-if="t.state === 'idle'" class="tc-dur">—</text>
            </view>
            <view class="tc-sub">
              <text>{{ $t('boss.tables.tablePeople', { count: t.people }) }}</text>
              <text v-if="t.waiter"> · {{ t.waiter }}</text>
              <text v-else-if="t.state === 'reserved'">{{ $t('boss.tables.reservedAt', { time: t.reservedTime }) }}</text>
              <text v-else-if="t.state === 'cleaning'">{{ $t('boss.tables.cleaningSuffix') }}</text>
            </view>

            <!-- 用餐中：进度条 + 上菜进度 -->
            <template v-if="t.state === 'dining'">
              <view class="tc-bar"><view class="tc-bar-in" :style="{ width: barWidth(t) }"></view></view>
              <view class="tc-prog">{{ $t('boss.tables.orderedServed', { ordered: t.orderedCount, served: t.servedCount }) }}</view>
            </template>
            <!-- 已预订 -->
            <template v-else-if="t.state === 'reserved'">
              <view class="tc-dep" :class="{ unpaid: !t.depositPaid }">
                {{ $t('boss.tables.deposit', { amount: t.deposit, status: t.depositPaid ? $t('boss.tables.paid') : $t('boss.tables.unpaid') }) }}
              </view>
            </template>
            <!-- 待清台 -->
            <template v-else-if="t.state === 'cleaning'">
              <view class="tc-clean-tip">{{ $t('boss.tables.cleanedNotice') }}</view>
            </template>
            <!-- 空闲 -->
            <template v-else>
              <view class="tc-idle-tip">{{ $t('boss.tables.availableNow') }}</view>
            </template>

            <view class="tc-foot">
              <text v-if="t.state === 'dining' || t.state === 'cleaning'" class="tc-amount">¥{{ t.amount }}</text>
              <text v-else-if="t.state === 'reserved'" class="tc-customer">{{ t.customerName }}</text>
              <text v-else class="tc-idle-txt">{{ $t('boss.tables.idle') }}</text>
              <text v-if="t.state === 'reserved'" class="tc-left">{{ $t('boss.tables.remaining', { time: t.remainingTime }) }}</text>
            </view>
          </view>
        </view>

        <view class="ver">{{ $t('boss.tables.syncFooter') }}</view>
      </template>
    </scroll-view>

    <!-- ============ 添加/编辑桌台弹层 ============ -->
    <view v-if="showAdd" class="mask" @click="showAdd = false">
      <view class="sheet" @click.stop>
        <view class="sh-title">{{ addForm.id ? $t('boss.tables.editTable') : $t('boss.tables.addTableTitle') }}</view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.tableNo') }}</text>
          <input class="fld-in" v-model="addForm.tableNo" :placeholder="$t('boss.tables.tableNoPlaceholder')" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.area') }}</text>
          <input class="fld-in" v-model="addForm.area" :placeholder="$t('boss.tables.areaPlaceholder')" />
        </view>
        <view v-if="allAreas.length" class="area-chips">
          <text
            v-for="a in allAreas"
            :key="a"
            class="area-chip"
            :class="{ on: addForm.area === a }"
            @click="addForm.area = a"
          >{{ a }}</text>
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.capacity') }}</text>
          <input class="fld-in" v-model="addForm.people" type="number" placeholder="4" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tableManage.tableType') }}</text>
          <picker :range="tableTypes" @change="onTypeChange">
            <view class="fld-in picker-val">{{ tableTypeLabel(addForm.tableType) }}</view>
          </picker>
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tableManage.waiter') }}</text>
          <picker :range="waiterLabels" @change="onWaiterChange">
            <view class="fld-in picker-val">{{ waiterLabel }}</view>
          </picker>
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tableManage.bookable') }}</text>
          <view class="switch" :class="{ on: addForm.bookable }" @click="addForm.bookable = !addForm.bookable">
            <view class="switch-dot"></view>
          </view>
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tableManage.enabled') }}</text>
          <view class="switch" :class="{ on: addForm.enabled }" @click="addForm.enabled = !addForm.enabled">
            <view class="switch-dot"></view>
          </view>
        </view>
        <view class="sh-btns">
          <view class="sh-btn ghost" @click="showAdd = false"><text>{{ $t('boss.tables.cancel') }}</text></view>
          <view class="sh-btn main" @click="submitAdd"><text>{{ $t('boss.tables.save') }}</text></view>
        </view>
      </view>
    </view>

    <!-- ============ 开台弹层 ============ -->
    <view v-if="showOpen" class="mask" @click="showOpen = false">
      <view class="sheet" @click.stop>
        <view class="sh-title">{{ $t('boss.tables.openTitle', { table: openForm.tableNo }) }}</view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.diners') }}</text>
          <input class="fld-in" v-model="openForm.people" type="number" :placeholder="$t('boss.tables.dinersPlaceholder')" />
        </view>
        <view v-if="openForm.mode === 'reservation'" class="sh-tip">{{ $t('boss.tables.reservationGuestHint') }}</view>
        <view v-else-if="openForm.mode === 'walkin'" class="sh-tip warn">{{ $t('boss.tables.walkInHint') }}</view>
        <view v-else class="sh-tip">{{ $t('boss.tables.openHint') }}</view>
        <view v-if="showDepositDest" class="fld">
          <text class="fld-l">{{ $t('cashier.tables.depositDestLabel') }}</text>
          <picker :range="depositDestLabels" @change="onDepositDestChange">
            <view class="fld-in picker-val">{{ depositDestLabel }}</view>
          </picker>
        </view>
        <view v-if="showDepositDest" class="sh-tip warn">{{ $t('cashier.tables.walkInDepositHint', { amount: '¥' + openForm.deposit }) }}</view>
        <view class="sh-btns">
          <view class="sh-btn ghost" @click="showOpen = false"><text>{{ $t('boss.tables.cancel') }}</text></view>
          <view class="sh-btn main" @click="submitOpen"><text>{{ $t('boss.tables.confirmOpen') }}</text></view>
        </view>
      </view>
    </view>

    <!-- ============ 新增预订弹层 ============ -->
    <view v-if="showReserve" class="mask" @click="showReserve = false">
      <view class="sheet" @click.stop>
        <view class="sh-title">{{ $t('boss.tables.reserveTitle', { table: reserveForm.tableNo }) }}</view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.customer') }}</text>
          <input class="fld-in" v-model="reserveForm.customerName" :placeholder="$t('boss.tables.customerPlaceholder')" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.customerPhone') }}</text>
          <input class="fld-in" v-model="reserveForm.phone" type="number" :placeholder="$t('boss.tables.customerPhonePlaceholder')" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.bookDate') }}</text>
          <input class="fld-in" v-model="reserveForm.bookDate" placeholder="YYYY-MM-DD" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.arrivalTime') }}</text>
          <input class="fld-in" v-model="reserveForm.reservedTime" placeholder="18:30" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.endTime') }}</text>
          <input class="fld-in" v-model="reserveForm.endTime" placeholder="20:30" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.diners') }}</text>
          <input class="fld-in" v-model="reserveForm.guestCount" type="number" :placeholder="$t('boss.tables.dinersPlaceholder')" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.depositAmount') }}</text>
          <input class="fld-in" v-model="reserveForm.deposit" type="digit" placeholder="0" />
        </view>
        <view class="fld">
          <text class="fld-l">{{ $t('boss.tables.depositPaid') }}</text>
          <view class="switch" :class="{ on: reserveForm.depositPaid }" @click="reserveForm.depositPaid = !reserveForm.depositPaid">
            <view class="switch-dot"></view>
          </view>
        </view>
        <view class="sh-btns">
          <view class="sh-btn ghost" @click="showReserve = false"><text>{{ $t('boss.tables.cancel') }}</text></view>
          <view class="sh-btn main" @click="submitReserve"><text>{{ $t('boss.tables.confirmReserve') }}</text></view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import storage from '@/utils/storage.js'
import LsfIcon from '@/components/lsf-icon/lsf-icon.vue'
import { goBackOr } from '@/utils/nav.js'

export default {
  components: { LsfIcon },
  data() {
    return {
      loading: false,
      loaded: false,
      error: '',
      areas: [],
      list: [],
      summary: {},
      activeArea: '全部',
      // 交互模式：'' 常态 / move-src move-dst / merge-src merge-dst / reserve
      mode: '',
      pickId: 0,
      pickNo: '',
      showAdd: false,
      addForm: {
        id: 0, tableNo: '', area: '', people: '4',
        tableType: '方桌', bookable: true, enabled: true, waiterNo: ''
      },
      staff: [],
      tableTypes: ['方桌', '圆桌', '卡座', '包间'],
      showOpen: false,
      openForm: { id: 0, tableNo: '', people: '4', mode: '', deposit: 0, depositDest: '' },
      showReserve: false,
      reserveForm: {
        id: 0, tableNo: '', customerName: '', phone: '', bookDate: '',
        reservedTime: '', endTime: '', guestCount: '', deposit: '', depositPaid: true
      }
    }
  },
  computed: {
    filteredList() {
      // 已停用桌台全端隐藏
      const visible = this.list.filter(t => t.state !== 'disabled')
      if (this.activeArea === '全部') return visible
      return visible.filter(t => t.area === this.activeArea)
    },
    allAreas() {
      return this.areas.filter(a => a !== '全部')
    },
    waiterOptions() {
      const opts = this.staff.map(s => ({ no: s.employeeNo, label: `${s.name} ${s.employeeNo}` }))
      opts.unshift({ no: '', label: this.$t('boss.tableManage.defaultWaiter') })
      return opts
    },
    waiterLabels() {
      return this.waiterOptions.map(o => o.label)
    },
    waiterLabel() {
      const hit = this.waiterOptions.find(o => o.no === this.addForm.waiterNo)
      return hit ? hit.label : this.waiterOptions[0].label
    },
    modeTip() {
      const map = {
        'move-src': this.$t('boss.tables.modeMoveSrc'),
        'move-dst': this.$t('boss.tables.modeMoveDst', { table: this.pickNo }),
        'merge-src': this.$t('boss.tables.modeMergeSrc'),
        'merge-dst': this.$t('boss.tables.modeMergeDst', { table: this.pickNo }),
        'reserve': this.$t('boss.tables.modeReserve')
      }
      return map[this.mode] || ''
    },
    /** 散客占用有订金的预约桌时才显示订金去向；订金为 0 不弹多余表单 */
    showDepositDest() {
      return this.openForm.mode === 'walkin' && Number(this.openForm.deposit || 0) > 0
    },
    depositDestLabels() {
      return [
        this.$t('cashier.deposit.originalRoute'),
        this.$t('cashier.deposit.toBalance'),
        this.$t('cashier.deposit.forfeit')
      ]
    },
    depositDestLabel() {
      const map = {
        '原路退回': 'cashier.deposit.originalRoute',
        '转门店储值': 'cashier.deposit.toBalance',
        '违约金没收': 'cashier.deposit.forfeit'
      }
      const key = map[this.openForm.depositDest]
      return key ? this.$t(key) : this.$t('cashier.tables.depositDestPlaceholder')
    }
  },
  onLoad() {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
    this.loadTables()
  },
  onPullDownRefresh() {
    this.loadTables().then(() => uni.stopPullDownRefresh())
  },
  methods: {
    goBack() { goBackOr('/pages/boss/store/store') },
    areaLabel(area) {
      return area === '全部' ? this.$t('boss.orders.all') : area
    },

    /** 进入桌台管理页（双栏编辑/新增桌台） */
    goManage() {
      uni.navigateTo({ url: '/pages/boss/table-manage/table-manage' })
    },

    async refresh() {
      if (this.loading) return
      await this.loadTables()
      if (!this.error) uni.showToast({ title: this.$t('boss.tables.refreshed'), icon: 'none' })
    },

    async loadTables() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const data = await boss.tableList()
        this.list = data.list || []
        this.areas = data.areas && data.areas.length ? data.areas : []
        this.summary = data.summary || {}
        this.staff = data.staff || []
        if (!this.areas.includes(this.activeArea) && this.activeArea !== '全部') {
          this.activeArea = '全部'
        }
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.tables.networkError')
      } finally {
        this.loading = false
      }
    },

    barWidth(t) {
      if (!t.orderedCount) return '0%'
      return Math.min(100, Math.round((t.servedCount / t.orderedCount) * 100)) + '%'
    },

    /** 选择模式下，不可选的桌台置灰 */
    isDimmed(t) {
      if (this.mode === 'move-src' || this.mode === 'merge-src') return t.state !== 'dining'
      if (this.mode === 'move-dst') return t.state !== 'idle'
      if (this.mode === 'merge-dst') return t.state !== 'dining' || t.id === this.pickId
      if (this.mode === 'reserve') return t.state !== 'idle'
      return false
    },

    /* ---------- 卡片点击（按模式分流） ---------- */
    onTap(t) {
      if (this.mode === 'move-src' || this.mode === 'merge-src') {
        if (t.state !== 'dining') return
        this.pickId = t.id
        this.pickNo = t.tableNo
        this.mode = this.mode === 'move-src' ? 'move-dst' : 'merge-dst'
        return
      }
      if (this.mode === 'move-dst') {
        if (t.state !== 'idle') return
        this.confirmMove(t)
        return
      }
      if (this.mode === 'merge-dst') {
        if (t.state !== 'dining' || t.id === this.pickId) return
        this.confirmMerge(t)
        return
      }
      if (this.mode === 'reserve') {
        if (t.state !== 'idle') return
        this.reserveForm = this.blankReserveForm(t)
        this.showReserve = true
        return
      }

      // 常态点击
      if (t.state === 'idle') {
        uni.showActionSheet({
          itemList: [this.$t('boss.tables.actionOpen'), this.$t('boss.tables.actionReserve')],
          success: res => {
            if (res.tapIndex === 0) {
              this.openForm = {
                id: t.id, tableNo: t.tableNo, people: String(t.people || 4),
                mode: '', deposit: 0, depositDest: ''
              }
              this.showOpen = true
            } else {
              this.reserveForm = this.blankReserveForm(t)
              this.showReserve = true
            }
          }
        })
      } else if (t.state === 'cleaning') {
        uni.showModal({
          title: this.$t('boss.tables.cleanTitle'),
          content: this.$t('boss.tables.cleanConfirm', { table: t.tableNo }),
          confirmColor: '#2563EB',
          success: async res => {
            if (!res.confirm) return
            try {
              await boss.tableClean(t.id)
              uni.showToast({ title: this.$t('boss.tables.cleaned'), icon: 'success' })
              this.loadTables()
            } catch (e) {
              uni.showToast({ title: e.message || this.$t('boss.tables.operationFailed'), icon: 'none' })
            }
          }
        })
      } else if (t.state === 'reserved') {
        this.showReservationChoice(t)
      } else if (t.state === 'dining') {
        uni.showActionSheet({
          itemList: [this.$t('boss.tables.actionMove'), this.$t('boss.tables.actionMerge')],
          success: res => {
            this.pickId = t.id
            this.pickNo = t.tableNo
            this.mode = res.tapIndex === 0 ? 'move-dst' : 'merge-dst'
          }
        })
      }
    },

    /* ---------- 添加桌台 ---------- */
    tableTypeLabel(type) {
      const keys = { 方桌: 'tableSquare', 圆桌: 'tableRound', 卡座: 'tableBooth', 包间: 'tablePrivate' }
      return keys[type] ? this.$t('boss.tableManage.' + keys[type]) : type
    },

    onTypeChange(e) {
      const opt = this.tableTypes[Number(e.detail.value)]
      if (opt) this.addForm.tableType = opt
    },

    onWaiterChange(e) {
      const opt = this.waiterOptions[Number(e.detail.value)]
      if (opt) this.addForm.waiterNo = opt.no
    },

    startAdd() {
      this.addForm = {
        id: 0,
        tableNo: '',
        area: this.activeArea === '全部' ? '' : this.activeArea,
        people: '4',
        tableType: '方桌',
        bookable: true,
        enabled: true,
        waiterNo: ''
      }
      this.showAdd = true
    },

    async submitAdd() {
      const f = this.addForm
      if (!f.tableNo.trim() || !f.area.trim()) {
        return uni.showToast({ title: this.$t('boss.tables.missingTableFields'), icon: 'none' })
      }
      const people = Number(f.people)
      if (!Number.isInteger(people) || people < 1 || people > 99) {
        return uni.showToast({ title: this.$t('boss.tableManage.capacityInvalid'), icon: 'none' })
      }
      try {
        await boss.tableSave({
          id: f.id,
          tableNo: f.tableNo.trim(),
          area: f.area.trim(),
          people,
          tableType: f.tableType,
          bookable: f.bookable ? 1 : 0,
          enabled: f.enabled ? 1 : 0,
          waiterNo: f.waiterNo
        })
        this.showAdd = false
        uni.showToast({ title: this.$t('boss.tables.added'), icon: 'success' })
        this.loadTables()
      } catch (e) {
        uni.showToast({ title: e.message || this.$t('boss.tables.saveFailed'), icon: 'none' })
      }
    },

    /* ---------- 开台 ---------- */
    onDepositDestChange(e) {
      const dests = ['原路退回', '转门店储值', '违约金没收']
      this.openForm.depositDest = dests[Number(e.detail.value)] || ''
    },

    async submitOpen() {
      const f = this.openForm
      const people = Number(f.people)
      if (!Number.isInteger(people) || people < 1 || people > 99) {
        return uni.showToast({ title: this.$t('boss.tables.enterDiners'), icon: 'none' })
      }
      const deposit = Number(f.deposit || 0)
      const needDepositDest = f.mode === 'walkin' && deposit > 0
      if (needDepositDest && ['原路退回', '转门店储值', '违约金没收'].indexOf(f.depositDest) < 0) {
        return uni.showToast({ title: this.$t('cashier.tables.depositDestInvalid'), icon: 'none' })
      }
      try {
        await boss.tableOpen(f.id, people, f.mode || '', needDepositDest ? f.depositDest : '')
        this.showOpen = false
        uni.showToast({
          title: f.mode === 'reservation' ? this.$t('boss.tables.reservationOpened') : this.$t('boss.tables.opened'),
          icon: 'success'
        })
        this.loadTables()
      } catch (e) {
        if (e && e.requiresChoice) {
          const rv = (e.data && e.data.reservation) || null
          this.showReservationChoice({ id: f.id, tableNo: f.tableNo, people, reservation: rv })
          return
        }
        uni.showToast({ title: e.message || this.$t('boss.tables.openFailed'), icon: 'none' })
      }
    },

    /* ---------- 预约桌三选一 ---------- */
    showReservationChoice(t) {
      const rv = t.reservation || {}
      uni.showActionSheet({
        itemList: [
          this.$t('boss.tables.reservationGuest'),
          this.$t('boss.tables.walkIn'),
          this.$t('boss.tables.cancelReservation')
        ],
        success: res => {
          if (res.tapIndex === 0) {
            this.openForm = {
              id: t.id,
              tableNo: t.tableNo,
              people: String(rv.guestCount || t.people || 4),
              mode: 'reservation',
              deposit: 0,
              depositDest: ''
            }
            this.showOpen = true
          } else if (res.tapIndex === 1) {
            const deposit = Number(rv.depositAmount || t.deposit || 0)
            this.openForm = {
              id: t.id,
              tableNo: t.tableNo,
              people: String(t.people || 4),
              mode: 'walkin',
              deposit: deposit > 0 ? deposit : 0,
              depositDest: ''
            }
            this.showOpen = true
          } else if (res.tapIndex === 2) {
            this.cancelReservedTable(t, rv)
          }
        }
      })
    },

    cancelReservedTable(t, rv) {
      const deposit = Number((rv && rv.depositAmount) || t.deposit || 0)
      const finish = (dest) => {
        uni.showModal({
          title: this.$t('boss.tables.cancelReserveTitle'),
          content: this.$t('boss.tables.cancelReserveConfirm', { table: t.tableNo, customer: t.customerName || '' }),
          confirmColor: '#DC2626',
          success: async res => {
            if (!res.confirm) return
            try {
              await boss.tableClean(t.id, {
                cancelReason: '到店取消',
                depositDest: dest
              })
              uni.showToast({ title: this.$t('boss.tables.reservationCancelled'), icon: 'success' })
              this.loadTables()
            } catch (e) {
              uni.showToast({ title: e.message || this.$t('boss.tables.operationFailed'), icon: 'none' })
            }
          }
        })
      }
      if (deposit <= 0) {
        finish('')
        return
      }
      uni.showActionSheet({
        itemList: [
          this.$t('cashier.deposit.originalRoute'),
          this.$t('cashier.deposit.toBalance'),
          this.$t('cashier.deposit.forfeit')
        ],
        success: res => {
          const dests = ['原路退回', '转门店储值', '违约金没收']
          finish(dests[res.tapIndex] || '')
        }
      })
    },

    /* ---------- 新增预订 ---------- */
    blankReserveForm(t) {
      const now = new Date()
      const pad = n => String(n).padStart(2, '0')
      const today = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
      return {
        id: t.id,
        tableNo: t.tableNo,
        customerName: '',
        phone: '',
        bookDate: today,
        reservedTime: '18:30',
        endTime: '20:30',
        guestCount: String(t.people || 4),
        deposit: '',
        depositPaid: true
      }
    },

    startReserve() {
      if (this.mode === 'reserve') {
        this.cancelMode()
        return
      }
      const idle = this.list.filter(t => t.state === 'idle').length
      if (!idle) {
        return uni.showToast({ title: this.$t('boss.tables.noIdleReserve'), icon: 'none' })
      }
      this.mode = 'reserve'
      uni.showToast({ title: this.$t('boss.tables.pickIdle'), icon: 'none' })
    },

    async submitReserve() {
      const f = this.reserveForm
      if (!f.customerName.trim()) {
        return uni.showToast({ title: this.$t('boss.tables.customerRequired'), icon: 'none' })
      }
      if (!/^\d{4}-\d{2}-\d{2}$/.test((f.bookDate || '').trim())) {
        return uni.showToast({ title: this.$t('boss.tables.bookDateInvalid'), icon: 'none' })
      }
      if (!/^\d{1,2}:\d{2}$/.test((f.reservedTime || '').trim())) {
        return uni.showToast({ title: this.$t('boss.tables.arrivalInvalid'), icon: 'none' })
      }
      if (!/^\d{1,2}:\d{2}$/.test((f.endTime || '').trim())) {
        return uni.showToast({ title: this.$t('boss.tables.endTimeInvalid'), icon: 'none' })
      }
      const guestCount = Number(f.guestCount || 0)
      if (!Number.isInteger(guestCount) || guestCount < 1 || guestCount > 99) {
        return uni.showToast({ title: this.$t('boss.tableManage.capacityInvalid'), icon: 'none' })
      }
      try {
        await boss.tableReserve({
          tableId: f.id,
          customerName: f.customerName.trim(),
          phone: (f.phone || '').trim(),
          bookDate: f.bookDate.trim(),
          reservedTime: f.reservedTime.trim(),
          endTime: f.endTime.trim(),
          guestCount,
          deposit: parseFloat(f.deposit) || 0,
          depositPaid: f.depositPaid
        })
        this.showReserve = false
        this.cancelMode()
        uni.showToast({ title: this.$t('boss.tables.reservedSuccess'), icon: 'success' })
        this.loadTables()
      } catch (e) {
        uni.showToast({ title: e.message || this.$t('boss.tables.reserveFailed'), icon: 'none' })
      }
    },

    /* ---------- 换台 / 并台 ---------- */
    startMove() {
      if (this.mode === 'move-src' || this.mode === 'move-dst') {
        this.cancelMode()
        return
      }
      this.mode = 'move-src'
    },

    startMerge() {
      if (this.mode === 'merge-src' || this.mode === 'merge-dst') {
        this.cancelMode()
        return
      }
      this.mode = 'merge-src'
    },

    cancelMode() {
      this.mode = ''
      this.pickId = 0
      this.pickNo = ''
    },

    confirmMove(t) {
      const srcNo = this.pickNo
      uni.showModal({
        title: this.$t('boss.tables.moveTitle'),
        content: this.$t('boss.tables.moveConfirm', { from: srcNo, to: t.tableNo }),
        confirmColor: '#2563EB',
        success: async res => {
          if (!res.confirm) return
          try {
            await boss.tableMove(this.pickId, t.id)
            this.cancelMode()
            uni.showToast({ title: this.$t('boss.tables.moveSuccess'), icon: 'success' })
            this.loadTables()
          } catch (e) {
            uni.showToast({ title: e.message || this.$t('boss.tables.moveFailed'), icon: 'none' })
          }
        }
      })
    },

    confirmMerge(t) {
      const srcNo = this.pickNo
      uni.showModal({
        title: this.$t('boss.tables.mergeTitle'),
        content: this.$t('boss.tables.mergeConfirm', { from: srcNo, to: t.tableNo }),
        confirmColor: '#2563EB',
        success: async res => {
          if (!res.confirm) return
          try {
            await boss.tableMerge(this.pickId, t.id)
            this.cancelMode()
            uni.showToast({ title: this.$t('boss.tables.mergeSuccess'), icon: 'success' })
            this.loadTables()
          } catch (e) {
            uni.showToast({ title: e.message || this.$t('boss.tables.mergeFailed'), icon: 'none' })
          }
        }
      })
    }
  }
}
</script>

<style scoped>
.tb-page {
  height: 100vh;
  background: #F4F6FA;
  display: flex;
  flex-direction: column;
}

/* ===================== 导航栏 ===================== */
.nb {
  flex: 0 0 auto;
  min-height: 50px;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 14px 4px;
  padding-top: calc(6px + env(safe-area-inset-top));
  background: #fff;
  box-sizing: content-box;
}

.nb-btn {
  width: 30px;
  height: 30px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #0F172A;
  flex: 0 0 auto;
}

.nb-title-wrap {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.nb-title {
  font-size: 17px;
  font-weight: 600;
  letter-spacing: -0.3px;
  color: #0F172A;
}

.nb-chips {
  display: flex;
  align-items: center;
  gap: 4px;
}

.chip {
  font-size: 10.5px;
  color: #64748B;
  background: #F1F5F9;
  border-radius: 4px;
  padding: 2px 5px;
  line-height: 1;
  font-variant-numeric: tabular-nums;
}

.chip-n {
  font-weight: 600;
}

.chip.c-blue { background: #EFF5FF; color: #2563EB; }
.chip.c-orange { background: #FEF2E7; color: #C2410C; }
.chip.c-red { background: #FEECEC; color: #DC2626; }

.nb-right {
  margin-left: auto;
  display: flex;
  align-items: center;
  color: #475569;
}

/* ===================== 操作栏 ===================== */
.ops {
  flex: 0 0 auto;
  display: flex;
  gap: 8px;
  padding: 8px 14px 10px;
  background: #fff;
}

.op-btn {
  display: flex;
  align-items: center;
  gap: 4px;
  height: 32px;
  padding: 0 12px;
  border-radius: 9px;
  background: #F1F5F9;
  color: #334155;
  font-size: 12.5px;
}

.op-btn.primary {
  background: #2563EB;
  color: #fff;
}

.op-btn.on {
  background: #DBEAFE;
  color: #1D4ED8;
  box-shadow: inset 0 0 0 1px #2563EB;
}

.mode-tip {
  flex: 0 0 auto;
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 8px 14px 0;
  padding: 8px 12px;
  border-radius: 10px;
  background: #EFF5FF;
  border: 1px solid #CFE0FB;
  color: #1D4ED8;
  font-size: 12.5px;
}

.mode-cancel {
  margin-left: auto;
  font-weight: 600;
}

/* ===================== 内容区 ===================== */
.body {
  flex: 1;
  min-height: 0;
  padding: 12px 14px 0;
  padding-bottom: calc(20px + env(safe-area-inset-bottom));
  box-sizing: border-box;
}

.tabs-row {
  display: flex;
  align-items: center;
  gap: 10px;
}

.tabs {
  flex: 1;
  min-width: 0;
  white-space: nowrap;
}

.tabs-inner {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding-right: 4px;
}

.tab {
  display: inline-flex;
  align-items: center;
  height: 32px;
  padding: 0 14px;
  border-radius: 16px;
  background: #fff;
  border: 1px solid #E2E8F2;
  color: #475569;
  font-size: 13px;
  flex: 0 0 auto;
}

.tab.on {
  background: #2563EB;
  border-color: #2563EB;
  color: #fff;
}

.legend {
  flex: 0 0 auto;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.lg {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 10px;
  color: #94A3B8;
}

.dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
}

.d-gray { background: #CBD5E1; }
.d-blue { background: #2563EB; }
.d-orange { background: #F59E0B; }
.d-red { background: #DC2626; }

/* ===================== 桌台网格 ===================== */
.grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  margin-top: 12px;
}

.tcard {
  position: relative;
  background: #fff;
  border: 1px solid #E8EDF5;
  border-left-width: 3px;
  border-radius: 12px;
  padding: 11px 12px 10px 13px;
  min-height: 108px;
  display: flex;
  flex-direction: column;
  transition: opacity 0.15s;
}

.tcard.dim { opacity: 0.35; }

.tcard.dining { border-left-color: #2563EB; }
.tcard.idle { border-left-color: #CBD5E1; }
.tcard.reserved {
  border-left-color: #F59E0B;
  background: #FFFBF3;
}
.tcard.cleaning {
  border-left-color: #DC2626;
  background: #FFF8F6;
}

.tc-top {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
}

.tc-no {
  font-size: 17px;
  font-weight: 700;
  color: #0F172A;
  letter-spacing: 0.3px;
}

.tcard.dining .tc-no { color: #2563EB; }
.tcard.reserved .tc-no, .tcard.cleaning .tc-no { color: #C2410C; }
.tcard.idle .tc-no { color: #94A3B8; }

.tc-dur {
  font-size: 11px;
  color: #A5B0C0;
  font-variant-numeric: tabular-nums;
}

.tc-sub {
  margin-top: 4px;
  font-size: 11.5px;
  color: #8A94A6;
}

.tc-bar {
  margin-top: 9px;
  height: 4px;
  border-radius: 2px;
  background: #EDF1F7;
  overflow: hidden;
}

.tc-bar-in {
  height: 100%;
  border-radius: 2px;
  background: #2563EB;
}

.tc-prog {
  margin-top: 6px;
  font-size: 10.5px;
  color: #94A3B8;
}

.tc-idle-tip, .tc-clean-tip {
  margin-top: 9px;
  font-size: 10.5px;
  color: #B6C0CE;
}

.tc-clean-tip { color: #D97706; }

.tc-dep {
  margin-top: 9px;
  font-size: 11px;
  color: #C2410C;
}

.tc-dep.unpaid { color: #94A3B8; }

.tc-foot {
  margin-top: auto;
  padding-top: 8px;
  display: flex;
  align-items: baseline;
  justify-content: space-between;
}

.tc-amount {
  font-size: 16px;
  font-weight: 700;
  color: #0F172A;
  font-variant-numeric: tabular-nums;
}

.tc-customer {
  font-size: 14px;
  font-weight: 600;
  color: #C2410C;
}

.tc-idle-txt {
  font-size: 14px;
  font-weight: 600;
  color: #B6C0CE;
}

.tc-left {
  font-size: 10.5px;
  color: #C2410C;
  opacity: 0.75;
}

/* ===================== 弹层 ===================== */
.mask {
  position: fixed;
  left: 0;
  top: 0;
  right: 0;
  bottom: 0;
  background: rgba(15, 23, 42, 0.45);
  z-index: 100;
  display: flex;
  align-items: flex-end;
}

.sheet {
  width: 100%;
  background: #fff;
  border-radius: 18px 18px 0 0;
  padding: 18px 18px calc(16px + env(safe-area-inset-bottom));
  box-sizing: border-box;
}

.sh-title {
  font-size: 15.5px;
  font-weight: 600;
  color: #0F172A;
  margin-bottom: 14px;
}

.fld {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 0;
  border-bottom: 1px solid #F1F5F9;
}

.fld-l {
  flex: 0 0 76px;
  font-size: 13.5px;
  color: #475569;
}

.fld-in {
  flex: 1;
  font-size: 14px;
  color: #0F172A;
}

.switch {
  width: 42px;
  height: 24px;
  border-radius: 12px;
  background: #E2E8F0;
  padding: 2px;
  box-sizing: border-box;
  transition: background 0.15s;
}

.switch.on { background: #2563EB; }

.switch-dot {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: #fff;
  transition: transform 0.15s;
}

.switch.on .switch-dot { transform: translateX(18px); }

.sh-tip {
  margin-top: 10px;
  font-size: 11.5px;
  color: #94A3B8;
}

.sh-btns {
  display: flex;
  gap: 10px;
  margin-top: 16px;
}

.sh-btn {
  flex: 1;
  height: 42px;
  border-radius: 11px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 14.5px;
  font-weight: 500;
}

.sh-btn.ghost {
  background: #F1F5F9;
  color: #475569;
}

.sh-btn.main {
  background: #2563EB;
  color: #fff;
}

/* ===================== 骨架屏 / 空态 ===================== */
.sk-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  margin-top: 12px;
}

.sk-block {
  background: linear-gradient(90deg, #ECEFF4, #F6F8FB, #ECEFF4);
  border-radius: 12px;
}

.sk-card {
  height: 108px;
}

.empty {
  padding: 60px 20px 0;
  text-align: center;
}

.empty-ic {
  width: 60px;
  height: 60px;
  margin: 0 auto 14px;
  border-radius: 50%;
  background: #FEF2E7;
  color: #C2410C;
  display: flex;
  align-items: center;
  justify-content: center;
}

.empty-ic.blue {
  background: #EFF5FF;
  color: #2563EB;
}

.empty-title {
  font-size: 15px;
  color: #0F172A;
  font-weight: 600;
}

.empty-sub {
  font-size: 12.5px;
  color: #8A94A6;
  margin-top: 7px;
  line-height: 1.6;
}

.empty-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 40px;
  padding: 0 26px;
  margin-top: 20px;
  border-radius: 11px;
  background: #2563EB;
  color: #fff;
  font-size: 14px;
  font-weight: 500;
}

.ver {
  text-align: center;
  font-size: 11px;
  color: #B6C0CE;
  margin: 16px 0 6px;
}
</style>
