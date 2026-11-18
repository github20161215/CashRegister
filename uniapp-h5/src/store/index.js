/**
 * H5 扫码点餐全局状态（Pinia）
 * shop      店铺信息 + 营业状态（business_hours 实时判定）
 * tableCtx  扫码桌台上下文（tableId/tableNo/orderId/人数）
 * member    登录会员（同步 localStorage）
 * cart      购物车
 * menu      菜单缓存
 */
import { defineStore } from 'pinia'
import { shop as shopApi, table as tableApi, goods as goodsApi, imgUrl } from '@/api/index.js'

/** 解析营业时间 "10:00-22:00" / "10:00~22:00" → 今天是否营业中 + 展示文本 */
export function parseHours(text) {
  const raw = (text || '').trim()
  const m = raw.match(/(\d{1,2}:\d{2})\s*[-~至到]\s*(\d{1,2}:\d{2})/)
  if (!m) return { open: true, text: raw || '10:00-22:00', start: '', end: '', known: false }
  const toMin = (s) => { const [h, mi] = s.split(':').map(Number); return h * 60 + mi }
  const start = toMin(m[1]), end = toMin(m[2])
  const now = new Date()
  const cur = now.getHours() * 60 + now.getMinutes()
  const open = start <= end ? (cur >= start && cur < end) : (cur >= start || cur < end) // 支持跨午夜
  return { open, text: m[1] + ' – ' + m[2], start: m[1], end: m[2], known: true }
}

