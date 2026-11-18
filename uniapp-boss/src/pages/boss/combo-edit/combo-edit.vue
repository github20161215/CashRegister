<template>
  <view class="ce-page">
    <view class="nav-bar">
      <text class="nav-cancel" @click="goBack">{{ $t('boss.combo.cancel') }}</text>
      <text class="nav-title">{{ id ? $t('boss.combo.editTitle') : $t('boss.combo.addTitle') }}</text>
      <text class="nav-save" :class="{ off: saving }" @click="save">{{ $t('boss.combo.save') }}</text>
    </view>

    <scroll-view class="ce-body" scroll-y>
      <!-- 基础信息 -->
      <view class="sec-label">{{ $t('boss.combo.info') }}</view>
      <view class="form-card">
        <view class="form-row">
          <text class="f-label">{{ $t('boss.combo.name') }} <text class="req">*</text></text>
          <input class="f-input right" v-model="form.name" :placeholder="$t('boss.combo.namePlaceholder')" placeholder-class="ph" />
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.combo.price') }} <text class="req">*</text></text>
          <view class="f-price">
            <text class="yen">¥</text>
            <input class="f-input num" type="digit" v-model="form.price" placeholder="0.00" placeholder-class="ph" />
          </view>
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.combo.timeLimit') }}</text>
          <view class="f-right" @click="pickTimeType">
            <text class="f-value">{{ timeTypeLabel(form.timeType) }}</text>
            <lsf-icon name="arrow-right" :size="12" color="#C7CFDE" />
          </view>
        </view>
        <view class="form-row last" v-if="form.timeType === '时段'">
          <text class="f-label">{{ $t('boss.combo.timeDesc') }}</text>
          <input class="f-input right" v-model="form.timeDesc" :placeholder="$t('boss.combo.timeDescPlaceholder')" placeholder-class="ph" />
        </view>
      </view>

      <!-- 组与菜品 -->
      <view class="sec-label">{{ $t('boss.combo.contents') }}</view>
      <view class="group-card" v-for="(g, gi) in form.groups" :key="gi">
        <view class="g-head">
          <input class="g-name-ipt" v-model="g.name" :placeholder="$t('boss.combo.groupNamePlaceholder')" placeholder-class="ph" maxlength="10" />
          <view class="g-metas">
            <view class="g-meta">
              <text>{{ $t('boss.combo.required') }}</text>
              <switch :checked="g.required" color="#2563EB" style="transform: scale(0.7); margin: 0" @change="(e) => (g.required = e.detail.value)" />
            </view>
            <view class="g-meta">
              <text>{{ $t('boss.combo.quantity') }}</text>
              <input class="g-pick" type="number" v-model="g.pickCount" />
            </view>
          </view>
        </view>

        <view class="g-items">
          <view class="g-item" v-for="(pid, ii) in g.productIds" :key="ii">
            <text class="gi-name">{{ productName(pid) }}</text>
            <text class="gi-del" @click="g.productIds.splice(ii, 1)">✕</text>
          </view>
          <view class="g-item add" @click="openPicker(gi)">
            <text>＋ {{ $t('boss.combo.addDish') }}</text>
          </view>
        </view>
      </view>

      <view class="add-group" @click="addGroup">
        <text>＋ {{ $t('boss.combo.addGroup') }}</text>
      </view>

      <view class="toggle-row">
        <text class="f-label">{{ $t('boss.combo.enabled') }}</text>
        <switch :checked="form.status" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (form.status = e.detail.value)" />
      </view>

      <view class="delete-combo" v-if="id" @click="deleteCombo">
        <text>{{ $t('boss.combo.delete') }}</text>
      </view>
      <view class="bottom-pad" />
    </scroll-view>

    <!-- 菜品选择弹窗 -->
    <view class="mask" v-if="showPicker" @click="showPicker = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ $t('boss.combo.selectDishes', { count: pool.length }) }}</text>
        <scroll-view class="pool-list" scroll-y>
          <view
            class="pool-row"
            v-for="p in pool"
            :key="p.id"
            :class="{ on: picking.indexOf(p.id) >= 0 }"
            @click="togglePick(p.id)"
          >
            <text class="p-name">{{ p.name }}</text>
            <text class="p-cat">{{ p.category }}</text>
            <text class="p-price">¥{{ fmt(p.price) }}</text>
          </view>
        </scroll-view>
        <view class="modal-acts">
          <view class="m-btn ghost" @click="showPicker = false">{{ $t('boss.combo.cancel') }}</view>
          <view class="m-btn primary" @click="confirmPick">{{ $t('boss.combo.confirmCount', { count: picking.length }) }}</view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * 套餐编辑（设计稿 21 编辑入口）
 * 数据：boss-combo-detail（组+项+菜品池） / boss-combo-save
 */
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      id: 0,
      saving: false,
      form: { name: '', price: '', timeType: '全天', timeDesc: '', status: true, groups: [] },
      pool: [],
      showPicker: false,
      pickingGroup: -1,
      picking: []
    }
  },
  computed: {
    pickingGroupObj() {
      return this.pickingGroup >= 0 ? this.form.groups[this.pickingGroup] : null
    }
  },
  onLoad(q) {
    this.id = parseInt(q.id || 0)
    this.load()
  },
  methods: {
    fmt(v) {
      const n = Number(v || 0)
      return n % 1 === 0 ? String(n) : n.toFixed(2)
    },
    timeTypeLabel(type) {
      if (type === '时段') return this.$t('boss.combo.timeRange')
      return this.$t('boss.combo.allDay')
    },
    productName(pid) {
      const p = this.pool.find((x) => x.id === pid)
      return p ? p.name : this.$t('boss.combo.dishFallback', { id: pid })
    },
    load() {
      boss.comboDetail(this.id)
        .then((res) => {
          this.form = {
            name: res.name || '',
            price: res.price != null && Number(res.price) > 0 ? String(res.price) : '',
            timeType: res.timeType || '全天',
            timeDesc: res.timeDesc || '',
            status: res.status == null ? true : !!res.status,
            groups: (res.groups || []).map((g) => ({
              name: g.name,
              required: !!g.required,
              pickCount: g.pickCount || 1,
              productIds: (g.items || []).map((it) => it.productId)
            }))
          }
          this.pool = res.pool || []
          // 新增套餐：默认给一个空分组，避免用户不知道可以添加
          if (!this.id && !this.form.groups.length) this.addGroup()
        })
        .catch(() => uni.showToast({ title: this.$t('boss.combo.loadFailedDetail'), icon: 'none' }))
    },
    addGroup() {
      this.form.groups.push({ name: '', required: true, pickCount: 1, productIds: [] })
    },
    deleteCombo() {
      uni.showModal({
        title: this.$t('boss.combo.deleteTitle'),
        content: this.$t('boss.combo.deleteConfirm', { name: this.form.name }),
        confirmColor: '#E5484D',
        success: (r) => {
          if (!r.confirm) return
          boss.comboSave({ action: 'delete', id: this.id })
            .then(() => {
              uni.showToast({ title: this.$t('boss.combo.deleted'), icon: 'none' })
              setTimeout(() => uni.navigateBack(), 600)
            })
            .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.combo.deleteFailed'), icon: 'none' }))
        }
      })
    },
    pickTimeType() {
      uni.showActionSheet({
        itemList: [this.$t('boss.combo.allDay'), this.$t('boss.combo.timeRange')],
        success: (r) => { this.form.timeType = r.tapIndex === 1 ? '时段' : '全天' }
      })
    },
    openPicker(gi) {
      this.pickingGroup = gi
      this.picking = this.form.groups[gi].productIds.slice()
      this.showPicker = true
    },
    togglePick(id) {
      const i = this.picking.indexOf(id)
      if (i >= 0) this.picking.splice(i, 1)
      else this.picking.push(id)
    },
    confirmPick() {
      const g = this.pickingGroupObj
      if (g) g.productIds = this.picking.slice()
      this.showPicker = false
    },
    validate() {
      if (!String(this.form.name).trim()) return this.$t('boss.combo.nameRequired')
      if (!(parseFloat(this.form.price) > 0)) return this.$t('boss.combo.priceInvalid')
      if (!this.form.groups.length) return this.$t('boss.combo.groupRequired')
      for (const g of this.form.groups) {
        if (!String(g.name || '').trim()) return this.$t('boss.combo.groupNameRequired')
        if (!g.productIds.length) return this.$t('boss.combo.dishesRequired', { name: g.name })
      }
      return ''
    },
    save() {
      const err = this.validate()
      if (err) return uni.showToast({ title: err, icon: 'none' })
      if (this.saving) return
      this.saving = true
      boss.comboSave({
        id: this.id,
        name: String(this.form.name).trim(),
        price: parseFloat(this.form.price),
        timeType: this.form.timeType,
        timeDesc: String(this.form.timeDesc || '').trim(),
        status: !!this.form.status,
        groups: this.form.groups.map((g) => ({
          name: String(g.name).trim(),
          required: !!g.required,
          pickCount: parseInt(g.pickCount) || 1,
          productIds: g.productIds
        }))
      })
        .then(() => {
          uni.showToast({ title: this.$t('boss.combo.saved'), icon: 'none' })
          setTimeout(() => uni.navigateBack(), 600)
        })
        .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.combo.saveFailed'), icon: 'none' }))
        .finally(() => { this.saving = false })
    },
    goBack() { goBackOr('/pages/boss/combo-manage/combo-manage') }
  }
}
</script>

