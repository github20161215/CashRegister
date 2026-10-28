<template>
  <view class="shops-page">
    <!-- ============ 导航栏 ============ -->
    <view class="nb">
      <view class="nb-btn" @click="goBack">
        <lsf-icon name="back" :size="22" />
      </view>
      <view class="nb-title-wrap">
        <view class="nb-title">
          <text>{{ $t('boss.shops.title') }}</text>
          <text v-if="total" class="nb-sub">{{ $t('boss.shops.count', { count: total }) }}</text>
        </view>
      </view>
      <view class="nb-right">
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
          <view class="sum-num">{{ summary.shopTotal || 0 }}</view>
          <view class="sum-label">{{ $t('boss.shops.total') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num c-green">{{ summary.openTotal || 0 }}</view>
          <view class="sum-label">{{ $t('boss.shops.open') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num c-gray">{{ summary.pendingTotal || 0 }}</view>
          <view class="sum-label">{{ $t('boss.shops.pending') }}</view>
        </view>
        <view class="sum-div"></view>
        <view class="sum">
          <view class="sum-num">{{ summary.deviceTotal || 0 }}</view>
          <view class="sum-label">{{ $t('boss.shops.devices') }}</view>
        </view>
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
        <view class="empty-title">{{ $t('boss.shops.loadFailed') }}</view>
        <view class="empty-sub">{{ error }}</view>
        <view class="empty-btn" @click="loadList(1)">
          <text>{{ $t('boss.shops.reload') }}</text>
        </view>
      </view>

      <template v-else>
        <!-- 门店卡片 -->
        <view
          v-for="s in list"
          :key="s.shopCode"
          class="shop"
          @click="openDetail(s)"
        >
          <view class="shop-head">
            <view class="shop-logo" :class="s.open ? '' : 'off'">
              <lsf-icon name="store" :size="21" />
            </view>
            <view class="shop-main">
              <view class="shop-name">
                <text class="shop-name-txt">{{ s.shopName }}</text>
                <text v-if="s.isCurrent" class="mini-tag blue">{{ $t('boss.shops.current') }}</text>
              </view>
              <view class="shop-code">
                <text>{{ s.shopCode }}</text>
                <text v-if="s.businessType" class="dot">·</text>
                <text v-if="s.businessType">{{ s.businessType }}</text>
              </view>
            </view>
            <view class="tag" :class="s.open ? 'green' : 'gray'">
              <text>{{ statusLabel(s.status) }}</text>
            </view>
          </view>

          <view class="shop-info">
            <view class="info-row">
              <lsf-icon name="shop" :size="13" />
              <text class="info-txt">{{ s.address || $t('boss.shops.addressEmpty') }}</text>
            </view>
            <view class="info-row">
              <lsf-icon name="clock" :size="13" />
              <text class="info-txt">{{ s.businessHours || $t('boss.shops.hoursEmpty') }}</text>
              <text v-if="s.phone" class="info-txt gap">{{ s.phone }}</text>
            </view>
          </view>

          <view class="shop-foot">
            <view class="foot-stat">
              <text class="fs-num">{{ s.deviceCount }}</text>
              <text class="fs-label">{{ $t('boss.shops.device') }}</text>
            </view>
            <view class="foot-stat">
              <text class="fs-num">{{ s.tableCount }}</text>
              <text class="fs-label">{{ $t('boss.shops.table') }}</text>
            </view>
            <view class="foot-stat">
              <text class="fs-num">{{ s.staffCount }}</text>
              <text class="fs-label">{{ $t('boss.shops.staff') }}</text>
            </view>
            <view class="foot-bind" @click.stop="genBindCode(s, 'list')">
              <lsf-icon name="qr" :size="15" />
              <text>{{ $t('boss.shops.bindCode') }}</text>
            </view>
          </view>
        </view>

        <!-- 分页 -->
        <view v-if="pages > 1" class="pager">
          <view class="pg-btn" :class="{ dis: page <= 1 }" @click="goPage(page - 1)">
            <lsf-icon name="back" :size="15" />
            <text>{{ $t('boss.shops.previous') }}</text>
          </view>
          <view class="pg-nums">
            <template v-for="(it, i) in pageItems" :key="i">
              <text v-if="it === '...'" class="pg-dots">…</text>
              <view
                v-else
                class="pg-num"
                :class="{ on: it === page }"
                @click="goPage(it)"
              >
                <text>{{ it }}</text>
              </view>
            </template>
          </view>
          <view class="pg-btn" :class="{ dis: page >= pages }" @click="goPage(page + 1)">
            <text>{{ $t('boss.shops.next') }}</text>
            <lsf-icon name="chev" :size="15" />
          </view>
        </view>

        <view class="pager-tip">
          <text>{{ $t('boss.shops.pageInfo', { size: pageSize, page, pages, total }) }}</text>
        </view>

        <view class="ver">{{ $t('boss.shops.syncFooter') }}</view>
      </template>
    </scroll-view>

    <!-- ============ 门店详情 ============ -->
    <view v-if="detail" class="mask" @click="detail = null">
      <view class="sheet" @click.stop>
        <view class="sheet-head">
          <view class="sheet-title">
            <text class="sheet-name">{{ detail.shopName }}</text>
            <text class="tag" :class="detail.open ? 'green' : 'gray'">{{ statusLabel(detail.status) }}</text>
          </view>
          <view class="sheet-close" @click="detail = null">
            <lsf-icon name="close" :size="18" />
          </view>
        </view>

        <scroll-view class="sheet-body" scroll-y>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.shopCode') }}</text>
            <text class="kv-v mono">{{ detail.shopCode }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.businessType') }}</text>
            <text class="kv-v">{{ detail.businessType || '—' }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.businessHours') }}</text>
            <text class="kv-v">{{ detail.businessHours || '—' }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.phone') }}</text>
            <text class="kv-v">{{ detail.phone || '—' }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.address') }}</text>
            <text class="kv-v">{{ detail.address || '—' }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.cashierDevices') }}</text>
            <text class="kv-v">{{ $t('boss.shops.deviceOnline', { count: detail.deviceCount }) }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.tableStaff') }}</text>
            <text class="kv-v">{{ $t('boss.shops.tableStaffValue', { tables: detail.tableCount, staff: detail.staffCount }) }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.members') }}</text>
            <text class="kv-v">{{ $t('boss.shops.memberCount', { count: detail.memberCount }) }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.lastBind') }}</text>
            <text class="kv-v">{{ fmtTime(detail.lastBindAt) || $t('boss.shops.noBind') }}</text>
          </view>
          <view class="kv">
            <text class="kv-k">{{ $t('boss.shops.updatedAt') }}</text>
            <text class="kv-v">{{ fmtTime(detail.updatedAt) || '—' }}</text>
          </view>
        </scroll-view>

        <view class="sheet-btns">
          <view class="btn ghost" @click="detail = null"><text>{{ $t('boss.shops.close') }}</text></view>
          <view class="btn primary" @click="genBindCode(detail, 'detail')">
            <lsf-icon name="qr" :size="16" />
            <text>{{ $t('boss.shops.generate') }}</text>
          </view>
        </view>
      </view>
    </view>

    <!-- ============ 绑定码弹窗 ============ -->
    <view v-if="bindVisible" class="mask center" @click="closeBind">
      <view class="dialog" @click.stop>
        <view class="dlg-head">
          <text class="dlg-title">{{ $t('boss.shops.bindTitle') }}</text>
          <view class="sheet-close" @click="closeBind">
            <lsf-icon name="close" :size="18" />
          </view>
        </view>
        <view class="dlg-shop">
          <text class="dlg-shop-name">{{ bindShop.shopName }}</text>
          <text class="dlg-shop-code">{{ $t('boss.shops.shopCode') }} {{ bindShop.shopCode }}</text>
        </view>

        <view class="code-box">
          <text class="code-txt">{{ bindData ? bindCodeText : '·····' }}</text>
          <view v-if="bindData" class="code-copy" @click="copyCode">
            <lsf-icon name="copy" :size="15" />
            <text>{{ $t('boss.shops.copy') }}</text>
          </view>
        </view>

        <view class="code-left" :class="{ warn: leftSeconds <= 60 }">
          <lsf-icon name="clock" :size="14" />
          <text v-if="leftSeconds > 0">
            {{ $t('boss.shops.remaining', { time: countdownText }) }}
          </text>
          <text v-else>{{ $t('boss.shops.expired') }}</text>
        </view>

        <view class="dlg-rows">
          <view class="kv small">
            <text class="kv-k">{{ $t('boss.shops.expiresAt') }}</text>
            <text class="kv-v">{{ bindData ? bindData.expiresAt : '—' }}</text>
          </view>
          <view class="kv small">
            <text class="kv-k">{{ $t('boss.shops.rules') }}</text>
            <text class="kv-v">{{ $t('boss.shops.oneTime') }}</text>
          </view>
        </view>

        <view class="sheet-btns">
          <view class="btn ghost" @click="closeBind"><text>{{ $t('boss.shops.close') }}</text></view>
          <view class="btn primary" :class="{ dis: bindLoading }" @click="genBindCode(bindShop, 'dialog')">
            <text>{{ bindLoading ? $t('boss.shops.generating') : $t('boss.shops.regenerate') }}</text>
          </view>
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

const PAGE_SIZE = 10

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
      summary: {},
      // 详情弹层
      detail: null,
      // 绑定码弹窗
      bindVisible: false,
      bindShop: {},
      bindData: null,
      bindLoading: false,
      leftSeconds: 0,
      timer: null
    }
  },
  computed: {
    bindCodeText() {
      const code = this.bindData ? String(this.bindData.bindCode || '') : ''
      return code.length === 8 ? code.slice(0, 4) + ' ' + code.slice(4) : code
    },
    countdownText() {
      const s = Math.max(0, this.leftSeconds)
      const m = Math.floor(s / 60)
      const sec = s % 60
      return m + ':' + (sec < 10 ? '0' + sec : sec)
    },
    pageItems() {
      const pages = this.pages || 1
      const cur = this.page
      if (pages <= 7) return Array.from({ length: pages }, (_, i) => i + 1)
      const set = new Set([1, pages, cur - 1, cur, cur + 1])
      const nums = [...set].filter(n => n >= 1 && n <= pages).sort((a, b) => a - b)
      const out = []
      let prev = 0
      nums.forEach(n => {
        if (n - prev > 1) out.push('...')
        out.push(n)
        prev = n
      })
      return out
    }
  },
  onLoad() {
    // 未登录直接回登录页
    if (!storage.token.get()) {
      uni.reLaunch({ url: '/pages/common/login/login' })
      return
    }
    this.loadList(1)
  },
  onHide() {
    this.clearTimer()
  },
  onUnload() {
    this.clearTimer()
  },
  onPullDownRefresh() {
    this.loadList(this.page).then(() => uni.stopPullDownRefresh())
  },
  methods: {
    statusLabel(status) {
      if (status === '营业中') return this.$t('boss.shops.statusOpen')
      if (status === '待启用') return this.$t('boss.shops.statusPending')
      return status || '—'
    },
    goBack() {
      this.clearTimer()
      goBackOr('/pages/boss/settings/settings')
    },

    async refresh() {
      if (this.loading) return
      await this.loadList(this.page)
      if (!this.error) uni.showToast({ title: this.$t('boss.shops.refreshed'), icon: 'none' })
    },

    /** 拉取门店列表（分页） */
    async loadList(page = 1) {
      if (this.loading) return
      this.loading = true
      this.error = ''
      try {
        const data = await boss.shopList(page, this.pageSize)
        this.list = data.list || []
        this.total = data.total || 0
        this.pages = data.pages || 1
        this.page = data.page || 1
        this.pageSize = data.pageSize || PAGE_SIZE
        this.summary = data.summary || {}
        this.loaded = true
      } catch (e) {
        if (e && e.code === 401) return // request 层已跳登录
        this.error = (e && (e.message || e.errMsg)) || this.$t('boss.shops.networkError')
      } finally {
        this.loading = false
      }
    },

    goPage(n) {
      if (this.loading) return
      if (n < 1 || n > this.pages || n === this.page) return
      this.loadList(n)
    },

    openDetail(s) {
      this.detail = s
    },

    /** 生成绑定码：from = 'list' 列表按钮 / 'detail' 详情弹层 / 'dialog' 弹窗内重新生成 */
    async genBindCode(shop, from = 'list') {
      if (!shop || !shop.shopCode || this.bindLoading) return
      if (from === 'detail') this.detail = null
      if (from === 'list') uni.showLoading({ title: this.$t('boss.shops.generating'), mask: true })
      this.bindLoading = true
      try {
        const data = await boss.shopBindCode(shop.shopCode, 10)
        this.bindShop = { shopName: data.shopName || shop.shopName, shopCode: data.shopCode || shop.shopCode }
        this.bindData = data
        this.bindVisible = true
        this.startCountdown(data.expiresAt)
      } catch (e) {
        // 失败提示已由 request 层统一弹出
      } finally {
        this.bindLoading = false
        uni.hideLoading()
      }
    },

    /** 绑定码剩余有效时间倒计时 */
    startCountdown(expiresAt) {
      this.clearTimer()
      const end = this.parseTime(expiresAt)
      const tick = () => {
        const left = Math.floor((end - Date.now()) / 1000)
        this.leftSeconds = left > 0 ? left : 0
        if (left <= 0) this.clearTimer()
      }
      tick()
      this.timer = setInterval(tick, 1000)
    },

    clearTimer() {
      if (this.timer) {
        clearInterval(this.timer)
        this.timer = null
      }
    },

    /** 'YYYY-MM-DD HH:mm:ss' → 时间戳（兼容 iOS） */
    parseTime(str) {
      if (!str) return 0
      const t = String(str).replace(/-/g, '/')
      const ms = new Date(t).getTime()
      return isNaN(ms) ? 0 : ms
    },

    /** 列表展示用：09-30 19:48 */
    fmtTime(str) {
      if (!str) return ''
      const s = String(str)
      return s.length >= 16 ? s.slice(5, 16) : s
    },

    copyCode() {
      if (!this.bindData) return
      uni.setClipboardData({
        data: this.bindData.bindCode,
        success: () => uni.showToast({ title: this.$t('boss.shops.bindCopied'), icon: 'none' }),
        fail: () => uni.showToast({ title: this.$t('boss.shops.copyFailed'), icon: 'none' })
      })
    },

    closeBind() {
      this.clearTimer()
      this.bindVisible = false
      this.bindData = null
      // 绑定动作发生在收银机，回来时刷新一次即可看到最新营业状态
      this.loadList(this.page)
    }
  }
}
</script>

<style scoped>
.shops-page {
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

.sum-num.c-green {
  color: #059669;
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

/* ===================== 门店卡片 ===================== */
.shop {
  background: #fff;
  border: 1px solid #E8EDF5;
  border-radius: 14px;
  padding: 14px 16px 12px;
  margin-top: 12px;
}

.shop-head {
  display: flex;
  align-items: center;
  gap: 11px;
}

.shop-logo {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  background: #2563EB;
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
}

.shop-logo.off {
  background: #94A3B8;
}

.shop-main {
  flex: 1;
  min-width: 0;
}

.shop-name {
  display: flex;
  align-items: center;
  gap: 6px;
}

.shop-name-txt {
  font-size: 15px;
  font-weight: 600;
  color: #0F172A;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.mini-tag {
  flex: 0 0 auto;
  font-size: 10px;
  line-height: 1;
  padding: 3px 5px;
  border-radius: 5px;
  font-weight: 500;
}

.mini-tag.blue {
  background: #EFF5FF;
  color: #2563EB;
}

.shop-code {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  color: #8A94A6;
  margin-top: 3px;
  font-variant-numeric: tabular-nums;
}

.dot {
  color: #C7D0DD;
}

.tag {
  flex: 0 0 auto;
  font-size: 11px;
  border-radius: 6px;
  padding: 2.5px 8px;
  font-weight: 500;
  white-space: nowrap;
}

.tag.green {
  background: #E7F8F1;
  color: #059669;
}

.tag.gray {
  background: #F1F5F9;
  color: #64748B;
}

.shop-info {
  margin-top: 12px;
  padding-top: 11px;
  border-top: 1px solid #F1F5F9;
  display: flex;
  flex-direction: column;
  gap: 7px;
}

.info-row {
  display: flex;
  align-items: center;
  gap: 7px;
  color: #94A3B8;
  min-width: 0;
}

.info-txt {
  font-size: 12.5px;
  color: #475569;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.info-txt.gap {
  margin-left: 10px;
  flex: 0 0 auto;
}

.shop-foot {
  display: flex;
  align-items: center;
  gap: 16px;
  margin-top: 12px;
  padding-top: 10px;
  border-top: 1px solid #F1F5F9;
}

.foot-stat {
  display: flex;
  align-items: baseline;
  gap: 3px;
}

.fs-num {
  font-size: 14px;
  font-weight: 600;
  color: #0F172A;
  font-variant-numeric: tabular-nums;
}

.fs-label {
  font-size: 11.5px;
  color: #8A94A6;
}

.foot-bind {
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 5px;
  height: 30px;
  padding: 0 13px;
  border-radius: 9px;
  border: 1px solid #BFD6F8;
  background: #F3F8FF;
  color: #2563EB;
  font-size: 12.5px;
  font-weight: 500;
  flex: 0 0 auto;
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

.pg-nums {
  display: flex;
  align-items: center;
  gap: 6px;
}

.pg-num {
  min-width: 32px;
  height: 32px;
  padding: 0 6px;
  border-radius: 9px;
  background: #fff;
  border: 1px solid #E2E8F2;
  color: #475569;
  font-size: 13px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-variant-numeric: tabular-nums;
}

.pg-num.on {
  background: #2563EB;
  border-color: #2563EB;
  color: #fff;
  font-weight: 600;
}

.pg-dots {
  color: #94A3B8;
  font-size: 13px;
  padding: 0 1px;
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

/* ===================== 弹层通用 ===================== */
.mask {
  position: fixed;
  left: 0;
  right: 0;
  top: 0;
  bottom: 0;
  background: rgba(15, 23, 42, 0.45);
  z-index: 90;
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
}

.mask.center {
  justify-content: center;
  align-items: center;
  padding: 0 26px;
}

/* 详情底部弹层 */
.sheet {
  background: #fff;
  border-radius: 18px 18px 0 0;
  padding: 16px 18px 8px;
  padding-bottom: calc(14px + env(safe-area-inset-bottom));
  max-height: 78vh;
  display: flex;
  flex-direction: column;
}

.sheet-head {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  flex: 0 0 auto;
}

.sheet-title {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 8px;
}

.sheet-name {
  font-size: 16px;
  font-weight: 600;
  color: #0F172A;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.sheet-close {
  width: 26px;
  height: 26px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #94A3B8;
  flex: 0 0 auto;
}

.sheet-body {
  flex: 1;
  min-height: 0;
  margin-top: 10px;
}

.kv {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 10px 0;
  border-bottom: 1px solid #F4F7FB;
}

.kv:last-child {
  border-bottom: 0;
}

.kv.small {
  padding: 7px 0;
}

.kv-k {
  width: 68px;
  flex: 0 0 auto;
  font-size: 12.5px;
  color: #8A94A6;
  line-height: 1.55;
}

.kv-v {
  flex: 1;
  min-width: 0;
  font-size: 13px;
  color: #0F172A;
  line-height: 1.55;
  word-break: break-all;
}

.kv-v.mono {
  font-variant-numeric: tabular-nums;
  letter-spacing: 0.4px;
}

.sheet-btns {
  display: flex;
  gap: 10px;
  margin-top: 12px;
  flex: 0 0 auto;
}

.btn {
  flex: 1;
  height: 44px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  font-size: 14.5px;
  font-weight: 500;
}

.btn.ghost {
  background: #F4F6FA;
  color: #475569;
}

.btn.primary {
  background: #2563EB;
  color: #fff;
}

.btn.primary.dis {
  opacity: 0.6;
}

/* ===================== 绑定码弹窗 ===================== */
.dialog {
  width: 100%;
  max-width: 340px;
  background: #fff;
  border-radius: 18px;
  padding: 16px 18px 16px;
  box-sizing: border-box;
}

.dlg-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.dlg-title {
  font-size: 16px;
  font-weight: 600;
  color: #0F172A;
}

.dlg-shop {
  margin-top: 10px;
  text-align: center;
}

.dlg-shop-name {
  display: block;
  font-size: 14.5px;
  font-weight: 600;
  color: #0F172A;
}

.dlg-shop-code {
  display: block;
  font-size: 12px;
  color: #8A94A6;
  margin-top: 4px;
  font-variant-numeric: tabular-nums;
}

.code-box {
  margin-top: 14px;
  background: #F3F8FF;
  border: 1px dashed #BFD6F8;
  border-radius: 14px;
  padding: 16px 12px;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}

.code-txt {
  font-size: 27px;
  font-weight: 700;
  letter-spacing: 3px;
  color: #1D4ED8;
  font-variant-numeric: tabular-nums;
  text-indent: 3px;
}

.code-copy {
  display: flex;
  align-items: center;
  gap: 4px;
  height: 26px;
  padding: 0 12px;
  border-radius: 13px;
  background: #fff;
  border: 1px solid #CFE0FB;
  color: #2563EB;
  font-size: 12px;
}

.code-left {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 12px;
  padding: 9px 11px;
  border-radius: 10px;
  background: #E7F8F1;
  color: #059669;
  font-size: 12px;
  line-height: 1.5;
}

.code-left.warn {
  background: #FEF2E7;
  color: #C2410C;
}

.dlg-rows {
  margin-top: 6px;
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
  height: 172px;
}

.empty {
  padding: 70px 20px 0;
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
