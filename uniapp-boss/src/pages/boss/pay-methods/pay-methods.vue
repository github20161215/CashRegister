<template>
  <view class="pay-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">{{ $t('boss.payMethods.title') }}</text>
      <text class="nav-save" :class="{ off: saving }" @click="save">{{ $t('boss.payMethods.save') }}</text>
    </view>

    <!-- 提示条 -->
    <view class="tip-bar">
      <lsf-icon name="warn" :size="14" color="#2563EB" />
      <text class="tip-text">{{ $t('boss.payMethods.tip') }}</text>
    </view>

    <text class="sec-label">{{ $t('boss.payMethods.enabled') }}</text>

    <!-- 方式列表 -->
    <view class="pay-list">
      <view
        class="pay-card"
        v-for="(p, idx) in list"
        :key="p.id"
        :class="{ dragging: dragIndex === idx, dim: !p.enabled }"
        :style="dragIndex === idx ? dragStyle : ''"
      >
        <view
          class="drag-handle"
          @longpress="startDrag(idx)"
          @touchstart="touchStart($event, idx)"
          @touchmove.stop.prevent="touchMove($event)"
          @touchend="touchEnd"
          @touchcancel="touchEnd"
        >
          <text class="handle-icon">≡</text>
        </view>
        <view class="pay-icon" :style="{ background: iconOf(p).bg }">
          <lsf-icon :name="iconOf(p).name" :size="18" :color="iconOf(p).color" />
        </view>
        <view class="pay-info">
          <text class="pay-name">{{ methodName(p) }}</text>
          <text class="pay-desc">{{ methodDesc(p) }}</text>
        </view>
        <switch
          :checked="p.enabled"
          color="#2563EB"
          style="transform: scale(0.85)"
          @change="(e) => onToggle(idx, e.detail.value)"
        />
      </view>
    </view>

    <!-- 名称自定义入口 -->
    <view class="rename-cell" @click="openRename">
      <view class="rc-info">
        <text class="rc-title">{{ $t('boss.payMethods.renameTitle') }}</text>
        <text class="rc-sub">{{ $t('boss.payMethods.renameSub') }}</text>
      </view>
      <lsf-icon name="chev" :size="13" color="#C7CFDE" />
    </view>

    <!-- 名称自定义弹窗 -->
    <view class="mask" v-if="showRename" @click="showRename = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ $t('boss.payMethods.renameTitle') }}</text>
        <text class="modal-sub">{{ $t('boss.payMethods.renameHelp') }}</text>
        <view class="rn-row" v-for="p in list" :key="'rn' + p.id">
          <text class="rn-label">{{ defaultMethodName(p) }}</text>
          <input class="rn-ipt" v-model="renameForm[p.id]" :placeholder="defaultMethodName(p)" placeholder-class="ph" maxlength="10" />
        </view>
        <view class="modal-acts">
          <view class="m-btn ghost" @click="showRename = false">{{ $t('boss.payMethods.cancel') }}</view>
          <view class="m-btn primary" @click="confirmRename">{{ $t('boss.payMethods.confirm') }}</view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * 结账方式设置（设计稿 13-结账方式设置）
 * 数据：boss-pay-list / boss-pay-save
 * 交互：长按 ≡ 拖动排序；开关即改启用（保存后生效）；名称自定义仅改收银台显示文案
 */
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

const ROW_H = 86 // 卡片高 76 + 间距 10

