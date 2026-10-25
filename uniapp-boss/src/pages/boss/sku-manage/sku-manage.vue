<template>
  <view class="sku-page">
    <!-- 顶部导航 -->
    <view class="navbar">
      <view class="nav-back" @click="goBack">
        <lsf-icon name="back" :size="18" />
      </view>
      <text class="nav-title">SKU 组合</text>
      <view class="nav-plus" />
    </view>

    <!-- 菜品信息 -->
    <view class="goods-bar" v-if="info.productName">
      <view class="gb-l">
        <text class="gb-name">{{ info.productName }}</text>
        <text class="gb-sub">
          {{ info.priceMode === 'sku' ? '按 SKU 定价' : '统一价（开启后组合价才生效）' }}
          · 菜品价 ¥{{ fmt(info.basePrice) }}
        </text>
      </view>
      <switch :checked="info.priceMode === 'sku'" color="#2563EB" style="transform: scale(0.8)"
        @change="togglePriceMode" />
    </view>

    <!-- 生成组合 -->
    <view class="gen-card">
      <view class="gc-l">
        <text class="gc-title">规格组合矩阵</text>
        <text class="gc-sub">
          预估 {{ info.comboSize }} 个组合（上限 {{ info.comboLimit }}）
          <block v-if="skuGroups.length"> · 维度：{{ skuGroupsText }}</block>
          <block v-else> · 未勾选参与 SKU 的规格组</block>
        </text>
      </view>
      <view class="gc-btn" @click="generate">生成</view>
    </view>

    <view class="tip" v-if="info.priceMode !== 'sku'">
      当前是「统一价」：组合价格仅用于展示，实际按菜品价 + 规格加价计算
    </view>

    <!-- 批量操作条 -->
    <view class="batch-bar" v-if="skus.length">
      <view class="bb-l" @click="toggleAll">
        <view class="bb-check" :class="{ on: allChecked }">
          <lsf-icon v-if="allChecked" name="check" :size="11" color="#fff" />
        </view>
        <text class="bb-txt">全选（{{ checkedIds.length }}/{{ skus.length }}）</text>
      </view>
      <view class="bb-r">
        <text class="bb-act" @click="batchStatus(1)">上架</text>
        <text class="bb-act" @click="batchStatus(0)">下架</text>
        <text class="bb-act" @click="batchStockZero">清零库存</text>
        <text class="bb-act" @click="openBatchPrice">改价</text>
        <text class="bb-act danger" @click="batchDelete">删除</text>
      </view>
    </view>

    <!-- 组合列表 -->
    <view class="sku-list">
      <view class="sku-card" v-for="s in skus" :key="s.id">
        <view class="sc-head">
          <view class="sc-check" @click="toggleCheck(s.id)">
            <lsf-icon v-if="checkedIds.indexOf(s.id) >= 0" name="check" :size="11" color="#fff" />
          </view>
          <text class="sc-name">{{ s.name || '未命名组合' }}</text>
          <text class="sc-badge" :class="s.status ? 'on' : 'off'">{{ s.status ? '在售' : '已下架' }}</text>
          <switch :checked="!!s.status" color="#2563EB" style="transform: scale(0.7)"
            @change="(e) => (s.status = e.detail.value ? 1 : 0)" />
        </view>
        <view class="sc-tags" v-if="(s.specNames || []).length">
          <text class="sc-tag" v-for="(n, i) in s.specNames" :key="i">{{ n }}</text>
        </view>
        <view class="sc-rows">
          <view class="sc-row">
            <text class="sc-label">售价</text>
            <input class="sc-ipt" type="digit" v-model="s.price" placeholder="0.00" placeholder-class="ph" />
          </view>
          <view class="sc-row">
            <text class="sc-label">会员价</text>
            <input class="sc-ipt" type="digit" v-model="s.memberPrice" placeholder="留空按折扣" placeholder-class="ph" />
          </view>
          <view class="sc-row">
            <text class="sc-label">库存</text>
            <input class="sc-ipt" type="digit" v-model="s.stockQty" placeholder="0" placeholder-class="ph" />
          </view>
          <view class="sc-row">
            <text class="sc-label">条码</text>
            <input class="sc-ipt" v-model="s.barcode" placeholder="可选" placeholder-class="ph" />
          </view>
          <view class="sc-row">
            <text class="sc-label">启用库存</text>
            <switch :checked="!!s.useStock" color="#2563EB" style="transform: scale(0.7)"
              @change="(e) => (s.useStock = e.detail.value)" />
          </view>
        </view>
      </view>

      <view class="empty" v-if="!loading && !skus.length">
        <text class="empty-icon">🧩</text>
        <text class="empty-text">暂无组合，先到菜品编辑勾选「参与 SKU」的规格组，再点上方生成</text>
      </view>
    </view>

    <view class="bottom-pad" />

    <!-- 底部保存 -->
    <view class="foot-bar" v-if="skus.length">
      <view class="fb-btn primary" @click="saveRows">保存修改</view>
    </view>

    <!-- 批量改价弹窗 -->
    <view class="mask" v-if="showPrice" @click="showPrice = false">
      <view class="modal" @click.stop>
        <text class="modal-title">批量改价</text>
        <text class="modal-sub">将选中的 {{ checkedIds.length }} 个组合统一设为该价格</text>
        <input class="m-ipt2" type="digit" v-model="batchPrice" placeholder="请输入价格" placeholder-class="ph" />
        <view class="modal-acts">
          <view class="m-btn ghost" @click="showPrice = false">取消</view>
          <view class="m-btn primary" @click="applyBatchPrice">确定</view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
