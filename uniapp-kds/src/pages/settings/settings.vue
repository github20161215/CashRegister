<template>
  <view class="set-page">
    <!-- 顶部栏 -->
    <view class="topbar">
      <text class="nav-back" @click="goBack">‹</text>
      <view class="tb-title">设置<text class="tb-sub" v-if="section !== 'base'"> · {{ sectionName }}</text></view>
      <view class="tb-right">
        <text class="tb-dev">{{ deviceName }}</text>
        <text class="tb-gear">⚙</text>
        <text class="tb-exit" @click="logout">⏻ 退出</text>
      </view>
    </view>

    <view class="layout">
      <!-- 左侧栏 -->
      <view class="side">
        <view class="side-item" v-for="s in sections" :key="s.key"
          :class="{ on: section === s.key }" @click="section = s.key">
          <text class="si-ico">{{ s.icon }}</text>
          <view class="si-main">
            <view class="si-name">{{ s.name }}</view>
            <view class="si-sub">{{ s.sub }}</view>
          </view>
        </view>
        <view class="side-tip" v-if="modes.length < 3">
          <text>配菜 / 制作 / 传菜 三项设置，需在「本机工作模式」启用对应模式后才生效。</text>
        </view>
      </view>

      <!-- 右侧内容 -->
      <scroll-view class="content" scroll-y>
        <!-- ============ 基础设置 ============ -->
        <template v-if="section === 'base'">
          <view class="sec-label">⊞ 工作模式</view>
          <view class="c-card row-card" @click="openModal('modes')">
            <view class="row-main">
              <view class="row-title">🗒 本机工作模式</view>
            </view>
            <view class="row-right">
              <text class="mini-tag" v-for="m in modes" :key="m">{{ modeName(m) }}</text>
              <text class="arrow">›</text>
            </view>
          </view>

          <view class="sec-label">🖥 设备与接单范围</view>
          <view class="c-card">
            <view class="row-card" @click="editName">
              <view class="row-main"><view class="row-title">🗒 KDS 名称</view></view>
              <view class="row-right"><text class="row-val">{{ device.name }}</text><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="openModal('stalls')">
              <view class="row-main"><view class="row-title">🍳 关联后厨档口</view></view>
              <view class="row-right">
                <text class="mini-tag" v-if="!stallNames.length">全部档口</text>
                <text class="mini-tag" v-for="s in stallNames" :key="s">{{ s }}</text>
                <text class="arrow">›</text>
              </view>
            </view>
            <view class="row-card" @click="openModal('sources')">
              <view class="row-main"><view class="row-title">🧾 订单来源</view>
                <view class="row-sub">关联后决定 KDS 可接收哪些渠道的菜品</view>
              </view>
              <view class="row-right">
                <text class="mini-tag" v-for="s in device.sources" :key="s">{{ s }}</text>
                <text class="arrow">›</text>
              </view>
            </view>
            <view class="row-card" @click="editRange">
              <view class="row-main"><view class="row-title">🕐 订单显示范围</view></view>
              <view class="row-right">
                <view class="row-col"><view class="row-val">最近 {{ device.rangeHours }} 小时</view>
                  <view class="row-sub r">超时未划菜的菜品会被隐藏，可调大</view></view>
                <text class="arrow">›</text>
              </view>
            </view>
          </view>

          <view class="sec-label">🔔 提醒与通知</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('voice')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🔊 语音提醒</text>
                  <view class="switch" :class="{ on: device.voice }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">开启后，来新订单、加菜时 KDS 播报语音提醒</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('return')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🔔 退菜通知</text>
                  <view class="switch" :class="{ on: device.returnNotify }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">收银或点餐宝退菜后，KDS 弹窗提示退菜通知</view>
              </view>
            </view>
          </view>

          <view class="sec-label">⏱ 超时预警</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('timeout')">
              <view class="row-main"><view class="row-title">⏱ 一级超时</view></view>
              <view class="row-right"><text class="row-val warn">{{ device.timeout1 }} 分钟</text><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="openModal('timeout')">
              <view class="row-main"><view class="row-title">⏱ 二级超时</view></view>
              <view class="row-right"><text class="row-val danger">{{ device.timeout2 }} 分钟</text><text class="arrow">›</text></view>
            </view>
          </view>
        </template>

        <!-- ============ 配菜 / 制作 / 传菜 ============ -->
        <template v-if="section !== 'base'">
          <view class="scene-tip">
            <text class="et-ico">⚠️</text>
            <text>{{ sceneTip }}</text>
          </view>

          <view class="sec-label">＋ 合并相同菜</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('merge')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">同一订单，合并相同菜</text>
                  <view class="switch" :class="{ on: conf.mergeSameOrder !== false }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">同一订单内同一次或多次下单的同一菜品，五项完全相同则合并</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('merge')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">▦ 不同订单，合并相同菜</text>
                  <view class="switch" :class="{ on: conf.mergeCrossOrder }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">不同订单或不同桌台，多次下单同一菜品，五项完全相同则合并</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('merge')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">📦 合并套餐子菜和普通菜</text>
                  <view class="switch" :class="{ on: conf.mergeCombo }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">同一菜品既作为套餐子菜又单独售卖，五项完全相同则合并</view>
              </view>
            </view>
            <view class="merge-note">合并条件（<text class="strong">五项完全相同</text>）：规格、做法、加料、单品备注、打包。五项全不匹配则每张卡片数量恒为 1。</view>
          </view>

          <view class="sec-label">☰ 例外与划菜方式</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('noMerge')">
              <view class="row-main"><view class="row-title">📄 指定菜品不合并</view>
                <view class="row-sub">所选菜品不受上方开关影响，始终按单份显示</view>
              </view>
              <view class="row-right">
                <text class="mini-tag" v-for="n in (conf.noMergeList || [])" :key="n">{{ n }}</text>
                <text class="arrow">›</text>
              </view>
            </view>
            <view class="row-card" @click="openModal('batch')">
              <view class="row-main">
                <view class="row-title">🖐 {{ batchLabel }}</view>
              </view>
              <view class="row-right"><text class="radio on">●</text></view>
            </view>
          </view>

          <view class="sec-label" v-if="section === 'cook'">🖨 打印设置</view>
          <view class="c-card" v-if="section === 'cook'">
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">⚡ 划菜后自动打印</text>
                  <view class="switch" :class="{ on: autoPrintOn }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">开启的环节：{{ autoPrintOn ? autoPrintDesc : '全部关闭（仅手动打印）' }}</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main"><view class="row-title">🍳 配菜环节出单</view>
                <view class="row-sub">划菜进入「待制作」时自动打配菜单</view>
              </view>
              <view class="row-right"><text class="row-val" :class="{ off: !printConf.auto.prep }">{{ printConf.auto.prep ? '开' : '关' }}</text></view>
            </view>
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main"><view class="row-title">🔥 制作环节出单</view>
                <view class="row-sub">划菜进入「待传菜」时自动打制作单</view>
              </view>
              <view class="row-right"><text class="row-val" :class="{ off: !printConf.auto.cook }">{{ printConf.auto.cook ? '开' : '关' }}</text></view>
            </view>
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main"><view class="row-title">🍱 传菜环节出单</view>
                <view class="row-sub">划菜完成时自动打传菜单（一般不需要）</view>
              </view>
              <view class="row-right"><text class="row-val" :class="{ off: !printConf.auto.serve }">{{ printConf.auto.serve ? '开' : '关' }}</text></view>
            </view>
          </view>

          <view class="c-card" v-if="section === 'cook'">
            <view class="row-card" @click="openModal('printer')">
              <view class="row-main"><view class="row-title">🖨 指定打印机</view>
                <view class="row-sub">{{ printerLabel }}</view>
              </view>
              <view class="row-right"><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="openModal('printer')">
              <view class="row-main"><view class="row-title">#️⃣ 打印份数</view></view>
              <view class="row-right"><text class="row-val">{{ printConf.copies }} 份</text><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="toggleStallRoute">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🗂 按档口分开出单</text>
                  <view class="switch" :class="{ on: printConf.stallRoute }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ printConf.stallRoute ? '同一档口的菜合并在一张单，不同档口分别出票' : '所有菜品合并成一张单' }}</view>
              </view>
            </view>
            <view class="row-card" @click="testPrint">
              <view class="row-main"><view class="row-title">🧪 打印测试页</view>
                <view class="row-sub">向当前打印机发送一张测试小票，验证链路</view>
              </view>
              <view class="row-right"><text class="arrow">›</text></view>
            </view>
          </view>

          <!-- ============ 打印机管理（制作设置页内） ============ -->
          <view class="sec-label" v-if="section === 'cook'">
            🖨 打印机管理
            <text class="sec-refresh" @click.stop="loadPrinters(true)">↻ 检测</text>
          </view>
          <view class="c-card" v-if="section === 'cook'">
            <view class="printer-row" v-for="p in printerList" :key="p.id" @click="editPrinter(p)">
              <view class="pr-icon" :class="{ off: !p.enabled }">🖨</view>
              <view class="pr-main">
                <view class="pr-title">
                  <text class="pr-name">{{ p.name }}</text>
                  <text class="pr-tag default" v-if="p.isDefault">默认</text>
                  <text class="pr-tag stop" v-if="!p.enabled">停用</text>
                  <text class="pr-tag online" v-else-if="p.status === '在线'">在线</text>
                  <text class="pr-tag offline" v-else-if="p.status === '离线'">{{ p.status }}</text>
                  <text class="pr-tag none" v-else-if="p.status === '停用'">停用</text>
                </view>
                <view class="pr-sub">{{ p.type }} · {{ p.connection }} · {{ p.address || p.localName || '未设置地址' }}</view>
                <view class="pr-sub dim" v-if="p.statusDetail">{{ p.statusDetail }} · 今日 {{ p.todayPrints || 0 }} 张</view>
              </view>
              <view class="pr-ops">
                <text class="pr-btn" @click.stop="testPrinter(p)">测试</text>
                <text class="pr-btn" v-if="!p.isDefault && p.enabled" @click.stop="setDefaultPrinter(p)">设默认</text>
                <text class="pr-btn" :class="{ danger: p.enabled }" @click.stop="togglePrinter(p)">{{ p.enabled ? '停用' : '启用' }}</text>
              </view>
            </view>
            <view class="empty-hint" v-if="!printerList.length">本店还没有登记打印机，点下方「新增打印机」开始添加</view>
            <view class="add-row" @click="editPrinter(null)">＋ 新增打印机</view>
          </view>

          <!-- ============ 档口管理（制作设置页内） ============ -->
          <view class="sec-label" v-if="section === 'cook'">
            🍳 档口管理
            <text class="sec-refresh" @click.stop="loadStalls()">↻ 刷新</text>
          </view>
          <view class="c-card" v-if="section === 'cook'">
            <view class="stall-row" v-for="s in stallList" :key="s.id" @click="editStall(s)">
              <view class="sr-head">
                <text class="sr-name">{{ s.name }}</text>
                <text class="sr-code">{{ s.code }}</text>
                <text class="pr-tag" :class="s.status === '营业中' ? 'online' : 'none'">{{ s.status }}</text>
                <view class="switch small" :class="{ on: s.autoPrint }" @click.stop="toggleStallAuto(s)"><view class="dot"></view></view>
              </view>
              <view class="sr-printer" :class="{ warn: !s.printerId }">
                <text class="srp-ico">🖨</text>
                <text class="srp-txt">{{ s.printerId ? (s.printerName + ' · ' + (s.printerAddress || '本机 USB')) : '默认连接默认打印机' }}</text>
                <text class="srp-edit">更换 ›</text>
              </view>
            </view>
            <view class="empty-hint" v-if="!stallList.length">本店还没有档口</view>
            <view class="add-row" @click="editStall(null)">＋ 新增档口</view>
          </view>

          <view class="sec-label" v-if="section === 'serve'">🥤 直达规则</view>
          <view class="c-card" v-if="section === 'serve'">
            <view class="row-card" @click="toggleServeDirect">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🥤 酒水饮料直达传菜屏</text>
                  <view class="switch" :class="{ on: conf.drinkDirect }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">酒水饮料类跳过配菜/制作环节，直接进入待传菜</view>
              </view>
            </view>
          </view>
        </template>

        <view style="height: 30px"></view>
      </scroll-view>
    </view>

    <!-- ======== 弹窗：工作模式 ======== -->
    <view class="kds-mask" v-if="modal === 'modes'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">⊞ 选择本机工作模式</view>
        <view class="md-item" v-for="m in modeList" :key="m.key"
          :class="{ on: tmpModes.indexOf(m.key) >= 0 }" @click="toggleTmp(m.key)">
          <view class="mc-ico">{{ m.icon }}</view>
          <view class="md-main">
            <view class="md-name">{{ m.name }}</view>
            <view class="md-desc">{{ m.desc }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpModes.indexOf(m.key) >= 0 }">✓</view>
        </view>
        <view class="dt-tip">⚠️ 推荐组合：正餐 = 配菜+制作+传菜；烧烤 = 制作+传菜；快餐（客人自选）= 仅传菜。</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveModes">✓ 保存（已选 {{ tmpModes.length }} 项）</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：档口 / 来源 / 不合并 ======== -->
    <view class="kds-mask" v-if="modal === 'stalls' || modal === 'sources' || modal === 'noMerge'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">{{ modal === 'stalls' ? '🍳 关联后厨档口' : modal === 'sources' ? '🧾 订单来源' : '📄 指定菜品不合并' }}</view>
        <view class="sel-list">
          <view class="sel-item" v-for="it in selOptions" :key="it.key"
            :class="{ on: tmpSel.indexOf(it.key) >= 0 }" @click="toggleSel(it.key)">
            <text>{{ it.name }}</text>
            <text class="sel-check" :class="{ on: tmpSel.indexOf(it.key) >= 0 }">✓</text>
          </view>
        </view>
        <view class="dt-tip" v-if="modal === 'stalls'">不选任何档口 = 接收全部菜品；未分配档口的菜品所有屏都可见。</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveSel">✓ 保存</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：语音提醒 ======== -->
    <view class="kds-mask" v-if="modal === 'voice'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🔊 语音提醒</view>
        <view class="st-row"><text>来新订单播报</text><view class="switch" :class="{ on: tmpVoice.newOrder }" @click="tmpVoice.newOrder = !tmpVoice.newOrder"><view class="dot"></view></view></view>
        <view class="st-row"><text>加菜播报</text><view class="switch" :class="{ on: tmpVoice.addOrder }" @click="tmpVoice.addOrder = !tmpVoice.addOrder"><view class="dot"></view></view></view>
        <view class="st-row"><text>播报次数</text>
          <view class="stepper"><text class="st-btn" @click="tmpVoice.times = Math.max(1, tmpVoice.times - 1)">−</text>
            <text class="st-num">{{ tmpVoice.times }}</text>
            <text class="st-btn" @click="tmpVoice.times = Math.min(3, tmpVoice.times + 1)">+</text></view>
        </view>
        <view class="st-row"><text>音量 {{ tmpVoice.volume }}%</text>
          <slider class="st-slider" :value="tmpVoice.volume" :min="0" :max="100" :step="5"
            activeColor="#2563EB" @change="(e) => tmpVoice.volume = e.detail.value" />
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveVoice">✓ 保存</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：超时设置 ======== -->
    <view class="kds-mask" v-if="modal === 'timeout'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">⏱ 超时设置</view>
        <view class="t1-preview"><text class="p1">一级超时变黄</text><text class="p2">二级超时变红</text></view>
        <view class="st-row"><text>一级超时（分钟）</text>
          <view class="stepper"><text class="st-btn" @click="tmpTimeout.t1 = Math.max(1, tmpTimeout.t1 - 1)">−</text>
            <text class="st-num">{{ tmpTimeout.t1 }}</text>
            <text class="st-btn" @click="tmpTimeout.t1 = Math.min(120, tmpTimeout.t1 + 1)">+</text></view>
        </view>
        <view class="st-row"><text>二级超时（分钟）</text>
          <view class="stepper"><text class="st-btn" @click="tmpTimeout.t2 = Math.max(1, tmpTimeout.t2 - 1)">−</text>
            <text class="st-num">{{ tmpTimeout.t2 }}</text>
            <text class="st-btn" @click="tmpTimeout.t2 = Math.min(240, tmpTimeout.t2 + 1)">+</text></view>
        </view>
        <view class="dt-tip">⚠️ 超出一级超时，卡片左侧色条与底色变黄；超出二级超时变红，便于后厨远距离识别。</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveTimeout">✓ 保存</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：退菜通知 ======== -->
    <view class="kds-mask" v-if="modal === 'return'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🔔 退菜通知</view>
        <view class="st-row"><text>退菜弹窗提醒</text><view class="switch" :class="{ on: tmpReturn }" @click="tmpReturn = !tmpReturn"><view class="dot"></view></view></view>
        <view class="dt-tip">ℹ️ 关闭后，收银或点餐宝退菜时 KDS 不再弹窗提示（等叫/起菜/催菜标记不受影响）。</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveReturn">✓ 保存</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：合并相同菜 ======== -->
    <view class="kds-mask" v-if="modal === 'merge'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">＋ 合并相同菜</view>
        <view class="md-item" :class="{ on: tmpMerge.mergeSameOrder }" @click="tmpMerge.mergeSameOrder = !tmpMerge.mergeSameOrder">
          <view class="mc-ico">🗒</view>
          <view class="md-main">
            <view class="md-name">同一订单，合并相同菜</view>
            <view class="md-desc">同一订单，同一次或多次下单的同一菜品，五项完全相同则数量合并为一张卡片</view>
          </view>
          <view class="mc-check" :class="{ on: tmpMerge.mergeSameOrder }">✓</view>
        </view>
        <view class="md-item" :class="{ on: tmpMerge.mergeCrossOrder }" @click="tmpMerge.mergeCrossOrder = !tmpMerge.mergeCrossOrder">
          <view class="mc-ico">▦</view>
          <view class="md-main">
            <view class="md-name">不同订单，合并相同菜</view>
            <view class="md-desc">不同订单或不同桌台，多次下单同一菜品，五项完全相同则合并</view>
          </view>
          <view class="mc-check" :class="{ on: tmpMerge.mergeCrossOrder }">✓</view>
        </view>
        <view class="md-item" :class="{ on: tmpMerge.mergeCombo }" @click="tmpMerge.mergeCombo = !tmpMerge.mergeCombo">
          <view class="mc-ico">📦</view>
          <view class="md-main">
            <view class="md-name">合并套餐子菜和普通菜</view>
            <view class="md-desc">同一菜品既作为套餐子菜又单独售卖，五项完全相同则合并</view>
          </view>
          <view class="mc-check" :class="{ on: tmpMerge.mergeCombo }">✓</view>
        </view>
        <view class="dt-tip">⚠️ 合并条件（五项完全相同）：规格、做法、加料、单品备注、打包。三项开关全关闭时，无论是否相同都不合并，每张卡片数量恒为 1。</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveMerge">✓ 保存（已开启 {{ mergeOnCount }} 项）</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：分批 ======== -->
    <view class="kds-mask" v-if="modal === 'batch'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🖐 分批划菜</view>
        <view class="bt-item" v-for="b in batchList" :key="b.key"
          :class="{ on: tmpBatch === b.key }" @click="tmpBatch = b.key">
          <view class="radio" :class="{ on: tmpBatch === b.key }">●</view>
          <view class="bt-main">
            <view class="bt-name">{{ b.name }}</view>
            <view class="bt-desc">{{ b.desc }}</view>
          </view>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveBatch">✓ 保存</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：自动打印环节 ======== -->
    <view class="kds-mask" v-if="modal === 'autoPrint'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">⚡ 划菜后自动打印</view>
        <view class="ap-item" v-for="s in stageList" :key="s.key" @click="toggleAutoStage(s.key)">
          <view class="mc-ico">{{ s.icon }}</view>
          <view class="md-main">
            <view class="md-name">{{ s.name }}环节出单</view>
            <view class="md-desc">{{ s.desc }}</view>
          </view>
          <view class="switch" :class="{ on: tmpPrint.auto[s.key] }"><view class="dot"></view></view>
        </view>
        <view class="dt-tip">
          <text class="et-ico">ℹ️</text>
          <text>开启后，在对应环节点卡片划菜时自动出单；未开启的环节仍可用卡片下方「🖨 打印」或顶部「批量补打」手动出单。</text>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveAutoPrint">✓ 保存</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：指定打印机 ======== -->
    <view class="kds-mask" v-if="modal === 'printer'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🖨 指定打印机</view>
        <view class="ap-item" @click="tmpPrinter.id = 0">
          <view class="mc-ico">🔄</view>
          <view class="md-main">
            <view class="md-name">自动择优（推荐）</view>
            <view class="md-desc">本店默认网口小票机 → 任意网口设备 → 内置地址</view>
          </view>
          <view class="mc-check" :class="{ on: tmpPrinter.id === 0 }">✓</view>
        </view>
        <view class="ap-item" v-for="p in printers" :key="p.id" @click="tmpPrinter.id = p.id">
          <view class="mc-ico">🖨</view>
          <view class="md-main">
            <view class="md-name">{{ p.name }}{{ p.isDefault ? ' · 默认' : '' }}</view>
            <view class="md-desc">{{ p.type }} · {{ p.connection }} · {{ p.address }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpPrinter.id === p.id }">✓</view>
        </view>
        <view class="empty-hint" v-if="!printers.length">本店未登记可直打的网络打印机，将使用内置地址</view>
        <view class="st-row"><text>打印份数</text>
          <view class="stepper"><text class="st-btn" @click="tmpPrinter.copies = Math.max(1, tmpPrinter.copies - 1)">−</text>
            <text class="st-num">{{ tmpPrinter.copies }}</text>
            <text class="st-btn" @click="tmpPrinter.copies = Math.min(5, tmpPrinter.copies + 1)">+</text></view>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="savePrinter">✓ 保存</button>
        </view>
      </view>
    </view>
    <!-- ======== 弹窗：新增/编辑打印机 ======== -->
    <view class="kds-mask" v-if="modal === 'printerEdit'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">{{ tmpPrinterForm.id ? '✏️ 编辑打印机' : '➕ 新增打印机' }}</view>
        <view class="fm-row"><text class="fm-label">设备名称</text>
          <input class="fm-input" v-model="tmpPrinterForm.name" placeholder="如：热菜档厨打机" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">设备类型</text>
          <view class="seg">
            <text class="seg-i" v-for="t in ['小票机','厨打机','标签机']" :key="t"
              :class="{ on: tmpPrinterForm.type === t }" @click="tmpPrinterForm.type = t">{{ t }}</text>
          </view>
        </view>
        <view class="fm-row"><text class="fm-label">连接方式</text>
          <view class="seg">
            <text class="seg-i" v-for="t in printerConns" :key="t"
              :class="{ on: tmpPrinterForm.connection === t }" @click="onConnChange(t)">{{ t }}</text>
          </view>
        </view>
        <view class="fm-row" v-if="tmpPrinterForm.connection === '网口'">
          <text class="fm-label">IP 地址</text>
          <input class="fm-input" v-model="tmpPrinterForm.address" placeholder="192.168.1.143:9100" placeholder-class="ph" /></view>
        <view class="fm-row" v-else-if="tmpPrinterForm.connection === 'USB'">
          <text class="fm-label">本机打印机</text>
          <input class="fm-input" v-model="tmpPrinterForm.localName" placeholder="与小票机名称一致，如 XP-80C" placeholder-class="ph" /></view>
        <view class="fm-row" v-else>
          <text class="fm-label">蓝牙 MAC</text>
          <input class="fm-input" v-model="tmpPrinterForm.address" placeholder="如 00:11:22:33:44:55" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">纸张规格</text>
          <view class="seg">
            <text class="seg-i" v-for="t in ['58mm','80mm']" :key="t"
              :class="{ on: tmpPrinterForm.paperSpec === t }" @click="tmpPrinterForm.paperSpec = t">{{ t }}</text>
          </view>
        </view>
        <view class="st-row" style="margin-top:6px"><text>启用该设备</text>
          <view class="switch" :class="{ on: tmpPrinterForm.enabled }" @click="tmpPrinterForm.enabled = !tmpPrinterForm.enabled"><view class="dot"></view></view></view>
        <view class="st-row"><text>设为默认打印机</text>
          <view class="switch" :class="{ on: tmpPrinterForm.isDefault }" @click="tmpPrinterForm.isDefault = !tmpPrinterForm.isDefault"><view class="dot"></view></view></view>
        <view class="dt-tip">
          <text class="et-ico">ℹ️</text>
          <text>网口设备由后端直接发送打印数据，需与后端服务器同一局域网；USB 设备由本机打印服务输出。</text>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-danger" v-if="tmpPrinterForm.id" @click="deletePrinter">删除</button>
          <button class="kds-btn kds-btn-primary" @click="savePrinterForm">✓ 保存</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：档口绑定打印机 ======== -->
    <view class="kds-mask" v-if="modal === 'stallEdit'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">{{ tmpStallForm.id ? '✏️ 编辑档口' : '➕ 新增档口' }}</view>
        <view class="fm-row"><text class="fm-label">档口名称</text>
          <input class="fm-input" v-model="tmpStallForm.name" placeholder="如：热菜档" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">档口编号</text>
          <input class="fm-input" v-model="tmpStallForm.code" placeholder="如：A1" placeholder-class="ph" /></view>

        <view class="fm-sec">🖨 绑定打印机</view>
        <view class="bind-item" @click="tmpStallForm.printerId = 0">
          <view class="bi-main">
            <view class="bi-name">不绑定 · 用默认打印机</view>
            <view class="bi-sub">{{ defaultPrinterName }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpStallForm.printerId === 0 }">✓</view>
        </view>
        <view class="bind-item" v-for="p in printerList" :key="p.id"
          :class="{ dis: !p.enabled }" @click="p.enabled && (tmpStallForm.printerId = p.id)">
          <view class="bi-main">
            <view class="bi-name">{{ p.name }}<text class="pr-tag default" v-if="p.isDefault" style="margin-left:6px">默认</text></view>
            <view class="bi-sub">{{ p.type }} · {{ p.connection }} · {{ p.address || p.localName || '未设置地址' }}{{ p.enabled ? '' : '（已停用）' }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpStallForm.printerId === p.id }">✓</view>
        </view>
        <view class="empty-hint" v-if="!printerList.length">本店暂无打印机，请先在上方「打印机管理」新增</view>

        <view class="st-row" style="margin-top:10px"><text>下单后自动出厨房单</text>
          <view class="switch" :class="{ on: tmpStallForm.autoPrint }" @click="tmpStallForm.autoPrint = !tmpStallForm.autoPrint"><view class="dot"></view></view></view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">取消</button>
          <button class="kds-btn kds-btn-primary" @click="saveStallForm">✓ 保存</button>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import api from '@/utils/api.js'
