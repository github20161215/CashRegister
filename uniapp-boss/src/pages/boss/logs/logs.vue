<template>
  <view class="logs-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">
          <text>{{ $t('boss.logs.title') }}</text>
          <text v-if="summary.total" class="nb-sub">{{ $t('boss.logs.count', { count: summary.total }) }}</text>
        </view>
      </view>
      <view class="nb-right">
        <view class="nb-print" :class="{ busy: printing }" @click="netPrint">
          <lsf-icon name="print" :size="16" />
          <text>{{ printing ? $t('boss.logs.printing') : $t('boss.logs.print') }}</text>
        </view>
        <view class="nb-btn" @click="refresh">
          <lsf-icon name="refresh" :size="20" />
        </view>
      </view>
    </view>

    <!-- ============ 内容 ============ -->
    <scroll-view class="body" scroll-y>
      <!-- 顶部汇总 -->
      <view v-if="loaded" class="sum-card">
        <view class="sum">
          <view class="sum-num">{{ summary.total || 0 }}</view>
          <view class="sum-label">{{ $t('boss.logs.recordTotal') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num c-blue">{{ summary.todayCount || 0 }}</view>
          <view class="sum-label">{{ $t('boss.logs.todayOps') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num c-orange">{{ summary.importantCount || 0 }}</view>
          <view class="sum-label">{{ $t('boss.logs.important') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num c-gray">{{ summary.staffCount || 0 }}</view>
          <view class="sum-label">{{ $t('boss.logs.staffCount') }}</view>
        </view>
      </view>

      <!-- 角色筛选 -->
      <scroll-view v-if="roles.length" class="tabs" scroll-x :show-scrollbar="false">
        <view class="tabs-inner">
          <view
            v-for="r in roles"
            :key="r.name"
            class="tab"
            :class="{ on: r.name === activeRole }"
            @click="switchRole(r.name)"
          >
            <text class="tab-name">{{ r.name === '全部' ? $t('boss.logs.all') : roleLabel(r.name) }}</text>
            <text class="tab-c">{{ r.count }}</text>
          </view>
        </view>
      </scroll-view>

      <view v-if="shopName" class="scope-tip">
        <lsf-icon name="store" :size="13" />
        <text v-if="scope === 'all'">{{ $t('boss.logs.scopeAll') }}</text>
        <text v-else>{{ $t('boss.logs.scopeShop', { shop: shopName }) }}</text>
      </view>

      <!-- 骨架屏 -->
      <view v-if="loading && !loaded" class="skeleton">
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
        <view class="sk-block sk-card"></view>
      </view>

      <!-- 加载失败 -->
      <view v-else-if="error && !loaded" class="empty">
        <view class="empty-ic"><lsf-icon name="warn" :size="26" /></view>
        <view class="empty-title">{{ $t('boss.logs.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="loadLogs(1)">
          <text>{{ $t('boss.logs.reload') }}</text>
        </view>
      </view>

      <template v-else>
        <!-- 空态 -->
        <view v-if="!list.length" class="empty">
          <view class="empty-ic blue"><lsf-icon name="log" :size="26" /></view>
          <view class="empty-title">{{ $t('boss.logs.empty') }}</view>
          <view class="empty-sub">
            {{ activeRole === '全部' ? $t('boss.logs.emptyAll') : $t('boss.logs.emptyRole', { role: roleLabel(activeRole) }) }}
          </view>
        </view>

        <!-- 日志卡片 -->
        <view v-for="it in list" :key="it.id" class="log">
          <view class="log-top">
            <view class="av" :class="roleCls(it.role)">{{ avatarOf(it.operator) }}</view>
            <view class="who">
              <text class="who-name">{{ it.operator }}</text>
              <text class="role-tag" :class="roleCls(it.role)">{{ roleLabel(it.role) }}</text>
            </view>
            <text class="log-time">{{ fmtTime(it.time) }}</text>
          </view>

          <view class="log-act">
            <text class="act-txt">{{ it.action }}</text>
            <text v-if="it.levelText" class="lv-tag" :class="it.level === 'danger' ? 'red' : 'orange'">
              {{ levelLabel(it.levelText) }}
            </text>
          </view>

          <view v-if="it.detail" class="log-detail">{{ it.detail }}</view>

          <view class="log-foot">
            <text v-if="it.target && it.target !== it.operatorNo" class="foot-item">
              <lsf-icon name="chev" :size="11" />
              <text>{{ it.target }}</text>
            </text>
            <text v-if="it.device" class="foot-item">
              <lsf-icon name="device" :size="11" />
              <text>{{ it.device }}</text>
            </text>
            <text v-if="it.operatorNo" class="foot-item mono">{{ it.operatorNo }}</text>
          </view>
        </view>

        <!-- 分页（游标式：上一页 / 下一页，深翻页不退化） -->
        <view v-if="total > pageSize" class="pager">
          <view class="pg-btn" :class="{ dis: page <= 1 || loading }" @click="goPrev">
            <lsf-icon name="back" :size="15" />
            <text>{{ $t('boss.logs.previous') }}</text>
          </view>
          <view class="pg-btn" :class="{ dis: page >= pages || loading }" @click="goNext">
            <text>{{ $t('boss.logs.next') }}</text>
            <lsf-icon name="chev" :size="15" />
          </view>
        </view>

        <view class="pager-tip">
          <text>{{ $t('boss.logs.pageInfo', { size: pageSize, page, pages, total }) }}</text>
        </view>

        <view class="ver">{{ $t('boss.logs.footer') }}</view>
      </template>
    </scroll-view>
  </view>
</template>

<script>
import boss from '@/api/boss.js'
import storage from '@/utils/storage.js'
import LsfIcon from '@/components/lsf-icon/lsf-icon.vue'
import { goBackOr } from '@/utils/nav.js'

const PAGE_SIZE = 10
// 角色 → 头像/标签配色
const ROLE_CLS = {
  店长: 'blue',
  管理员: 'blue',
  老板: 'blue',
  经理: 'blue',
  收银员: 'green',
  服务员: 'orange',
  后厨: 'purple',
  系统: 'gray'
}

export default {
  components: { LsfIcon },
  data() {
    return {
      loading: false,
      loaded: false,
      error: '',
      list: [],
      page: 1,
      pages: 1,
      total: 0,
      pageSize: PAGE_SIZE,
      roles: [],
      activeRole: '全部',
      keyword: '',
      summary: {},
      shopName: '',
      scope: 'shop',
      printing: false,   // 网络打印请求进行中
      // 游标分页状态：当前页首尾 id + 各页尾 id（供刷新当前页定位）
      curFirstId: 0,
      curLastId: 0,
      pageAnchors: {}
    }
  },
  onLoad() {
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
    this.loadLogs(1)
  },
  onPullDownRefresh() {
    this.reloadCurrent().then(() => uni.stopPullDownRefresh())
  },
  methods: {
    goBack() { goBackOr('/pages/boss/settings/settings') },
    roleLabel(role) {
      const keys = {
        店长: 'roleManager',
        收银员: 'roleCashier',
        服务员: 'roleWaiter',
        后厨: 'roleKitchen',
        经理: 'roleManager2',
        区域经理: 'roleAreaManager',
        管理员: 'roleAdmin',
        老板: 'roleBoss',
        系统: 'roleSystem'
      }
      return keys[role] ? this.$t('boss.staff.' + keys[role]) : role
    },
    levelLabel(level) {
      if (level === '重要') return this.$t('boss.logs.levelImportant')
      if (level === '一般') return this.$t('boss.logs.levelNormal')
      return level
    },

    async refresh() {
      if (this.loading) return
      await this.reloadCurrent()
      if (!this.error) uni.showToast({ title: this.$t('boss.logs.refreshed'), icon: 'none' })
    },

    /** 刷新当前页：第 1 页直接重拉，其它页用上一页尾 id 定位，不漂移 */
    reloadCurrent() {
      if (this.page <= 1) return this.loadLogs(1)
      return this.loadLogs(this.page, { beforeId: this.pageAnchors[this.page - 1] })
    },

    /** 拉取操作日志（游标分页 + 角色筛选） */
    async loadLogs(page = 1, cursor = {}) {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const data = await boss.opLogList({
          page,
          pageSize: this.pageSize,
          role: this.activeRole,
          keyword: this.keyword,
          beforeId: cursor.beforeId || 0,
          afterId: cursor.afterId || 0
        })
        this.list = data.list || []
        this.total = data.total || 0
        this.pages = data.pages || 1
        this.page = page
        this.summary = data.summary || {}
        this.shopName = (data.shop && data.shop.shopName) || ''
        this.scope = data.scope === 'all' ? 'all' : 'shop'
        if (data.roles && data.roles.length) this.roles = data.roles
        // 记录本页首尾 id：下一页用尾 id、上一页用首 id
        if (this.list.length) {
          this.curFirstId = this.list[0].id
          this.curLastId = this.list[this.list.length - 1].id
          this.pageAnchors = { ...this.pageAnchors, [page]: this.curLastId }
        }
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return // request 层已跳登录
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.logs.networkError')
      } finally {
        this.loading = false
      }
    },

    /** 切换角色筛选（回到第 1 页并重置游标） */
    switchRole(name) {
      if (name === this.activeRole) return
      this.activeRole = name
      this.page = 1
      this.curFirstId = 0
      this.curLastId = 0
      this.pageAnchors = {}
      this.list = []
      this.loadLogs(1)
    },

    goPrev() {
      if (this.loading || this.page <= 1 || !this.curFirstId) return
      this.loadLogs(this.page - 1, { afterId: this.curFirstId })
    },
    goNext() {
      if (this.loading || this.page >= this.pages || !this.curLastId) return
      this.loadLogs(this.page + 1, { beforeId: this.pageAnchors[this.page] || this.curLastId })
    },

    /**
     * 网络打印：手机无法直连打印机的 9100 端口，
     * 由服务端直连门店网络小票机（XP-80TS）出票，这里只选条数并展示结果。
     */
    netPrint() {
      if (this.printing) return
      const scopeTip = this.activeRole === '全部'
        ? this.$t('boss.logs.printAll')
        : this.$t('boss.logs.printRole', { role: this.roleLabel(this.activeRole) })
      uni.showActionSheet({
        itemList: [
          this.$t('boss.logs.printRecent', { count: 5, scope: scopeTip }),
          this.$t('boss.logs.printPage', { count: this.pageSize, scope: scopeTip })
        ],
        success: (r) => this.doPrint(r.tapIndex === 0 ? 5 : this.pageSize)
      })
    },

    /** 发起远程打印并提示结果 */
    async doPrint(limit) {
      if (this.printing) return
      this.printing = true
      uni.showLoading({ title: this.$t('boss.shifts.printing'), mask: true })
      try {
        const d = await boss.opLogPrint({
          limit,
          role: this.activeRole,
          keyword: this.keyword
        })
        uni.hideLoading()
        const n = (d && d.count) || limit
        const pn = (d && d.printer && d.printer.name) || this.$t('boss.logs.printerFallback')
        uni.showToast({ title: this.$t('boss.logs.printSent', { count: n, printer: pn }), icon: 'none', duration: 2200 })
      } catch (e) {
        uni.hideLoading()   // 失败原因由请求层统一 toast
      } finally {
        this.printing = false
      }
    },

    roleCls(role) {
      return ROLE_CLS[role] || 'gray'
    },

    avatarOf(name) {
      const s = String(name || '')
      return s ? s.slice(0, 1) : '·'
    },

    /** 时间展示：今天只显示时分秒，其它显示月-日 时:分 */
    fmtTime(str) {
      if (!str) return ''
      const s = String(str)
      const d = new Date()
      const p = n => (n < 10 ? '0' + n : '' + n)
      const today = d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate())
      if (s.slice(0, 10) === today) return s.slice(11, 19)
      return s.slice(5, 16)
    }
  }
}
</script>

<style scoped>
.logs-page {
  height: 100vh;
  background: #F4F6FA;
  display: flex;
  flex-direction: column;
}

/* ===================== 导航栏 ===================== */
.nb {
  flex: 0 0 auto;
  height: 50px;
  display: flex;
  align-items: center;
  gap: 8px;
  padding-left: 14px;
  padding-right: 14px;
  padding-top: 6px;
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
}

.nb-title {
  display: flex;
  align-items: baseline;
  gap: 8px;
  font-size: 17px;
  font-weight: 600;
  letter-spacing: -0.3px;
  color: #0F172A;
  overflow: hidden;
  white-space: nowrap;
}

.nb-sub {
  font-size: 12px;
  color: #8A94A6;
  font-weight: 400;
}

.nb-right {
  margin-left: auto;
  display: flex;
  align-items: center;
  color: #475569;
}

/* 网络打印（远程打小票） */
.nb-print {
  display: flex;
  align-items: center;
  gap: 4px;
  height: 30px;
  padding: 0 11px;
  margin-right: 2px;
  border-radius: 15px;
  background: #EFF5FF;
  color: #2563EB;
  font-size: 12.5px;
  font-weight: 500;
  flex: 0 0 auto;
}

.nb-print.busy {
  opacity: 0.55;
}

/* ===================== 内容区 ===================== */
.body {
  flex: 1;
  min-height: 0;
  padding: 14px 16px 0;
  padding-bottom: calc(20px + env(safe-area-inset-bottom));
  box-sizing: border-box;
}

/* 顶部汇总 */
.sum-card {
  display: flex;
  align-items: center;
  background: linear-gradient(150deg, #F5F9FF, #ECF3FF);
  border: 1px solid #CFE0FB;
  border-radius: 14px;
  padding: 14px 4px;
}

.sum {
  flex: 1;
  text-align: center;
  min-width: 0;
}

.sum-num {
  font-size: 20px;
  font-weight: 600;
  color: #0F172A;
  font-variant-numeric: tabular-nums;
  line-height: 1.2;
}

.sum-num.c-blue {
  color: #2563EB;
}

.sum-num.c-orange {
  color: #C2410C;
}

.sum-num.c-gray {
  color: #64748B;
}

.sum-label {
  font-size: 11.5px;
  color: #8A94A6;
  margin-top: 5px;
}

.sum-div {
  width: 1px;
  height: 24px;
  background: #DCE8FB;
  flex: 0 0 auto;
}

/* ===================== 角色页签 ===================== */
.tabs {
  margin-top: 14px;
  white-space: nowrap;
  width: 100%;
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
  gap: 5px;
  height: 32px;
  padding: 0 13px;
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

.tab-name {
  font-size: 13px;
}

.tab-c {
  font-size: 11px;
  opacity: 0.72;
  font-variant-numeric: tabular-nums;
}

.scope-tip {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 12px;
  padding: 0 2px;
  font-size: 11.5px;
  color: #94A3B8;
}

/* ===================== 日志卡片 ===================== */
.log {
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 13px 15px 11px;
  margin-top: 12px;
}

.log-top {
  display: flex;
  align-items: center;
  gap: 9px;
}

.av {
  width: 32px;
  height: 32px;
  border-radius: 11px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 13px;
  font-weight: 600;
  flex: 0 0 auto;
}

.av.blue {
  background: #EFF5FF;
  color: #2563EB;
}

.av.green {
  background: #E7F8F1;
  color: #059669;
}

.av.orange {
  background: #FEF2E7;
  color: #C2410C;
}

.av.purple {
  background: #F3EEFE;
  color: #7C3AED;
}

.av.gray {
  background: #F1F5F9;
  color: #64748B;
}

.who {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 6px;
}

.who-name {
  font-size: 14px;
  font-weight: 600;
  color: #0F172A;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.role-tag {
  flex: 0 0 auto;
  font-size: 10px;
  line-height: 1;
  padding: 3px 6px;
  border-radius: 5px;
  font-weight: 500;
}

.role-tag.blue {
  background: #EFF5FF;
  color: #2563EB;
}

.role-tag.green {
  background: #E7F8F1;
  color: #059669;
}

.role-tag.orange {
  background: #FEF2E7;
  color: #C2410C;
}

.role-tag.purple {
  background: #F3EEFE;
  color: #7C3AED;
}

.role-tag.gray {
  background: #F1F5F9;
  color: #64748B;
}

.log-time {
  flex: 0 0 auto;
  font-size: 11.5px;
  color: #A5B0C0;
  font-variant-numeric: tabular-nums;
}

.log-act {
  display: flex;
  align-items: center;
  gap: 7px;
  margin-top: 10px;
}

.act-txt {
  font-size: 14px;
  font-weight: 600;
  color: #0F172A;
}

.lv-tag {
  flex: 0 0 auto;
  font-size: 10px;
  line-height: 1;
  padding: 3px 6px;
  border-radius: 5px;
  font-weight: 500;
}

.lv-tag.orange {
  background: #FEF2E7;
  color: #C2410C;
}

.lv-tag.red {
  background: #FEECEC;
  color: #DC2626;
}

.log-detail {
  font-size: 12.5px;
  color: #475569;
  line-height: 1.6;
  margin-top: 5px;
  word-break: break-all;
}

.log-foot {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin-top: 9px;
  padding-top: 9px;
  border-top: 1px solid #F4F7FB;
}

.foot-item {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 11.5px;
  color: #94A3B8;
}

.foot-item.mono {
  font-variant-numeric: tabular-nums;
}

/* ===================== 分页 ===================== */
.pager {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  margin-top: 18px;
}

.pg-btn {
  display: flex;
  align-items: center;
  gap: 3px;
  height: 32px;
  padding: 0 11px;
  border-radius: 9px;
  background: #fff;
  border: 1px solid #E2E8F2;
  color: #475569;
  font-size: 12.5px;
  flex: 0 0 auto;
}

.pg-btn.dis {
  color: #C7D0DD;
  background: #F7F9FC;
}

.pager-tip {
  text-align: center;
  font-size: 11.5px;
  color: #A5B0C0;
  margin-top: 12px;
}

.ver {
  text-align: center;
  font-size: 11px;
  color: #B6C0CE;
  margin: 16px 0 6px;
}

/* ===================== 骨架屏 / 空态 ===================== */
.skeleton {
  padding-top: 4px;
}

.sk-block {
  background: linear-gradient(90deg, #ECEFF4, #F6F8FB, #ECEFF4);
  border-radius: 14px;
  margin-bottom: 12px;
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
</style>