export default {
  data() {
    return {
      list: [],
      saving: false,
      showRename: false,
      renameForm: {},
      // 拖动状态
      dragIndex: -1,
      dragOffsetY: 0,
      startY: 0,
      pressTimer: null,
      dragging: false,
      moved: false
    }
  },
  computed: {
    dragStyle() {
      return this.dragIndex >= 0 ? `transform: translateY(${this.dragOffsetY}px); z-index: 10;` : ''
    }
  },
  onShow() {
    this.load()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/settings/settings') },
    load() {
      boss.payList()
        .then((res) => {
          this.list = res.list || []
          this.syncRenameForm()
        })
        .catch(() => uni.showToast({ title: this.$t('boss.payMethods.loadFailed'), icon: 'none' }))
    },
    syncRenameForm() {
      const f = {}
      this.list.forEach((p) => { f[p.id] = p.displayName || '' })
      this.renameForm = f
    },
    methodName(p) {
      if (p.displayName && String(p.displayName).trim()) return p.displayName
      return this.defaultMethodName(p)
    },
    defaultMethodName(p) {
      const keys = { 扫码: 'scan', 现金: 'cash', 银行卡: 'card', 会员: 'member', 团购券: 'group', 挂账: 'credit' }
      return keys[p.type] ? this.$t('boss.payMethods.' + keys[p.type]) : (p.name || p.type || '')
    },
    methodDesc(p) {
      const keys = {
        扫码: 'scanDesc',
        现金: 'cashDesc',
        银行卡: 'cardDesc',
        会员: 'memberDesc',
        团购券: 'groupDesc',
        挂账: 'creditDesc'
      }
      return keys[p.type] ? this.$t('boss.payMethods.' + keys[p.type]) : p.desc
    },
    iconOf(p) {
      const map = {
        '扫码':   { name: 'scan',   color: '#16a34a', bg: '#e8f7ee' },
        '现金':   { name: 'cash',   color: '#16a34a', bg: '#e8f7ee' },
        '银行卡': { name: 'pay',    color: '#2563eb', bg: '#eaf0fe' },
        '会员':   { name: 'member', color: '#f59e0b', bg: '#fdf3e0' },
        '团购券': { name: 'promo',  color: '#f97316', bg: '#fef1e7' },
        '挂账':   { name: 'doc',    color: '#64748b', bg: '#f1f4f9' }
      }
      const it = map[p.type] || { name: 'pay', color: '#2563eb', bg: '#eaf0fe' }
      return { name: it.name, color: it.color, bg: it.bg }
    },
    onToggle(idx, on) {
      this.list[idx].enabled = !!on
    },
    /* ===== 长按拖动排序 ===== */
    touchStart(e, idx) {
      if (this.dragging) return
      this.moved = false
      const t = e.touches && e.touches[0]
      this.startY = t ? t.clientY : 0
      clearTimeout(this.pressTimer)
      this.pressTimer = setTimeout(() => {
        this.dragIndex = idx
        this.dragging = true
        this.dragOffsetY = 0
        try { uni.vibrateShort({}) } catch (err) {}
      }, 350)
    },
    touchMove(e) {
      // 未长按成功前有位移 → 视为滚动，取消长按
      if (!this.dragging) {
        const t = e.touches && e.touches[0]
        if (t && Math.abs(t.clientY - this.startY) > 8) clearTimeout(this.pressTimer)
        return
      }
      this.moved = true
      const t = e.touches && e.touches[0]
      if (!t) return
      this.dragOffsetY = t.clientY - this.startY
      // 越过相邻行中线 → 交换
      const shift = Math.round(this.dragOffsetY / (ROW_H / 2))
      if (shift !== 0) {
        const from = this.dragIndex
        const to = Math.min(this.list.length - 1, Math.max(0, from + (shift > 0 ? Math.ceil(shift / 2) : Math.floor(shift / 2))))
        if (to !== from) {
          const arr = this.list.slice()
          const [row] = arr.splice(from, 1)
          arr.splice(to, 0, row)
          this.list = arr
          this.dragIndex = to
          this.startY = t.clientY
          this.dragOffsetY = 0
        }
      }
    },
    touchEnd() {
      clearTimeout(this.pressTimer)
      if (this.dragging) {
        this.dragging = false
        this.dragIndex = -1
        this.dragOffsetY = 0
      }
    },
    /* ===== 名称自定义 ===== */
    openRename() {
      this.syncRenameForm()
      this.showRename = true
    },
    confirmRename() {
      this.list.forEach((p) => { p.displayName = String(this.renameForm[p.id] || '').trim() })
      this.showRename = false
      this.save()
    },
    /* ===== 保存 ===== */
    save() {
      if (this.saving || !this.list.length) return
      this.saving = true
      const items = this.list.map((p, i) => ({
        id: p.id,
        enabled: !!p.enabled,
        sort: i + 1,
        displayName: String(p.displayName || '').trim()
      }))
      boss.paySave(items)
        .then(() => uni.showToast({ title: this.$t('boss.payMethods.saved'), icon: 'none' }))
        .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.payMethods.saveFailed'), icon: 'none' }))
        .finally(() => { this.saving = false })
    }
  }
}
</script>

