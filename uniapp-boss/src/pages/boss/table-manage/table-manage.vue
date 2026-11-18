<template>
  <view class="tm-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">{{ $t('boss.tableManage.title') }}</view>
        <view class="nb-sub">
          {{ $t('boss.tableManage.summary', { area: areaLabel(activeArea), total: areaList.length, busy: areaBusy, idle: areaIdle }) }}
        </view>
      </view>
      <view class="nb-right">
        <view class="ghost-btn" @click="backToMap">
          <lsf-icon name="table" :size="15" />
          <text>{{ $t('boss.tableManage.backMap') }}</text>
        </view>
        <view class="primary-btn" @click="startAdd">
          <lsf-icon name="plus" :size="14" />
          <text>{{ $t('boss.tableManage.addTable') }}</text>
        </view>
      </view>
    </view>

    <!-- ============ 双栏 ============ -->
    <view class="panes">
      <!-- 左侧：区域 + 桌台网格 -->
      <view class="pane-left">
        <view class="pl-head">
          <view class="pl-title">{{ $t('boss.tableManage.chooseArea') }}</view>
          <view class="pl-hint">{{ $t('boss.tableManage.areaHelp') }}</view>
        </view>
        <view class="pl-tabs">
          <scroll-view scroll-x :show-scrollbar="false" class="pl-tabs-scroll">
            <view class="pl-tabs-inner">
              <view
                v-for="a in areaTabs"
                :key="a"
                class="pl-tab"
                :class="{ on: a === activeArea }"
                @click="switchArea(a)"
                @longpress="renameArea(a)"
              >
                <text>{{ areaLabel(a) }}</text>
              </view>
            </view>
          </scroll-view>
          <view class="pl-count">
            {{ $t('boss.tableManage.areaCount', { count: areaList.length, total: list.length }) }}
          </view>
        </view>

        <!-- 骨架屏 -->
        <view v-if="loading && !loaded" class="skeleton">
          <view class="sk-grid">
            <view v-for="i in 8" :key="i" class="sk-block"></view>
          </view>
        </view>

        <!-- 加载失败 -->
        <view v-else-if="error" class="empty">
          <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
          <view class="empty-title">{{ error }}</view>
          <view class="empty-btn" @click="loadTables">{{ $t('boss.tableManage.reload') }}</view>
        </view>

        <!-- 空区域 -->
        <view v-else-if="!areaList.length" class="empty">
          <view class="empty-ic blue"><lsf-icon name="table" :size="26" /></view>
          <view class="empty-title">{{ $t('boss.tableManage.areaEmpty') }}</view>
          <view class="empty-sub">{{ $t('boss.tableManage.areaEmptyHelp') }}</view>
        </view>

        <!-- 桌台网格 -->
        <scroll-view v-else class="pl-body" scroll-y>
          <view class="tgrid">
            <view
              v-for="t in areaList"
              :key="t.id"
              class="tcell"
              :class="[t.state, { sel: form.id === t.id }]"
              @click="pick(t)"
            >
              <view class="tc-no">{{ t.tableNo }}</view>
              <view class="tc-info">{{ cardInfo(t) }}</view>
            </view>
          </view>
        </scroll-view>
      </view>

      <!-- 右侧：桌台设置 -->
      <view class="pane-right">
        <view class="pr-head">
          <view class="pr-title">{{ form.id ? $t('boss.tableManage.settingsTitle', { table: form.tableNo }) : $t('boss.tableManage.newTable') }}</view>
          <view class="pr-hint">{{ $t('boss.tableManage.saveHint') }}</view>
        </view>

        <scroll-view class="pr-body" scroll-y>
          <!-- 所属区域 -->
          <view class="frow">
            <view class="flabel">
              <text class="ft">{{ $t('boss.tableManage.area') }}</text>
              <text class="fh">{{ $t('boss.tableManage.autoGroup') }}</text>
            </view>
            <view class="fctrl seg">
              <view
                v-for="a in areaTabs"
                :key="a"
                class="seg-item"
                :class="{ on: form.area === a, dis: busyLock }"
                @click="setArea(a)"
              >
                <text>{{ areaLabel(a) }}</text>
              </view>
              <view class="seg-item add" @click="addArea">
                <lsf-icon name="plus" :size="12" />
              </view>
            </view>
          </view>

          <!-- 桌号 -->
          <view class="frow">
            <view class="flabel">
              <text class="ft">{{ $t('boss.tableManage.tableNo') }}</text>
              <text class="fh">{{ $t('boss.tableManage.unique') }}</text>
            </view>
            <view class="fctrl input-w">
              <input
                v-model="form.tableNo"
                class="finput"
                :disabled="busyLock"
                :placeholder="$t('boss.tableManage.tableNoPlaceholder')"
                placeholder-class="ph"
              />
            </view>
          </view>

          <!-- 容纳人数 -->
          <view class="frow">
            <view class="flabel">
              <text class="ft">{{ $t('boss.tableManage.capacity') }}</text>
            </view>
            <view class="fctrl input-w people">
              <input v-model="form.people" class="finput" type="number" placeholder="4" placeholder-class="ph" />
              <text class="unit">{{ $t('boss.tableManage.peopleUnit') }}</text>
            </view>
          </view>

          <!-- 桌型 -->
          <view class="frow">
            <view class="flabel">
              <text class="ft">{{ $t('boss.tableManage.tableType') }}</text>
            </view>
            <view class="fctrl seg">
              <view
                v-for="tp in tableTypes"
                :key="tp"
                class="seg-item"
                :class="{ on: form.tableType === tp }"
                @click="form.tableType = tp"
              >
                <text>{{ tableTypeLabel(tp) }}</text>
              </view>
            </view>
          </view>

          <!-- 开台服务员 -->
          <view class="frow">
            <view class="flabel">
              <text class="ft">{{ $t('boss.tableManage.waiter') }}</text>
              <text class="fh">{{ $t('boss.tableManage.waiterHelp') }}</text>
            </view>
            <view class="fctrl">
              <picker
                class="picker"
                mode="selector"
                :range="waiterOptions"
                range-key="label"
                @change="onWaiterChange"
              >
                <view class="picker-val">
                  <text :class="{ phv: !waiterLabel }">{{ waiterLabel || $t('boss.tableManage.defaultWaiter') }}</text>
                  <lsf-icon name="chev" :size="14" />
                </view>
              </picker>
            </view>
          </view>

          <!-- 可被预订 -->
          <view class="frow">
            <view class="flabel">
              <text class="ft">{{ $t('boss.tableManage.bookable') }}</text>
              <text class="fh">{{ $t('boss.tableManage.bookableHelp') }}</text>
            </view>
            <view class="fctrl">
              <switch
                class="sw"
                :checked="form.bookable"
                color="#FF7A2F"
                @change="e => (form.bookable = e.detail.value)"
              />
            </view>
          </view>

          <!-- 启用状态 -->
          <view class="frow">
            <view class="flabel">
              <text class="ft">{{ $t('boss.tableManage.enabled') }}</text>
              <text class="fh">{{ $t('boss.tableManage.enabledHelp') }}</text>
            </view>
            <view class="fctrl">
              <switch
                class="sw"
                :checked="form.enabled"
                color="#FF7A2F"
                @change="e => (form.enabled = e.detail.value)"
              />
            </view>
          </view>

          <!-- 押金说明 -->
          <view class="notice">
            <view class="nt-check"><lsf-icon name="check" :size="13" /></view>
            <view class="nt-text">
              {{ $t('boss.tableManage.depositNotice') }}
            </view>
          </view>
        </scroll-view>

        <!-- 底部按钮 -->
        <view class="pr-foot">
          <view
            v-if="form.id && form.enabled"
            class="btn-danger"
            @click="disableTable"
          >
            {{ $t('boss.tableManage.disable') }}
          </view>
          <view class="btn-save" @click="save">
            <lsf-icon name="check" :size="15" />
            <text>{{ $t('boss.tableManage.save') }}</text>
          </view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import LsfIcon from '@/components/lsf-icon/lsf-icon.vue'
