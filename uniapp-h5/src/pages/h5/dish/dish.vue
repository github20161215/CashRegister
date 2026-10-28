<template>
  <view class="page" v-if="g">
    <!-- 大图 -->
    <view class="heroimg" :style="g.image ? 'background-image:url(' + g.image + ')' : ''">
      <view class="back" @click="goBack">‹</view>
      <text v-if="!g.image" class="heroicon">🍽</text>
    </view>

    <!-- 信息 -->
    <scroll-view scroll-y class="body">
      <view class="info">
        <view class="dtitle">{{ g.name }}</view>
        <view class="dsub">{{ $t('customer.monthlySales', { qty: g.sales }) }}{{ g.useStock ? ' · ' + $t('customer.stock') + ' ' + g.stockQty : '' }}</view>
        <view class="dpricerow">
          <text class="y">¥</text>
          <text class="bigv">{{ priceNow }}</text>
          <text v-if="g.origPrice != null && g.origPrice > g.price" class="orig">¥{{ g.origPrice }}</text>
          <text v-if="memberPrice != null" class="tag tag-orange" style="margin-left: 8px;">{{ $t('customer.memberPrice', { price: memberPrice }) }}</text>
          <text v-if="g.soldout" class="tag tag-gray" style="margin-left: 8px;">{{ $t('customer.soldout') }}</text>
        </view>
      </view>

      <!-- 规格组（来自商家「商品 → 规格管理」，必选/多选/上下限/加价均以后端配置为准） -->
      <view v-for="grp in specGroups" :key="grp.id" class="optgrp">
        <view class="gt">{{ grp.name }} <text class="gtsub">{{ groupTag(grp) }}</text></view>
        <view class="opts">
          <view v-for="it in grp.items" :key="it.id"
                class="opt" :class="{ on: isSpecOn(grp, it.id), off: isSoldout(it.id) }"
                @click="toggleSpec(grp, it.id)">
            {{ it.name }}<text v-if="it.priceDiff" class="optprice">{{ priceText(it.priceDiff) }}</text>
          </view>
        </view>
      </view>

      <!-- 加料组（以前 H5 完全选不到加料，只能写备注口头交代） -->
      <view v-for="grp in addonGroups" :key="'a' + grp.id" class="optgrp addon">
        <view class="gt">{{ grp.name }} <text class="gtsub">{{ groupTag(grp) }}</text></view>
        <view class="opts">
          <view v-for="it in grp.items" :key="it.id"
                class="opt" :class="{ on: isAddonOn(grp, it.id) }"
                @click="toggleAddon(grp, it.id)">
            {{ it.name }}<text v-if="it.price" class="optprice">{{ priceText(it.price) }}</text>
          </view>
        </view>
      </view>

      <view v-if="g.skuMode" class="optgrp skuinfo">
        <template v-if="sku">
          <text class="skuname">{{ sku.name }}</text>
          <text v-if="sku.useStock" class="gtsub">{{ $t('customer.stock') }} {{ sku.stockQty }}</text>
        </template>
        <text v-else class="skuname warn">{{ $t('customer.specSelectionRequired') }}</text>
      </view>

      <view class="optgrp">
        <view class="gt">{{ $t('customer.quantity') }} <text v-if="g.useStock" class="gtsub">{{ $t('customer.stock') }} {{ g.stockQty }}</text></view>
        <view class="stepper" style="margin-top: 12px;">
          <text class="sp" @click="changeQty(-1)">−</text>
          <text class="num">{{ qty }}</text>
          <text class="sp plus" @click="changeQty(1)">+</text>
        </view>
      </view>

      <view class="optgrp">
        <view class="gt">{{ $t('customer.remark') }}</view>
        <textarea
          class="remark"
          v-model="remark"
          :placeholder="$t('customer.remarkPlaceholder')"
          :maxlength="60"
        />
      </view>

      <view style="height: 24px;"></view>
    </scroll-view>

    <!-- 底部 -->
    <view class="foot">
      <view class="amt">
        <view class="k">{{ $t('customer.total') }}</view>
        <view class="v">¥{{ totalText }}</view>
      </view>
      <view class="cartgo" :class="{ off: g.soldout }" @click="addToCart">
        {{ g.soldout ? $t('customer.soldout') : $t('customer.addToCart') }}
      </view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