export const useOrderStore = defineStore('order', {
  state: () => ({
    // 店铺
    shopName: '',
    shopCode: '',
    businessHours: '',
    address: '',
    phone: '',
    // 桌台二维码换取的服务端会话（不信任 URL 中的 shopCode/tableId）
    qrToken: '',
    h5SessionToken: '',
    sessionExpiresAt: '',
    scanOrderAllowed: false,
    // 桌台上下文（扫码得到）
    tableId: 0,
    tableNo: '',
    tableArea: '',
    tablePeople: 2,
    tableState: '',       // 空闲/用餐中/...
    orderId: 0,           // 开台/续点得到的订单
    orderKey: '',         // 订单支付凭据（后端签发，匿名支付必须携带）
    // 会员
    member: null,         // {id,cardNo,name,phone,level,balance,points}
    useBalance: true,     // 结算页「余额抵扣」开关
    // 菜单
    menu: [],
    // 后端下发的分类顺序（含暂无菜品的空分类）
    menuCategories: [],
    menuLoaded: false,
    // 购物车 [{productId,name,category,price,qty,spec,remark}]
    cart: [],
    // 本桌已下单菜品（只读展示，绝不自动塞回 cart，避免再次提交重复下单）
    orderedItems: [],
    // 最近一次下单结果（下单成功页用）
    lastSubmit: null
  }),

  getters: {
    /** 是否营业中 */
    isOpen(state) {
      return parseHours(state.businessHours).open
    },
    hoursText(state) {
      const p = parseHours(state.businessHours)
      return p.text
    },
    /** 菜单按分类分组（后端分类顺序优先，空分类也展示） */
    categories(state) {
      const map = new Map()
      const order = []
      const push = (name) => {
        if (!map.has(name)) {
          map.set(name, [])
          order.push(name)
        }
      }
      for (const name of state.menuCategories) push(String(name))
      for (const g of state.menu) {
        const key = g.category || '其他'
        push(key)
        map.get(key).push(g)
      }
      return order.map((name) => ({ name, list: map.get(name) }))
    },
    cartCount(state) {
      return state.cart.reduce((s, i) => s + i.qty, 0)
    },
    /** 菜品小计（不含优惠） */
    subtotal(state) {
      return Math.round(state.cart.reduce((s, i) => s + i.price * i.qty, 0) * 100) / 100
    }
  },

  actions: {
    /** 拉店铺信息（二维码带 shopCode；不带则走后端默认店） */
    async loadShop(shopCode) {
      const res = await shopApi.info(shopCode ? { shopCode } : {})
      if (res && res.success && res.shopName) {
        this.shopName = res.shopName
        this.shopCode = res.shopCode || ''
        this.businessHours = res.businessHours || ''
        this.address = res.address || ''
        this.phone = res.phone || ''
      }
      return res
    },

    /**
     * 用二维码中的不可枚举 qrToken 创建会话。
     * 门店、桌台、订单之后不再从 URL 或桌台列表推断。
     */
    async initializeSession(qrToken) {
      const token = String(qrToken || '').trim()
      if (!token) return { ok: false, message: '二维码缺少有效桌台凭据，请重新扫码' }
      const res = await tableApi.sessionOpen({ qrToken: token })
      if (!(res && (res.success === true || res.code === 200) && res.data)) {
        return { ok: false, message: (res && res.message) || '桌台二维码无效或已失效' }
      }
      const d = res.data
      const table = d.table || {}
      this.qrToken = token
      this.h5SessionToken = String(d.sessionToken || '')
      this.sessionExpiresAt = String(d.expiresAt || '')
      this.scanOrderAllowed = !!d.scanOrderAllowed
      this.shopCode = String(d.shopCode || '')
      this.tableId = Number(d.tableId || table.id) || 0
      this.tableNo = String(table.tableNo || '')
      this.tableArea = String(table.area || '')
      this.tablePeople = Number(table.people) || 2
      this.tableState = String(table.status || '')
      // 会话刚建立时尚未绑定订单；ensureOrder() 会先恢复本桌已有订单。
      this.orderId = 0
      this.orderKey = ''
      try {
        uni.setStorageSync('lsf_h5_session', this.h5SessionToken)
      } catch (e) { /* ignore */ }
      return { ok: true, data: d }
    },

    clearSession() {
      this.h5SessionToken = ''
      this.sessionExpiresAt = ''
      this.orderId = 0
      this.orderKey = ''
      try {
        uni.removeStorageSync('lsf_h5_session')
      } catch (e) { /* ignore */ }
    },

    /** 刷新桌台行（下单后状态会变） */
    async refreshTable() {
      if (!this.tableId) return
      if (!this.orderId) return
      try {
        const d = await tableApi.orderDetail({ orderId: this.orderId })
        const table = d && d.data && d.data.table
        if (table) {
          this.tableNo = String(table.tableNo || this.tableNo)
          this.tableArea = String(table.area || this.tableArea)
          this.tablePeople = Number(table.people) || this.tablePeople
          this.tableState = String(table.state || this.tableState)
        }
      } catch (e) { /* 页面即将跳转，刷新失败不阻塞 */ }
    },

    /**
     * 拉取本桌已下单菜品（只读）。再次扫码时用来展示旧菜，
     * 禁止写回 cart：历史行已在订单里，回填购物车会导致再次提交重复下单。
     */
    async loadOrderedItems() {
      if (!this.orderId) {
        this.orderedItems = []
        return []
      }
      try {
        const d = await tableApi.orderDetail({ orderId: this.orderId })
        const list = d && d.data && Array.isArray(d.data.items) ? d.data.items : []
        this.orderedItems = list.map((it) => ({
          id: Number(it.id) || 0,
          productId: Number(it.productId) || 0,
          name: String(it.name || ''),
          price: Number(it.price) || 0,
          qty: Number(it.qty) || 0,
          effQty: Number(it.effQty) || 0,
          returnQty: Number(it.returnQty) || 0,
          refundedQty: Number(it.refundedQty) || 0,
          spec: String(it.spec || it.specText || ''),
          itemNote: String(it.itemNote || '')
        }))
        return this.orderedItems
      } catch (e) {
        return this.orderedItems
      }
    },

    /** 确保订单存在：桌台空闲 → 开台；已有进行中订单 → 续点。返回 {ok, orderId, message} */
    async ensureOrder() {
      if (this.orderId) {
        // 校验订单仍在进行中（响应会附带最新的支付凭据 orderKey）
        try {
          const d = await tableApi.orderDetail({ orderId: this.orderId })
          const st = d && d.data && d.data.order && d.data.order.status
          if (d && d.data && d.data.orderKey) this.orderKey = String(d.data.orderKey)
          if (st === '进行中') {
            await this.loadOrderedItems()
            return { ok: true, orderId: this.orderId, continued: true }
          }
        } catch (e) { /* 订单已结束则重新开台 */ }
        this.orderId = 0
        this.orderKey = ''
      }

      // 同一桌已有人的订单 → 续点；空闲桌才新建，tableId 永远由服务端 Session 决定。
      const recovered = await tableApi.recover()
      if (recovered && (recovered.success === true || recovered.code === 200)
          && recovered.data && recovered.data.orderId) {
        this.orderId = Number(recovered.data.orderId)
        this.orderKey = String(recovered.data.orderKey || '')
        this.tableState = 'dining'
        await this.loadOrderedItems()
        return { ok: true, orderId: this.orderId, continued: true }
      }

      const res = await tableApi.open({ people: this.tablePeople })
      if (res && (res.success === true || res.code === 200) && res.data && res.data.orderId) {
        this.orderId = Number(res.data.orderId)
        this.orderKey = String(res.data.orderKey || '')
        this.tableState = 'dining'
        this.orderedItems = []
        return { ok: true, orderId: this.orderId }
      }
      return { ok: false, message: (res && res.message) || '开台失败，请联系服务员' }
    },

    /** 拉菜单 */
    async loadMenu(force) {
      if (this.menuLoaded && !force) return
      const res = await goodsApi.posMenu()
      if (res && res.success) {
        this.menuCategories = (res.categories || []).map(name => String(name))
        this.menu = (res.data || []).map(g => ({
          id: Number(g.id),
          name: String(g.name || ''),
          category: String(g.category || '其他'),
          price: Number(g.price) || 0,
          origPrice: g.origPrice != null ? Number(g.origPrice) : null,
          stockQty: Number(g.stockQty) || 0,
          sales: Number(g.sales) || 0,
          soldout: !!g.soldout,
          useStock: !!g.useStock,
          lowStock: !!g.lowStock,
          memberPrice: g.memberPrice != null ? Number(g.memberPrice) : null,
          memberDiscount: !!g.memberDiscount,
          promoDiscount: !!g.promoDiscount,
          // 规格 / 加料 / SKU：后端 pos-menu 已按「菜品-组」ID 关系下发，这里透传给详情页使用
          skuMode: !!g.skuMode,
          specGroups: (g.specGroups || []).map(sg => ({
            id: Number(sg.id),
            name: String(sg.name || ''),
            multi: !!sg.multi,
            required: !!sg.required,
            inSku: !!sg.inSku,
            minSel: Number(sg.minSel) || 0,
            maxSel: Number(sg.maxSel) || 0,
            legacy: false,
            items: (sg.items || []).map(it => ({
              id: Number(it.id),
              name: String(it.name || ''),
              priceDiff: Number(it.priceDiff) || 0,
              isDefault: !!it.isDefault
            }))
          })),
          addonGroups: (g.addonGroups || []).map(ag => ({
            id: Number(ag.id),
            name: String(ag.name || ''),
            multi: !!ag.multi,
            required: !!ag.required,
            minSel: Number(ag.minSel) || 0,
            maxSel: Number(ag.maxSel) || 0,
            legacy: false,
            items: (ag.items || []).map(it => ({
              id: Number(it.id),
              name: String(it.name || ''),
              price: Number(it.price) || 0
            }))
          })),
          skus: (g.skus || []).map(s => ({
            id: Number(s.id),
            comboKey: String(s.comboKey || ''),
            specItemIds: (s.specItemIds || []).map(Number),
            name: String(s.name || ''),
            price: Number(s.price) || 0,
            memberPrice: s.memberPrice != null ? Number(s.memberPrice) : null,
            stockQty: Number(s.stockQty) || 0,
            useStock: !!s.useStock
          })),
          // 后端只回相对路径（uploads/products/...），这里一次性补成绝对地址，
          // 菜单/详情/首页三处模板都直接用 g.image 即可
          image: imgUrl(g.image)
        }))
        this.menuLoaded = true
      }
    },

    /**
     * 购物车分组键：同一「菜品 + SKU 组合 + 规格项 + 加料项 + 备注」才合并成一行。
     * 以前只比 spec 文本，「大份」和「大份 + 加蛋」文本相近就串成一行、加料被吃掉；
     * 现在按 ID 组合判断，与服务端计价口径一致。
     */
    cartKey(it) {
      const ids = (it.specItemIds || []).slice().sort((a, b) => a - b).join(',')
      const aids = (it.addonItemIds || []).slice().sort((a, b) => a - b).join(',')
      return [it.productId != null ? it.productId : it.id, it.skuId || 0, ids, aids, it.remark || ''].join('|')
    },
    /** 加购物车（统一存标准价，会员折扣在结算页按服务端口径预估） */
    addCart(item, qty = 1) {
      const row = {
        productId: item.id,
        name: item.name,
        category: item.category,
        price: item.price,
        qty,
        spec: item.spec || '',
        remark: item.remark || '',
        specItemIds: item.specItemIds || [],
        addonItemIds: item.addonItemIds || [],
        skuId: item.skuId || 0,
        skuName: item.skuName || '',
        mPrice: item.memberPrice != null ? item.memberPrice : null,
        mDiscount: !!item.memberDiscount
      }
      const hit = this.cart.find(i => this.cartKey(i) === this.cartKey(row))
      if (hit) hit.qty += qty
      else this.cart.push(row)
    },
    changeQty(index, delta) {
      const it = this.cart[index]
      if (!it) return
      it.qty += delta
      if (it.qty <= 0) this.cart.splice(index, 1)
    },
    clearCart() {
      this.cart = []
    },
    /** 该菜品是否已加入购物车（列表角标用） */
    inCart(productId) {
      return this.cart.some(i => i.productId === productId)
    },
    removeAt(index) {
      this.cart.splice(index, 1)
    },

    /** 会员登录/退出 */
    setMember(m) {
      this.member = m
      this.useBalance = true
      try {
        if (m) uni.setStorageSync('lsf_h5_member', JSON.stringify(m))
        else uni.removeStorageSync('lsf_h5_member')
      } catch (e) { /* ignore */ }
    },
    restoreMember() {
      try {
        const raw = uni.getStorageSync('lsf_h5_member')
        if (raw) this.member = JSON.parse(raw)
      } catch (e) { /* ignore */ }
    }
  }
})