import { goBackOr } from '@/utils/nav.js'

const TABLE_TYPES = ['方桌', '圆桌', '卡座', '包间']

export default {
  components: { LsfIcon },
  data() {
    return {
      loading: false,
      loaded: false,
      error: '',
      list: [],
      staff: [],
      areaTabs: [],
      areaRows: [],
      extraAreas: [],
      activeArea: '全部',
      tableTypes: TABLE_TYPES,
      form: this.blankForm()
    }
  },

  computed: {
    areas() {
      // 后端已有区域 + 本次会话新增的区域
      return [...this.areaTabs.filter(a => a !== '全部'), ...this.extraAreas]
    },
    areaList() {
      if (this.activeArea === '全部') return this.list
      return this.list.filter(t => t.area === this.activeArea)
    },
    areaBusy() {
      return this.areaList.filter(t => ['dining', 'reserved', 'cleaning'].includes(t.state)).length
    },
    areaIdle() {
      return this.areaList.filter(t => t.state === 'idle').length
    },
    busyLock() {
      // 使用中的桌台锁定桌号/区域
      if (!this.form.id) return false
      const t = this.list.find(x => x.id === this.form.id)
      return !!t && !['idle', 'disabled'].includes(t.state)
    },
    waiterOptions() {
      const opts = this.staff.map(s => ({
        no: s.employeeNo,
        label: `${s.name} ${s.employeeNo}`
      }))
      opts.unshift({ no: '', label: this.$t('boss.tableManage.defaultWaiter') })
      return opts
    },
    waiterLabel() {
      const f = this.waiterOptions.find(o => o.no === this.form.waiterNo)
      return f ? f.label : ''
    }
  },

  onLoad() {
    this.loadTables()
  },

  onPullDownRefresh() {
    this.loadTables().then(() => uni.stopPullDownRefresh())
  },

  methods: {
    blankForm() {
      return {
        id: 0,
        tableNo: '',
        area: '',
        people: '4',
        tableType: '方桌',
        waiterNo: '',
        bookable: true,
        enabled: true
      }
    },

    goBack() { goBackOr('/pages/boss/settings/settings') },
    areaLabel(area) {
      return area === '全部' ? this.$t('boss.orders.all') : area
    },
    tableTypeLabel(type) {
      const keys = { 方桌: 'tableSquare', 圆桌: 'tableRound', 卡座: 'tableBooth', 包间: 'tablePrivate' }
      return keys[type] ? this.$t('boss.tableManage.' + keys[type]) : type
    },

    backToMap() { this.goBack() },

    async loadTables() {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const data = await boss.tableList()
        this.list = data.list || []
        this.staff = data.staff || []
        try {
          const areaData = await boss.tableAreaList()
          this.areaRows = areaData.list || []
          this.areaTabs = ['全部', ...(areaData.areas || data.areas || [])]
        } catch (e) {
          this.areaTabs = ['全部', ...(data.areas || [])]
        }
        if (!this.areaTabs.includes(this.activeArea)) this.activeArea = '全部'
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.tables.networkError')
      } finally {
        this.loading = false
      }
    },

    switchArea(a) {
      this.activeArea = a
    },

    /** 左侧点桌台 → 信息同步到右侧 */
    pick(t) {
      const st = this.staff.find(s => s.name === t.waiter)
      this.form = {
        id: t.id,
        tableNo: t.tableNo,
        area: t.area,
        people: String(t.people),
        tableType: t.tableType || '方桌',
        waiterNo: st ? st.employeeNo : '',
        bookable: !!t.bookable,
        enabled: !!t.enabled
      }
    },

    /** 右上角添加桌台 → 右侧切到新增模式 */
    startAdd() {
      this.form = this.blankForm()
      if (this.activeArea !== '全部') this.form.area = this.activeArea
    },

    setArea(a) {
      if (this.busyLock) return
      this.form.area = a
    },

    addArea() {
      uni.showModal({
        title: this.$t('boss.tableManage.addAreaTitle'),
        editable: true,
        placeholderText: this.$t('boss.tableManage.addAreaPlaceholder'),
        success: async res => {
          if (!res.confirm) return
          const name = (res.content || '').trim()
          if (!name) {
            uni.showToast({ title: this.$t('boss.tableManage.areaNameRequired'), icon: 'none' })
            return
          }
          try {
            await boss.tableAreaSave({ action: 'create', name })
            await this.loadTables()
            this.form.area = name
            uni.showToast({ title: this.$t('boss.tableManage.areaSaved'), icon: 'success' })
          } catch (e) {
            uni.showToast({ title: e.message || this.$t('boss.tableManage.saveFailed'), icon: 'none' })
          }
        }
      })
    },

    renameArea(area) {
      if (!area || area === '全部') return
      const row = this.areaRows.find(a => a.name === area)
      if (!row || !row.id) return
      uni.showModal({
        title: this.$t('boss.tableManage.renameAreaTitle'),
        editable: true,
        content: area,
        placeholderText: area,
        success: async res => {
          if (!res.confirm) return
          const name = (res.content || '').trim()
          if (!name || name === area) return
          try {
            await boss.tableAreaSave({ action: 'rename', id: row.id, name })
            await this.loadTables()
            this.activeArea = name
            if (this.form.area === area) this.form.area = name
            uni.showToast({ title: this.$t('boss.tableManage.areaRenamed'), icon: 'success' })
          } catch (e) {
            uni.showToast({ title: e.message || this.$t('boss.tableManage.saveFailed'), icon: 'none' })
          }
        }
      })
    },

    onWaiterChange(e) {
      const opt = this.waiterOptions[Number(e.detail.value)]
      if (opt) this.form.waiterNo = opt.no
    },

    /** 卡片第二行文案 */
    cardInfo(t) {
      if (t.state === 'disabled') return `${this.$t('boss.tables.tablePeople', { count: t.people })} · ${this.tableTypeLabel(t.tableType)} · ${this.$t('boss.tableManage.disabled')}`
      if (t.state === 'reserved') return `${this.$t('boss.tables.tablePeople', { count: t.people })} · ${this.$t('boss.tableManage.reservedAt', { time: t.reservedTime || '' })}`
      if (t.state === 'dining') {
        return `${this.$t('boss.tables.tablePeople', { count: t.people })}${t.waiter ? ' · ' + t.waiter : ''} · ${this.$t('boss.tableManage.diningState')}`
      }
      if (t.state === 'cleaning') return `${this.$t('boss.tables.tablePeople', { count: t.people })} · ${this.$t('boss.tableManage.cleaningState')}`
      // 空闲
      let s = `${this.$t('boss.tables.tablePeople', { count: t.people })} · ${this.tableTypeLabel(t.tableType)} · ${this.$t('boss.tableManage.idleState')}`
      if (!t.bookable) s += ' · ' + this.$t('boss.tableManage.notBookable')
      return s
    },

    /** 保存（新增 / 编辑） */
    async save() {
      const f = this.form
      if (!f.area) return uni.showToast({ title: this.$t('boss.tableManage.missingArea'), icon: 'none' })
      if (!f.tableNo.trim()) return uni.showToast({ title: this.$t('boss.tableManage.missingTableNo'), icon: 'none' })
      const people = parseInt(f.people, 10)
      if (!(people >= 1 && people <= 99)) return uni.showToast({ title: this.$t('boss.tableManage.capacityInvalid'), icon: 'none' })

      const payload = {
        id: f.id,
        tableNo: f.tableNo.trim(),
        area: f.area,
        people,
        tableType: f.tableType,
        bookable: f.bookable ? 1 : 0,
        enabled: f.enabled ? 1 : 0,
        waiterNo: f.waiterNo
      }
      try {
        const res = await boss.tableSave(payload)
        uni.showToast({ title: res.message || this.$t('boss.tableManage.saved'), icon: 'none' })
        await this.loadTables()
        // 保存后选回该桌
        const found = this.list.find(t => t.area === payload.area && t.tableNo === payload.tableNo)
        if (found) this.pick(found)
      } catch (e) {
        if (e && e.code === 401) return
        uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.tableManage.saveFailed'), icon: 'none' })
      }
    },

    /** 停用桌台 */
    disableTable() {
      const f = this.form
      if (!f.id) return
      uni.showModal({
        title: this.$t('boss.tableManage.disableTitle'),
        content: this.$t('boss.tableManage.disableConfirm', { area: f.area, table: f.tableNo }),
        confirmColor: '#DC2626',
        success: async res => {
          if (!res.confirm) return
          try {
            const st = this.list.find(x => x.id === f.id)
            await boss.tableSave({
              id: f.id,
              tableNo: f.tableNo,
              area: f.area,
              people: parseInt(f.people, 10) || 4,
              tableType: f.tableType,
              bookable: f.bookable ? 1 : 0,
              enabled: 0,
              waiterNo: f.waiterNo,
              keepBusy: !!(st && !['idle', 'disabled'].includes(st.state))
            })
            uni.showToast({ title: this.$t('boss.tableManage.disabledToast'), icon: 'none' })
            await this.loadTables()
            const found = this.list.find(t => t.id === f.id)
            if (found) this.pick(found)
          } catch (e) {
            if (e && e.code === 401) return
            uni.showToast({ title: (e && (e.message || e.errMsg)) || this.$t('boss.tableManage.operationFailed'), icon: 'none' })
          }
        }
      })
    }
  }
}
</script>

