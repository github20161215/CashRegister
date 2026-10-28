<template>
  <view class="page">
    <!-- #ifdef H5 -->
    <fullscreen-btn />
    <!-- #endif -->
    <!-- 左图区 -->
    <view class="left">
      <view class="back" @click="goBack">‹</view>
      <view class="dish-ball" :style="{ background: ballBg }">
        <view class="dish-ball-core" :style="{ background: ballColor }"></view>
      </view>
      <view class="badges">
        <view class="tag tag-gray">{{ $t('waiter.goods.monthlySold', { count: goods.sales || 0 }) }}</view>
      </view>
    </view>

    <!-- 右信息区 -->
    <view class="right">
      <text class="g-name">{{ goods.name }}</text>
      <view class="price-row">
        <text class="g-price">¥ {{ money(unitPrice) }}</text>
        <text v-if="goods.memberPrice" class="g-member">{{ $t('waiter.goods.memberPrice', { price: money(goods.memberPrice) }) }}</text>
      </view>
      <text v-if="sku" class="g-sku">
        {{ sku.name }}<text v-if="sku.useStock"> · {{ $t('waiter.goods.stock', { count: sku.stockQty }) }}</text>
      </text>
      <text v-else-if="goods.skuMode" class="g-sku warn">{{ $t('waiter.goods.chooseSku') }}</text>

      <!-- 规格组：来自「商品 → 规格管理」，必选/多选/上下限/加价都以后端配置为准 -->
      <view v-for="g in specGroups" :key="g.id" class="spec-group">
        <view class="sg-head">
          <text class="sg-title">{{ g.name }}</text>
          <text class="sg-req">{{ groupTag(g) }}</text>
        </view>
        <view class="opt-row">
          <view v-for="it in g.items" :key="it.id"
                class="opt" :class="{ on: isSpecOn(g, it.id), off: isSoldout(it.id) }"
                @click="toggleSpec(g, it.id)">
            <text>{{ it.name }}{{ priceText(it.priceDiff) }}</text>
          </view>
        </view>
      </view>

      <!-- 加料组：以前点餐宝根本选不到加料，只能靠备注口头交代 -->
      <view v-for="g in addonGroups" :key="'a' + g.id" class="spec-group addon">
        <view class="sg-head">
          <text class="sg-title">{{ g.name }}</text>
          <text class="sg-req">{{ groupTag(g) }}</text>
        </view>
        <view class="opt-row">
          <view v-for="it in g.items" :key="it.id"
                class="opt" :class="{ on: isAddonOn(g, it.id) }"
                @click="toggleAddon(g, it.id)">
            <text>{{ it.name }}{{ priceText(it.price) }}</text>
          </view>
        </view>
      </view>

      <!-- 口味做法（固定常用组，按需选择） -->
      <view class="spec-group">
        <view class="sg-head">
          <text class="sg-title">{{ $t('waiter.goods.taste') }}</text>
          <text class="sg-req">{{ $t('waiter.goods.multiSelect') }}</text>
        </view>
        <view class="opt-row">
          <view v-for="(o, i) in tasteOptions" :key="i"
                class="opt" :class="{ on: chosenTastes.indexOf(o) > -1 }"
                @click="toggleTaste(o)">
            <text>{{ o }}</text>
          </view>
        </view>
      </view>

      <!-- 备注 -->
      <view class="spec-group">
        <view class="sg-head">
          <text class="sg-title">{{ $t('waiter.goods.remark') }}</text>
        </view>
        <textarea
          class="remark-input"
          v-model="remark"
          :placeholder="$t('waiter.goods.remarkPlaceholder')"
          :maxlength="60"
          auto-height
        />
      </view>

      <!-- 底部：数量 + 合计 + 加入 -->
      <view class="footer">
        <view class="qty-ctrl">
          <view class="qty-btn" @click="qtyMinus">−</view>
          <text class="qty-num">{{ qty }}</text>
          <view class="qty-btn plus" @click="qtyPlus">＋</view>
        </view>
        <view class="total col">
          <text class="total-label">{{ $t('waiter.goods.total') }}</text>
          <text class="total-num">¥{{ money(unitPrice * qty) }}</text>
        </view>
        <view class="add-btn" @click="addToCart"><text>{{ $t('waiter.goods.addToCart') }}</text></view>
      </view>
    </view>
  </view>
</template>

<script>
import { formatMoney } from '@/utils/money.js'
// 规格 / SKU 核心算法：与收银端、顾客 H5 共用同一份（由 tools/sync-spec-core.js 同步）
import SpecSkuCore from '@/common/spec-sku-core.js'

const TASTE_KEYS = [
  'tasteNoCilantro', 'tasteLessOil', 'tasteLessSpicy', 'tasteExtraSpicy', 'tasteMild',
  'tasteMedium', 'tasteHot', 'tasteNoOnion', 'tasteNoGarlic'
]

