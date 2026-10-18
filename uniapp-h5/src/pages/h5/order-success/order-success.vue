<template>
  <view class="page">
    <view class="statusbar"></view>
    <view class="navbar">
      <text class="back" @click="goMenu">‹</text>
      <h1>订单详情</h1>
      <text class="rt" @click="goSync">同步状态</text>
    </view>

    <scroll-view scroll-y class="body" v-if="d">
      <!-- 成功头部 -->
      <view class="succ">
        <view class="ring">✓</view>
        <view class="succ-t">{{ headTitle }}</view>
        <view class="succ-p">
          订单已同步到收银台并驱动后厨出餐&#10;出餐后会送到 {{ d.tableNo }} 桌
        </view>
      </view>

      <!-- 取餐号 -->
      <view class="card" style="background: linear-gradient(150deg, #FFF7ED, #FEF0E1); border-color: #FBD9B5;" v-if="d.pickupNo">
        <view class="between">
          <view>
            <view style="font-size: 12px; color: #B45309;">取餐号</view>
            <view class="tknum" style="margin-top: 6px;">{{ d.pickupNo }}</view>
          </view>
          <view style="text-align: right;">
            <view style="font-size: 12px; color: #B45309;">当前状态</view>
            <view style="font-size: 17px; font-weight: 600; color: #C2410C; margin-top: 8px;">{{ pickupText }}</view>
          </view>
        </view>
      </view>

      <!-- 订单进度 -->
      <view class="card mt">
        <view class="ctitle">订单进度</view>
        <view class="timeline">
          <view class="tlrow on">
            <text class="dot"></text>
            <view class="tt">订单已提交</view>
            <view class="td">{{ d.createdAt }} · 已同步收银台</view>
          </view>
          <view class="tlrow" :class="{ on: step >= 1, dim: step < 1 }">
            <text class="dot"></text>
            <view class="tt">后厨已接单</view>
            <view class="td">{{ step >= 1 ? '后厨小票已打印，开始制作' : '等待后厨接单' }}</view>
          </view>
          <view class="tlrow" :class="{ on: step >= 2, dim: step < 2 }">
            <text class="dot"></text>
            <view class="tt">已出餐叫号</view>
            <view class="td">{{ step >= 2 ? '请留意取餐叫号' : '制作完成后服务员送桌' }}</view>
          </view>
          <view class="tlrow" :class="{ on: step >= 3, dim: step < 3 }">
            <text class="dot"></text>
            <view class="tt">已上桌 / 已取餐</view>
            <view class="td">出餐后由服务员送达 {{ d.tableNo }} 桌</view>
          </view>
        </view>
      </view>

      <!-- 订单信息 -->
      <view class="card mt">
        <view class="ctitle">订单信息</view>
        <view style="margin-top: 4px;">
          <view class="kv"><text class="k">订单号</text><text class="v">#{{ d.orderNo }}</text></view>
          <view class="kv"><text class="k">用餐方式</text><text class="v">堂食 · {{ d.tableNo }} 桌 · {{ d.people }} 人</text></view>
          <view class="kv"><text class="k">支付方式</text><text class="v">{{ payText }}</text></view>
          <view class="kv" v-if="d.memberName"><text class="k">会员</text><text class="v">{{ d.memberName }}{{ d.settleStatus === '已结账' ? '' : '（待支付）' }}</text></view>
          <view class="kv" style="border-bottom: 0;">
            <text class="k">实付金额</text>
            <text class="v" style="color: #EA580C; font-size: 15px; font-weight: 700;">¥{{ (d.payable != null ? d.payable : d.amount).toFixed(2) }}</text>
          </view>
        </view>
      </view>

      <!-- 菜品清单 -->
      <view class="card mt">
        <view class="ctitle">菜品清单（{{ d.items.length }} 项）</view>
        <view class="kv" v-for="(it, i) in d.items" :key="i">
          <text class="k">{{ it.name }}<text v-if="it.isGift" class="tag tag-orange" style="margin-left: 5px;">赠品</text></text>
          <text class="v">× {{ it.qty }}<text style="margin-left: 8px;" :class="{ dim: it.isGift }">{{ it.isGift ? '赠' : '¥' + it.price.toFixed(2) }}</text></text>
        </view>
      </view>

      <view class="hint" style="margin: 12px 0 20px;">
        <text class="ico">ⓘ</text>
        <view>还想加菜？点下方「继续加菜」即可，会合并到同一张单，不用重新排队。</view>
      </view>
    </scroll-view>
    <view v-else class="loading">{{ loadError || '订单加载中…' }}</view>

    <view class="foot">
      <view class="btn-ghost" @click="goSync">同步状态</view>
      <view class="cartgo" style="width: 140px;" @click="goMenu">继续加菜</view>
    </view>
  </view>
</template>

<script>
import { useOrderStore } from '@/store/index.js'
import { order as orderApi } from '@/api/index.js'

