<template>
  <view class="edit-page">
    <!-- 自定义导航：取消 / 保存 -->
    <view class="nav-bar">
      <text class="nav-cancel" @click="goBack">{{ $t('boss.goodsEdit.cancel') }}</text>
      <text class="nav-title">{{ isEdit ? $t('boss.goodsEdit.editTitle') : $t('boss.goodsEdit.addTitle') }}</text>
      <text class="nav-save" :class="{ off: saving }" @click="save">{{ $t('boss.goodsEdit.save') }}</text>
    </view>

    <scroll-view class="edit-body" scroll-y>
      <!-- 图片 -->
      <view class="sec-label">{{ $t('boss.goodsEdit.image') }}</view>
      <view class="img-main" @click="chooseImage">
        <image v-if="form.image" :src="imgUrl(form.image)" mode="aspectFill" class="img-preview" />
        <view v-else class="img-empty">
          <lsf-icon name="home" :size="30" color="#B9C3D8" />
          <text class="img-tip">{{ $t('boss.goodsEdit.imageTip') }}</text>
        </view>
        <view class="img-del" v-if="form.image" @click.stop="form.image = ''">✕</view>
      </view>

      <!-- 基本信息 -->
      <view class="sec-label">{{ $t('boss.goodsEdit.basic') }}</view>
      <view class="form-card">
        <view class="form-row">
          <text class="f-label">{{ $t('boss.goodsEdit.name') }} <text class="req">*</text></text>
          <input class="f-input right" v-model="form.name" :placeholder="$t('boss.goodsEdit.namePlaceholder')" placeholder-class="ph" />
        </view>
        <view class="form-row" @click="pickCategory">
          <text class="f-label">{{ $t('boss.goodsEdit.category') }} <text class="req">*</text></text>
          <view class="f-right">
            <text class="f-value" :class="{ ph: !form.category }">{{ form.category || $t('boss.goodsEdit.choose') }}</text>
            <lsf-icon name="arrow-right" :size="12" color="#C7CFDE" />
          </view>
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.goodsEdit.price') }} <text class="req">*</text></text>
          <view class="f-price">
            <text class="yen">¥</text>
            <input class="f-input num" type="digit" v-model="form.price" placeholder="0.00" placeholder-class="ph" />
          </view>
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.goodsEdit.origPrice') }}</text>
          <view class="f-price">
            <text class="yen gray">¥</text>
            <input class="f-input num" type="digit" v-model="form.origPrice" :placeholder="$t('boss.goodsEdit.optional')" placeholder-class="ph" />
          </view>
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.goodsEdit.memberPrice') }}</text>
          <view class="f-price">
            <text class="yen blue">¥</text>
            <input class="f-input num" type="digit" v-model="form.memberPrice" :placeholder="$t('boss.goodsEdit.optional')" placeholder-class="ph" />
          </view>
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.goodsEdit.unit') }}</text>
          <input class="f-input right" v-model="form.unit" :placeholder="$t('boss.goodsEdit.unitPlaceholder')" placeholder-class="ph" />
        </view>
        <view class="form-row">
          <text class="f-label">{{ $t('boss.goodsEdit.tag') }}</text>
          <input class="f-input right" v-model="form.tag" :placeholder="$t('boss.goodsEdit.tagPlaceholder')" placeholder-class="ph" />
        </view>
        <view class="form-row" @click="openAddonPick">
          <text class="f-label">{{ $t('boss.goodsEdit.addons') }}</text>
          <view class="f-right">
            <text class="f-value" :class="{ ph: !addonsSel.length }">{{ addonsText || $t('boss.goodsEdit.choose') }}</text>
            <lsf-icon name="arrow-right" :size="12" color="#C7CFDE" />
          </view>
        </view>
        <view class="form-row" @click="openSpecPick">
          <text class="f-label">{{ $t('boss.goodsEdit.specGroups') }}</text>
          <view class="f-right">
            <text class="f-value" :class="{ ph: !specSel.length }">{{ specText || $t('boss.goodsEdit.choose') }}</text>
            <lsf-icon name="arrow-right" :size="12" color="#C7CFDE" />
          </view>
        </view>
        <view class="form-row">
          <view class="f-label-col">
            <text class="f-label">{{ $t('boss.goodsEdit.skuPricing') }}</text>
            <text class="f-sub">{{ $t('boss.goodsEdit.skuHelp') }}</text>
          </view>
          <switch :checked="form.priceMode === 'sku'" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (form.priceMode = e.detail.value ? 'sku' : 'unit')" />
        </view>
        <view class="form-row" v-if="form.priceMode === 'sku'" @click="openSkuManage">
          <text class="f-label">{{ $t('boss.goodsEdit.skuManage') }}</text>
          <view class="f-right">
            <text class="f-value ph">{{ skuCount ? $t('boss.goodsEdit.configuredCount', { count: skuCount }) : $t('boss.goodsEdit.generateCombo') }}</text>
            <lsf-icon name="arrow-right" :size="12" color="#C7CFDE" />
          </view>
        </view>
        <view class="form-row last">
          <text class="f-label">{{ $t('boss.goodsEdit.description') }}</text>
          <input class="f-input right" v-model="form.description" :placeholder="$t('boss.goodsEdit.descriptionPlaceholder')" placeholder-class="ph" />
        </view>
      </view>

      <!-- 库存与沽清 -->
      <view class="sec-label">{{ $t('boss.goodsEdit.stockSection') }}</view>
      <view class="form-card">
        <view class="form-row">
          <text class="f-label">{{ $t('boss.goodsEdit.stockEnabled') }}</text>
          <switch :checked="form.useStock" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (form.useStock = e.detail.value)" />
        </view>
        <view class="form-row" v-if="form.useStock">
          <text class="f-label">{{ $t('boss.goodsEdit.currentStock') }}</text>
          <input class="f-input right" type="digit" v-model="form.stockQty" placeholder="0" placeholder-class="ph" />
        </view>
        <view class="form-row" v-if="form.useStock">
          <text class="f-label">{{ $t('boss.goodsEdit.alertQty') }}</text>
          <input class="f-input right" type="digit" v-model="form.alertQty" placeholder="0" placeholder-class="ph" />
        </view>
        <view class="form-row last">
          <view class="f-label-col">
            <text class="f-label">{{ $t('boss.goodsEdit.soldoutAuto') }}</text>
            <text class="f-sub">{{ $t('boss.goodsEdit.soldoutAutoHelp') }}</text>
          </view>
          <switch :checked="form.soldoutAuto" color="#2563EB" style="transform: scale(0.8)" @change="(e) => (form.soldoutAuto = e.detail.value)" />
        </view>
      </view>
      <view class="bottom-pad" />
    </scroll-view>

    <!-- 加料组多选弹窗 -->
    <view class="mask" v-if="showAddonPick" @click="showAddonPick = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ $t('boss.goodsEdit.addonTitle') }}</text>
        <text class="modal-sub">{{ $t('boss.goodsEdit.addonHelp') }}</text>
        <view class="ap-row" v-for="g in addonGroups" :key="g.id" @click="toggleAddon(g.id)">
          <text class="ap-name">{{ g.name }}（{{ $t('boss.goodsEdit.itemCount', { count: (g.items || []).length }) }}）</text>
          <view class="ap-check" :class="{ on: addonsSel.indexOf(g.id) >= 0 }">
            <lsf-icon v-if="addonsSel.indexOf(g.id) >= 0" name="check" :size="12" color="#fff" />
          </view>
        </view>
        <view class="ap-empty" v-if="!addonGroups.length">{{ $t('boss.goodsEdit.addonEmpty') }}</view>
        <view class="modal-acts">
          <view class="m-btn ghost" @click="showAddonPick = false">{{ $t('boss.goodsEdit.cancel') }}</view>
          <view class="m-btn primary" @click="showAddonPick = false">{{ $t('boss.goodsEdit.confirm') }}</view>
        </view>
      </view>
    </view>

    <!-- 规格组多选弹窗 -->
    <view class="mask" v-if="showSpecPick" @click="showSpecPick = false">
      <view class="modal" @click.stop>
        <text class="modal-title">{{ $t('boss.goodsEdit.specTitle') }}</text>
        <text class="modal-sub">{{ $t('boss.goodsEdit.specHelp') }}</text>
        <view class="ap-row" v-for="g in specGroups" :key="g.id">
          <view class="ap-l" @click="toggleSpec(g.id)">
            <view class="ap-check" :class="{ on: specSel.indexOf(g.id) >= 0 }">
              <lsf-icon v-if="specSel.indexOf(g.id) >= 0" name="check" :size="12" color="#fff" />
            </view>
            <text class="ap-name">{{ g.name }} · {{ specItemsText(g) }}</text>
          </view>
          <view class="ap-sku" v-if="!g.multi && specSel.indexOf(g.id) >= 0" @click="toggleInSku(g.id)">
            <text class="ap-sku-txt" :class="{ on: !!specInSku[g.id] }">SKU</text>
          </view>
        </view>
        <view class="ap-empty" v-if="!specGroups.length">{{ $t('boss.goodsEdit.specEmpty') }}</view>
        <view class="modal-acts">
          <view class="m-btn ghost" @click="showSpecPick = false">{{ $t('boss.goodsEdit.cancel') }}</view>
          <view class="m-btn primary" @click="showSpecPick = false">{{ $t('boss.goodsEdit.confirm') }}</view>
        </view>
      </view>
    </view>

    <!-- 底部操作 -->
    <view class="footer">
      <view class="btn-del" v-if="isEdit" @click="del">{{ $t('boss.goodsEdit.delete') }}</view>
      <view class="btn-save" @click="save">{{ $t('boss.goodsEdit.saveDish') }}</view>
    </view>
  </view>
