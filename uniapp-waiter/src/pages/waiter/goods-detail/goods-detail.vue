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
        <view class="tag tag-gray">月售 {{ goods.sales || 0 }} 份</view>
      </view>
    </view>

    <!-- 右信息区 -->
    <view class="right">
      <text class="g-name">{{ goods.name }}</text>
      <view class="price-row">
        <text class="g-price">¥ {{ money(goods.price) }}</text>
        <text v-if="goods.memberPrice" class="g-member">会员价 ¥{{ money(goods.memberPrice) }}</text>
      </view>

      <!-- 规格（后端 spec 支持「A/B/C」斜杠多档） -->
      <view v-if="specOptions.length" class="spec-group">
        <view class="sg-head">
          <text class="sg-title">规格</text>
          <text class="sg-req">必选 1 项</text>
        </view>
        <view class="opt-row">
          <view v-for="(o, i) in specOptions" :key="i"
                class="opt" :class="{ on: chosenSpec === o }"
                @click="chosenSpec = o">
            <text>{{ o }}</text>
          </view>
        </view>
      </view>

      <!-- 口味做法（固定常用组，按需选择） -->
      <view class="spec-group">
        <view class="sg-head">
          <text class="sg-title">口味</text>
          <text class="sg-req">可多选</text>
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
          <text class="sg-title">备注</text>
        </view>
        <textarea
          class="remark-input"
          v-model="remark"
          placeholder="不要香菜，少油…"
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
          <text class="total-label">合计</text>
          <text class="total-num">¥{{ money(unitPrice * qty) }}</text>
        </view>
        <view class="add-btn" @click="addToCart"><text>加入已点</text></view>
      </view>
    </view>
  </view>
</template>

<script>
import { formatMoney } from '@/utils/money.js'

const TASTES = ['不要香菜', '少油', '少辣', '加辣', '微辣', '中辣', '特辣', '免葱', '免蒜']

export default {
  data() {
    return {
      goods: {},
      specOptions: [],
      chosenSpec: '',
      tasteOptions: TASTES,
      chosenTastes: [],
      remark: '',
      qty: 1
    }
  },
  computed: {
    unitPrice() {
      // 选择了会员价则按会员价（服务员协助顾客时直接展示会员价）
      return this.goods.memberPrice != null ? this.goods.memberPrice : this.goods.price
    },
    ballBg() {
      return ['#FEF3E2', '#FDE8E8', '#E8F5EE', '#EEF2FF', '#F3E8FF'][(this.goods.name || '?').charCodeAt(0) % 5]
    },
    ballColor() {
      return ['#F59E0B', '#EF4444', '#10B981', '#6366F1', '#A855F7'][(this.goods.name || '?').charCodeAt(0) % 5]
    }
  },
  onLoad(options) {
    try {
      this.goods = JSON.parse(decodeURIComponent(options.goods || '{}'))
    } catch (e) { this.goods = {} }
    // 解析规格档位：「小份/标准/大份」
    const spec = (this.goods.spec || '').trim()
    if (spec.indexOf('/') > -1) {
      this.specOptions = spec.split('/').map(s => s.trim()).filter(Boolean)
      if (this.specOptions.length) this.chosenSpec = this.specOptions[0]
    } else if (spec) {
      this.specOptions = [spec]
      this.chosenSpec = spec
    }
  },
  methods: {
    money: formatMoney,
    toggleTaste(o) {
      const i = this.chosenTastes.indexOf(o)
      if (i > -1) this.chosenTastes.splice(i, 1)
      else this.chosenTastes.push(o)
    },
    qtyMinus() { if (this.qty > 1) this.qty -= 1 },
    qtyPlus() { if (this.qty < 99) this.qty += 1 },
    buildSpecText() {
      const parts = []
      if (this.chosenSpec) parts.push(this.chosenSpec)
      if (this.chosenTastes.length) parts.push(this.chosenTastes.join('、'))
      if (this.remark.trim()) parts.push(this.remark.trim())
      return parts.join(' · ')
    },
    addToCart() {
      const pages = getCurrentPages()
      const prev = pages[pages.length - 2]
      const specText = this.buildSpecText()
      if (prev && prev.quickAddSpec) {
        // 回点餐页并入购物车
        prev.quickAddSpec({
          id: this.goods.id,
          name: this.goods.name,
          price: this.unitPrice,
          qty: this.qty,
          spec: specText,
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
