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
        <view class="dsub">月售 {{ g.sales }} 份{{ g.useStock ? ' · 库存 ' + g.stockQty : '' }}</view>
        <view class="dpricerow">
          <text class="y">¥</text>
          <text class="bigv">{{ priceNow }}</text>
          <text v-if="g.origPrice != null && g.origPrice > g.price" class="orig">¥{{ g.origPrice }}</text>
          <text v-if="memberPrice != null" class="tag tag-orange" style="margin-left: 8px;">会员价 ¥{{ memberPrice }}</text>
          <text v-if="g.soldout" class="tag tag-gray" style="margin-left: 8px;">已估清</text>
        </view>
      </view>

      <view class="optgrp">
        <view class="gt">购买数量 <text v-if="g.useStock" class="gtsub">库存 {{ g.stockQty }}</text></view>
        <view class="stepper" style="margin-top: 12px;">
          <text class="sp" @click="changeQty(-1)">−</text>
          <text class="num">{{ qty }}</text>
          <text class="sp plus" @click="changeQty(1)">+</text>
        </view>
      </view>

      <view class="optgrp">
        <view class="gt">备注</view>
        <textarea
          class="remark"
          v-model="remark"
          placeholder="口味偏好、忌口等（不要香菜、少油…）"
          :maxlength="60"
        />
      </view>

      <view style="height: 24px;"></view>
    </scroll-view>

    <!-- 底部 -->
    <view class="foot">
      <view class="amt">
        <view class="k">合计</view>
        <view class="v">¥{{ totalText }}</view>
      </view>
      <view class="cartgo" :class="{ off: g.soldout }" @click="addToCart">
        {{ g.soldout ? '已估清' : '加入购物车' }}
      </view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'

export default {
  data() {
    return {
      productId: 0,
      qty: 1,
      remark: ''
    }
  },
  computed: {
    st() { return useOrderStore() },
    g() {
      return this.st.menu.find(x => x.id === this.productId) || null
    },
    priceNow() {
      if (!this.g) return 0
      return this.memberPrice != null ? this.memberPrice : this.g.price
    },
    memberPrice() {
      if (!this.g || !this.st.member) return null
      return this.g.memberPrice
    },
    totalText() {
      return (this.priceNow * this.qty).toFixed(2)
    }
  },
  onLoad(query) {
    this.productId = Number(query.productId) || 0
  },
  methods: {
    changeQty(d) {
      const v = this.qty + d
      if (v < 1) return
      if (this.g && this.g.useStock && v > this.g.stockQty) {
        uni.showToast({ title: '库存仅剩 ' + this.g.stockQty, icon: 'none' })
        return
      }
      this.qty = v
    },
    addToCart() {
      if (!this.g) return
      if (this.g.soldout) {
        uni.showToast({ title: '「' + this.g.name + '」已估清', icon: 'none' })
        return
      }
      this.st.addCart({
        id: this.g.id, name: this.g.name, category: this.g.category,
        price: this.g.price, spec: '', remark: this.remark,
        memberPrice: this.g.memberPrice, memberDiscount: this.g.memberDiscount
      }, this.qty)
      uni.showToast({ title: '已加入购物车', icon: 'success', duration: 700 })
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
