<template>
  <view class="cart-bar" v-if="visible">
    <view class="cart-left" @click="handleToggle">
      <view class="cart-icon-wrap">
        <text class="cart-icon">🛒</text>
        <view class="cart-badge" v-if="totalCount > 0">{{ totalCount > 99 ? '99+' : totalCount }}</view>
      </view>
      <view class="cart-info">
        <view class="cart-total">
          <text class="symbol">¥</text>
          <text class="amount">{{ formatPrice(totalPrice) }}</text>
        </view>
        <text class="cart-tip" v-if="totalCount === 0">请选择商品</text>
        <text class="cart-tip" v-else>共{{ totalCount }}件</text>
      </view>
    </view>
    <view class="cart-right">
      <view class="clear-btn" v-if="totalCount > 0" @click="handleClear">清空</view>
      <view class="submit-btn" :class="{ disabled: totalCount === 0 }" @click="handleSubmit">
        <text>{{ submitText }}</text>
      </view>
    </view>
    <!-- 购物车展开面板 -->
    <view class="cart-panel" v-if="expanded" @click.stop>
      <view class="panel-header">
        <text class="panel-title">已选商品</text>
        <text class="panel-clear" @click="handleClear">清空</text>
      </view>
      <scroll-view class="panel-list" scroll-y>
        <view class="cart-item" v-for="(item, index) in items" :key="item.id || index">
          <view class="item-info">
            <text class="item-name">{{ item.name }}</text>
            <text class="item-spec" v-if="item.specText">{{ item.specText }}</text>
          </view>
          <view class="item-right">
            <text class="item-price">¥{{ formatPrice(item.price) }}</text>
            <view class="qty-control">
              <text class="qty-btn minus" @click="handleMinus(item, index)">-</text>
              <text class="qty-num">{{ item.qty }}</text>
              <text class="qty-btn plus" @click="handleAdd(item, index)">+</text>
            </view>
          </view>
        </view>
        <view class="empty" v-if="items.length === 0">
          <text>购物车是空的</text>
        </view>
      </scroll-view>
    </view>
    <view class="cart-mask" v-if="expanded" @click="handleToggle"></view>
  </view>
</template>

<script>
import { formatMoney } from '@/utils/money.js'

export default {
  name: 'CartBar',
  props: {
    items: {
      type: Array,
      default: () => []
    },
    visible: {
      type: Boolean,
      default: true
    },
    submitText: {
      type: String,
      default: '去结算'
    }
  },
  data() {
    return {
      expanded: false
    }
  },
  computed: {
    totalCount() {
      return this.items.reduce((sum, item) => sum + (item.qty || 1), 0)
    },
    totalPrice() {
      return this.items.reduce((sum, item) => sum + (item.price || 0) * (item.qty || 1), 0)
    }
  },
  methods: {
    formatPrice(price) {
      return formatMoney(price, 2)
    },
    handleToggle() {
      if (this.totalCount > 0) {
        this.expanded = !this.expanded
      }
    },
    handleSubmit() {
      if (this.totalCount === 0) {
        uni.showToast({ title: '请先选择商品', icon: 'none' })
        return
      }
      this.expanded = false
      this.$emit('submit', this.items)
    },
    handleClear() {
      uni.showModal({
        title: '提示',
        content: '确定清空购物车？',
        success: (res) => {
          if (res.confirm) {
            this.$emit('clear')
            this.expanded = false
          }
        }
      })
    },
    handleAdd(item, index) {
      this.$emit('add', item, index)
    },
    handleMinus(item, index) {
      this.$emit('minus', item, index)
    }
  }
}
</script>

<style scoped>
.cart-bar {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  background: #fff;
  display: flex;
  align-items: center;
  padding: 10px 16px;
  box-shadow: 0 -2px 10px rgba(0,0,0,0.08);
  z-index: 100;
}

.cart-left {
  flex: 1;
  display: flex;
  align-items: center;
}

.cart-icon-wrap {
  position: relative;
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-top: -20px;
  box-shadow: 0 2px 8px rgba(37,99,235,0.3);
}

.cart-icon {
  font-size: 20px;
}

.cart-badge {
  position: absolute;
  top: -2px;
  right: -2px;
  min-width: 18px;
  height: 18px;
  background: #EA580C;
  color: #fff;
  font-size: 11px;
  border-radius: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0 4px;
}

.cart-info {
  margin-left: 12px;
}

.cart-total {
  display: flex;
  align-items: baseline;
}

.symbol {
  font-size: 14px;
  color: #EA580C;
  font-weight: 500;
}

.amount {
  font-size: 22px;
  color: #EA580C;
  font-weight: 700;
}

.cart-tip {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 2px;
}

.cart-right {
  display: flex;
  align-items: center;
  gap: 12px;
}

.clear-btn {
  font-size: 14px;
  color: #8A94A6;
  padding: 8px 4px;
}

.submit-btn {
  background: linear-gradient(135deg, #2563EB, #1D4ED8);
  color: #fff;
  font-size: 16px;
  font-weight: 500;
  padding: 12px 28px;
  border-radius: 24px;
}

.submit-btn.disabled {
  background: #CBD5E1;
  color: #fff;
}

.cart-mask {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  bottom: 0;
  background: rgba(0,0,0,0.5);
  z-index: 99;
}

.cart-panel {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 64px;
  background: #fff;
  border-radius: 16px 16px 0 0;
  max-height: 60vh;
  display: flex;
  flex-direction: column;
  z-index: 101;
}

.panel-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px;
  border-bottom: 1px solid #EDF1F7;
}

.panel-title {
  font-size: 16px;
  font-weight: 600;
  color: #1F2937;
}

.panel-clear {
  font-size: 14px;
  color: #8A94A6;
}

.panel-list {
  flex: 1;
  padding: 0 16px;
  max-height: 40vh;
}

.cart-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 0;
  border-bottom: 1px solid #F4F6FA;
}

.item-info {
  flex: 1;
  min-width: 0;
}

.item-name {
  font-size: 14px;
  color: #1F2937;
  font-weight: 500;
}

.item-spec {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 4px;
}

.item-right {
  display: flex;
  align-items: center;
  gap: 12px;
}

.item-price {
  font-size: 15px;
  color: #EA580C;
  font-weight: 500;
}

.qty-control {
  display: flex;
  align-items: center;
  gap: 10px;
}

.qty-btn {
  width: 24px;
  height: 24px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  line-height: 1;
}

.qty-btn.minus {
  background: #F4F6FA;
  color: #475569;
}

.qty-btn.plus {
  background: #2563EB;
  color: #fff;
}

.qty-num {
  font-size: 15px;
  font-weight: 500;
  color: #1F2937;
  min-width: 20px;
  text-align: center;
}

.empty {
  padding: 40px 0;
  text-align: center;
  color: #8A94A6;
  font-size: 14px;
}
</style>