import storage from '@/utils/storage.js'

const MODE_LIST = [
  { key: 'prep', icon: '🍳', name: '配菜', desc: '切菜、清洗、备料环节 · 适用于需要粗加工的菜品' },
  { key: 'cook', icon: '🔥', name: '制作', desc: '煎、炒、烹、炸环节 · 厨师按屏出餐' },
  { key: 'serve', icon: '🍱', name: '传菜', desc: '装盘、打包、送餐到桌 · 含外卖与自取订单' }
]
const BATCH_LIST = [
  { key: 'none', name: '不使用分批划菜', desc: '点卡片即全部数量一起划菜' },
  { key: 'occasional', name: '偶尔使用分批划菜', desc: '点卡片中间 = 全部划菜；点卡片下方 = 改本次划菜数量' },
  { key: 'frequent', name: '频繁使用分批划菜', desc: '点卡片中间和下方，都支持修改本次划菜数量' }
]
const SECTION_TIP = {
  prep: '场景：高峰期多桌重复点同一招牌菜（如清蒸鲈鱼），按相同规格 / 做法 / 加料合并数量，方便批量清洗、切菜、备料。',
  cook: '场景：烧烤等重复点单多的门店，不同桌重复点同一菜品（如羊肉串）概率高，按相同规格 / 做法 / 加料合并数量，方便批量制作、批量出餐。',
  serve: '场景：传菜口按同一目的地（同订单 / 同桌台）聚合菜品，划菜即确认上桌。'
}

