<template>
  <view class="tb-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">桌台点餐</view>
        <view class="nb-chips">
          <text class="chip">空闲 <text class="chip-n">{{ summary.idle || 0 }}</text></text>
          <text class="chip c-blue">用餐 <text class="chip-n">{{ summary.dining || 0 }}</text></text>
          <text class="chip c-orange">预订 <text class="chip-n">{{ summary.reserved || 0 }}</text></text>
          <text class="chip c-red">待清 <text class="chip-n">{{ summary.cleaning || 0 }}</text></text>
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
        <text>添加桌台</text>
      </view>
      <view class="op-btn" :class="{ on: mode === 'merge-src' || mode === 'merge-dst' }" @click="startMerge">
        <lsf-icon name="merge" :size="14" />
        <text>并台</text>
      </view>
      <view class="op-btn" :class="{ on: mode === 'move-src' || mode === 'move-dst' }" @click="startMove">
        <lsf-icon name="swap" :size="14" />
        <text>换台</text>
      </view>
      <view class="op-btn primary" :class="{ on: mode === 'reserve' }" @click="startReserve">
        <lsf-icon name="book" :size="14" />
        <text>新增预订</text>
      </view>
    </view>
    <view v-if="modeTip" class="mode-tip" @click="cancelMode">
      {{ modeTip }}
      <text class="mode-cancel">取消</text>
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
              <text>{{ a }}</text>
            </view>
          </view>
        </scroll-view>
        <view class="legend">
          <text class="lg"><text class="dot d-gray"></text>空闲</text>
          <text class="lg"><text class="dot d-blue"></text>用餐中</text>
          <text class="lg"><text class="dot d-orange"></text>已预订</text>
          <text class="lg"><text class="dot d-red"></text>待清台</text>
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
        <view class="empty-title">桌台数据加载失败</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="loadTables">
          <text>重新加载</text>
        </view>
      </view>

      <template v-else>
        <!-- 空态 -->
        <view v-if="!filteredList.length" class="empty">
          <view class="empty-ic blue"><lsf-icon name="table" :size="26" /></view>
          <view class="empty-title">该区域暂无桌台</view>
          <view class="empty-sub">点击顶部「添加桌台」创建第一张桌台</view>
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
              <text v-if="t.state === 'dining' && t.duration" class="tc-dur">{{ t.duration }} 分钟</text>
              <text v-else-if="t.state === 'cleaning'" class="tc-dur">刚结账</text>
              <text v-else-if="t.state === 'idle'" class="tc-dur">—</text>
            </view>
            <view class="tc-sub">
              <text>{{ t.people }}人桌</text>
              <text v-if="t.waiter"> · {{ t.waiter }}</text>
              <text v-else-if="t.state === 'reserved'"> · 预订 {{ t.reservedTime }}</text>
              <text v-else-if="t.state === 'cleaning'"> · 待清台</text>
            </view>

            <!-- 用餐中：进度条 + 上菜进度 -->
            <template v-if="t.state === 'dining'">
              <view class="tc-bar"><view class="tc-bar-in" :style="{ width: barWidth(t) }"></view></view>
              <view class="tc-prog">已点 {{ t.orderedCount }} 道 · 已上 {{ t.servedCount }} 道</view>
            </template>
            <!-- 已预订 -->
            <template v-else-if="t.state === 'reserved'">
              <view class="tc-dep" :class="{ unpaid: !t.depositPaid }">
                预订金 ¥{{ t.deposit }} · {{ t.depositPaid ? '已付' : '未付' }}
              </view>
            </template>
            <!-- 待清台 -->
            <template v-else-if="t.state === 'cleaning'">
              <view class="tc-clean-tip">已通知服务员清台</view>
            </template>
            <!-- 空闲 -->
            <template v-else>
              <view class="tc-idle-tip">可开台 · 空闲中</view>
            </template>

            <view class="tc-foot">
              <text v-if="t.state === 'dining' || t.state === 'cleaning'" class="tc-amount">¥{{ t.amount }}</text>
              <text v-else-if="t.state === 'reserved'" class="tc-customer">{{ t.customerName }}</text>
              <text v-else class="tc-idle-txt">空闲</text>
              <text v-if="t.state === 'reserved'" class="tc-left">还有{{ t.remainingTime }}</text>
            </view>
          </view>
        </view>

        <view class="ver">数据实时同步收银台 · 操作自动写入日志</view>
      </template>
    </scroll-view>

    <!-- ============ 添加/编辑桌台弹层 ============ -->
    <view v-if="showAdd" class="mask" @click="showAdd = false">
      <view class="sheet" @click.stop>
        <view class="sh-title">{{ addForm.id ? '编辑桌台' : '添加桌台' }}</view>
        <view class="fld">
          <text class="fld-l">桌台编号</text>
          <input class="fld-in" v-model="addForm.tableNo" placeholder="如 A11" />
        </view>
        <view class="fld">
          <text class="fld-l">所属区域</text>
          <input class="fld-in" v-model="addForm.area" placeholder="如 大厅 / 包间 / 二楼" />
        </view>
        <view class="fld">
          <text class="fld-l">容纳人数</text>
          <input class="fld-in" v-model="addForm.people" type="number" placeholder="4" />
        </view>
        <view class="sh-btns">
          <view class="sh-btn ghost" @click="showAdd = false"><text>取消</text></view>
          <view class="sh-btn main" @click="submitAdd"><text>保存</text></view>
        </view>
      </view>
    </view>

    <!-- ============ 开台弹层 ============ -->
    <view v-if="showOpen" class="mask" @click="showOpen = false">
      <view class="sheet" @click.stop>
        <view class="sh-title">开台 · {{ openForm.tableNo }}</view>
        <view class="fld">
          <text class="fld-l">用餐人数</text>
          <input class="fld-in" v-model="openForm.people" type="number" placeholder="几位客人" />
        </view>
        <view class="sh-tip">将创建一张「进行中」订单，服务员默认为当前登录人</view>
        <view class="sh-btns">
          <view class="sh-btn ghost" @click="showOpen = false"><text>取消</text></view>
          <view class="sh-btn main" @click="submitOpen"><text>确认开台</text></view>
        </view>
      </view>
    </view>

    <!-- ============ 新增预订弹层 ============ -->
    <view v-if="showReserve" class="mask" @click="showReserve = false">
      <view class="sheet" @click.stop>
        <view class="sh-title">新增预订 · {{ reserveForm.tableNo }}</view>
        <view class="fld">
          <text class="fld-l">预订人</text>
          <input class="fld-in" v-model="reserveForm.customerName" placeholder="客人姓名" />
        </view>
        <view class="fld">
          <text class="fld-l">到店时间</text>
          <input class="fld-in" v-model="reserveForm.reservedTime" placeholder="18:30" />
        </view>
        <view class="fld">
          <text class="fld-l">预订金</text>
          <input class="fld-in" v-model="reserveForm.deposit" type="digit" placeholder="0" />
        </view>
        <view class="fld">
          <text class="fld-l">预订金已收</text>
          <view class="switch" :class="{ on: reserveForm.depositPaid }" @click="reserveForm.depositPaid = !reserveForm.depositPaid">
            <view class="switch-dot"></view>
          </view>
        </view>
        <view class="sh-btns">
          <view class="sh-btn ghost" @click="showReserve = false"><text>取消</text></view>
          <view class="sh-btn main" @click="submitReserve"><text>确认预订</text></view>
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
      addForm: { id: 0, tableNo: '', area: '', people: '4' },
      showOpen: false,
      openForm: { id: 0, tableNo: '', people: '4' },
      showReserve: false,
      reserveForm: { id: 0, tableNo: '', customerName: '', reservedTime: '', deposit: '', depositPaid: true }
    }
  },
  computed: {
    filteredList() {
      // 已停用桌台全端隐藏
      const visible = this.list.filter(t => t.state !== 'disabled')
      if (this.activeArea === '全部') return visible
      return visible.filter(t => t.area === this.activeArea)
    },
    modeTip() {
      const map = {
        'move-src': '换台：请点一张「用餐中」的桌作为源桌',
        'move-dst': `换台：将「${this.pickNo}」换到哪张空桌？`,
        'merge-src': '并台：请点一张「用餐中」的桌作为源桌',
        'merge-dst': `并台：将「${this.pickNo}」并入哪张用餐中的桌？`,
        'reserve': '预订：请点一张「空闲」的桌'
      }
      return map[this.mode] || ''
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

    /** 进入桌台管理页（双栏编辑/新增桌台） */
    goManage() {
      uni.navigateTo({ url: '/pages/boss/table-manage/table-manage' })
    },

    async refresh() {
      if (this.loading) return
      await this.loadTables()
      if (!this.error) uni.showToast({ title: '已刷新', icon: 'none' })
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
        if (!this.areas.includes(this.activeArea) && this.activeArea !== '全部') {
          this.activeArea = '全部'
        }
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return
        this.error = (e && (e.message || e.errMsg)) || '网络异常，请稍后重试'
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
        this.reserveForm = {
          id: t.id, tableNo: t.tableNo,
          customerName: '', reservedTime: '', deposit: '', depositPaid: true
        }
        this.showReserve = true
        return
      }

      // 常态点击
      if (t.state === 'idle') {
        uni.showActionSheet({
          itemList: ['开台', '新增预订'],
          success: res => {
            if (res.tapIndex === 0) {
              this.openForm = { id: t.id, tableNo: t.tableNo, people: String(t.people || 4) }
              this.showOpen = true
            } else {
              this.reserveForm = {
                id: t.id, tableNo: t.tableNo,
                customerName: '', reservedTime: '', deposit: '', depositPaid: true
              }
              this.showReserve = true
            }
          }
        })
      } else if (t.state === 'cleaning') {
        uni.showModal({
          title: '清台确认',
          content: `确定将 ${t.tableNo} 清台恢复为空闲吗？`,
          confirmColor: '#2563EB',
          success: async res => {
            if (!res.confirm) return
            try {
              await boss.tableClean(t.id)
              uni.showToast({ title: '已清台', icon: 'success' })
              this.loadTables()
            } catch (e) {
              uni.showToast({ title: e.message || '操作失败', icon: 'none' })
            }
          }
        })
      } else if (t.state === 'reserved') {
        uni.showModal({
          title: '取消预订',
          content: `确定取消 ${t.tableNo} 的预订（${t.customerName}）吗？`,
          confirmColor: '#DC2626',
          success: async res => {
            if (!res.confirm) return
            try {
              await boss.tableClean(t.id)
              uni.showToast({ title: '预订已取消', icon: 'success' })
              this.loadTables()
            } catch (e) {
              uni.showToast({ title: e.message || '操作失败', icon: 'none' })
            }
          }
        })
      } else if (t.state === 'dining') {
        uni.showActionSheet({
          itemList: ['换台（整单换到空桌）', '并台（并入其它用餐桌）'],
          success: res => {
            this.pickId = t.id
            this.pickNo = t.tableNo
            this.mode = res.tapIndex === 0 ? 'move-dst' : 'merge-dst'
          }
        })
      }
    },

    /* ---------- 添加桌台 ---------- */
    startAdd() {
      this.addForm = { id: 0, tableNo: '', area: this.activeArea === '全部' ? '' : this.activeArea, people: '4' }
      this.showAdd = true
    },

    async submitAdd() {
      const f = this.addForm
      if (!f.tableNo.trim() || !f.area.trim()) {
        return uni.showToast({ title: '请填写编号和区域', icon: 'none' })
      }
      try {
        await boss.tableSave({
          id: f.id,
          tableNo: f.tableNo.trim(),
          area: f.area.trim(),
          people: parseInt(f.people) || 4
        })
        this.showAdd = false
        uni.showToast({ title: '桌台已添加', icon: 'success' })
        this.loadTables()
      } catch (e) {
        uni.showToast({ title: e.message || '保存失败', icon: 'none' })
      }
    },

    /* ---------- 开台 ---------- */
    async submitOpen() {
      const f = this.openForm
      const people = parseInt(f.people) || 0
      if (people < 1) {
        return uni.showToast({ title: '请填写用餐人数', icon: 'none' })
      }
      try {
        await boss.tableOpen(f.id, people)
        this.showOpen = false
        uni.showToast({ title: '已开台', icon: 'success' })
        this.loadTables()
      } catch (e) {
        uni.showToast({ title: e.message || '开台失败', icon: 'none' })
      }
    },

    /* ---------- 新增预订 ---------- */
    startReserve() {
      if (this.mode === 'reserve') {
        this.cancelMode()
        return
      }
      const idle = this.list.filter(t => t.state === 'idle').length
      if (!idle) {
        return uni.showToast({ title: '当前没有空闲桌台可预订', icon: 'none' })
      }
      this.mode = 'reserve'
      uni.showToast({ title: '请点一张空闲桌', icon: 'none' })
    },

    async submitReserve() {
      const f = this.reserveForm
      if (!f.customerName.trim()) {
        return uni.showToast({ title: '请填写预订人', icon: 'none' })
      }
      if (!/^\d{1,2}:\d{2}$/.test(f.reservedTime.trim())) {
        return uni.showToast({ title: '到店时间格式如 18:30', icon: 'none' })
      }
      try {
        await boss.tableReserve({
          tableId: f.id,
          customerName: f.customerName.trim(),
          reservedTime: f.reservedTime.trim(),
          deposit: parseFloat(f.deposit) || 0,
          depositPaid: f.depositPaid
        })
        this.showReserve = false
        this.cancelMode()
        uni.showToast({ title: '预订成功', icon: 'success' })
        this.loadTables()
      } catch (e) {
        uni.showToast({ title: e.message || '预订失败', icon: 'none' })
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
        title: '换台确认',
        content: `确定将 ${srcNo} 整单换到 ${t.tableNo} 吗？`,
        confirmColor: '#2563EB',
        success: async res => {
          if (!res.confirm) return
          try {
            await boss.tableMove(this.pickId, t.id)
            this.cancelMode()
            uni.showToast({ title: '换台成功', icon: 'success' })
            this.loadTables()
          } catch (e) {
            uni.showToast({ title: e.message || '换台失败', icon: 'none' })
          }
        }
      })
    },

    confirmMerge(t) {
      const srcNo = this.pickNo
      uni.showModal({
        title: '并台确认',
        content: `确定将 ${srcNo} 的消费并入 ${t.tableNo} 吗？${srcNo} 将恢复空闲。`,
        confirmColor: '#2563EB',
        success: async res => {
          if (!res.confirm) return
          try {
            await boss.tableMerge(this.pickId, t.id)
            this.cancelMode()
            uni.showToast({ title: '并台成功', icon: 'success' })
            this.loadTables()
          } catch (e) {
            uni.showToast({ title: e.message || '并台失败', icon: 'none' })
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