/**
 * SKU 组合管理（按规格分别定价 / 库存 / 条码）
 * 数据：boss-sku-list / boss-sku-generate / boss-sku-save
 * 入参：productId（菜品 id）
 */
import boss from '@/api/boss.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      productId: 0,
      loading: false,
      saving: false,
      info: { productId: 0, productName: '', priceMode: 'unit', basePrice: 0, specGroups: [], comboSize: 0, comboLimit: 200 },
      skus: [],
      checkedIds: [],
      showPrice: false,
      batchPrice: ''
    }
  },
  computed: {
    skuGroups() {
      return (this.info.specGroups || []).filter((g) => g.inSku)
    },
    skuGroupsText() {
      return this.skuGroups.map((g) => g.name).join(' × ')
    },
    allChecked() {
      return this.skus.length > 0 && this.checkedIds.length === this.skus.length
    }
  },
  onLoad(q) {
    this.productId = parseInt(q.productId || 0)
    if (!this.productId) {
      uni.showToast({ title: '缺少菜品 ID', icon: 'none' })
      return
    }
    this.load()
  },
  onShow() {
    // 从菜品编辑页改完规格组返回时刷新
    if (this.productId) this.load()
  },
  methods: {
    goBack() { goBackOr('/pages/boss/goods/goods') },
    fmt(v) {
      const n = Number(v || 0)
      return n % 1 === 0 ? String(n) : n.toFixed(2)
    },
    load() {
      this.loading = true
      boss.skuList(this.productId)
        .then((res) => {
          this.info = {
            productId: res.productId || this.productId,
            productName: res.productName || '',
            priceMode: res.priceMode === 'sku' ? 'sku' : 'unit',
            basePrice: Number(res.basePrice || 0),
            specGroups: res.specGroups || [],
            comboSize: res.comboSize || 0,
            comboLimit: res.comboLimit || 200
          }
          this.skus = (res.skus || []).map((s) => ({
            ...s,
            price: s.price != null ? String(s.price) : '',
            memberPrice: s.memberPrice != null ? String(s.memberPrice) : '',
            stockQty: s.stockQty != null ? String(s.stockQty) : '0',
            barcode: s.barcode || ''
          }))
        })
        .catch(() => uni.showToast({ title: '加载失败', icon: 'none' }))
        .finally(() => { this.loading = false })
    },
    generate() {
      if (!this.skuGroups.length) {
        return uni.showToast({ title: '请先在菜品编辑里勾选参与 SKU 的规格组', icon: 'none' })
      }
      if (this.info.comboSize > this.info.comboLimit) {
        return uni.showToast({ title: '组合数超过上限 ' + this.info.comboLimit, icon: 'none' })
      }
      uni.showLoading({ title: '生成中' })
      boss.skuGenerate(this.productId)
        .then((res) => {
          uni.showToast({ title: res.generated > 0 ? ('新增 ' + res.generated + ' 个组合') : '没有新增组合', icon: 'none' })
          this.load()
        })
        .catch((e) => uni.showToast({ title: (e && e.message) || '生成失败', icon: 'none' }))
        .finally(() => uni.hideLoading())
    },
    togglePriceMode(e) {
      const mode = e.detail.value ? 'sku' : 'unit'
      boss.skuSave({ productId: this.productId, priceMode: mode, action: 'save', skus: [] })
        .then(() => {
          this.info.priceMode = mode
          uni.showToast({ title: mode === 'sku' ? '已切换为按 SKU 定价' : '已切换为统一价', icon: 'none' })
        })
        .catch((err) => uni.showToast({ title: (err && err.message) || '切换失败', icon: 'none' }))
    },
    toggleCheck(id) {
      const i = this.checkedIds.indexOf(id)
      if (i >= 0) this.checkedIds.splice(i, 1)
      else this.checkedIds.push(id)
    },
    toggleAll() {
      this.checkedIds = this.allChecked ? [] : this.skus.map((s) => s.id)
    },
    needChecked() {
      if (!this.checkedIds.length) {
        uni.showToast({ title: '请先选择组合', icon: 'none' })
        return false
      }
      return true
    },
    batchStatus(on) {
      if (!this.needChecked()) return
      boss.skuSave({ productId: this.productId, action: 'status', ids: this.checkedIds, on: !!on })
        .then(() => { uni.showToast({ title: '已更新', icon: 'none' }); this.load() })
        .catch((e) => uni.showToast({ title: (e && e.message) || '操作失败', icon: 'none' }))
    },
    batchStockZero() {
      if (!this.needChecked()) return
      boss.skuSave({ productId: this.productId, action: 'stock-zero', ids: this.checkedIds })
        .then(() => { uni.showToast({ title: '库存已清零', icon: 'none' }); this.load() })
        .catch((e) => uni.showToast({ title: (e && e.message) || '操作失败', icon: 'none' }))
    },
    batchDelete() {
      if (!this.needChecked()) return
      uni.showModal({
        title: '删除组合',
        content: '将删除选中的 ' + this.checkedIds.length + ' 个组合，确定继续？',
        success: (r) => {
          if (!r.confirm) return
          boss.skuSave({ productId: this.productId, action: 'delete', ids: this.checkedIds })
            .then(() => { uni.showToast({ title: '已删除', icon: 'none' }); this.load() })
            .catch((e) => uni.showToast({ title: (e && e.message) || '删除失败', icon: 'none' }))
        }
      })
    },
    openBatchPrice() {
      if (!this.needChecked()) return
      this.batchPrice = ''
      this.showPrice = true
    },
    applyBatchPrice() {
      const p = parseFloat(this.batchPrice)
      if (!(p >= 0)) return uni.showToast({ title: '请输入正确的价格', icon: 'none' })
      const rows = this.skus
        .filter((s) => this.checkedIds.indexOf(s.id) >= 0)
        .map((s) => ({ id: s.id, price: p }))
      this.showPrice = false
      boss.skuSave({ productId: this.productId, action: 'save', skus: rows })
        .then(() => { uni.showToast({ title: '已改价', icon: 'none' }); this.load() })
        .catch((e) => uni.showToast({ title: (e && e.message) || '改价失败', icon: 'none' }))
    },
    saveRows() {
      if (this.saving) return
      const rows = this.skus.map((s) => ({
        id: s.id,
        price: parseFloat(s.price) || 0,
        memberPrice: s.memberPrice === '' ? null : (parseFloat(s.memberPrice) || 0),
        stockQty: parseFloat(s.stockQty) || 0,
        useStock: !!s.useStock,
        barcode: String(s.barcode || '').trim(),
        status: s.status ? 1 : 0
      }))
      this.saving = true
      boss.skuSave({ productId: this.productId, action: 'save', skus: rows })
        .then(() => { uni.showToast({ title: '已保存', icon: 'none' }); this.load() })
        .catch((e) => uni.showToast({ title: (e && e.message) || '保存失败', icon: 'none' }))
        .finally(() => { this.saving = false })
    }
  }
}
</script>