<style scoped>
.tm-page {
  min-height: 100vh;
  background: #f3f5f9;
  display: flex;
  flex-direction: column;
}

/* ============ 导航栏 ============ */
.nb {
  display: flex;
  align-items: center;
  padding: 12px 16px;
  background: #fff;
  border-bottom: 1px solid #eef1f6;
}
.nb-btn {
  width: 36px;
  height: 36px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #334155;
}
.nb-title-wrap {
  flex: 1;
  min-width: 0;
  margin-left: 4px;
}
.nb-title {
  font-size: 17px;
  font-weight: 700;
  color: #1e293b;
}
.nb-sub {
  margin-top: 2px;
  font-size: 12px;
  color: #94a3b8;
}
.nb-right {
  display: flex;
  align-items: center;
  gap: 8px;
}
.ghost-btn {
  display: flex;
  align-items: center;
  gap: 5px;
  height: 34px;
  padding: 0 12px;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  color: #475569;
  font-size: 13px;
  background: #fff;
}
.primary-btn {
  display: flex;
  align-items: center;
  gap: 5px;
  height: 34px;
  padding: 0 14px;
  border-radius: 9px;
  color: #fff;
  font-size: 13px;
  font-weight: 600;
  background: linear-gradient(135deg, #ff9a3c, #ff7a2f);
  box-shadow: 0 4px 10px rgba(255, 122, 47, 0.3);
}

/* ============ 双栏布局 ============ */
.panes {
  flex: 1;
  display: flex;
  align-items: stretch;
  gap: 14px;
  padding: 14px;
}
.pane-left {
  flex: 1.35;
  min-width: 0;
  background: #fff;
  border-radius: 16px;
  padding: 18px;
  display: flex;
  flex-direction: column;
}
.pane-right {
  flex: 1;
  min-width: 340px;
  background: #fff;
  border-radius: 16px;
  padding: 18px;
  display: flex;
  flex-direction: column;
}
@media (max-width: 750px) {
  .panes {
    flex-direction: column;
  }
  .pane-right {
    min-width: 0;
  }
  .pl-body {
    max-height: 46vh;
  }
}

/* ============ 左侧 ============ */
.pl-title {
  font-size: 16px;
  font-weight: 700;
  color: #1e293b;
}
.pl-hint {
  margin-top: 3px;
  font-size: 12px;
  color: #94a3b8;
}
.pl-tabs {
  margin-top: 12px;
  display: flex;
  align-items: center;
  gap: 10px;
}
.pl-tabs-scroll {
  flex: 1;
  min-width: 0;
  white-space: nowrap;
}
.pl-tabs-inner {
  display: inline-flex;
  gap: 8px;
}
.pl-tab {
  padding: 7px 16px;
  border-radius: 9px;
  background: #f4f6fa;
  color: #64748b;
  font-size: 13px;
}
.pl-tab.on {
  background: #eaf1ff;
  color: #2563eb;
  font-weight: 600;
}
.pl-count {
  flex-shrink: 0;
  font-size: 12px;
  color: #94a3b8;
}
.pl-count .hl {
  color: #2563eb;
  font-weight: 700;
}
.pl-body {
  flex: 1;
  margin-top: 14px;
  min-height: 200px;
}

.tgrid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
  gap: 10px;
}
.tcell {
  border: 1.5px solid #e8edf4;
  border-radius: 12px;
  padding: 12px 12px 10px;
  background: #fff;
  transition: all 0.15s;
}
.tcell .tc-no {
  font-size: 17px;
  font-weight: 800;
  color: #334155;
  font-variant-numeric: tabular-nums;
}
.tcell .tc-info {
  margin-top: 5px;
  font-size: 11px;
  color: #94a3b8;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.tcell.dining {
  border-color: #bfd6ff;
  background: #f5f9ff;
}
.tcell.dining .tc-no {
  color: #2563eb;
}
.tcell.reserved {
  border-color: #fde9c8;
  background: #fffaf1;
}
.tcell.reserved .tc-no {
  color: #d97706;
}
.tcell.cleaning {
  border-color: #fbd5d5;
  background: #fff7f7;
}
.tcell.cleaning .tc-no {
  color: #dc2626;
}
.tcell.disabled {
  border-color: #eef1f6;
  background: #f8fafc;
}
.tcell.disabled .tc-no {
  color: #b6c2d2;
}
.tcell.sel {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
  background: #f0f6ff;
}