<style scoped>
.pay-page {
  min-height: 100vh;
  background: #f5f6fa;
  padding: 0 12px 40px;
}
.navbar {
  display: flex;
  align-items: center;
  padding: calc(env(safe-area-inset-top) + 14px) 4px 12px;
}
.nav-back {
  width: 34px;
  height: 34px;
  display: flex;
  align-items: center;
}
.nav-title {
  flex: 1;
  font-size: 17px;
  font-weight: 600;
  color: #1f2430;
}
.nav-save {
  font-size: 15px;
  font-weight: 600;
  color: #2563eb;
  padding: 0 10px;
}
.nav-save.off {
  opacity: 0.5;
}
.tip-bar {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  background: #eaf0fe;
  border-radius: 10px;
  padding: 10px 12px;
  margin-bottom: 14px;
}
.tip-text {
  flex: 1;
  font-size: 12px;
  line-height: 18px;
  color: #2563eb;
}
.sec-label {
  display: block;
  font-size: 12px;
  color: #8a94a6;
  padding: 0 4px 8px;
}
.pay-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.pay-card {
  display: flex;
  align-items: center;
  background: #fff;
  border-radius: 12px;
  padding: 14px 12px;
  height: 76px;
  box-sizing: border-box;
  position: relative;
  transition: box-shadow 0.15s;
}
.pay-card.dragging {
  box-shadow: 0 6px 18px rgba(31, 36, 48, 0.18);
}
.pay-card.dim {
  opacity: 0.55;
}
.drag-handle {
  width: 30px;
  height: 44px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.handle-icon {
  font-size: 20px;
  color: #c7cfde;
  font-weight: 700;
}
.pay-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  margin: 0 10px 0 2px;
  flex-shrink: 0;
}
.pay-info {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.pay-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.pay-desc {
  font-size: 11px;
  color: #a8b0c0;
}
.rename-cell {
  display: flex;
  align-items: center;
  justify-content: space-between;
  background: #fff;
  border-radius: 12px;
  padding: 16px 14px;
  margin-top: 14px;
}
.rc-info {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.rc-title {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.rc-sub {
  font-size: 11px;
  color: #a8b0c0;
}
.mask {
  position: fixed;
  inset: 0;
  background: rgba(31, 36, 48, 0.45);
  z-index: 30;
  display: flex;
  align-items: center;
  justify-content: center;
}
.modal {
  width: 320px;
  max-height: 80vh;
  overflow-y: auto;
  background: #fff;
  border-radius: 14px;
  padding: 18px 16px 14px;
}
.modal-title {
  display: block;
  font-size: 16px;
  font-weight: 600;
  color: #1f2430;
  text-align: center;
}
.modal-sub {
  display: block;
  font-size: 11px;
  color: #a8b0c0;
  text-align: center;
  margin: 4px 0 10px;
}
.rn-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 44px;
  border-bottom: 1px solid #f0f2f7;
}
.rn-label {
  font-size: 14px;
  color: #1f2430;
}
.rn-ipt {
  width: 150px;
  height: 34px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 14px;
  text-align: right;
}
.ph {
  color: #a8b0c0;
}
.modal-acts {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  margin-top: 14px;
}
.m-btn {
  min-width: 76px;
  height: 36px;
  line-height: 36px;
  text-align: center;
  border-radius: 18px;
  font-size: 13px;
  padding: 0 14px;
}
.m-btn.ghost {
  background: #f0f2f7;
  color: #3d4452;
}
.m-btn.primary {
  background: #2563eb;
  color: #fff;
}
</style>
