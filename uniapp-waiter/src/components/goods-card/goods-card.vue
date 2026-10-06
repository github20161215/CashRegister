<template>
  <view class="goods-card" :class="{ 'sold-out': item.soldout, 'selected': selected }" @click="handleClick">
    <view class="goods-image" v-if="showImage">
      <image :src="imgSrc" mode="aspectFill" class="img" />
      <view class="soldout-tag" v-if="item.soldout">已沽清</view>
    </view>
    <view class="goods-info">
      <view class="goods-name">
        <text class="name">{{ item.name }}</text>
        <text class="name-en" v-if="item.name_en && showBilingual">{{ item.name_en }}</text>
      </view>
      <view class="goods-desc" v-if="item.description">{{ item.description }}</view>
      <view class="goods-bottom">
        <view class="goods-price">
          <text class="symbol">¥</text>
          <text class="price">{{ formatPrice(item.price) }}</text>
          <text class="original" v-if="item.original_price && item.original_price > item.price">¥{{ formatPrice(item.original_price) }}</text>
        </view>
        <view class="goods-action" @click.stop="handleAdd">
          <view class="qty-control" v-if="item.qty && item.qty > 0">
            <text class="qty-btn minus" @click.stop="handleMinus">-</text>
            <text class="qty-num">{{ item.qty }}</text>
            <text class="qty-btn plus" @click.stop="handleAdd">+</text>
          </view>
          <view class="add-btn" v-else>
            <text class="add-icon">+</text>
          </view>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import { formatMoney } from '@/utils/money.js'
import { imgUrl } from '@/api/request.js'

export default {
  name: 'GoodsCard',
  props: {
    item: {
      type: Object,
      required: true
    },
    showImage: {
      type: Boolean,
      default: true
    },
    showBilingual: {
      type: Boolean,
      default: false
    },
    selected: {
      type: Boolean,
      default: false
    }
  },
  data() {
    return {
      defaultImage: '/static/images/default-goods.png'
    }
  },
  computed: {
    // 后端只回相对路径（uploads/products/...），展示时才补上点餐宝自己的后端基址
    imgSrc() {
      return this.item.image ? imgUrl(this.item.image) : this.defaultImage
    }
  },
  methods: {
    formatPrice(price) {
      return formatMoney(price, 2)
    },
    handleClick() {
      this.$emit('click', this.item)
    },
    handleAdd() {
      if (this.item.soldout) {
        uni.showToast({ title: '该菜品已沽清', icon: 'none' })
        return
      }
      this.$emit('add', this.item)
    },
    handleMinus() {
      this.$emit('minus', this.item)
    }
  }
}
</script>

<style scoped>
.goods-card {
  background: #fff;
  border-radius: 10px;
  padding: 10px;
  margin-bottom: 10px;
  display: flex;
  flex-direction: row;
  box-shadow: 0 1px 3px rgba(0,0,0,0.04);
}

.goods-card.sold-out {
  opacity: 0.6;
}

.goods-card.selected {
  border: 1px solid #2563EB;
  background: #EFF5FF;
}

.goods-image {
  width: 80px;
  height: 80px;
  border-radius: 8px;
  overflow: hidden;
  flex-shrink: 0;
  position: relative;
  background: #F4F6FA;
}

.img {
  width: 100%;
  height: 100%;
}

.soldout-tag {
  position: absolute;
  top: 0;
  left: 0;
  right: 0;
  bottom: 0;
  background: rgba(0,0,0,0.5);
  color: #fff;
  font-size: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.goods-info {
  flex: 1;
  margin-left: 10px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  min-width: 0;
}

.goods-name {
  display: flex;
  flex-direction: column;
}

.name {
  font-size: 15px;
  font-weight: 500;
  color: #1F2937;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.name-en {
  font-size: 11px;
  color: #8A94A6;
  margin-top: 2px;
}

.goods-desc {
  font-size: 12px;
  color: #8A94A6;
  margin-top: 4px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.goods-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.goods-price {
  display: flex;
  align-items: baseline;
}

.symbol {
  font-size: 12px;
  color: #EA580C;
  font-weight: 500;
}

.price {
  font-size: 18px;
  color: #EA580C;
  font-weight: 600;
  margin-left: 1px;
}

.original {
  font-size: 12px;
  color: #8A94A6;
  text-decoration: line-through;
  margin-left: 6px;
}

.add-btn {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  background: #2563EB;
  display: flex;
  align-items: center;
  justify-content: center;
}

.add-icon {
  color: #fff;
  font-size: 18px;
  line-height: 1;
}

.qty-control {
  display: flex;
  align-items: center;
  gap: 8px;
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
</style>