/* 骨架屏 / 空态 */
.skeleton,
.empty {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 30px 0;
}
.sk-grid {
  width: 100%;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
  gap: 10px;
}
.sk-block {
  height: 66px;
  border-radius: 12px;
  background: linear-gradient(90deg, #f1f4f8 25%, #e8edf4 50%, #f1f4f8 75%);
  background-size: 200% 100%;
  animation: shine 1.2s infinite;
}
@keyframes shine {
  to {
    background-position: -200% 0;
  }
}
.empty-ic {
  width: 54px;
  height: 54px;
  border-radius: 16px;
  background: #f1f4f8;
  color: #b6c2d2;
  display: flex;
  align-items: center;
  justify-content: center;
}
.empty-ic.blue {
  background: #eaf1ff;
  color: #2563eb;
}
.empty-title {
  margin-top: 10px;
  font-size: 14px;
  color: #475569;
  font-weight: 600;
}
.empty-sub {
  margin-top: 4px;
  font-size: 12px;
  color: #94a3b8;
}
.empty-btn {
  margin-top: 12px;
  padding: 8px 22px;
  border-radius: 9px;
  background: #2563eb;
  color: #fff;
  font-size: 13px;
}

/* ============ 右侧表单 ============ */
.pr-title {
  font-size: 16px;
  font-weight: 700;
  color: #1e293b;
}
.pr-hint {
  margin-top: 3px;
  font-size: 12px;
  color: #94a3b8;
}
.pr-body {
  flex: 1;
  margin-top: 6px;
  min-height: 0;
}
.frow {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 13px 0;
  border-bottom: 1px solid #f3f5f9;
}
.frow:last-of-type {
  border-bottom: none;
}
.flabel {
  flex-shrink: 0;
  display: flex;
  flex-direction: column;
}
.ft {
  font-size: 14px;
  font-weight: 600;
  color: #334155;
}
.fh {
  margin-top: 2px;
  font-size: 11px;
  color: #94a3b8;
}
.fctrl {
  display: flex;
  align-items: center;
  min-width: 0;
}
.seg {
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 6px;
}
.seg-item {
  padding: 7px 14px;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  background: #fff;
  color: #64748b;
  font-size: 13px;
}
.seg-item.on {
  border-color: #2563eb;
  background: #eaf1ff;
  color: #2563eb;
  font-weight: 600;
}
.seg-item.dis {
  opacity: 0.55;
}
.seg-item.add {
  padding: 7px 10px;
  color: #94a3b8;
}
.input-w {
  width: 170px;
  justify-content: flex-end;
}
.finput {
  height: 36px;
  padding: 0 12px;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  background: #fff;
  font-size: 14px;
  color: #1e293b;
  text-align: right;
  width: 100%;
  box-sizing: border-box;
}
.finput[disabled] {
  background: #f6f8fb;
  color: #94a3b8;
}
.ph {
  color: #cbd5e1;
}
.people .unit {
  margin-left: 8px;
  font-size: 13px;
  color: #94a3b8;
}
.picker-val {
  display: flex;
  align-items: center;
  gap: 6px;
  height: 36px;
  padding: 0 12px;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  font-size: 13px;
  color: #1e293b;
}
.phv {
  color: #cbd5e1;
}
.sw {
  transform: scale(0.85);
}

.notice {
  margin-top: 12px;
  display: flex;
  gap: 9px;
  padding: 12px;
  border-radius: 11px;
  background: #fff9ec;
  border: 1px solid #fbe9bd;
}
.nt-check {
  flex-shrink: 0;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: #f59e0b;
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-top: 1px;
}
.nt-text {
  font-size: 12px;
  line-height: 1.65;
  color: #92700c;
}

/* ============ 底部按钮 ============ */
.pr-foot {
  margin-top: 12px;
  padding-top: 14px;
  border-top: 1px solid #f3f5f9;
  display: flex;
  gap: 10px;
}
.btn-danger {
  flex: 1;
  height: 44px;
  border-radius: 12px;
  border: 1px solid #fbd5d5;
  background: #fff7f7;
  color: #dc2626;
  font-size: 14px;
  font-weight: 600;
  display: flex;
  align-items: center;
  justify-content: center;
}
.btn-save {
  flex: 2;
  height: 44px;
  border-radius: 12px;
  background: linear-gradient(135deg, #ff9a3c, #ff7a2f);
  color: #fff;
  font-size: 15px;
  font-weight: 700;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  box-shadow: 0 5px 14px rgba(255, 122, 47, 0.32);
}
</style>