</template>

<script>
/**
 * 菜品编辑 / 新增（设计稿 18-菜品编辑）
 * 数据：boss-goods-list 取详情（接口无单条 detail，用列表过滤） + boss-goods-save
 */
import boss from '@/api/boss.js'
import { imgUrl as resolveImgUrl } from '@/api/request.js'
import { goBackOr } from '@/utils/nav.js'

export default {
  data() {
    return {
      id: 0,
      isEdit: false,
      saving: false,
      categories: [],
      addonGroups: [],
      addonsSel: [],
      showAddonPick: false,
      specGroups: [],
      // 规格/加料一律按「组 ID」勾选（改名不断链）；specInSku 标记该组是否决定价格与库存
      specSel: [],
      specInSku: {},
      showSpecPick: false,
      skuCount: 0,
      form: {
        name: '', category: '', price: '', origPrice: '', memberPrice: '',
        unit: '份', tag: '', description: '', image: '',
        useStock: false, stockQty: '', alertQty: '', soldoutAuto: false,
        priceMode: 'unit'
      }
    }
  },
  onLoad(q) {
    this.id = parseInt(q.id || 0)
    this.isEdit = this.id > 0
    this.bootstrap()
  },
  onShow() {
    // 从分类/规格管理页返回时刷新选择器，保证“另一侧修改后立即显示”
    if (this.isEdit) this.loadPickers()
  },
  computed: {
    addonsText() {
      return (this.addonsSel || []).map((id) => this.nameOfGroup(this.addonGroups, id)).filter(Boolean).join('、')
    },
    specText() {
      const names = (this.specSel || []).map((id) => {
        const n = this.nameOfGroup(this.specGroups, id)
        return n + (this.specInSku[id] ? '(SKU)' : '')
      }).filter(Boolean)
      return names.join('、')
    }
  },
  methods: {
    imgUrl(p) {
      // 后端只回相对路径（uploads/goods/...），统一交给公共方法补后端基址
      return resolveImgUrl(p)
    },
    /** 分类/规格/加料选择器：分类只取启用中的（B5-01） */
    loadPickers() {
      boss.categoryList().then((res) => {
        this.categories = (res.list || []).filter((c) => c.status === 1).map((c) => c.name)
        if (!this.isEdit && !this.form.category && this.categories.length) {
          this.form.category = this.categories[0]
        }
      }).catch(() => {})
      boss.addonList().then((res) => { this.addonGroups = res.list || [] }).catch(() => {})
      boss.specList().then((res) => { this.specGroups = res.list || [] }).catch(() => {})
    },
    bootstrap() {
      this.loadPickers()
      if (this.isEdit) this.loadDetail()
    },
    loadDetail() {
      boss.goodsList({}).then((res) => {
        const g = (res.list || []).find((x) => x.id === this.id)
        if (!g) return uni.showToast({ title: this.$t('boss.goodsEdit.dishMissing'), icon: 'none' })
        this.form = {
          name: g.name,
          category: g.category,
          price: String(g.price),
          origPrice: g.origPrice != null ? String(g.origPrice) : '',
          memberPrice: g.memberPrice != null ? String(g.memberPrice) : '',
          unit: g.unit || '份',
          tag: g.tag || '',
          description: g.description || '',
          image: g.image || '',
          useStock: !!g.useStock,
          stockQty: g.stockQty != null ? String(g.stockQty) : '',
          alertQty: g.alertQty != null ? String(g.alertQty) : '',
          soldoutAuto: !!g.soldoutAuto,
          priceMode: g.priceMode === 'sku' ? 'sku' : 'unit'
        }
        // 优先按 ID 关系恢复勾选；老菜品（无关系）回落到 spec/addons 组名匹配
        this.addonsSel = (g.addonGroupIds || []).map((x) => (typeof x === 'object' ? x.groupId : x)).filter(Boolean)
        if (!this.addonsSel.length) {
          this.addonsSel = String(g.addons || '').split(',').map((s) => s.trim()).filter(Boolean)
            .map((n) => this.idOfGroup(this.addonGroups, n)).filter(Boolean)
        }
        this.specSel = (g.specGroupIds || []).map((x) => (typeof x === 'object' ? x.groupId : x)).filter(Boolean)
        this.specInSku = {}
        ;(g.specGroupIds || []).forEach((x) => {
          if (typeof x === 'object' && x.groupId) this.$set(this.specInSku, x.groupId, !!x.inSku)
        })
        if (!this.specSel.length) {
          this.specSel = String(g.spec || '').split(',').map((s) => s.trim()).filter(Boolean)
            .map((n) => this.idOfGroup(this.specGroups, n)).filter(Boolean)
        }
        if (this.form.priceMode === 'sku') this.loadSkuCount()
      }).catch(() => uni.showToast({ title: this.$t('boss.goodsEdit.loadFailed'), icon: 'none' }))
    },
    /** 组 ID → 名称 */
    nameOfGroup(list, id) {
      const g = (list || []).find((x) => x.id === id)
      return g ? g.name : ''
    },
    /** 组名 → 组 ID（老数据回落用） */
    idOfGroup(list, name) {
      const g = (list || []).find((x) => x.name === name)
      return g ? g.id : 0
    },
    loadSkuCount() {
      if (!this.id) return
      boss.skuList(this.id).then((res) => {
        this.skuCount = (res.skus || []).length
      }).catch(() => {})
    },
    openSkuManage() {
      if (!this.id) {
        return uni.showToast({ title: this.$t('boss.goodsEdit.saveFirstSku'), icon: 'none' })
      }
      uni.navigateTo({ url: `/pages/boss/sku-manage/sku-manage?productId=${this.id}` })
    },
    pickCategory() {
      if (!this.categories.length) return
      uni.showActionSheet({
        itemList: this.categories.slice(0, 6),
        success: (r) => { this.form.category = this.categories[r.tapIndex] }
      })
    },
    openAddonPick() {
      this.showAddonPick = true
    },
    toggleAddon(id) {
      const i = this.addonsSel.indexOf(id)
      if (i >= 0) this.addonsSel.splice(i, 1)
      else this.addonsSel.push(id)
    },
    openSpecPick() {
      this.showSpecPick = true
    },
    toggleSpec(id) {
      const i = this.specSel.indexOf(id)
      if (i >= 0) {
        this.specSel.splice(i, 1)
        this.$set(this.specInSku, id, false)
      } else {
        this.specSel.push(id)
        // 默认沿用规格组自身在「规格管理」里的设置，省得每道菜再勾一次
        const g = this.specGroups.find((x) => x.id === id)
        this.$set(this.specInSku, id, !!(g && g.inSku) && !g.multi)
      }
    },
    toggleInSku(id) {
      this.specInSku[id] = !this.specInSku[id]
      this.specInSku = Object.assign({}, this.specInSku)
    },
    /** 规格组一行摘要：小份 −10 / 标准 不加价 / 大份 +20；多选组只列名称 */
    specItemsText(g) {
      const items = g.items || []
      if (!items.length) return this.$t('boss.goodsEdit.noSpecItems')
      const list = items.map((it) => {
        const d = Number(it.priceDiff) || 0
        if (!d) return it.name
        return it.name + (d > 0 ? ' +' + d : ' ' + d)
      })
      return list.join(' / ') + (g.multi ? this.$t('boss.goodsEdit.multiSuffix') : this.$t('boss.goodsEdit.requiredSuffix'))
    },
    chooseImage() {
      uni.chooseImage({
        count: 1,
        sizeType: ['compressed'],
        success: (r) => {
          const path = r.tempFilePaths && r.tempFilePaths[0]
          if (!path) return
          uni.showLoading({ title: this.$t('boss.goodsEdit.uploading') })
          // #ifdef H5
          const reader = new FileReader()
          reader.onload = () => {
            boss.goodsUpload(String(reader.result))
              .then((res) => { this.form.image = res.url || '' })
              .catch(() => uni.showToast({ title: this.$t('boss.goodsEdit.uploadFailed'), icon: 'none' }))
              .finally(() => uni.hideLoading())
          }
          reader.readAsDataURL(path)
          // #endif
          // #ifndef H5
          uni.hideLoading()
          uni.showToast({ title: this.$t('boss.goodsEdit.h5UploadOnly'), icon: 'none' })
          // #endif
        }
      })
    },
    validate() {
      if (!String(this.form.name).trim()) return this.$t('boss.goodsEdit.nameRequired')
      if (!String(this.form.category).trim()) return this.$t('boss.goodsEdit.categoryRequired')
      const p = parseFloat(this.form.price)
      if (!(p > 0)) return this.$t('boss.goodsEdit.priceInvalid')
      return ''
    },
    save() {
      const err = this.validate()
      if (err) return uni.showToast({ title: err, icon: 'none' })
      if (this.saving) return
      this.saving = true
      const p = {
        action: 'save',
        id: this.id,
        name: String(this.form.name).trim(),
        category: this.form.category,
        price: parseFloat(this.form.price),
        origPrice: this.form.origPrice === '' ? null : parseFloat(this.form.origPrice),
        memberPrice: this.form.memberPrice === '' ? null : parseFloat(this.form.memberPrice),
        unit: String(this.form.unit || '份').trim() || '份',
        tag: String(this.form.tag || '').trim(),
        // 规格/加料按「组 ID」整份提交（改名不断链）；文本字段由服务端回写，仅作兼容
        specGroups: (this.specSel || []).map((id) => ({ groupId: id, inSku: !!this.specInSku[id] })),
        addonGroups: (this.addonsSel || []).map((id) => ({ groupId: id })),
        priceMode: this.form.priceMode === 'sku' ? 'sku' : 'unit',
        description: String(this.form.description || '').trim(),
        image: this.form.image,
        useStock: !!this.form.useStock,
        stockQty: parseFloat(this.form.stockQty) || 0,
        alertQty: parseFloat(this.form.alertQty) || 0,
        soldoutAuto: !!this.form.soldoutAuto
      }
      boss.goodsSave(p)
        .then((res) => {
          uni.showToast({ title: res && res.id ? this.$t('boss.goodsEdit.saved') : this.$t('boss.goodsEdit.created'), icon: 'none' })
          setTimeout(() => uni.navigateBack(), 600)
        })
        .catch((e) => uni.showToast({ title: (e && e.message) || this.$t('boss.goodsEdit.saveFailed'), icon: 'none' }))
        .finally(() => { this.saving = false })
    },
    del() {
      uni.showModal({
        title: this.$t('boss.goodsEdit.deleteTitle'),
        content: this.$t('boss.goodsEdit.deleteConfirm', { name: this.form.name }),
        confirmColor: '#E5484D',
        success: (r) => {
          if (!r.confirm) return
          boss.goodsSave({ action: 'delete', id: this.id })
            .then(() => {
              uni.showToast({ title: this.$t('boss.goodsEdit.deleted'), icon: 'none' })
              setTimeout(() => uni.navigateBack(), 600)
            })
            .catch(() => uni.showToast({ title: this.$t('boss.goodsEdit.deleteFailed'), icon: 'none' }))
        }
      })
    },
    goBack() { goBackOr('/pages/boss/goods/goods') }
  }
}
</script>