<style scoped>
.sku-page {
  min-height: 100vh;
  background: #f5f6fa;
  padding: 0 12px 90px;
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
  color: #0f172a;
}
.nav-plus {
  width: 34px;
}
.goods-bar {
  background: #fff;
  border-radius: 12px;
  padding: 12px 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}
.gb-l {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.gb-name {
  font-size: 15px;
  font-weight: 600;
  color: #1f2430;
}
.gb-sub {
  font-size: 11px;
  color: #a8b0c0;
}
.gen-card {
  background: #fff;
  border-radius: 12px;
  padding: 12px 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}
.gc-l {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.gc-title {
  font-size: 14px;
  font-weight: 600;
  color: #1f2430;
}
.gc-sub {
  font-size: 11px;
  color: #a8b0c0;
}
.gc-btn {
  padding: 7px 16px;
  border-radius: 16px;
  background: #2563eb;
  color: #fff;
  font-size: 13px;
}
.tip {
  font-size: 11px;
  color: #c47d10;
  background: #fdf9e8;
  border-radius: 8px;
  padding: 8px 12px;
  margin-bottom: 10px;
}
.batch-bar {
  background: #fff;
  border-radius: 12px;
  padding: 10px 12px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}
.bb-l {
  display: flex;
  align-items: center;
  gap: 8px;
}
.bb-check {
  width: 18px;
  height: 18px;
  border-radius: 50%;
  border: 1.5px solid #c7cfde;
  display: flex;
  align-items: center;
  justify-content: center;
}
.bb-check.on {
  background: #2563eb;
  border-color: #2563eb;
}
.bb-txt {
  font-size: 13px;
  color: #3d4452;
}
.bb-r {
  display: flex;
  align-items: center;
  gap: 10px;
}
.bb-act {
  font-size: 12px;
  color: #2563eb;
}
.bb-act.danger {
  color: #e5484d;
}
.sku-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.sku-card {
  background: #fff;
  border-radius: 12px;
  padding: 12px 14px;
}
.sc-head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}
.sc-check {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  border: 1.5px solid #c7cfde;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.sc-check.on {
  background: #2563eb;
  border-color: #2563eb;
}
.sc-name {
  flex: 1;
  font-size: 14px;
  font-weight: 600;
  color: #1f2430;
}
.sc-badge {
  padding: 2px 7px;
  border-radius: 5px;
  font-size: 10px;
}
.sc-badge.on {
  color: #1c9a5e;
  background: #e6f6ee;
}
.sc-badge.off {
  color: #8a94a6;
  background: #f0f2f7;
}
.sc-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 8px;
}
.sc-tag {
  padding: 3px 9px;
  border-radius: 6px;
  background: #f5f6fa;
  font-size: 11px;
  color: #3d4452;
}
.sc-rows {
  border-top: 1px solid #f0f2f7;
}
.sc-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 42px;
  border-bottom: 1px solid #f5f6fa;
}
.sc-label {
  font-size: 13px;
  color: #3d4452;
}
.sc-ipt {
  width: 160px;
  height: 32px;
  padding: 0 10px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 13px;
  text-align: right;
}
.empty {
  padding: 60px 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}