<style scoped>
.ce-page {
  display: flex;
  flex-direction: column;
  height: 100vh;
  background: #f5f6fa;
}
.nav-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: calc(env(safe-area-inset-top) + 14px) 16px 12px;
  background: #fff;
  flex-shrink: 0;
}
.nav-cancel {
  font-size: 15px;
  color: #3d4452;
}
.nav-title {
  font-size: 16px;
  font-weight: 600;
  color: #1f2430;
}
.nav-save {
  font-size: 15px;
  font-weight: 600;
  color: #2563eb;
}
.nav-save.off {
  opacity: 0.5;
}
.ce-body {
  flex: 1;
  padding: 0 12px;
}
.sec-label {
  font-size: 12px;
  color: #8a94a6;
  padding: 12px 4px 8px;
}
.form-card,
.group-card,
.toggle-row {
  background: #fff;
  border-radius: 12px;
}
.form-card {
  padding: 0 14px;
}
.form-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 50px;
  border-bottom: 1px solid #f0f2f7;
}
.form-row.last {
  border-bottom: none;
}
.f-label {
  font-size: 14px;
  color: #1f2430;
  flex-shrink: 0;
}
.req {
  color: #e5484d;
}
.f-input {
  flex: 1;
  min-width: 0;
  font-size: 14px;
  color: #1f2430;
  text-align: right;
}
.f-input.num {
  width: 90px;
  flex: none;
}
.f-input.right {
  text-align: right;
}
.ph {
  color: #a8b0c0;
}
.f-price {
  display: flex;
  align-items: center;
  gap: 3px;
}
.yen {
  font-size: 14px;
  font-weight: 700;
  color: #e5484d;
}
.f-right {
  display: flex;
  align-items: center;
  gap: 4px;
}
.f-value {
  font-size: 14px;
  color: #1f2430;
}
.group-card {
  padding: 12px 14px;
  margin-bottom: 10px;
}
.g-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 8px;
}
.g-name-ipt {
  flex: 1;
  height: 34px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 14px;
  font-weight: 600;
}
.g-metas {
  display: flex;
  align-items: center;
  gap: 12px;
}
.g-meta {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 12px;
  color: #8a94a6;
}
.g-pick {
  width: 40px;
  height: 30px;
  border-radius: 6px;
  background: #f5f6fa;
  font-size: 13px;
  text-align: center;
}
.g-items {
  display: flex;
  flex-wrap: wrap;
  gap: 7px;
}
.g-item {
  display: flex;
  align-items: center;
  gap: 5px;
  padding: 6px 10px;
  border-radius: 8px;
  background: #eaf0fe;
  font-size: 12px;
  color: #1f2430;
}
.g-item.add {
  background: #fff;
  border: 1px dashed #c7cfde;
  color: #2563eb;
}
.gi-del {
  color: #8a94a6;
  font-size: 10px;
}
.toggle-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 14px;
  margin-top: 2px;
}
.add-group {
  margin: 12px 12px 0;
  height: 42px;
  border-radius: 12px;
  border: 1px dashed #a9c2f5;
  background: #f6f9ff;
  color: #2563eb;
  font-size: 13px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.delete-combo {
  margin: 18px 12px 0;
  height: 44px;
  border-radius: 12px;
  background: #fff;
  color: #e5484d;
  font-size: 14px;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid #f4c8ca;
}
.bottom-pad {
  height: 40px;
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
  height: 480px;
  background: #fff;
  border-radius: 14px;
  padding: 16px;
  display: flex;
  flex-direction: column;
}
.modal-title {
  font-size: 16px;
  font-weight: 600;
  color: #1f2430;
  text-align: center;
  margin-bottom: 10px;
}
.pool-list {
  flex: 1;
}
.pool-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 8px;
  border-bottom: 1px solid #f0f2f7;
  border-radius: 6px;
}
.pool-row.on {
  background: #eaf0fe;
}
.p-name {
  flex: 1;
  font-size: 14px;
  color: #1f2430;
}
.p-cat {
  font-size: 11px;
  color: #8a94a6;
}
.p-price {
  font-size: 13px;
  color: #e5484d;
  width: 60px;
  text-align: right;
}
.modal-acts {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  padding-top: 10px;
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