export default {
  data() {
    return {
      orderId: 0,
      d: null,
      loadError: ''
    }
  },
  computed: {
    st() { return useOrderStore() },
    headTitle() {
      if (!this.d) return ''
      return this.d.settleStatus === '已结账' ? '下单成功，后厨已开始制作' : '下单成功，请到收银台完成付款'
    },
    pickupText() {
      const map = { '制作中': '制作中', '待叫号': '待叫号', '已叫号': '叫号取餐中', '已取餐': '已取餐' }
      return map[this.d.pickupStatus] || this.d.pickupStatus || '—'
    },
    step() {
      if (!this.d) return 0
      const s = this.d.pickupStatus
      if (s === '已取餐' || s === '已叫号') return 2
      if (s === '制作中' || s === '待叫号') return 1
      return 0
    },
    payText() {
      if (!this.d) return ''
      const pays = this.d.payments || []
      if (this.d.settleStatus === '已结账') {
        const m = this.d.payMethod || (pays.length ? pays[pays.length - 1].method : '')
        return (m || '已支付') + (pays.length ? '（已收 ¥' + this.d.received.toFixed(2) + '）' : '')
      }
      return '待支付（可到收银台补付）'
    }
  },
  onLoad(query) {
    this.orderId = Number(query.orderId) || (this.st.lastSubmit && this.st.lastSubmit.orderId) || 0
    this.load()
  },
  onShow() {
    if (this.orderId) this.load()
  },
  methods: {
    async load() {
      if (!this.orderId) {
        this.loadError = '缺少订单信息'
        return
      }
      try {
        const res = await orderApi.status({ orderId: this.orderId })
        if (res && res.success) {
          this.d = res.data
        } else {
          this.loadError = (res && res.message) || '订单不存在'
        }
      } catch (e) {
        this.loadError = '加载失败，请下拉重试'
      }
    },
    goMenu() {
      uni.redirectTo({ url: '/pages/h5/menu/menu' })
    },
    goSync() {
      uni.navigateTo({ url: '/pages/h5/sync/sync?orderId=' + this.orderId })
    }
  }
}
</script>

<style scoped>
.page { display: flex; flex-direction: column; height: 100vh; background: #F6F7FA; }
.statusbar { height: 24px; background: #fff; }
.body { flex: 1; min-height: 0; padding: 0 16px; box-sizing: border-box; }
.loading { flex: 1; display: flex; align-items: center; justify-content: center; color: #8A94A6; }

.succ { display: flex; flex-direction: column; align-items: center; padding: 34px 0 24px; }
.ring {
  width: 66px; height: 66px;
  border-radius: 50%;
  background: #E7F8F1;
  color: #059669;
  display: flex; align-items: center; justify-content: center;
  font-size: 30px;
  font-weight: 700;
}
.succ-t { font-size: 19px; font-weight: 600; color: #0F172A; margin-top: 16px; letter-spacing: -0.3px; }
.succ-p { font-size: 12.5px; color: #8A94A6; margin-top: 8px; text-align: center; line-height: 1.6; }

.tknum { font-size: 34px; font-weight: 700; letter-spacing: -1.4px; color: #EA580C; font-variant-numeric: tabular-nums; line-height: 1; }

.ctitle { font-size: 13px; font-weight: 600; color: #0F172A; }
.timeline { position: relative; padding-left: 20px; margin-top: 14px; }
.timeline::before {
  content: "";
  position: absolute;
  left: 4px; top: 8px; bottom: 10px;
  width: 1.5px;
  background: #EDF1F7;
}
.tlrow { position: relative; padding: 0 0 16px; }
.tlrow:last-child { padding-bottom: 0; }
.tlrow .dot {
  position: absolute; left: -20px; top: 4px;
  width: 9px; height: 9px;
  border-radius: 50%;
  background: #D6DEEA;
  border: 2px solid #fff;
  box-sizing: border-box;
}
.tlrow.on .dot { background: #F97316; }
.tlrow .tt { font-size: 13.5px; color: #0F172A; }
.tlrow .td { font-size: 11.5px; color: #8A94A6; margin-top: 3px; }
.tlrow.dim .tt { color: #94A3B8; }

.kv { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid #F1F5F9; font-size: 13.5px; }
.kv:last-child { border-bottom: 0; }
.kv .k { color: #8A94A6; font-weight: 400; }
.kv .v { color: #0F172A; font-variant-numeric: tabular-nums; }

.foot {
  flex: 0 0 auto;
  background: #fff;
  border-top: 1px solid #E8EDF5;
  padding: 11px 16px 20px;
  display: flex; align-items: center; gap: 12px;
}
.btn-ghost {
  flex: 1;
  height: 46px;
  background: #F4F6FA;
  border-radius: 12px;
  display: flex; align-items: center; justify-content: center;
  font-size: 15px;
  color: #475569;
}
.cartgo {
  width: 140px; height: 46px;
  border-radius: 23px;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: 15.5px; font-weight: 600;
  flex: 0 0 auto;
}
</style>
