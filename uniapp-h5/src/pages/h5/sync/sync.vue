<template>
  <view class="page">
    <view class="statusbar"></view>
    <view class="navbar">
      <text class="back" @click="goBack">‹</text>
      <h1>同步状态</h1>
      <text class="rt" @click="reload">刷新</text>
    </view>

    <scroll-view scroll-y class="body" v-if="d">
      <!-- 同步结果 -->
      <view class="card" style="background: linear-gradient(150deg, #FFF7ED, #FEF0E1); border-color: #FBD9B5;">
        <view class="between">
          <view>
            <view style="font-size: 12.5px; color: #B45309;">本单同步结果</view>
            <view style="font-size: 19px; font-weight: 600; color: #C2410C; margin-top: 7px;">{{ syncTitle }}</view>
          </view>
          <view class="ring">✓</view>
        </view>
        <view style="font-size: 11.5px; color: #B45309; margin-top: 12px; padding-top: 11px; border-top: 1px solid #FBD9B5;">
          订单号 #{{ d.orderNo }} · 下单时间 {{ d.createdAt }}
        </view>
      </view>

      <!-- 同步明细 -->
      <view class="grp-t">同步明细</view>
      <view class="synclist">
        <view class="syncrow" v-for="(r, i) in rows" :key="i">
          <view class="sdot" :class="{ wait: r.wait }">{{ r.wait ? '⏳' : '✓' }}</view>
          <view class="grow">
            <view class="stit">{{ r.title }}</view>
            <view class="ssub">{{ r.sub }}</view>
          </view>
          <text class="tm">{{ r.time }}</text>
        </view>
      </view>

      <!-- 同步链路 -->
      <view class="grp-t">本单信息链路</view>
      <view class="card">
        <view class="kv"><text class="k">H5 点餐端</text><text class="v"><text class="tag tag-green">在线</text></text></view>
        <view class="kv"><text class="k">主收银机</text><text class="v">{{ st.shopName }}<text class="tag tag-green" style="margin-left: 8px;">已接入</text></text></view>
        <view class="kv"><text class="k">桌台状态</text><text class="v">{{ d.tableNo }} 桌 · {{ d.tableStatus || '—' }}</text></view>
        <view class="kv" style="border-bottom: 0;"><text class="k">取餐号</text><text class="v">{{ d.pickupNo || '—' }} · {{ d.pickupStatus || '—' }}</text></view>
      </view>

      <view class="hint blue" style="margin: 12px 0 20px;">
        <text class="ico">ⓘ</text>
        <view>菜品价格以下单时服务端校验为准；若与收银机的连接中断，订单不会丢失，恢复后自动补单并补打后厨小票。</view>
      </view>
    </scroll-view>
    <view v-else class="loading">{{ loadError || '加载中…' }}</view>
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
    payable() {
      return this.d ? (this.d.payable != null ? this.d.payable : this.d.amount) : 0
    },
    syncTitle() {
      if (!this.d) return ''
      const ok = this.rows.filter(r => !r.wait).length
      return ok + ' 项全部成功'
    },
    rows() {
      if (!this.d) return []
      const paid = this.d.settleStatus === '已结账'
      const list = [
        {
          title: '菜品与价格校验',
          sub: this.d.items.length + ' 个菜品与收银机一致（服务端下单校验通过）',
          wait: false,
          time: this.hhmm(this.d.createdAt)
        },
        {
          title: '订单写入主收银',
          sub: '收银台已出现本单（订单号 #' + this.d.orderNo + '）',
          wait: false,
          time: this.hhmm(this.d.createdAt)
        },
        {
          title: '桌台状态更新',
          sub: this.d.tableNo + ' 桌 → ' + (this.d.tableStatus || '用餐中'),
          wait: false,
          time: this.hhmm(this.d.createdAt)
        },
        {
          title: paid ? '会员余额支付成功' : '收款进行中',
          sub: paid
            ? '实收 ¥' + this.d.received.toFixed(2) + ' · 订单已结账'
            : '待收 ¥' + this.payable.toFixed(2) + ' · 可到收银台补付，不影响出餐',
          wait: !paid,
          time: paid ? ((this.d.payments || []).length ? this.hhmm(this.d.payments[this.d.payments.length - 1].paidAt) : '') : '等待中'
        },
        {
          title: '后厨出票与沽清回写',
          sub: '由主收银机分发后厨打印；沽清状态 30 秒内回写点餐菜单',
          wait: this.d.pickupStatus === '制作中',
          time: this.d.pickupStatus === '制作中' ? '处理中' : '已完成'
        }
      ]
      return list
    }
  },
  onLoad(query) {
    this.orderId = Number(query.orderId) || (this.st.lastSubmit && this.st.lastSubmit.orderId) || 0
    this.reload()
  },
  methods: {
    hhmm(t) {
      if (!t) return ''
      const m = String(t).match(/(\d{2}:\d{2}):\d{2}/)
      return m ? m[1] : String(t)
    },
    async reload() {
      if (!this.orderId) {
        this.loadError = '缺少订单信息'
        return
      }
      try {
        const res = await orderApi.status({ orderId: this.orderId })
        if (res && res.success) this.d = res.data
        else this.loadError = (res && res.message) || '订单不存在'
      } catch (e) {
        this.loadError = '加载失败，请点右上角刷新'
      }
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
.statusbar { height: 24px; background: #fff; }
.body { flex: 1; min-height: 0; padding: 14px 16px 0; box-sizing: border-box; }
.loading { flex: 1; display: flex; align-items: center; justify-content: center; color: #8A94A6; }

.ring {
  width: 44px; height: 44px;
  border-radius: 50%;
  background: #FEF0E1;
  color: #EA580C;
  display: flex; align-items: center; justify-content: center;
  font-size: 20px;
  font-weight: 700;
  flex: 0 0 auto;
}

.grp-t { font-size: 12.5px; color: #8A94A6; margin: 18px 0 9px 4px; font-weight: 500; }
.synclist { background: #fff; border-radius: 14px; border: 1px solid #E8EDF5; overflow: hidden; }
.syncrow { display: flex; align-items: flex-start; gap: 12px; padding: 15px 16px; border-bottom: 1px solid #F1F5F9; }
.syncrow:last-child { border-bottom: 0; }
.sdot {
  width: 22px; height: 22px;
  border-radius: 50%;
  background: #E7F8F1;
  color: #059669;
  display: flex; align-items: center; justify-content: center;
  font-size: 12px;
  flex: 0 0 auto;
  margin-top: 1px;
}
.sdot.wait { background: #FEF6E4; }
.stit { font-size: 14px; color: #0F172A; }
.ssub { font-size: 11.5px; color: #8A94A6; margin-top: 3px; }
.tm { margin-left: auto; font-size: 11.5px; color: #A3ADBD; font-variant-numeric: tabular-nums; flex: 0 0 auto; }

.kv { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; border-bottom: 1px solid #F1F5F9; font-size: 13.5px; }
.kv .k { color: #8A94A6; font-weight: 400; }
.kv .v { color: #0F172A; display: flex; align-items: center; }
</style>