.empty-icon {
  font-size: 36px;
}
.empty-text {
  font-size: 13px;
  color: #a8b0c0;
  text-align: center;
  padding: 0 30px;
}
.bottom-pad {
  height: 10px;
}
.foot-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  padding: 10px 12px calc(10px + env(safe-area-inset-bottom));
  background: #fff;
  box-shadow: 0 -2px 10px rgba(31, 36, 48, 0.06);
}
.fb-btn {
  height: 44px;
  line-height: 44px;
  text-align: center;
  border-radius: 22px;
  font-size: 15px;
}
.fb-btn.primary {
  background: #2563eb;
  color: #fff;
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
  width: 300px;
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
  margin-bottom: 6px;
}
.modal-sub {
  display: block;
  font-size: 12px;
  color: #a8b0c0;
  text-align: center;
  margin-bottom: 12px;
}
.m-ipt2 {
  height: 40px;
  padding: 0 12px;
  border-radius: 8px;
  background: #f5f6fa;
  font-size: 14px;
  margin-bottom: 14px;
}
.modal-acts {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}
.m-btn {
  min-width: 76px;
  height: 36px;
  line-height: 36px;
  text-align: center;
  border-radius: 18px;
  font-size: 13px;
}
.m-btn.ghost {
  background: #f0f2f7;
  color: #3d4452;
}
.m-btn.primary {
  background: #2563eb;
  color: #fff;
}
.ph {
  color: #a8b0c0;
}
</style>