export default {
  data() {
    return {
      device: { name: '', modes: [], stalls: [], sources: [], rangeHours: 2, voice: true, voiceConf: {}, returnNotify: true, timeout1: 10, timeout2: 20, sortBy: 'time', prepConf: {}, cookConf: {}, serveConf: {} },
      stalls: [],
      section: 'base',
      sections: [
        { key: 'base', icon: '⚙️', name: '基础设置', sub: '工作模式 · 档口 · 预警' },
        { key: 'prep', icon: '🍳', name: '配菜设置', sub: '合并 · 分批 · 卡片' },
        { key: 'cook', icon: '🔥', name: '制作设置', sub: '合并 · 分批 · 传菜单' },
        { key: 'serve', icon: '🍱', name: '传菜设置', sub: '合并 · 分批 · 直达' }
      ],
      modeList: MODE_LIST,
      batchList: BATCH_LIST,
      modal: null,
      tmpModes: [],
      tmpSel: [],
      tmpVoice: { newOrder: true, addOrder: true, times: 1, volume: 80 },
      tmpReturn: true,
      tmpTimeout: { t1: 10, t2: 20 },
      tmpMerge: { mergeSameOrder: true, mergeCrossOrder: false, mergeCombo: false },
      tmpBatch: 'none',
      tmpPrint: { auto: { prep: true, cook: false, serve: false }, printerId: 0, copies: 1, stallRoute: true },
      tmpPrinter: { id: 0, copies: 1 },
      tmpPrinterForm: { id: 0, name: '', type: '小票机', connection: '网口', address: '', localName: '', paperSpec: '80mm', enabled: true, isDefault: false },
      tmpStallForm: { id: 0, name: '', code: '', printerId: 0, autoPrint: true },
      printerList: [],
      stallList: [],
      printers: [],
      printerConns: ['USB', '网口', '蓝牙'],
      stageList: [
        { key: 'prep', icon: '🍳', name: '配菜', desc: '划菜进入「待制作」时出单' },
        { key: 'cook', icon: '🔥', name: '制作', desc: '划菜进入「待传菜」时出单' },
        { key: 'serve', icon: '🍱', name: '传菜', desc: '划菜完成时出单' }
      ]
    }
  },
  computed: {
    modes() { return this.device.modes || [] },
    deviceName() { return this.device.name || '' },
    sectionName() {
      const s = this.sections.find((x) => x.key === this.section)
      return s ? s.name : ''
    },
    sceneTip() { return SECTION_TIP[this.section] || '' },
    conf() {
      const key = this.section + 'Conf'
      return (this.device && this.device[key]) || {}
    },
    batchLabel() {
      const b = this.conf.batch || 'none'
      return BATCH_LIST.find((x) => x.key === b).name
    },
    stallNames() {
      return (this.device.stalls || []).map((id) => {
        const s = this.stalls.find((x) => String(x.id) === String(id))
        return s ? s.name : id
      })
    },
    selOptions() {
      if (this.modal === 'stalls') return this.stalls.map((s) => ({ key: String(s.id), name: s.name }))
      if (this.modal === 'sources') {
        return ['堂食扫码', '收银机', '外卖', '自取', '点餐宝'].map((s) => ({ key: s, name: s }))
      }
      // noMerge：取本店菜品名
      return (this._productNames || []).map((n) => ({ key: n, name: n }))
    },
    mergeOnCount() {
      return (this.tmpMerge.mergeSameOrder ? 1 : 0) + (this.tmpMerge.mergeCrossOrder ? 1 : 0) + (this.tmpMerge.mergeCombo ? 1 : 0)
    },
    /** KDS 打印配置（后端缺省已补全） */
    printConf() {
      const p = (this.device && this.device.printConf) || {}
      return {
        auto: Object.assign({ prep: true, cook: false, serve: false }, p.auto || {}),
        printerId: p.printerId || 0,
        copies: p.copies || 1,
        stallRoute: p.stallRoute !== false
      }
    },
    autoPrintOn() {
      const a = this.printConf.auto
      return !!(a.prep || a.cook || a.serve)
    },
    autoPrintDesc() {
      const a = this.printConf.auto
      const names = this.stageList.filter((s) => a[s.key]).map((s) => s.name)
      return names.length ? names.join(' / ') : '无'
    },
    printerLabel() {
      const id = this.printConf.printerId
      if (!id) return '自动择优（默认网络小票机）'
      const p = this.printers.find((x) => x.id === id)
      return p ? (p.name + ' · ' + p.address) : '已停用或不可用（ID ' + id + '）'
    },
    /** 全量打印机里找默认那台的名字（档口未绑定时的回落目标） */
    defaultPrinterName() {
      const d = this.printerList.find((x) => x.isDefault && x.enabled)
      if (d) return '默认：' + d.name + ' · ' + (d.address || d.localName || '未设置地址')
      const n = this.printerList.find((x) => x.enabled && x.address)
      if (n) return '未设默认，将用：' + n.name
      return '暂无可用打印机，请先新增'
    }
  },
  async onLoad() {
    const d = storage.device.get()
    if (!d) { uni.reLaunch({ url: '/pages/login/login' }); return }
    this.device = d
    try {
      const res = await api.deviceGet()
      this.device = res.device
      this.stalls = res.stalls || []
      this.printers = res.printers || []
      storage.device.set(res.device)
      this.loadProducts()
      this.loadPrinters()
      this.loadStalls()
    } catch (e) { /* ignore */ }
  },
  methods: {
    goBack() {
      // H5 刷新后页面栈只剩当前页，navigateBack 静默无效且 fail 不触发 → 先查栈深度
      if (getCurrentPages().length > 1) {
        uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/work/work' }) })
      } else {
        uni.reLaunch({ url: '/pages/work/work' })
      }
    },
    /** 退出登录 */
    logout() {
      uni.showModal({
        title: '退出登录',
        content: '退出后本机需重新输入账号密码登录，确定退出吗？',
        confirmText: '退出',
        cancelText: '取消',
        success: (r) => {
          if (!r.confirm) return
          try {
            uni.removeStorageSync('kds_token')
            uni.removeStorageSync('kds_device')
            uni.removeStorageSync('kds_user')
            uni.removeStorageSync('kds_shop')
          } catch (e) { /* ignore */ }
          uni.reLaunch({ url: '/pages/login/login' })
        }
      })
    },
    modeName(k) { const m = MODE_LIST.find((x) => x.key === k); return m ? m.name : k },
    async loadProducts() {
      try {
        const res = await api.goodsNames()
        this._productNames = res.names || []
      } catch (e) {
        this._productNames = []
      }
    },

    openModal(kind) {
      this.modal = kind
      if (kind === 'modes') this.tmpModes = (this.device.modes || []).slice()
      if (kind === 'stalls') this.tmpSel = (this.device.stalls || []).map(String)
      if (kind === 'sources') this.tmpSel = (this.device.sources || []).slice()
      if (kind === 'noMerge') this.tmpSel = ((this.conf && this.conf.noMergeList) || []).slice()
      if (kind === 'voice') this.tmpVoice = Object.assign({ newOrder: true, addOrder: true, times: 1, volume: 80 }, this.device.voiceConf || {})
      if (kind === 'return') this.tmpReturn = this.device.returnNotify !== false
      if (kind === 'timeout') this.tmpTimeout = { t1: this.device.timeout1 || 10, t2: this.device.timeout2 || 20 }
      if (kind === 'merge') this.tmpMerge = {
        mergeSameOrder: (this.conf && this.conf.mergeSameOrder) !== false,
        mergeCrossOrder: !!(this.conf && this.conf.mergeCrossOrder),
        mergeCombo: !!(this.conf && this.conf.mergeCombo)
      }
      if (kind === 'batch') this.tmpBatch = (this.conf && this.conf.batch) || 'none'
      if (kind === 'autoPrint') this.tmpPrint = JSON.parse(JSON.stringify(this.printConf))
      if (kind === 'printer') this.tmpPrinter = { id: this.printConf.printerId, copies: this.printConf.copies }
    },
    toggleTmp(k) {
      const i = this.tmpModes.indexOf(k)
      if (i >= 0) this.tmpModes.splice(i, 1)
      else this.tmpModes.push(k)
    },
    toggleSel(k) {
      const i = this.tmpSel.indexOf(k)
      if (i >= 0) this.tmpSel.splice(i, 1)
      else this.tmpSel.push(k)
    },
    applyDevice(d) {
      this.device = d
      storage.device.set(d)
    },
    async patchSave(patch) {
      const res = await api.deviceSave(patch)
      this.applyDevice(res.device)
      this.modal = null
      uni.showToast({ title: '设置已保存', icon: 'none' })
    },

    async saveModes() {
      if (!this.tmpModes.length) { uni.showToast({ title: '至少选择一项', icon: 'none' }); return }
      const order = ['prep', 'cook', 'serve']
      await this.patchSave({ modes: order.filter((k) => this.tmpModes.indexOf(k) >= 0) })
    },
    async saveSel() {
      if (this.modal === 'stalls') await this.patchSave({ stalls: this.tmpSel.map((x) => parseInt(x) || x) })
      else if (this.modal === 'sources') await this.patchSave({ sources: this.tmpSel })
      else {
        const confKey = this.section + 'Conf'
        await this.patchSave({ [confKey]: Object.assign({}, this.conf, { noMergeList: this.tmpSel }) })
      }
    },
    async saveVoice() { await this.patchSave({ voice: this.tmpVoice.newOrder || this.tmpVoice.addOrder, voiceConf: this.tmpVoice }) },
    async saveReturn() { await this.patchSave({ returnNotify: this.tmpReturn }) },
    async saveTimeout() {
      if (this.tmpTimeout.t2 < this.tmpTimeout.t1) {
        uni.showToast({ title: '二级超时应不小于一级超时', icon: 'none' })
        return
      }
      await this.patchSave({ timeout1: this.tmpTimeout.t1, timeout2: this.tmpTimeout.t2 })
    },
    async saveMerge() {
      const confKey = this.section + 'Conf'
      await this.patchSave({ [confKey]: Object.assign({}, this.conf, this.tmpMerge) })
    },
    async saveBatch() {
      const confKey = this.section + 'Conf'
      await this.patchSave({ [confKey]: Object.assign({}, this.conf, { batch: this.tmpBatch }) })
    },
    async savePrint() {
      const confKey = this.section + 'Conf'
      await this.patchSave({ [confKey]: Object.assign({}, this.conf, this.tmpPrint) })
    },

    // ==================== KDS 打印设置 ====================
    toggleAutoStage(k) {
      const auto = Object.assign({}, this.tmpPrint.auto)
      auto[k] = !auto[k]
      this.tmpPrint = Object.assign({}, this.tmpPrint, { auto })
    },
    async saveAutoPrint() {
      await this.patchSave({ printConf: this.tmpPrint })
    },
    async savePrinter() {
      await this.patchSave({
        printConf: Object.assign({}, this.printConf, { printerId: this.tmpPrinter.id, copies: this.tmpPrinter.copies })
      })
    },
    async toggleStallRoute() {
      await this.patchSave({ printConf: Object.assign({}, this.printConf, { stallRoute: !this.printConf.stallRoute }) })
    },
    /** 打印测试页：拉取一张待处理票行，以预览模式验证链路 */
    async testPrint() {
      uni.showLoading({ title: '发送中…' })
      try {
        const poll = await api.poll()
        const row = (poll.tickets || []).find((t) => t.state !== 'done')
        if (!row) {
          uni.hideLoading()
          uni.showToast({ title: '暂无待处理菜品，无法测试', icon: 'none', duration: 2400 })
          return
        }
        const res = await api.print([{ id: row.id }], {
          stage: 'prep',
          printerId: this.printConf.printerId,
          copies: 1
        })
        uni.hideLoading()
        const printer = (res.printer && res.printer.name) || '打印机'
        if (res.success > 0) {
          uni.showToast({ title: '测试页已发往 ' + printer, icon: 'none', duration: 2600 })
        } else {
          const f = (res.results || [])[0] || {}
          uni.showModal({ title: '打印失败', content: f.error || '未知错误（请检查打印机是否开机、与后端同一网段）', showCancel: false })
        }
      } catch (e) {
        uni.hideLoading()
        uni.showModal({ title: '打印失败', content: (e && e.message) || '请求异常', showCancel: false })
      }
    },
    // ==================== 打印机管理 ====================
    /** 从接口返回里取打印机数组（request 层已解包到 data，兼容多形态） */
    takeList(res) {
      if (Array.isArray(res)) return res
      if (res && Array.isArray(res.list)) return res.list
      return null
    },
    /** 加载本店打印机（detect=true 时先做一次连通性检测） */
    async loadPrinters(detect) {
      try {
        if (detect) {
          uni.showLoading({ title: '检测中…' })
          const r = await api.printerDetect()
          const l = this.takeList(r)
          if (l) this.printerList = l
          uni.hideLoading()
        }
        const res = await api.printerList()
        const list = this.takeList(res)
        if (list) this.printerList = list
      } catch (e) {
        uni.hideLoading()
      }
    },
    editPrinter(p) {
      this.tmpPrinterForm = p
        ? {
            id: p.id, name: p.name, type: p.type, connection: p.connection,
            address: p.address || '', localName: p.localName || '',
            paperSpec: p.paperSpec || '80mm', enabled: p.enabled !== false, isDefault: !!p.isDefault
          }
        : { id: 0, name: '', type: '小票机', connection: '网口', address: '', localName: '', paperSpec: '80mm', enabled: true, isDefault: false }
      this.modal = 'printerEdit'
    },
    onConnChange(t) {
      this.tmpPrinterForm.connection = t
      if (t !== '网口') this.tmpPrinterForm.address = ''
      if (t === '网口') this.tmpPrinterForm.localName = ''
    },
    async savePrinterForm() {
      const f = this.tmpPrinterForm
      if (!String(f.name).trim()) { uni.showToast({ title: '请填写设备名称', icon: 'none' }); return }
      if (f.connection === '网口' && !String(f.address).trim()) {
        uni.showToast({ title: '网口设备请填写 IP 地址', icon: 'none' }); return
      }
      if (f.connection === 'USB' && !String(f.localName).trim()) {
        uni.showToast({ title: 'USB 设备请填写本机打印机名', icon: 'none' }); return
      }
      try {
        const res = await api.printerSave({
          id: f.id || 0, name: f.name.trim(), type: f.type, connection: f.connection,
          address: f.address.trim(), localName: f.localName.trim(),
          paperSpec: f.paperSpec, enabled: !!f.enabled, isDefault: !!f.isDefault
        })
        const list = this.takeList(res)
        if (list) this.printerList = list
        else await this.loadPrinters()
        this.modal = null
        uni.showToast({ title: '已保存', icon: 'none' })
      } catch (e) { /* toast 已弹 */ }
    },
    async deletePrinter() {
      const self = this
      uni.showModal({
        title: '删除打印机',
        content: '确定删除「' + this.tmpPrinterForm.name + '」？已绑定该打印机的档口会回到「默认打印机」。',
        confirmText: '删除',
        success: async (r) => {
          if (!r.confirm) return
          try {
            const res = await api.printerDelete(self.tmpPrinterForm.id)
            const list = self.takeList(res)
            if (list) self.printerList = list
            else await self.loadPrinters()
            self.modal = null
            await self.loadStalls()
            uni.showToast({ title: '已删除', icon: 'none' })
          } catch (e) { /* ignore */ }
        }
      })
    },
    async togglePrinter(p) {
      try {
        const res = await api.printerToggle(p.id, !p.enabled)
        const list = this.takeList(res)
        if (list) this.printerList = list
        else await this.loadPrinters()
        uni.showToast({ title: p.enabled ? '已停用' : '已启用', icon: 'none' })
      } catch (e) { /* ignore */ }
    },
    async setDefaultPrinter(p) {
      try {
        const res = await api.printerSetDefault(p.id)
        const list = this.takeList(res)
        if (list) this.printerList = list
        else await this.loadPrinters()
        uni.showToast({ title: '已设为默认', icon: 'none' })
      } catch (e) { /* ignore */ }
    },
    async testPrinter(p) {
      uni.showLoading({ title: '发送中…' })
      try {
        const res = await api.printerTest(p.id)
        uni.hideLoading()
        if (res && res.success === false) {
          uni.showModal({ title: '打印失败', content: (res.message || '打印机无响应'), showCancel: false })
        } else {
          uni.showToast({ title: (res && res.message) || '测试页已发送', icon: 'none', duration: 2600 })
        }
      } catch (e) {
        uni.hideLoading()
        uni.showModal({ title: '打印失败', content: (e && e.message) || '请求异常', showCancel: false })
      }
    },

    // ==================== 档口管理 ====================
    async loadStalls() {
      try {
        const res = await api.stallList()
        const list = this.takeList(res)
        if (list) this.stallList = list
      } catch (e) { /* ignore */ }
    },
    editStall(s) {
      this.tmpStallForm = s
        ? { id: s.id, name: s.name, code: s.code, printerId: s.printerId || 0, autoPrint: s.autoPrint !== false }
        : { id: 0, name: '', code: '', printerId: 0, autoPrint: true }
      this.modal = 'stallEdit'
    },
    async saveStallForm() {
      const f = this.tmpStallForm
      if (!String(f.name).trim()) { uni.showToast({ title: '请填写档口名称', icon: 'none' }); return }
      try {
        const res = await api.stallSave({
          id: f.id || 0, name: f.name.trim(), code: String(f.code).trim(),
          printerId: f.printerId || 0, autoPrint: !!f.autoPrint,
          operatorNo: (storage.user.get() && storage.user.get().phone) || ''
        })
        const list = this.takeList(res)
        if (list) this.stallList = list
        else await this.loadStalls()
        this.modal = null
        uni.showToast({ title: '已保存', icon: 'none' })
      } catch (e) { /* toast 已弹 */ }
    },
    async toggleStallAuto(s) {
      try {
        const res = await api.stallAuto(s.id, !s.autoPrint)
        const list = this.takeList(res)
        if (list) this.stallList = list
        else await this.loadStalls()
        uni.showToast({ title: s.autoPrint ? '已关闭该档口出单' : '已开启该档口出单', icon: 'none' })
      } catch (e) { /* ignore */ }
    },

    async toggleServeDirect() {
      const confKey = this.section + 'Conf'
      await this.patchSave({ [confKey]: Object.assign({}, this.conf, { drinkDirect: !(this.conf && this.conf.drinkDirect) }) })
    },
    editName() {
      const self = this
      uni.showModal({
        title: 'KDS 名称',
        editable: true,
        placeholderText: '如：热菜档口屏 01',
        content: this.device.name,
        success: async (r) => {
          if (r.confirm && r.content) {
            try { await self.patchSave({ name: r.content.trim() }) } catch (e) { /* ignore */ }
          }
        }
      })
    },
    editRange() {
      const self = this
      const opts = ['最近 1 小时', '最近 2 小时', '最近 4 小时', '最近 8 小时']
      uni.showActionSheet({
        itemList: opts,
        success: async (r) => {
          const hours = [1, 2, 4, 8][r.tapIndex]
          try { await self.patchSave({ rangeHours: hours }) } catch (e) { /* ignore */ }
        }
      })
    }
  }
}
</script>