export default {
  data() {
    return {
      goods: {},
      // 规格组 / 加料组来自后端 pos-menu（按 ID 关系下发）；老菜品回落到 spec 文本合成一个组
      specGroups: [],
      addonGroups: [],
      sel: {},          // 规格组 id → 规格项 id（单选）/ [规格项 id]（多选）
      addonSel: {},
      tasteOptions: [],
      chosenTastes: [],
      remark: '',
      qty: 1
    }
  },
  computed: {
    /** 组装成共用模块认识的产品形状（本页的规格组 / 加料组是分别取的数据） */
    coreProduct() {
      const g = this.goods || {}
      return {
        id: g.id, name: g.name, category: g.category,
        price: g.price, memberPrice: g.memberPrice,
        skuMode: !!(g.skuMode || g.priceMode === 'sku'),
        specGroups: this.specGroups, addonGroups: this.addonGroups,
        skus: g.skus || [],
        useStock: g.useStock, stockQty: g.stockQty
      }
    },
    /** 规格组 + 加料组的归一化结构 */
    coreGroups() { return SpecSkuCore.normalizeGroups(this.coreProduct) },
    /** 规格/加料分别建映射；核心模块用类型前缀避免两组 ID 同号互相覆盖 */
    coreContext() { return SpecSkuCore.buildContext(this.coreProduct, this.sel, this.addonSel) },
    /** 按 SKU 定价时：已选的「参与 SKU」规格项拼 comboKey 命中组合 */
    sku() { return SpecSkuCore.findSelectedSku(this.coreProduct, this.coreContext.selection) },
    /** 该规格项对应的所有组合都售罄 → 置灰，避免选了才发现没货 */
    soldoutItems() { return SpecSkuCore.skuSoldoutMap(this.coreProduct) },
    priceInfo() {
      // 点餐宝一直按会员价展示；实收仍由服务端重算
      return SpecSkuCore.calculateDisplayPrice(this.coreContext, true)
    },
    unitPrice() { return this.priceInfo.unitPrice },
    ballBg() {
      return ['#FEF3E2', '#FDE8E8', '#E8F5EE', '#EEF2FF', '#F3E8FF'][(this.goods.name || '?').charCodeAt(0) % 5]
    },
    ballColor() {
      return ['#F59E0B', '#EF4444', '#10B981', '#6366F1', '#A855F7'][(this.goods.name || '?').charCodeAt(0) % 5]
    }
  },
  onLoad(options) {
    this.tasteOptions = TASTE_KEYS.map(key => this.$t('waiter.goods.' + key))
    // 优先从点餐页缓存按 id 取（整对象塞 URL 会超限）；老链路仍兼容 goods 参数
    let g = null
    if (options.id) {
      try {
        const list = uni.getStorageSync('waiter_menu_cache') || []
        g = list.filter(x => String(x.id) === String(options.id))[0] || null
      } catch (e) { g = null }
    }
    if (!g) {
      try { g = JSON.parse(decodeURIComponent(options.goods || '{}')) } catch (e) { g = {} }
    }
    this.goods = g || {}

    const gs = this.goods.specGroups || []
    if (gs.length) {
      this.specGroups = gs.map(g => ({
        id: g.id, name: g.name, multi: !!g.multi, required: !!g.required,
        inSku: !!g.inSku, minSel: Number(g.minSel) || 0, maxSel: Number(g.maxSel) || 0,
        legacy: false,
        items: (g.items || []).map(it => ({
          id: it.id, name: it.name, priceDiff: Number(it.priceDiff) || 0, isDefault: !!it.isDefault
        }))
      }))
    } else {
      // 老数据兜底：spec 文本「小份/标准/大份」当作一个单选规格组。
      // 这类组没有真实规格项 ID，只出文本不参与 specItemIds 上送。
      const spec = String(this.goods.spec || '').trim()
      const arr = (spec.indexOf('/') > -1 ? spec.split('/') : (spec ? [spec] : []))
        .map(s => s.trim()).filter(Boolean)
      if (arr.length) {
        this.specGroups = [{
          id: 0, name: this.$t('waiter.goods.specFallback'), multi: false, required: true, inSku: false,
          minSel: 0, maxSel: 0, legacy: true,
          items: arr.map((n, i) => ({ id: -(i + 1), name: n, priceDiff: 0, isDefault: i === 0 }))
        }]
      }
    }
    this.addonGroups = (this.goods.addonGroups || []).map(g => ({
      id: g.id, name: g.name, multi: !!g.multi, required: !!g.required,
      minSel: Number(g.minSel) || 0, maxSel: Number(g.maxSel) || 0, legacy: false,
      items: (g.items || []).map(it => ({ id: it.id, name: it.name, price: Number(it.price) || 0 }))
    }))
    this.resetSel()
  },
  methods: {
    money: formatMoney,
    /** 默认选中：优先组内「默认项」，其次不加价那档，都没有才留空等服务员选 */
    resetSel() {
      const sel = {}
      this.specGroups.forEach(g => {
        if (g.multi) { sel[g.id] = []; return }
        const def = g.items.filter(it => it.isDefault)[0]
        const zero = g.items.filter(it => it.priceDiff === 0)[0]
        sel[g.id] = (def || zero) ? (def || zero).id : 0
      })
      this.sel = sel
      const as = {}
      this.addonGroups.forEach(g => { as[g.id] = g.multi ? [] : 0 })
      this.addonSel = as
    },
    priceText(d) {
      const n = Number(d) || 0
      if (!n) return ''
      return n > 0 ? ' +¥' + n : ' -¥' + Math.abs(n)
    },
    groupTag(g) {
      let t = g.multi
        ? this.$t('waiter.goods.multiSelect')
        : (g.required ? this.$t('waiter.goods.requiredOne') : this.$t('waiter.goods.optional'))
      if (g.minSel || g.maxSel) {
        t += this.$t('waiter.goods.range', {
          min: g.minSel || 0,
          max: g.maxSel || this.$t('waiter.goods.unlimited')
        })
      }
      if (g.inSku) t += ' · ' + this.$t('waiter.goods.affectsPrice')
      return t
    },
    isSpecOn(g, id) {
      const v = this.sel[g.id]
      return g.multi ? (v || []).indexOf(id) >= 0 : v === id
    },
    isAddonOn(g, id) {
      const v = this.addonSel[g.id]
      return g.multi ? (v || []).indexOf(id) >= 0 : v === id
    },
    isSoldout(id) { return !!this.soldoutItems[id] },
    toggleSpec(g, id) {
      if (g.multi) {
        const arr = (this.sel[g.id] || []).slice()
        const i = arr.indexOf(id)
        if (i >= 0) arr.splice(i, 1); else arr.push(id)
        this.sel[g.id] = arr
      } else {
        this.sel[g.id] = this.sel[g.id] === id ? 0 : id
      }
      this.sel = Object.assign({}, this.sel)   // 换引用触发视图更新
    },
    toggleAddon(g, id) {
      if (g.multi) {
        const arr = (this.addonSel[g.id] || []).slice()
        const i = arr.indexOf(id)
        if (i >= 0) arr.splice(i, 1); else arr.push(id)
        this.addonSel[g.id] = arr
      } else {
        this.addonSel[g.id] = this.addonSel[g.id] === id ? 0 : id
      }
      this.addonSel = Object.assign({}, this.addonSel)
    },
    toggleTaste(o) {
      const i = this.chosenTastes.indexOf(o)
      if (i > -1) this.chosenTastes.splice(i, 1)
      else this.chosenTastes.push(o)
    },
    qtyMinus() { if (this.qty > 1) this.qty -= 1 },
    qtyPlus() { if (this.qty < 99) this.qty += 1 },
    /** 已选项 → 名称与 ID（老文本组不产生 ID，避免服务端归属校验失败） */
    pickResult() {
      const ctx = this.coreContext
      return SpecSkuCore.collectSelectionIds(ctx.groups, ctx.selection)
    },
    /** 必选 / 单选 / 上下限前置校验（服务端还会再拦一遍） */
    validate() {
      const ctx = this.coreContext
      const v = SpecSkuCore.validateSelections(ctx.groups, ctx.selection, {
        skuMode: SpecSkuCore.isSkuMode(this.coreProduct),
        sku: this.sku,
        messages: {
          invalidOption: ({ name }) => this.$t('waiter.validation.invalidOption', { name }),
          required: ({ name }) => this.$t('waiter.validation.required', { name }),
          single: ({ name }) => this.$t('waiter.validation.single', { name }),
          max: ({ name, max }) => this.$t('waiter.validation.max', { name, max }),
          min: ({ name, min }) => this.$t('waiter.validation.min', { name, min }),
          unavailable: () => this.$t('waiter.validation.unavailable')
        }
      })
      return v.ok ? '' : v.message
    },
    addToCart() {
      const err = this.validate()
      if (err) { uni.showToast({ title: err, icon: 'none' }); return }
      const r = this.pickResult()
      const extraParts = []
      if (this.chosenTastes.length) extraParts.push(this.chosenTastes.join('、'))
      if (this.remark.trim()) extraParts.push(this.remark.trim())
      const spec = r.specNames.concat(r.addonNames, extraParts).join(' · ')

      const pages = getCurrentPages()
      const prev = pages[pages.length - 2]
      if (prev && prev.quickAddSpec) {
        // 回点餐页并入购物车：只送 ID，金额由服务端重算
        prev.quickAddSpec({
          id: this.goods.id,
          name: this.goods.name,
          price: this.unitPrice,
          qty: this.qty,
          spec: spec,
          specExtra: extraParts.join(' · '),
          specItemIds: r.specItemIds,
          addonItemIds: r.addonItemIds,
          skuId: this.sku ? this.sku.id : 0,
          skuName: this.sku ? this.sku.name : '',
          category: this.goods.category
        })
      }
      uni.navigateBack()
    },
    goBack() { uni.navigateBack() }
  }
}
</script>