<style scoped>
.edit-page {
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
  background: #f5f6fa;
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
.edit-body {
  flex: 1;
  padding: 0 12px;
}
.sec-label {
  font-size: 12px;
  color: #8a94a6;
  padding: 12px 4px 8px;
}
.img-main {
  position: relative;
  height: 150px;
  border-radius: 12px;
  overflow: hidden;
  background: #e9edf6;
  display: flex;
  align-items: center;
  justify-content: center;
}
.img-preview {
  width: 100%;
  height: 100%;
}
.img-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}
.img-tip {
  font-size: 12px;
  color: #8a94a6;
}
.img-del {
  position: absolute;
  top: 8px;
  right: 8px;
  width: 22px;
  height: 22px;
  line-height: 22px;
  text-align: center;
  border-radius: 50%;
  background: rgba(31, 36, 48, 0.55);
  color: #fff;
  font-size: 11px;
}
.form-card {
  background: #fff;
  border-radius: 12px;
  padding: 0 14px;
}
.form-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 50px;
  border-bottom: 1px solid #f0f2f7;
  gap: 10px;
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
.f-label-col {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.f-sub {
  font-size: 11px;
  color: #a8b0c0;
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
.f-right {
  display: flex;
  align-items: center;
  gap: 4px;
}
.f-value {
  font-size: 14px;
  color: #1f2430;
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
.yen.gray {
  color: #a8b0c0;
  font-weight: 400;
}
.yen.blue {
  color: #2563eb;
}
.bottom-pad {
  height: 80px;
}
.footer {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  display: flex;
  gap: 10px;
  padding: 10px 16px calc(10px + env(safe-area-inset-bottom));
  background: #f5f6fa;
  z-index: 20;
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
  max-height: 70vh;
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
.ap-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 44px;
  border-bottom: 1px solid #f0f2f7;
}
.ap-l {
  flex: 1;
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 44px;
}
.ap-sku {
  padding: 0 6px;
  height: 44px;
  display: flex;
  align-items: center;
}
.ap-sku-txt {
  padding: 3px 8px;
  border-radius: 6px;
  background: #f0f2f7;
  font-size: 11px;
  color: #8a94a6;
}
.ap-sku-txt.on {
  background: #e6f6ee;
  color: #1c9a5e;
  font-weight: 600;
}
.ap-name {
  font-size: 14px;
  color: #1f2430;
}
.ap-check {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  border: 1.5px solid #c7cfde;
  display: flex;
  align-items: center;
  justify-content: center;
}
.ap-check.on {
  background: #2563eb;
  border-color: #2563eb;
}
.ap-empty {
  padding: 20px 0;
  text-align: center;
  font-size: 12px;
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
.btn-del {
  flex: 1;
  height: 44px;
  line-height: 44px;
  text-align: center;
  border-radius: 22px;
  background: #fff;
  color: #e5484d;
  font-size: 15px;
}
.btn-save {
  flex: 2;
  height: 44px;
  line-height: 44px;
  text-align: center;
  border-radius: 22px;
  background: #2563eb;
  color: #fff;
  font-size: 15px;
  font-weight: 600;
}
</style>