// 规格 / SKU 核心算法：与收银端、点餐宝共用同一份（由 tools/sync-spec-core.js 同步）
import SpecSkuCore from '@/common/spec-sku-core.js'

export default {
  data() {
    return {
      productId: 0,
      qty: 1,
      remark: '',
      sel: {},        // 规格组 id → 规格项 id（单选）/ [规格项 id]（多选）
      addonSel: {}
    }
  },
  computed: {
    st() { return useOrderStore() },
    g() {
      return this.st.menu.find(x => x.id === this.productId) || null
    },
    specGroups() { return (this.g && this.g.specGroups) || [] },
    addonGroups() { return (this.g && this.g.addonGroups) || [] },
    /** 规格组 + 加料组的归一化结构（加价字段统一成 price，口味箔参加 SKU 定价的标记） */
    coreGroups() { return SpecSkuCore.normalizeGroups(this.g) },
    /** 规格/加料分别建映射；核心模块用类型前缀避免两组 ID 同号互相覆盖 */
    coreContext() { return SpecSkuCore.buildContext(this.g, this.sel, this.addonSel) },
    /** 按 SKU 定价时：已选的「参与 SKU」规格项拼 comboKey 命中组合 */
    sku() { return SpecSkuCore.findSelectedSku(this.g, this.coreContext.selection) },
    /** 该规格项对应的所有组合都售罄 → 置灰，避免选完才发现没货 */
    soldoutItems() { return SpecSkuCore.skuSoldoutMap(this.g) },
    /** 单价：组合售价 / 菜品价 + 规格加价 + 加料价（会员价仅作展示，实收由服务端重算） */
    priceInfo() {
      return SpecSkuCore.calculateDisplayPrice(this.coreContext, !!this.st.member)
    },
    unitPrice() { return this.priceInfo.unitPrice },
    priceNow() { return this.unitPrice },
    memberPrice() {
      if (!this.g || !this.st.member) return null
      return this.g.memberPrice
    },
    totalText() {
      return (this.unitPrice * this.qty).toFixed(2)
    }
  },
  watch: {
    // 菜单异步加载完成后才能建默认选中
    g(val) { this.resetSel(val) }
  },
  onLoad(query) {
    this.productId = Number(query.productId) || 0
    this.resetSel(this.g)
  },
  methods: {
    resetSel(g) {
      const sel = {}
      ;((g && g.specGroups) || []).forEach(grp => {
        if (grp.multi) { sel[grp.id] = []; return }
        const def = grp.items.filter(it => it.isDefault)[0]
        const zero = grp.items.filter(it => !it.priceDiff)[0]
        sel[grp.id] = (def || zero) ? (def || zero).id : 0
      })
      this.sel = sel
      const as = {}
      ;((g && g.addonGroups) || []).forEach(grp => { as[grp.id] = grp.multi ? [] : 0 })
      this.addonSel = as
    },
    priceText(d) {
      const n = Number(d) || 0
      if (!n) return ''
      return n > 0 ? ' +¥' + n : ' -¥' + Math.abs(n)
    },
    groupTag(grp) {
      let t = grp.multi ? this.$t('customer.multiSelect') : (grp.required ? this.$t('customer.requiredOne') : this.$t('customer.optional'))
      if (grp.minSel || grp.maxSel) {
        t += this.$t('customer.range', {
          min: grp.minSel || 0,
          max: grp.maxSel || this.$t('customer.unlimited')
        })
      }
      if (grp.inSku) t += ' · ' + this.$t('customer.affectsPrice')
      return t
    },
    isSpecOn(grp, id) {
      const v = this.sel[grp.id]
      return grp.multi ? (v || []).indexOf(id) >= 0 : v === id
    },
    isAddonOn(grp, id) {
      const v = this.addonSel[grp.id]
      return grp.multi ? (v || []).indexOf(id) >= 0 : v === id
    },
    isSoldout(id) { return !!this.soldoutItems[id] },
    toggleSpec(grp, id) {
      if (grp.multi) {
        const arr = (this.sel[grp.id] || []).slice()
        const i = arr.indexOf(id)
        if (i >= 0) arr.splice(i, 1); else arr.push(id)
        this.sel[grp.id] = arr
      } else {
        this.sel[grp.id] = this.sel[grp.id] === id ? 0 : id
      }
      this.sel = Object.assign({}, this.sel)
    },
    toggleAddon(grp, id) {
      if (grp.multi) {
        const arr = (this.addonSel[grp.id] || []).slice()
        const i = arr.indexOf(id)
        if (i >= 0) arr.splice(i, 1); else arr.push(id)
        this.addonSel[grp.id] = arr
      } else {
        this.addonSel[grp.id] = this.addonSel[grp.id] === id ? 0 : id
      }
      this.addonSel = Object.assign({}, this.addonSel)
    },
    /** 必选 / 单选 / 上下限前置校验（服务端还会再拦一遍） */
    validate() {
      const ctx = this.coreContext
      const v = SpecSkuCore.validateSelections(ctx.groups, ctx.selection, {
        skuMode: SpecSkuCore.isSkuMode(this.g),
        sku: this.sku,
        messages: {
          invalidOption: ({ name }) => this.$t('customer.validation.invalidOption', { name }),
          required: ({ name }) => this.$t('customer.validation.required', { name }),
          single: ({ name }) => this.$t('customer.validation.single', { name }),
          max: ({ name, max }) => this.$t('customer.validation.max', { name, max }),
          min: ({ name, min }) => this.$t('customer.validation.min', { name, min }),
          unavailable: () => this.$t('customer.validation.unavailable')
        }
      })
      return v.ok ? '' : v.message
    },
    pickResult() {
      const ctx = this.coreContext
      return SpecSkuCore.collectSelectionIds(ctx.groups, ctx.selection)
    },
    changeQty(d) {
      const v = this.qty + d
      if (v < 1) return
      // 库存口径与服务端一致：SKU 自管库存优先，否则看菜品级
      const lim = SpecSkuCore.stockLimitOf(this.g, this.coreContext.selection)
      if (v > lim.left) {
        const skuOn = !!(this.sku && this.sku.useStock)
        uni.showToast({
          title: this.$t(skuOn ? 'customer.validation.skuStockRemaining' : 'customer.validation.stockRemaining', { count: lim.left }),
          icon: 'none'
        })
        return
      }
      this.qty = v
    },
    addToCart() {
      if (!this.g) return
      if (this.g.soldout) {
        uni.showToast({ title: '「' + this.g.name + '」' + this.$t('customer.soldout'), icon: 'none' })
        return
      }
      const err = this.validate()
      if (err) {
        uni.showToast({ title: err, icon: 'none' })
        return
      }
      const r = this.pickResult()
      this.st.addCart({
        id: this.g.id, name: this.g.name, category: this.g.category,
        price: this.unitPrice,
        spec: r.specNames.concat(r.addonNames).join(' · '),
        remark: this.remark,
        specItemIds: r.specItemIds,
        addonItemIds: r.addonItemIds,
        skuId: this.sku ? this.sku.id : 0,
        skuName: this.sku ? this.sku.name : '',
        memberPrice: this.g.memberPrice, memberDiscount: this.g.memberDiscount
      }, this.qty)
      uni.showToast({ title: this.$t('customer.addToCart'), icon: 'success', duration: 700 })
      setTimeout(() => this.goBack(), 650)
    },
    goBack() {
      const pages = getCurrentPages()
      if (pages.length > 1) uni.navigateBack()
      else uni.redirectTo({ url: '/pages/h5/menu/menu' })
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; height: 100vh; background: #F6F7FA; }
.heroimg {
  height: 220px;
  flex: 0 0 auto;
  background: linear-gradient(150deg, #EEF2F9, #D7E3F4);
  background-size: cover;
  background-position: center;
  display: flex; align-items: center; justify-content: center;
  color: #9FB2CC;
  position: relative;
}
.heroicon { font-size: 52px; }
.back {
  position: absolute; left: 14px; top: 40px;
  width: 34px; height: 34px;
  border-radius: 50%;
  background: rgba(255,255,255,0.86);
  display: flex; align-items: center; justify-content: center;
  color: #0F172A;
  font-size: 22px;
}

.body { flex: 1; min-height: 0; padding: 0 16px; box-sizing: border-box; }
.info { background: #fff; border-radius: 18px 18px 0 0; margin-top: -16px; position: relative; padding: 18px 16px 0; }
.dtitle { font-size: 20px; font-weight: 600; color: #0F172A; letter-spacing: -0.4px; }
.dsub { font-size: 12.5px; color: #8A94A6; margin-top: 7px; }
.dpricerow { display: flex; align-items: baseline; gap: 4px; margin-top: 12px; padding-bottom: 16px; }
.dpricerow .y { font-size: 13px; color: #EA580C; font-weight: 600; }
.dpricerow .bigv { font-size: 28px; font-weight: 700; letter-spacing: -1px; color: #EA580C; font-variant-numeric: tabular-nums; }
.dpricerow .orig { font-size: 12.5px; color: #A3ADBD; text-decoration: line-through; margin-left: 5px; }

.optgrp {
  background: #fff;
  border-radius: 14px;
  border: 1px solid #E8EDF5;
  padding: 15px 16px;
  margin-top: 12px;
}
.gt { font-size: 14px; font-weight: 600; color: #0F172A; }
.gtsub { font-style: normal; font-size: 11px; font-weight: 400; color: #8A94A6; margin-left: 8px; }

/* 规格 / 加料选项 */
.opts { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 12px; }
.opt {
  padding: 8px 14px;
  border-radius: 10px;
  border: 1.5px solid #E8EDF5;
  background: #fff;
  font-size: 13.5px;
  color: #334155;
}
.opt.on { border-color: #EA580C; background: #FFF3E8; color: #C2410C; font-weight: 600; }
.opt.off { opacity: .45; text-decoration: line-through; }
.optprice { font-size: 11.5px; color: #94A3B8; margin-left: 4px; }
.opt.on .optprice { color: #C2410C; }
/* 加料组与规格组视觉区分：加料只加钱，不参与组合定价 */
.optgrp.addon .gt { color: #C2410C; }
.skuinfo { display: flex; align-items: center; gap: 8px; }
.skuname { font-size: 13px; color: #EA580C; font-weight: 600; }
.skuname.warn { color: #D97706; font-weight: 400; }
.remark {
  margin-top: 11px;
  background: #F4F6FA;
  border-radius: 10px;
  padding: 11px 13px;
  font-size: 13px;
  color: #0F172A;
  width: 100%;
  min-height: 60px;
  box-sizing: border-box;
}

.foot {
  flex: 0 0 auto;
  background: #fff;
  border-top: 1px solid #E8EDF5;
  padding: 11px 16px 20px;
  display: flex; align-items: center; gap: 12px;
}
.amt .k { font-size: 11.5px; color: #8A94A6; }
.amt .v { font-size: 21px; font-weight: 700; letter-spacing: -0.7px; font-variant-numeric: tabular-nums; color: #0F172A; }
.cartgo {
  width: 150px; height: 46px;
  border-radius: 23px;
  margin-left: auto;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 15.5px; font-weight: 600;
  flex: 0 0 auto;
}
.cartgo.off { background: #E2E8F0; color: #94A3B8; }
</style>