<style scoped>
.set-page { width: 100vw; height: 100vh; background: #F4F6FA; display: flex; flex-direction: column; overflow: hidden; }
.topbar {
  height: 54px; background: #0B1220; color: #fff; flex: none;
  display: flex; align-items: center; padding: 0 16px; gap: 12px;
}
.nav-back { font-size: 24px; color: #C6CFE2; padding: 0 6px; }
.tb-title { flex: 1; font-size: 17px; font-weight: 800; }
.tb-sub { font-size: 14px; font-weight: 500; color: #9CA9C4; margin-left: 6px; }
.tb-right { display: flex; align-items: center; gap: 12px; font-size: 13px; }
.tb-dev { color: #C6CFE2; }
.tb-gear { font-size: 18px; color: #C6CFE2; }
.tb-exit {
  font-size: 13px; color: #FCA5A5; padding: 6px 12px;
  border: 1px solid #4B2A2A; border-radius: 8px; background: #2A1618;
}
.tb-exit:active { background: #3D1F22; }
.layout { flex: 1; display: flex; overflow: hidden; }
.side { width: 230px; flex: none; padding: 14px; display: flex; flex-direction: column; gap: 8px; }
.side-item {
  background: #fff; border-radius: 12px; padding: 13px 14px;
  display: flex; align-items: center; gap: 11px; border: 2px solid transparent;
}
.side-item.on { background: #EFF4FF; border-color: #2563EB; }
.si-ico { font-size: 18px; flex: none; }
.si-name { font-size: 14.5px; font-weight: 700; color: #111827; }
.side-item.on .si-name { color: #2563EB; }
.si-sub { font-size: 11.5px; color: #9CA3AF; margin-top: 2px; }
.side-tip {
  margin-top: 10px; background: #FEF7E0; border-radius: 10px; padding: 11px 12px;
  font-size: 11.5px; color: #92700B; line-height: 1.6;
}
.content { flex: 1; overflow: hidden; padding: 14px 18px 0; }
.sec-label { font-size: 13px; color: #6B7280; margin: 12px 2px 8px; }
.c-card { background: #fff; border-radius: 13px; overflow: hidden; }
.row-card { display: flex; align-items: center; padding: 14px 16px; border-bottom: 1px solid #F3F4F6; }
.row-card:last-child { border-bottom: none; }
.row-main { flex: 1; }
.row-title { font-size: 14.5px; color: #111827; font-weight: 600; }
.row-sub { font-size: 12px; color: #9CA3AF; margin-top: 4px; }
.row-sub.r { text-align: right; margin-top: 3px; }
.row-title-row { display: flex; align-items: center; justify-content: space-between; gap: 14px; }
.row-right { display: flex; align-items: center; gap: 7px; flex: none; flex-wrap: wrap; justify-content: flex-end; max-width: 55%; }
.row-val { font-size: 14px; color: #111827; font-weight: 600; }
.row-val.warn { color: #F59E0B; }.row-val.danger { color: #EF4444; }
.row-col { text-align: right; }
.mini-tag { background: #EFF4FF; color: #2563EB; border-radius: 6px; padding: 3px 9px; font-size: 12px; }
.arrow { color: #C4CBD6; font-size: 17px; }
.switch { width: 40px; height: 22px; border-radius: 11px; background: #D1D5DB; position: relative; flex: none; }
.switch.on { background: #2563EB; }
.switch .dot { position: absolute; top: 2px; left: 2px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: left 0.2s; }
.switch.on .dot { left: 20px; }
.scene-tip { background: #EFF4FF; border-radius: 11px; padding: 11px 14px; display: flex; gap: 9px; font-size: 12.5px; color: #3B5CA8; line-height: 1.65; }
.merge-note { padding: 11px 16px; background: #FEF7E0; font-size: 12px; color: #92700B; line-height: 1.7; }
.strong { font-weight: 800; }
.radio { color: #D1D5DB; font-size: 15px; }
.radio.on { color: #2563EB; }

/* 弹窗 */
.md-item {
  display: flex; align-items: flex-start; gap: 12px; padding: 13px 14px;
  border: 2px solid #E5E7EB; border-radius: 12px; margin-bottom: 10px;
}
.md-item.on { border-color: #2563EB; background: #F5F8FF; }
.mc-ico { width: 38px; height: 38px; border-radius: 10px; background: #EFF4FF; display: flex; align-items: center; justify-content: center; font-size: 17px; flex: none; }
/* 打印设置弹窗行 */
.ap-item {
  display: flex; align-items: center; gap: 12px; padding: 12px 14px;
  border: 2px solid #E5E7EB; border-radius: 12px; margin-bottom: 10px;
}
.ap-item .md-main { flex: 1; }
.row-val.off { color: #9CA3AF; font-weight: 500; }
.empty-hint { padding: 14px; text-align: center; color: #9CA3AF; font-size: 13px; }

/* ---------- 打印机管理 / 档口管理 ---------- */
.sec-refresh {
  float: right; font-size: 12px; font-weight: 600; color: #2563EB;
  background: #EFF4FF; border-radius: 7px; padding: 3px 10px;
}
.printer-row, .stall-row {
  display: flex; align-items: center; gap: 12px;
  padding: 12px 16px; border-bottom: 1px solid #F1F4F9;
}
.printer-row:last-child, .stall-row:last-child { border-bottom: none; }
.printer-row:active, .stall-row:active { background: #F8FAFD; }
.pr-icon {
  width: 38px; height: 38px; border-radius: 10px; background: #EFF4FF;
  display: flex; align-items: center; justify-content: center; font-size: 18px; flex: none;
}
.pr-icon.off { background: #F3F4F6; opacity: 0.6; }
.pr-main { flex: 1; min-width: 0; }
.pr-title { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.pr-name { font-size: 14.5px; font-weight: 700; color: #111827; }
.pr-tag { font-size: 10.5px; border-radius: 5px; padding: 2px 6px; font-weight: 700; flex: none; }
.pr-tag.default { background: #EFF4FF; color: #2563EB; }
.pr-tag.online { background: #ECFDF5; color: #047857; }
.pr-tag.offline { background: #FDECEC; color: #DC2626; }
.pr-tag.stop, .pr-tag.none { background: #F3F4F6; color: #6B7280; }
.pr-sub { font-size: 12px; color: #6B7280; margin-top: 3px; word-break: break-all; }
.pr-sub.dim { color: #9CA3AF; font-size: 11.5px; }
.pr-ops { display: flex; gap: 6px; flex: none; }
.pr-btn {
  font-size: 12px; font-weight: 600; color: #2563EB; background: #F1F5FD;
  border-radius: 7px; padding: 6px 10px;
}
.pr-btn:active { background: #E2EBFB; }
.pr-btn.danger { color: #DC2626; background: #FDECEC; }
.add-row {
  padding: 13px; text-align: center; font-size: 13.5px; font-weight: 700; color: #2563EB;
  border-top: 1px solid #F1F4F9;
}
.add-row:active { background: #F5F8FF; }
.sr-head { display: flex; align-items: center; gap: 8px; }
.sr-name { font-size: 14.5px; font-weight: 700; color: #111827; }
.sr-code { font-size: 11.5px; color: #6B7280; background: #F3F4F6; border-radius: 5px; padding: 2px 7px; }
.sr-head .switch { margin-left: auto; }
.sr-printer {
  display: flex; align-items: center; gap: 7px; margin-top: 7px;
  background: #F8FAFC; border-radius: 9px; padding: 8px 11px; font-size: 12.5px; color: #374151;
}
.sr-printer.warn { background: #FEF7E0; color: #92700B; }
.srp-txt { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.srp-edit { color: #2563EB; font-weight: 600; flex: none; }
.switch.small { width: 34px; height: 19px; border-radius: 10px; }
.switch.small .dot { width: 15px; height: 15px; }
.switch.small.on .dot { left: 17px; }

/* ---------- 表单弹窗 ---------- */
.fm-row { display: flex; align-items: center; gap: 12px; margin-bottom: 11px; }
.fm-label { width: 84px; flex: none; font-size: 13px; color: #6B7280; }
.fm-input {
  flex: 1; height: 40px; background: #F8FAFC; border: 1px solid #E9EDF3;
  border-radius: 9px; padding: 0 12px; font-size: 14px; color: #111827;
}
.fm-sec { font-size: 12.5px; font-weight: 700; color: #6B7280; margin: 14px 0 9px; }
.seg { display: flex; gap: 8px; flex: 1; }
.seg-i {
  padding: 8px 15px; border-radius: 9px; font-size: 13px; color: #4B5563;
  background: #F3F4F7; font-weight: 600;
}
.seg-i.on { background: #2563EB; color: #fff; }
.bind-item {
  display: flex; align-items: center; gap: 12px; padding: 11px 13px;
  border: 2px solid #E5E7EB; border-radius: 11px; margin-bottom: 8px;
}
.bind-item.dis { opacity: 0.45; }
.bi-main { flex: 1; min-width: 0; }
.bi-name { font-size: 14px; font-weight: 700; color: #111827; }
.bi-sub { font-size: 12px; color: #6B7280; margin-top: 3px; word-break: break-all; }
.md-main { flex: 1; }
.md-name { font-size: 14.5px; font-weight: 700; color: #111827; }
.md-desc { margin-top: 4px; font-size: 12px; color: #6B7280; line-height: 1.55; }
.mc-check { width: 21px; height: 21px; border-radius: 50%; border: 2px solid #D1D5DB; color: transparent; font-size: 12px; display: flex; align-items: center; justify-content: center; flex: none; margin-top: 8px; }
.mc-check.on { background: #2563EB; border-color: #2563EB; color: #fff; }
.sel-list { display: flex; flex-direction: column; gap: 8px; }
.sel-item {
  display: flex; align-items: center; justify-content: space-between;
  border: 2px solid #E5E7EB; border-radius: 11px; padding: 11px 14px; font-size: 14px; color: #111827;
}
.sel-item.on { border-color: #2563EB; background: #F5F8FF; color: #2563EB; font-weight: 700; }
.sel-check { color: transparent; font-size: 13px; }
.sel-check.on { color: #2563EB; }
.st-row { display: flex; align-items: center; justify-content: space-between; padding: 11px 0; font-size: 14px; color: #111827; border-bottom: 1px solid #F3F4F6; }
.st-row:last-of-type { border-bottom: none; }
.stepper { display: flex; align-items: center; gap: 10px; }
.st-btn { width: 30px; height: 30px; border-radius: 8px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 16px; color: #374151; }
.st-num { font-size: 16px; font-weight: 800; min-width: 26px; text-align: center; }
.st-slider { width: 200px; }
.t1-preview { display: flex; gap: 10px; margin-bottom: 10px; }
.t1-preview .p1 { flex: 1; background: #FEFBEA; color: #B45309; border-radius: 10px; padding: 12px; text-align: center; font-size: 13px; font-weight: 700; }
.t1-preview .p2 { flex: 1; background: #FEF1F1; color: #B91C1C; border-radius: 10px; padding: 12px; text-align: center; font-size: 13px; font-weight: 700; }
.bt-item {
  display: flex; align-items: center; gap: 12px; border: 2px solid #E5E7EB;
  border-radius: 12px; padding: 13px 14px; margin-bottom: 10px;
}
.bt-item.on { border-color: #2563EB; background: #F5F8FF; }
.bt-main { flex: 1; }
.bt-name { font-size: 14.5px; font-weight: 700; color: #111827; }
.bt-item.on .bt-name { color: #2563EB; }
.bt-desc { margin-top: 4px; font-size: 12px; color: #6B7280; }
.print-preview { margin-top: 12px; background: #F8FAFC; border: 1px dashed #D1D5DB; border-radius: 11px; padding: 12px 14px; }
.pp-title { font-size: 13px; font-weight: 800; color: #111827; margin-bottom: 6px; }
.pp-line { font-size: 12px; color: #4B5563; line-height: 1.9; }
</style>
