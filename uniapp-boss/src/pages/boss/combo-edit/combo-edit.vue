<template>
  <view class="ce-page">
    <view class="nav-bar">
      <text class="nav-cancel" @click="goBack">取消</text>
      <text class="nav-title">编辑套餐</text>
      <text class="nav-save" :class="{ off: saving }" @click="save">保存</text>
    </view>

    <scroll-view class="ce-body" scroll-y>
      <!-- 基础信息 -->
      <view class="sec-label">套餐信息</view>
      <view class="form-card">
        <view class="form-row">
          <text class="f-label">套餐名称 <text class="req">*</text></text>
          <input class="f-input right" v-model="form.name" placeholder="请输入套餐名称" placeholder-class="ph" />
        </view>
        <view class="form-row">
          <text class="f-label">售价 <text class="req">*</text></text>
          <view class="f-price">
            <text class="yen">¥</text>
            <input class="f-input num" type="digit" v-model="form.price" placeholder="0.00" placeholder-class="ph" />
          </view>
        </view>
        <view class="form-row">
          <text class="f-label">限售时段</text>
          <view class="f-right" @click="pickTimeType">
            <text class="f-value">{{ form.timeType }}</text>
            <lsf-icon name="arrow-right" :size="12" color="#C7CFDE" />
          </view>
        </view>
        <view class="form-row last" v-if="form.timeType === '时段'">
          <text class="f-label">时段描述</text>
          <input class="f-input right" v-model="form.timeDesc" placeholder="如：周一至周五 11:00-14:00" placeholder-class="ph" />
        </view>
      </view>

      <!-- 组与菜品 -->
      <view class="sec-label">包含内容（组 → 菜品）</view>
      <view class="group-card" v-for="(g, gi) in form.groups" :key="gi">
        <view class="g-head">
          <input class="g-name-ipt" v-model="g.name" placeholder="组名（如 锅底）" placeholder-class="ph" maxlength="10" />
          <view class="g-metas">
            <view class="g-meta">
              <text>必选</text>
              <switch :checked="g.required" color="#2563EB" style="transform: scale(0.7); margin: 0" @change="(e) => (g.required = e.detail.value)" />
            </view>
            <view class="g-meta">
              <text>份数</text>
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
            <text>＋ 添加菜品</text>
          </view>
        </view>
      </view>

      <view class="toggle-row">
        <text class="f-label">套餐上架</text>
        <switch :checked="form.status" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (form.status = e.detail.value)" />
      </view>
      <view class="bottom-pad" />
    </scroll-view>

    <!-- 菜品选择弹窗 -->
    <view class="mask" v-if="showPicker" @click="showPicker = false">
      <view class="modal" @click.stop>
        <text class="modal-title">选择菜品（{{ pool.length }}）</text>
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
          <view class="m-btn ghost" @click="showPicker = false">取消</view>
          <view class="m-btn primary" @click="confirmPick">确定（{{ picking.length }}）</view>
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
    productName(pid) {
      const p = this.pool.find((x) => x.id === pid)
      return p ? p.name : '菜品#' + pid
    },
    load() {
      boss.comboDetail(this.id)
        .then((res) => {
          this.form = {
            name: res.name,
            price: String(res.price),
            timeType: res.timeType || '全天',
            timeDesc: res.timeDesc || '',
            status: !!res.status,
            groups: (res.groups || []).map((g) => ({
              name: g.name,
              required: !!g.required,
              pickCount: g.pickCount || 1,
              productIds: (g.items || []).map((it) => it.productId)
            }))
          }
          this.pool = res.pool || []
        })
        .catch(() => uni.showToast({ title: '加载失败', icon: 'none' }))
    },
    pickTimeType() {
      uni.showActionSheet({
        itemList: ['全天', '时段'],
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
      if (!String(this.form.name).trim()) return '请填写套餐名称'
      if (!(parseFloat(this.form.price) > 0)) return '请填写正确的售价'
      if (!this.form.groups.length) return '请至少保留一个内容组'
      for (const g of this.form.groups) {
        if (!String(g.name || '').trim()) return '内容组名称不能为空'
        if (!g.productIds.length) return `「${g.name}」请至少选择一个菜品`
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
          uni.showToast({ title: '套餐已保存', icon: 'none' })
          setTimeout(() => uni.navigateBack(), 600)
        })
        .catch((e) => uni.showToast({ title: (e && e.message) || '保存失败', icon: 'none' }))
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