<style scoped>
/* 内容可能超出一屏（规格 + 9 项口味 + 备注）：此前整页固定 100vh 且无滚动容器，
   小屏上底部的「加入已点」被挤出可视区，页面又滑不动（客户反馈）。
   改为：页面不外滚，右侧信息区自身纵向滚动，底部操作条吸底常驻。 */
.page { width: 100vw; height: 100vh; display: flex; overflow: hidden; background: #fff; }

.left {
  width: 42%; flex: none; position: relative;
  background: linear-gradient(160deg, #EFF4FB, #E3ECF7);
  display: flex; align-items: center; justify-content: center;
}
.back {
  position: absolute; top: 24px; left: 24px;
  width: 38px; height: 38px; border-radius: 50%;
  background: rgba(255,255,255,0.9); color: #475569;
  display: flex; align-items: center; justify-content: center;
  font-size: 22px; font-weight: 600;
}
.dish-ball {
  width: 260px; height: 260px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  box-shadow: 0 20px 50px rgba(30, 64, 175, 0.12);
}
.dish-ball-core { width: 104px; height: 104px; border-radius: 50%; }
.badges { position: absolute; bottom: 24px; left: 24px; display: flex; gap: 8px; }

/* 右侧 padding-right 加大到 108px：顶部全屏按钮浮在页面右上角，避免压住菜名 */
.right {
  flex: 1; min-height: 0; overflow-y: auto; -webkit-overflow-scrolling: touch;
  padding: 36px 108px 0 40px; display: flex; flex-direction: column; box-sizing: border-box;
}
.g-name { font-size: 26px; font-weight: 700; color: #111827; }
.price-row { display: flex; align-items: baseline; gap: 12px; margin-top: 12px; }
.g-price { font-size: 28px; font-weight: 700; color: #DC2626; }
.g-member { font-size: 13px; color: #2563EB; }

.spec-group { margin-top: 22px; }
.sg-head { display: flex; align-items: baseline; gap: 10px; }
.sg-title { font-size: 15px; font-weight: 600; color: #374151; }
.sg-req { font-size: 12px; color: #B0BAC9; }
.opt-row { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 10px; }
.opt {
  padding: 8px 16px; border-radius: 8px;
  border: 1.5px solid #E1E6EF; font-size: 14px; color: #475569;
  background: #fff;
}
.opt.on { border-color: #2563EB; background: #EFF5FF; color: #2563EB; font-weight: 600; }
/* 组合售罄：置灰但不禁用，避免服务员以为页面坏了 */
.opt.off { opacity: .45; text-decoration: line-through; }
/* 加料组与规格组视觉区分：加料只加钱，不参与 SKU 组合定价 */
.spec-group.addon .sg-title { color: #C2410C; }
.spec-group.addon .opt.on { border-color: #F59E0B; background: #FFF7ED; color: #C2410C; }
.g-sku { display: block; margin-top: 8px; font-size: 12px; color: #2563EB; }
.g-sku.warn { color: #D97706; }

.remark-input {
  margin-top: 10px; width: 100%; min-height: 44px;
  border: 1.5px solid #E1E6EF; border-radius: 10px;
  padding: 10px 14px; font-size: 14px; box-sizing: border-box;
  background: #F8FAFC;
}

.footer {
  position: sticky; bottom: 0; z-index: 2;
  margin-top: auto; padding: 16px 0;
  background: #fff;
  border-top: 1px solid #F1F4F9;
  display: flex; align-items: center; gap: 20px;
}
.qty-ctrl { display: flex; align-items: center; gap: 14px; }
.qty-btn {
  width: 34px; height: 34px; border-radius: 50%;
  border: 1.5px solid #CBD5E1; color: #64748B; font-size: 18px;
  display: flex; align-items: center; justify-content: center;
}
.qty-btn.plus { background: #2563EB; border-color: #2563EB; color: #fff; }
.qty-num { font-size: 17px; font-weight: 700; min-width: 24px; text-align: center; }
.total { margin-left: auto; align-items: flex-end; }
.total-label { font-size: 12px; color: #8A94A6; }
.total-num { font-size: 24px; font-weight: 700; color: #111827; }
.add-btn {
  background: linear-gradient(135deg, #2563EB, #1D4ED8); color: #fff;
  border-radius: 12px; padding: 14px 40px; font-size: 16px; font-weight: 600;
}
</style>
