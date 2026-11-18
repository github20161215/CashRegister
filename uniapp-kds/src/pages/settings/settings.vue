<template>
  <view class="set-page">
    <!-- 顶部栏 -->
    <view class="topbar">
      <text class="nav-back" @click="goBack">‹</text>
      <view class="tb-title">{{ $t('kds.settings.title') }}<text class="tb-sub" v-if="section !== 'base'"> · {{ sectionName }}</text></view>
      <view class="tb-right">
        <text class="tb-dev">{{ deviceName }}</text>
        <text class="tb-gear">⚙</text>
        <text class="tb-exit" @click="logout">⏻ {{ $t('kds.settings.exit') }}</text>
      </view>
    </view>

    <view class="layout">
      <!-- 左侧栏 -->
      <view class="side">
        <view class="side-item" v-for="s in sections" :key="s.key"
          :class="{ on: section === s.key }" @click="section = s.key">
          <text class="si-ico">{{ s.icon }}</text>
          <view class="si-main">
            <view class="si-name">{{ $t('kds.settings.' + s.nameKey) }}</view>
            <view class="si-sub">{{ $t('kds.settings.' + s.subKey) }}</view>
          </view>
        </view>
        <view class="side-tip" v-if="modes.length < 3">
          <text>{{ $t('kds.settings.sectionModeTip') }}</text>
        </view>
      </view>

      <!-- 右侧内容 -->
      <scroll-view class="content" scroll-y>
        <!-- ============ 基础设置 ============ -->
        <template v-if="section === 'base'">
          <view class="sec-label">⊞ {{ $t('kds.settings.workModeSection') }}</view>
          <view class="c-card row-card" @click="openModal('modes')">
            <view class="row-main">
              <view class="row-title">🗒 {{ $t('kds.settings.workMode') }}</view>
            </view>
            <view class="row-right">
              <text class="mini-tag" v-for="m in modes" :key="m">{{ modeName(m) }}</text>
              <text class="arrow">›</text>
            </view>
          </view>

          <view class="sec-label">🖥 {{ $t('kds.settings.deviceScope') }}</view>
          <view class="c-card">
            <view class="row-card" @click="editName">
              <view class="row-main"><view class="row-title">🗒 {{ $t('kds.settings.kdsName') }}</view></view>
              <view class="row-right"><text class="row-val">{{ device.name }}</text><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="openModal('stalls')">
              <view class="row-main"><view class="row-title">🍳 {{ $t('kds.settings.linkedStalls') }}</view></view>
              <view class="row-right">
                <text class="mini-tag" v-if="!stallNames.length">{{ $t('kds.settings.allStalls') }}</text>
                <text class="mini-tag" v-for="s in stallNames" :key="s">{{ s }}</text>
                <text class="arrow">›</text>
              </view>
            </view>
            <view class="row-card" @click="openModal('sources')">
              <view class="row-main"><view class="row-title">🧾 {{ $t('kds.settings.orderSource') }}</view>
                <view class="row-sub">{{ $t('kds.settings.orderSourceHelp') }}</view>
              </view>
              <view class="row-right">
                <text class="mini-tag" v-for="s in device.sources" :key="s">{{ s }}</text>
                <text class="arrow">›</text>
              </view>
            </view>
            <view class="row-card" @click="editRange">
              <view class="row-main"><view class="row-title">🕐 {{ $t('kds.settings.displayRange') }}</view></view>
              <view class="row-right">
                <view class="row-col"><view class="row-val">{{ $t('kds.settings.recentHours', { hours: device.rangeHours }) }}</view>
                  <view class="row-sub r">{{ $t('kds.settings.displayRangeHelp') }}</view></view>
                <text class="arrow">›</text>
              </view>
            </view>
          </view>

          <view class="sec-label">🔔 {{ $t('kds.settings.notifications') }}</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('voice')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🔊 {{ $t('kds.settings.voiceReminder') }}</text>
                  <view class="switch" :class="{ on: device.voice }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ $t('kds.settings.voiceReminderHelp') }}</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('return')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🔔 {{ $t('kds.settings.returnNotice') }}</text>
                  <view class="switch" :class="{ on: device.returnNotify }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ $t('kds.settings.returnNoticeHelp') }}</view>
              </view>
            </view>
          </view>

          <view class="sec-label">⏱ {{ $t('kds.settings.timeoutAlerts') }}</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('timeout')">
              <view class="row-main"><view class="row-title">⏱ {{ $t('kds.settings.timeout1') }}</view></view>
              <view class="row-right"><text class="row-val warn">{{ $t('kds.settings.minuteValue', { count: device.timeout1 }) }}</text><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="openModal('timeout')">
              <view class="row-main"><view class="row-title">⏱ {{ $t('kds.settings.timeout2') }}</view></view>
              <view class="row-right"><text class="row-val danger">{{ $t('kds.settings.minuteValue', { count: device.timeout2 }) }}</text><text class="arrow">›</text></view>
            </view>
          </view>
        </template>

        <!-- ============ 配菜 / 制作 / 传菜 ============ -->
        <template v-if="section !== 'base'">
          <view class="scene-tip">
            <text class="et-ico">⚠️</text>
            <text>{{ sceneTip }}</text>
          </view>

          <view class="sec-label">＋ {{ $t('kds.settings.mergeSection') }}</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('merge')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">{{ $t('kds.settings.sameOrderMerge') }}</text>
                  <view class="switch" :class="{ on: conf.mergeSameOrder !== false }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ $t('kds.settings.sameOrderMergeHelp') }}</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('merge')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">▦ {{ $t('kds.settings.crossOrderMerge') }}</text>
                  <view class="switch" :class="{ on: conf.mergeCrossOrder }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ $t('kds.settings.crossOrderMergeHelp') }}</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('merge')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">📦 {{ $t('kds.settings.comboMerge') }}</text>
                  <view class="switch" :class="{ on: conf.mergeCombo }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ $t('kds.settings.comboMergeHelp') }}</view>
              </view>
            </view>
            <view class="merge-note">{{ $t('kds.settings.mergeConditionBefore') }}<text class="strong">{{ $t('kds.settings.fiveIdentical') }}</text>{{ $t('kds.settings.mergeConditionAfter') }}</view>
          </view>

          <view class="sec-label">☰ {{ $t('kds.settings.exceptionsSection') }}</view>
          <view class="c-card">
            <view class="row-card" @click="openModal('noMerge')">
              <view class="row-main"><view class="row-title">📄 {{ $t('kds.settings.excludeMerge') }}</view>
                <view class="row-sub">{{ $t('kds.settings.excludeMergeHelp') }}</view>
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

          <view class="sec-label" v-if="section === 'cook'">🖨 {{ $t('kds.settings.printSettings') }}</view>
          <view class="c-card" v-if="section === 'cook'">
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">⚡ {{ $t('kds.settings.autoPrint') }}</text>
                  <view class="switch" :class="{ on: autoPrintOn }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ $t('kds.settings.enabledStages', { stages: autoPrintOn ? autoPrintDesc : $t('kds.settings.allManual') }) }}</view>
              </view>
            </view>
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main"><view class="row-title">🍳 {{ $t('kds.settings.prepPrint') }}</view>
                <view class="row-sub">{{ $t('kds.settings.prepPrintHelp') }}</view>
              </view>
              <view class="row-right"><text class="row-val" :class="{ off: !printConf.auto.prep }">{{ printConf.auto.prep ? $t('kds.settings.on') : $t('kds.settings.off') }}</text></view>
            </view>
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main"><view class="row-title">🔥 {{ $t('kds.settings.cookPrint') }}</view>
                <view class="row-sub">{{ $t('kds.settings.cookPrintHelp') }}</view>
              </view>
              <view class="row-right"><text class="row-val" :class="{ off: !printConf.auto.cook }">{{ printConf.auto.cook ? $t('kds.settings.on') : $t('kds.settings.off') }}</text></view>
            </view>
            <view class="row-card" @click="openModal('autoPrint')">
              <view class="row-main"><view class="row-title">🍱 {{ $t('kds.settings.servePrint') }}</view>
                <view class="row-sub">{{ $t('kds.settings.servePrintHelp') }}</view>
              </view>
              <view class="row-right"><text class="row-val" :class="{ off: !printConf.auto.serve }">{{ printConf.auto.serve ? $t('kds.settings.on') : $t('kds.settings.off') }}</text></view>
            </view>
          </view>

          <view class="c-card" v-if="section === 'cook'">
            <view class="row-card" @click="openModal('printer')">
              <view class="row-main"><view class="row-title">🖨 {{ $t('kds.settings.selectedPrinter') }}</view>
                <view class="row-sub">{{ printerLabel }}</view>
              </view>
              <view class="row-right"><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="openModal('printer')">
              <view class="row-main"><view class="row-title">#️⃣ {{ $t('kds.settings.copies') }}</view></view>
              <view class="row-right"><text class="row-val">{{ $t('kds.settings.copiesValue', { count: printConf.copies }) }}</text><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="toggleStallRoute">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🗂 {{ $t('kds.settings.stallSplit') }}</text>
                  <view class="switch" :class="{ on: printConf.stallRoute }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ printConf.stallRoute ? $t('kds.settings.stallSplitOn') : $t('kds.settings.stallSplitOff') }}</view>
              </view>
            </view>
            <view class="row-card" @click="testPrint">
              <view class="row-main"><view class="row-title">🧪 {{ $t('kds.settings.testPage') }}</view>
                <view class="row-sub">{{ $t('kds.settings.testPageHelp') }}</view>
              </view>
              <view class="row-right"><text class="arrow">›</text></view>
            </view>
          </view>

          <!-- ============ 打印机管理（制作设置页内） ============ -->
          <view class="sec-label" v-if="section === 'cook'">
            🖨 {{ $t('kds.settings.printerManagement') }}
            <text class="sec-refresh" @click.stop="loadPrinters(true)">↻ {{ $t('kds.settings.detect') }}</text>
          </view>
          <view class="c-card" v-if="section === 'cook'">
            <view class="printer-row" v-for="p in printerList" :key="p.id" @click="editPrinter(p)">
              <view class="pr-icon" :class="{ off: !p.enabled }">🖨</view>
              <view class="pr-main">
                <view class="pr-title">
                  <text class="pr-name">{{ p.name }}</text>
                  <text class="pr-tag default" v-if="p.isDefault">{{ $t('kds.settings.default') }}</text>
                  <text class="pr-tag stop" v-if="!p.enabled">{{ $t('kds.settings.disabled') }}</text>
                  <text class="pr-tag online" v-else-if="p.status === '在线'">{{ $t('kds.settings.online') }}</text>
                  <text class="pr-tag offline" v-else-if="p.status === '离线'">{{ printerStatusLabel(p.status) }}</text>
                  <text class="pr-tag none" v-else-if="p.status === '停用'">{{ $t('kds.settings.disabled') }}</text>
                </view>
                <view class="pr-sub">{{ printerTypeLabel(p.type) }} · {{ printerConnectionLabel(p.connection) }} · {{ p.address || p.localName || $t('kds.settings.notSetAddress') }}</view>
                <view class="pr-sub dim" v-if="p.statusDetail">{{ p.statusDetail }} · {{ $t('kds.settings.todayPrints', { count: p.todayPrints || 0 }) }}</view>
              </view>
              <view class="pr-ops">
                <text class="pr-btn" @click.stop="testPrinter(p)">{{ $t('kds.settings.test') }}</text>
                <text class="pr-btn" v-if="!p.isDefault && p.enabled" @click.stop="setDefaultPrinter(p)">{{ $t('kds.settings.setDefault') }}</text>
                <text class="pr-btn" :class="{ danger: p.enabled }" @click.stop="togglePrinter(p)">{{ p.enabled ? $t('kds.settings.disabled') : $t('kds.settings.enable') }}</text>
              </view>
            </view>
            <view class="empty-hint" v-if="!printerList.length">{{ $t('kds.settings.printerEmpty') }}</view>
            <view class="add-row" @click="editPrinter(null)">＋ {{ $t('kds.settings.addPrinter') }}</view>
          </view>

          <!-- ============ 档口管理（制作设置页内） ============ -->
          <view class="sec-label" v-if="section === 'cook'">
            🍳 {{ $t('kds.settings.stallManagement') }}
            <text class="sec-refresh" @click.stop="loadStalls()">↻ {{ $t('kds.settings.refresh') }}</text>
          </view>
          <view class="c-card" v-if="section === 'cook'">
            <view class="stall-row" v-for="s in stallList" :key="s.id" @click="editStall(s)">
              <view class="sr-head">
                <text class="sr-name">{{ s.name }}</text>
                <text class="sr-code">{{ s.code }}</text>
                <text class="pr-tag" :class="s.status === '营业中' ? 'online' : 'none'">{{ stallStatusLabel(s.status) }}</text>
                <view class="switch small" :class="{ on: s.autoPrint }" @click.stop="toggleStallAuto(s)"><view class="dot"></view></view>
              </view>
              <view class="sr-printer" :class="{ warn: !(s.printerIds || []).length }">
                <text class="srp-ico">🖨</text>
                <text class="srp-txt">{{ (s.printers && s.printers.length) ? s.printers.map(p => p.name).join(' / ') : ((s.printerIds || []).length ? s.printerName : $t('kds.settings.defaultPrinterConnection')) }}</text>
                <text class="srp-edit">{{ $t('kds.settings.change') }} ›</text>
              </view>
            </view>
            <view class="empty-hint" v-if="!stallList.length">{{ $t('kds.settings.stallEmpty') }}</view>
            <view class="add-row" @click="editStall(null)">＋ {{ $t('kds.settings.addStall') }}</view>
          </view>

          <!-- 阶段路由 / 模板（B5-12） -->
          <view class="sec-label" v-if="section === 'cook'">🧭 {{ $t('kds.settings.stageRouteTitle') }}</view>
          <view class="c-card" v-if="section === 'cook'">
            <view class="row-card" @click="openStageRoutes">
              <view class="row-main">
                <view class="row-title">🧭 {{ $t('kds.settings.stageRouteTitle') }}</view>
                <view class="row-sub">{{ $t('kds.settings.stageRouteHelp') }}</view>
              </view>
              <view class="row-right"><text class="row-val">{{ stageRoutes.length }}</text><text class="arrow">›</text></view>
            </view>
            <view class="row-card" @click="openTemplates">
              <view class="row-main">
                <view class="row-title">📄 {{ $t('kds.settings.templateTitle') }}</view>
                <view class="row-sub">{{ $t('kds.settings.templateHelp') }}</view>
              </view>
              <view class="row-right"><text class="row-val">{{ printTemplates.length }}</text><text class="arrow">›</text></view>
            </view>
          </view>

          <view class="sec-label" v-if="section === 'serve'">🥤 {{ $t('kds.settings.directRules') }}</view>
          <view class="c-card" v-if="section === 'serve'">
            <view class="row-card" @click="toggleServeDirect">
              <view class="row-main">
                <view class="row-title-row"><text class="row-title">🥤 {{ $t('kds.settings.drinkDirect') }}</text>
                  <view class="switch" :class="{ on: conf.drinkDirect }"><view class="dot"></view></view>
                </view>
                <view class="row-sub">{{ $t('kds.settings.drinkDirectHelp') }}</view>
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
        <view class="kds-modal-title">⊞ {{ $t('kds.settings.selectModeTitle') }}</view>
        <view class="md-item" v-for="m in modeList" :key="m.key"
          :class="{ on: tmpModes.indexOf(m.key) >= 0 }" @click="toggleTmp(m.key)">
          <view class="mc-ico">{{ m.icon }}</view>
          <view class="md-main">
            <view class="md-name">{{ $t('kds.settings.' + m.nameKey) }}</view>
            <view class="md-desc">{{ $t('kds.settings.' + m.descKey) }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpModes.indexOf(m.key) >= 0 }">✓</view>
        </view>
        <view class="dt-tip">⚠️ {{ $t('kds.settings.recommendedModes') }}</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveModes">✓ {{ $t('kds.settings.saveWithCount', { count: tmpModes.length }) }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：档口 / 来源 / 不合并 ======== -->
    <view class="kds-mask" v-if="modal === 'stalls' || modal === 'sources' || modal === 'noMerge'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">{{ modal === 'stalls' ? '🍳 ' + $t('kds.settings.linkStallsTitle') : modal === 'sources' ? '🧾 ' + $t('kds.settings.orderSourcesTitle') : '📄 ' + $t('kds.settings.excludeDishesTitle') }}</view>
        <view class="sel-list">
          <view class="sel-item" v-for="it in selOptions" :key="it.key"
            :class="{ on: tmpSel.indexOf(it.key) >= 0 }" @click="toggleSel(it.key)">
            <text>{{ it.name }}</text>
            <text class="sel-check" :class="{ on: tmpSel.indexOf(it.key) >= 0 }">✓</text>
          </view>
        </view>
        <view class="dt-tip" v-if="modal === 'stalls'">{{ $t('kds.settings.stallsHelp') }}</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveSel">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：语音提醒 ======== -->
    <view class="kds-mask" v-if="modal === 'voice'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🔊 {{ $t('kds.settings.voiceTitle') }}</view>
        <view class="st-row"><text>{{ $t('kds.settings.newOrderAnnounce') }}</text><view class="switch" :class="{ on: tmpVoice.newOrder }" @click="tmpVoice.newOrder = !tmpVoice.newOrder"><view class="dot"></view></view></view>
        <view class="st-row"><text>{{ $t('kds.settings.addOrderAnnounce') }}</text><view class="switch" :class="{ on: tmpVoice.addOrder }" @click="tmpVoice.addOrder = !tmpVoice.addOrder"><view class="dot"></view></view></view>
        <view class="st-row"><text>{{ $t('kds.settings.announceTimes') }}</text>
          <view class="stepper"><text class="st-btn" @click="tmpVoice.times = Math.max(1, tmpVoice.times - 1)">−</text>
            <text class="st-num">{{ tmpVoice.times }}</text>
            <text class="st-btn" @click="tmpVoice.times = Math.min(3, tmpVoice.times + 1)">+</text></view>
        </view>
        <view class="st-row"><text>{{ $t('kds.settings.volume', { value: tmpVoice.volume }) }}</text>
          <slider class="st-slider" :value="tmpVoice.volume" :min="0" :max="100" :step="5"
            activeColor="#2563EB" @change="(e) => tmpVoice.volume = e.detail.value" />
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveVoice">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：超时设置 ======== -->
    <view class="kds-mask" v-if="modal === 'timeout'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">⏱ {{ $t('kds.settings.timeoutTitle') }}</view>
        <view class="t1-preview"><text class="p1">{{ $t('kds.settings.timeoutOneYellow') }}</text><text class="p2">{{ $t('kds.settings.timeoutTwoRed') }}</text></view>
        <view class="st-row"><text>{{ $t('kds.settings.timeoutOneMinutes') }}</text>
          <view class="stepper"><text class="st-btn" @click="tmpTimeout.t1 = Math.max(1, tmpTimeout.t1 - 1)">−</text>
            <text class="st-num">{{ tmpTimeout.t1 }}</text>
            <text class="st-btn" @click="tmpTimeout.t1 = Math.min(120, tmpTimeout.t1 + 1)">+</text></view>
        </view>
        <view class="st-row"><text>{{ $t('kds.settings.timeoutTwoMinutes') }}</text>
          <view class="stepper"><text class="st-btn" @click="tmpTimeout.t2 = Math.max(1, tmpTimeout.t2 - 1)">−</text>
            <text class="st-num">{{ tmpTimeout.t2 }}</text>
            <text class="st-btn" @click="tmpTimeout.t2 = Math.min(240, tmpTimeout.t2 + 1)">+</text></view>
        </view>
        <view class="dt-tip">⚠️ {{ $t('kds.settings.timeoutHelp') }}</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveTimeout">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：退菜通知 ======== -->
    <view class="kds-mask" v-if="modal === 'return'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🔔 {{ $t('kds.settings.returnNotice') }}</view>
        <view class="st-row"><text>{{ $t('kds.settings.returnPopup') }}</text><view class="switch" :class="{ on: tmpReturn }" @click="tmpReturn = !tmpReturn"><view class="dot"></view></view></view>
        <view class="dt-tip">ℹ️ {{ $t('kds.settings.returnPopupHelp') }}</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveReturn">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：合并相同菜 ======== -->
    <view class="kds-mask" v-if="modal === 'merge'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">＋ {{ $t('kds.settings.mergeSection') }}</view>
        <view class="md-item" :class="{ on: tmpMerge.mergeSameOrder }" @click="tmpMerge.mergeSameOrder = !tmpMerge.mergeSameOrder">
          <view class="mc-ico">🗒</view>
          <view class="md-main">
            <view class="md-name">{{ $t('kds.settings.sameOrderMerge') }}</view>
            <view class="md-desc">{{ $t('kds.settings.sameOrderMergeDetail') }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpMerge.mergeSameOrder }">✓</view>
        </view>
        <view class="md-item" :class="{ on: tmpMerge.mergeCrossOrder }" @click="tmpMerge.mergeCrossOrder = !tmpMerge.mergeCrossOrder">
          <view class="mc-ico">▦</view>
          <view class="md-main">
            <view class="md-name">{{ $t('kds.settings.crossOrderMerge') }}</view>
            <view class="md-desc">{{ $t('kds.settings.crossOrderMergeHelp') }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpMerge.mergeCrossOrder }">✓</view>
        </view>
        <view class="md-item" :class="{ on: tmpMerge.mergeCombo }" @click="tmpMerge.mergeCombo = !tmpMerge.mergeCombo">
          <view class="mc-ico">📦</view>
          <view class="md-main">
            <view class="md-name">{{ $t('kds.settings.comboMerge') }}</view>
            <view class="md-desc">{{ $t('kds.settings.comboMergeHelp') }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpMerge.mergeCombo }">✓</view>
        </view>
        <view class="dt-tip">⚠️ {{ $t('kds.settings.mergeDetailHelp') }}</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveMerge">✓ {{ $t('kds.settings.saveWithEnabled', { count: mergeOnCount }) }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：分批 ======== -->
    <view class="kds-mask" v-if="modal === 'batch'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🖐 {{ $t('kds.settings.batchTitle') }}</view>
        <view class="bt-item" v-for="b in batchList" :key="b.key"
          :class="{ on: tmpBatch === b.key }" @click="tmpBatch = b.key">
          <view class="radio" :class="{ on: tmpBatch === b.key }">●</view>
          <view class="bt-main">
            <view class="bt-name">{{ $t('kds.settings.' + b.nameKey) }}</view>
            <view class="bt-desc">{{ $t('kds.settings.' + b.descKey) }}</view>
          </view>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveBatch">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：自动打印环节 ======== -->
    <view class="kds-mask" v-if="modal === 'autoPrint'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">⚡ {{ $t('kds.settings.autoPrint') }}</view>
        <view class="ap-item" v-for="s in stageList" :key="s.key" @click="toggleAutoStage(s.key)">
          <view class="mc-ico">{{ s.icon }}</view>
          <view class="md-main">
            <view class="md-name">{{ $t('kds.settings.' + s.nameKey) }}</view>
            <view class="md-desc">{{ $t('kds.settings.' + s.descKey) }}</view>
          </view>
          <view class="switch" :class="{ on: tmpPrint.auto[s.key] }"><view class="dot"></view></view>
        </view>
        <view class="dt-tip">
          <text class="et-ico">ℹ️</text>
          <text>{{ $t('kds.settings.autoPrintHelp') }}</text>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveAutoPrint">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：指定打印机 ======== -->
    <view class="kds-mask" v-if="modal === 'printer'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🖨 {{ $t('kds.settings.selectedPrinter') }}</view>
        <view class="ap-item" @click="tmpPrinter.id = 0">
          <view class="mc-ico">🔄</view>
          <view class="md-main">
            <view class="md-name">{{ $t('kds.settings.printerAuto') }}</view>
            <view class="md-desc">{{ $t('kds.settings.printerAutoHelp') }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpPrinter.id === 0 }">✓</view>
        </view>
        <view class="ap-item" v-for="p in printers" :key="p.id" @click="tmpPrinter.id = p.id">
          <view class="mc-ico">🖨</view>
          <view class="md-main">
            <view class="md-name">{{ p.name }}{{ p.isDefault ? ' · ' + $t('kds.settings.default') : '' }}</view>
            <view class="md-desc">{{ printerTypeLabel(p.type) }} · {{ printerConnectionLabel(p.connection) }} · {{ p.address }}</view>
          </view>
          <view class="mc-check" :class="{ on: tmpPrinter.id === p.id }">✓</view>
        </view>
        <view class="empty-hint" v-if="!printers.length">{{ $t('kds.settings.printerNone') }}</view>
        <view class="st-row"><text>{{ $t('kds.settings.copies') }}</text>
          <view class="stepper"><text class="st-btn" @click="tmpPrinter.copies = Math.max(1, tmpPrinter.copies - 1)">−</text>
            <text class="st-num">{{ tmpPrinter.copies }}</text>
            <text class="st-btn" @click="tmpPrinter.copies = Math.min(5, tmpPrinter.copies + 1)">+</text></view>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="savePrinter">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>
    <!-- ======== 弹窗：新增/编辑打印机 ======== -->
    <view class="kds-mask" v-if="modal === 'printerEdit'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">{{ tmpPrinterForm.id ? '✏️ ' + $t('kds.settings.editPrinter') : '➕ ' + $t('kds.settings.addPrinterTitle') }}</view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.deviceName') }}</text>
          <input class="fm-input" v-model="tmpPrinterForm.name" :placeholder="$t('kds.settings.deviceNamePlaceholder')" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.deviceType') }}</text>
          <view class="seg">
            <text class="seg-i" v-for="t in ['小票机','厨打机','标签机']" :key="t"
              :class="{ on: tmpPrinterForm.type === t }" @click="tmpPrinterForm.type = t">{{ printerTypeLabel(t) }}</text>
          </view>
        </view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.connectionType') }}</text>
          <view class="seg">
            <text class="seg-i" v-for="t in printerConns" :key="t"
              :class="{ on: tmpPrinterForm.connection === t }" @click="onConnChange(t)">{{ printerConnectionLabel(t) }}</text>
          </view>
        </view>
        <view class="fm-row" v-if="tmpPrinterForm.connection === '网口'">
          <text class="fm-label">{{ $t('kds.settings.ipAddress') }}</text>
          <input class="fm-input" v-model="tmpPrinterForm.address" placeholder="192.168.1.143:9100" placeholder-class="ph" /></view>
        <view class="fm-row" v-else-if="tmpPrinterForm.connection === 'USB'">
          <text class="fm-label">{{ $t('kds.settings.localPrinter') }}</text>
          <input class="fm-input" v-model="tmpPrinterForm.localName" :placeholder="$t('kds.settings.localPrinterPlaceholder')" placeholder-class="ph" /></view>
        <view class="fm-row" v-else>
          <text class="fm-label">{{ $t('kds.settings.bluetoothMac') }}</text>
          <input class="fm-input" v-model="tmpPrinterForm.address" :placeholder="$t('kds.settings.bluetoothMacPlaceholder')" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.paperSpec') }}</text>
          <view class="seg">
            <text class="seg-i" v-for="t in ['58mm','80mm']" :key="t"
              :class="{ on: tmpPrinterForm.paperSpec === t }" @click="tmpPrinterForm.paperSpec = t">{{ t }}</text>
          </view>
        </view>
        <view class="st-row" style="margin-top:6px"><text>{{ $t('kds.settings.enableDevice') }}</text>
          <view class="switch" :class="{ on: tmpPrinterForm.enabled }" @click="tmpPrinterForm.enabled = !tmpPrinterForm.enabled"><view class="dot"></view></view></view>
        <view class="st-row"><text>{{ $t('kds.settings.setDefaultPrinter') }}</text>
          <view class="switch" :class="{ on: tmpPrinterForm.isDefault }" @click="tmpPrinterForm.isDefault = !tmpPrinterForm.isDefault"><view class="dot"></view></view></view>
        <view class="fm-sec">🍳 {{ $t('kds.settings.bindStalls') }} · {{ $t('kds.settings.multiSelectHint') }}</view>
        <view class="bind-item" v-for="s in stallList" :key="s.id" @click="togglePrinterStall(s.id)">
          <view class="bi-main">
            <view class="bi-name">{{ s.name }}<text class="pr-tag" v-if="s.code" style="margin-left:6px">{{ s.code }}</text></view>
            <view class="bi-sub">{{ stallStatusLabel(s.status) }}</view>
          </view>
          <view class="mc-check" :class="{ on: (tmpPrinterForm.stallIds || []).indexOf(s.id) >= 0 }">✓</view>
        </view>
        <view class="empty-hint" v-if="!stallList.length">{{ $t('kds.settings.stallEmpty') }}</view>
        <view class="dt-tip">
          <text class="et-ico">ℹ️</text>
          <text>{{ $t('kds.settings.networkPrinterHelp') }}</text>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-danger" v-if="tmpPrinterForm.id" @click="deletePrinter">{{ $t('kds.settings.delete') }}</button>
          <button class="kds-btn kds-btn-primary" @click="savePrinterForm">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：档口绑定打印机 ======== -->
    <view class="kds-mask" v-if="modal === 'stallEdit'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">{{ tmpStallForm.id ? '✏️ ' + $t('kds.settings.editStall') : '➕ ' + $t('kds.settings.addStallTitle') }}</view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.stallName') }}</text>
          <input class="fm-input" v-model="tmpStallForm.name" :placeholder="$t('kds.settings.stallNamePlaceholder')" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.stallCode') }}</text>
          <input class="fm-input" v-model="tmpStallForm.code" :placeholder="$t('kds.settings.stallCodePlaceholder')" placeholder-class="ph" /></view>

        <view class="fm-sec">🖨 {{ $t('kds.settings.bindPrinter') }} · {{ $t('kds.settings.multiSelectHint') }}</view>
        <view class="bind-item" @click="tmpStallForm.printerIds = []">
          <view class="bi-main">
            <view class="bi-name">{{ $t('kds.settings.noPrinterBinding') }}</view>
            <view class="bi-sub">{{ defaultPrinterName }}</view>
          </view>
          <view class="mc-check" :class="{ on: !(tmpStallForm.printerIds || []).length }">✓</view>
        </view>
        <view class="bind-item" v-for="p in printerList" :key="p.id"
          :class="{ dis: !p.enabled }" @click="p.enabled && toggleStallPrinter(p.id)">
          <view class="bi-main">
            <view class="bi-name">{{ p.name }}<text class="pr-tag default" v-if="p.isDefault" style="margin-left:6px">{{ $t('kds.settings.default') }}</text></view>
            <view class="bi-sub">{{ printerTypeLabel(p.type) }} · {{ printerConnectionLabel(p.connection) }} · {{ p.address || p.localName || $t('kds.settings.notSetAddress') }}{{ p.enabled ? '' : $t('kds.settings.stallDisabledSuffix') }}</view>
          </view>
          <view class="mc-check" :class="{ on: (tmpStallForm.printerIds || []).indexOf(p.id) >= 0 }">✓</view>
        </view>
        <view class="empty-hint" v-if="!printerList.length">{{ $t('kds.settings.stallPrinterEmpty') }}</view>

        <view class="st-row" style="margin-top:10px"><text>{{ $t('kds.settings.autoKitchenPrint') }}</text>
          <view class="switch" :class="{ on: tmpStallForm.autoPrint }" @click="tmpStallForm.autoPrint = !tmpStallForm.autoPrint"><view class="dot"></view></view></view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveStallForm">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：KDS 阶段路由列表 ======== -->
    <view class="kds-mask" v-if="modal === 'stageRoutes'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🧭 {{ $t('kds.settings.stageRouteTitle') }}</view>
        <view class="dt-tip"><text class="et-ico">ℹ️</text><text>{{ $t('kds.settings.stageRouteHelp') }}</text></view>
        <view class="ap-item" v-for="r in stageRoutes" :key="r.id" @click="openRouteEdit(r)">
          <view class="mc-ico">{{ stageIcon(r.stage) }}</view>
          <view class="md-main">
            <view class="md-name">{{ stageName(r.stage) }} · {{ r.stallName || $t('kds.settings.allStalls') }}</view>
            <view class="md-desc">🖨 {{ r.printerName || $t('kds.settings.noPrinter') }} · 📄 {{ r.templateName || $t('kds.settings.defaultTemplate') }}</view>
          </view>
          <text class="pr-btn danger" @click.stop="deleteRoute(r)">{{ $t('kds.settings.delete') }}</text>
        </view>
        <view class="empty-hint" v-if="!stageRoutes.length">{{ $t('kds.settings.stageRouteEmpty') }}</view>
        <view class="add-row" @click="openRouteEdit(null)">＋ {{ $t('kds.settings.addRoute') }}</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.close') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：新增/编辑阶段路由 ======== -->
    <view class="kds-mask" v-if="modal === 'routeEdit'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">🧭 {{ $t('kds.settings.routeStage') }}</view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.routeStage') }}</text>
          <view class="seg">
            <text class="seg-i" v-for="s in stageList" :key="s.key"
              :class="{ on: tmpRoute.stage === s.key }" @click="tmpRoute.stage = s.key">{{ $t('kds.settings.' + s.nameKey) }}</text>
          </view>
        </view>
        <view class="fm-sec">🍳 {{ $t('kds.settings.routeStall') }}</view>
        <view class="bind-item" v-for="s in stallOptions" :key="'rs' + s.id" @click="tmpRoute.stallId = s.id">
          <view class="bi-main"><view class="bi-name">{{ s.name }}</view></view>
          <view class="mc-check" :class="{ on: tmpRoute.stallId === s.id }">✓</view>
        </view>
        <view class="fm-sec">🖨 {{ $t('kds.settings.routePrinter') }}</view>
        <view class="bind-item" v-for="p in printerOptions" :key="'rp' + p.id" @click="tmpRoute.printerId = p.id">
          <view class="bi-main"><view class="bi-name">{{ p.name }}</view></view>
          <view class="mc-check" :class="{ on: tmpRoute.printerId === p.id }">✓</view>
        </view>
        <view class="fm-sec">📄 {{ $t('kds.settings.routeTemplate') }}</view>
        <view class="bind-item" v-for="t in templateOptions" :key="'rt' + t.id" @click="tmpRoute.templateId = t.id">
          <view class="bi-main"><view class="bi-name">{{ t.name }}</view></view>
          <view class="mc-check" :class="{ on: tmpRoute.templateId === t.id }">✓</view>
        </view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = 'stageRoutes'">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveRoute">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：打印模板列表 ======== -->
    <view class="kds-mask" v-if="modal === 'templates'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">📄 {{ $t('kds.settings.templateTitle') }}</view>
        <view class="dt-tip"><text class="et-ico">ℹ️</text><text>{{ $t('kds.settings.templateHelp') }}</text></view>
        <view class="ap-item" v-for="t in printTemplates" :key="t.id" @click="editTemplate(t)">
          <view class="mc-ico">📄</view>
          <view class="md-main">
            <view class="md-name">{{ t.name }}{{ t.enabled === false ? ' · ' + $t('kds.settings.disabled') : '' }}</view>
            <view class="md-desc">{{ t.stage ? stageName(t.stage) + ' · ' : '' }}{{ t.title || $t('kds.settings.defaultTemplate') }}</view>
          </view>
          <text class="pr-btn danger" @click.stop="deleteTemplate(t)">{{ $t('kds.settings.delete') }}</text>
        </view>
        <view class="empty-hint" v-if="!printTemplates.length">{{ $t('kds.settings.templateEmpty') }}</view>
        <view class="add-row" @click="editTemplate(null)">＋ {{ $t('kds.settings.addTemplate') }}</view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = null">{{ $t('kds.settings.close') }}</button>
        </view>
      </view>
    </view>

    <!-- ======== 弹窗：新增/编辑打印模板 ======== -->
    <view class="kds-mask" v-if="modal === 'templateEdit'" @click="modal = null">
      <view class="kds-modal" @click.stop>
        <view class="kds-modal-title">📄 {{ tmpTemplate.id ? $t('kds.settings.editTemplate') : $t('kds.settings.addTemplate') }}</view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.templateName') }}</text>
          <input class="fm-input" v-model="tmpTemplate.name" :placeholder="$t('kds.settings.templateNamePlaceholder')" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.templateStage') }}</text>
          <view class="seg">
            <text class="seg-i" :class="{ on: tmpTemplate.stage === '' }" @click="tmpTemplate.stage = ''">{{ $t('kds.settings.allStages') }}</text>
            <text class="seg-i" v-for="s in stageList" :key="'ts' + s.key"
              :class="{ on: tmpTemplate.stage === s.key }" @click="tmpTemplate.stage = s.key">{{ $t('kds.settings.' + s.nameKey) }}</text>
          </view>
        </view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.templateTitleField') }}</text>
          <input class="fm-input" v-model="tmpTemplate.title" :placeholder="$t('kds.settings.defaultTemplate')" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.templateSubtitle') }}</text>
          <input class="fm-input" v-model="tmpTemplate.subtitle" placeholder="" placeholder-class="ph" /></view>
        <view class="fm-row"><text class="fm-label">{{ $t('kds.settings.templateFooter') }}</text>
          <input class="fm-input" v-model="tmpTemplate.footer" placeholder="" placeholder-class="ph" /></view>
        <view class="st-row"><text>{{ $t('kds.settings.enableDevice') }}</text>
          <view class="switch" :class="{ on: tmpTemplate.enabled }" @click="tmpTemplate.enabled = !tmpTemplate.enabled"><view class="dot"></view></view></view>
        <view class="kds-modal-foot">
          <button class="kds-btn kds-btn-ghost" @click="modal = 'templates'">{{ $t('kds.settings.cancel') }}</button>
          <button class="kds-btn kds-btn-primary" @click="saveTemplate">✓ {{ $t('kds.settings.save') }}</button>
        </view>
      </view>
    </view>
  </view>
</template>

<script>
import api from '@/utils/api.js'
import storage from '@/utils/storage.js'

const MODE_LIST = [
  { key: 'prep', icon: '🍳', nameKey: 'modePrepName', descKey: 'modePrepDescription' },
  { key: 'cook', icon: '🔥', nameKey: 'modeCookName', descKey: 'modeCookDescription' },
  { key: 'serve', icon: '🍱', nameKey: 'modeServeName', descKey: 'modeServeDescription' }
]
const BATCH_LIST = [
  { key: 'none', nameKey: 'batchNone', descKey: 'batchNoneDescription' },
  { key: 'occasional', nameKey: 'batchOccasional', descKey: 'batchOccasionalDescription' },
  { key: 'frequent', nameKey: 'batchFrequent', descKey: 'batchFrequentDescription' }
]
const SECTION_TIP_KEY = {
  prep: 'scenePrep',
  cook: 'sceneCook',
  serve: 'sceneServe'
}

export default {
  data() {
    return {
      device: { name: '', modes: [], stalls: [], sources: [], rangeHours: 2, voice: true, voiceConf: {}, returnNotify: true, timeout1: 10, timeout2: 20, sortBy: 'time', prepConf: {}, cookConf: {}, serveConf: {} },
      stalls: [],
      section: 'base',
      sections: [
        { key: 'base', icon: '⚙️', nameKey: 'sectionBase', subKey: 'sectionBaseHelp' },
        { key: 'prep', icon: '🍳', nameKey: 'sectionPrep', subKey: 'sectionPrepHelp' },
        { key: 'cook', icon: '🔥', nameKey: 'sectionCook', subKey: 'sectionCookHelp' },
        { key: 'serve', icon: '🍱', nameKey: 'sectionServe', subKey: 'sectionServeHelp' }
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
      tmpPrint: { auto: { order: false, prep: true, cook: false, serve: false, return: true }, printerId: 0, copies: 1, stallRoute: true },
      tmpPrinter: { id: 0, copies: 1 },
      tmpPrinterForm: { id: 0, name: '', type: '小票机', connection: '网口', address: '', localName: '', paperSpec: '80mm', enabled: true, isDefault: false, stallIds: [] },
      tmpStallForm: { id: 0, name: '', code: '', printerIds: [], autoPrint: true },
      tmpRoute: { stage: 'prep', stallId: 0, printerId: 0, templateId: 0 },
      tmpTemplate: { id: 0, name: '', stage: '', title: '', subtitle: '', footer: '', enabled: true },
      printerList: [],
      stallList: [],
      printers: [],
      printerConns: ['USB', '网口', '蓝牙'],
      stageList: [
        { key: 'order', icon: '📝', nameKey: 'stageOrderName', descKey: 'stageOrderPrintDescription' },
        { key: 'prep', icon: '🍳', nameKey: 'modePrepName', descKey: 'stagePrepPrintDescription' },
        { key: 'cook', icon: '🔥', nameKey: 'modeCookName', descKey: 'stageCookPrintDescription' },
        { key: 'serve', icon: '🍱', nameKey: 'modeServeName', descKey: 'stageServePrintDescription' },
        { key: 'return', icon: '↩️', nameKey: 'stageReturnName', descKey: 'stageReturnPrintDescription' }
      ]
    }
  },
  computed: {
    modes() { return this.device.modes || [] },
    deviceName() { return this.device.name || '' },
    sectionName() {
      const s = this.sections.find((x) => x.key === this.section)
      return s ? this.$t('kds.settings.' + s.nameKey) : ''
    },
    sceneTip() {
      const key = SECTION_TIP_KEY[this.section]
      return key ? this.$t('kds.settings.' + key) : ''
    },
    conf() {
      const key = this.section + 'Conf'
      return (this.device && this.device[key]) || {}
    },
    batchLabel() {
      const b = this.conf.batch || 'none'
      const item = BATCH_LIST.find((x) => x.key === b) || BATCH_LIST[0]
      return this.$t('kds.settings.' + item.nameKey)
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
        return ['堂食扫码', '收银机', '外卖', '自取', '点餐宝'].map((s) => ({ key: s, name: this.sourceLabel(s) }))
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
      const sp = (this.device && this.device.stagePrint) || {}
      return {
        // 五阶段开关以门店级 stagePrint 为准；旧设备回退到 printConf.auto。
        auto: {
          order: !!sp.order,
          prep: sp.prep !== undefined ? !!sp.prep : p.auto && p.auto.prep !== false,
          cook: sp.cook !== undefined ? !!sp.cook : !!(p.auto && p.auto.cook),
          serve: sp.serve !== undefined ? !!sp.serve : !!(p.auto && p.auto.serve),
          return: sp.return !== undefined ? !!sp.return : true
        },
        printerId: p.printerId || 0,
        copies: p.copies || 1,
        stallRoute: p.stallRoute !== false
      }
    },
    autoPrintOn() {
      const a = this.printConf.auto
      return !!(a.order || a.prep || a.cook || a.serve || a.return)
    },
    autoPrintDesc() {
      const a = this.printConf.auto
      const names = this.stageList.filter((s) => a[s.key]).map((s) => this.$t('kds.settings.' + s.nameKey))
      return names.length ? names.join(' / ') : this.$t('kds.settings.none')
    },
    stageRoutes() {
      return (this.device && this.device.stageRoutes) || []
    },
    printTemplates() {
      return (this.device && this.device.templates) || []
    },
    stallOptions() {
      return [{ id: 0, name: this.$t('kds.settings.allStalls') }]
        .concat(this.stallList.map((s) => ({ id: s.id, name: s.name })))
    },
    printerOptions() {
      return [{ id: 0, name: this.$t('kds.settings.noPrinter') }]
        .concat(this.printerList.map((p) => ({ id: p.id, name: p.name })))
    },
    templateOptions() {
      return [{ id: 0, name: this.$t('kds.settings.defaultTemplate') }]
        .concat(this.printTemplates.map((t) => ({ id: t.id, name: t.name })))
    },
    printerLabel() {
      const id = this.printConf.printerId
      if (!id) return this.$t('kds.settings.printerAutoSelect')
      const p = this.printers.find((x) => x.id === id)
      return p ? (p.name + ' · ' + p.address) : this.$t('kds.settings.printerUnavailable', { id })
    },
    /** 全量打印机里找默认那台的名字（档口未绑定时的回落目标） */
    defaultPrinterName() {
      const d = this.printerList.find((x) => x.isDefault && x.enabled)
      if (d) return this.$t('kds.settings.defaultPrinter', {
        name: d.name,
        address: d.address || d.localName || this.$t('kds.settings.notSetAddress')
      })
      const n = this.printerList.find((x) => x.enabled && x.address)
      if (n) return this.$t('kds.settings.fallbackPrinter', { name: n.name })
      return this.$t('kds.settings.noAvailablePrinter')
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
        title: this.$t('kds.settings.logoutTitle'),
        content: this.$t('kds.settings.logoutConfirm'),
        confirmText: this.$t('kds.settings.exit'),
        cancelText: this.$t('kds.settings.cancel'),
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
    modeName(k) {
      const m = MODE_LIST.find((x) => x.key === k)
      return m ? this.$t('kds.settings.' + m.nameKey) : k
    },
    sourceLabel(value) {
      const keys = {
        堂食扫码: 'sourceDineInQr',
        收银机: 'sourceCashier',
        外卖: 'sourceDelivery',
        自取: 'sourcePickup',
        点餐宝: 'sourceOrderDevice'
      }
      return keys[value] ? this.$t('kds.settings.' + keys[value]) : value
    },
    printerTypeLabel(value) {
      const keys = { 小票机: 'receiptPrinter', 厨打机: 'kitchenPrinter', 标签机: 'labelPrinter' }
      return keys[value] ? this.$t('kds.settings.' + keys[value]) : value
    },
    printerConnectionLabel(value) {
      const keys = { USB: 'localUsb', 网口: 'networkConnection', 蓝牙: 'bluetoothConnection' }
      return keys[value] ? this.$t('kds.settings.' + keys[value]) : value
    },
    printerStatusLabel(value) {
      const keys = { 在线: 'online', 离线: 'offline', 停用: 'disabled' }
      return keys[value] ? this.$t('kds.settings.' + keys[value]) : value
    },
    stallStatusLabel(value) {
      const keys = { 营业中: 'businessOpen', 休息中: 'businessClosed' }
      return keys[value] ? this.$t('kds.settings.' + keys[value]) : value
    },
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
      uni.showToast({ title: this.$t('kds.settings.saved'), icon: 'none' })
    },

    async saveModes() {
      if (!this.tmpModes.length) { uni.showToast({ title: this.$t('kds.settings.pickAtLeastOne'), icon: 'none' }); return }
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
        uni.showToast({ title: this.$t('kds.settings.timeoutOrderInvalid'), icon: 'none' })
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
      await this.patchSave({
        printConf: this.tmpPrint,
        stagePrint: {
          order: !!this.tmpPrint.auto.order,
          prep: !!this.tmpPrint.auto.prep,
          cook: !!this.tmpPrint.auto.cook,
          serve: !!this.tmpPrint.auto.serve,
          return: !!this.tmpPrint.auto.return
        }
      })
    },
    async savePrinter() {
      await this.patchSave({
        printConf: Object.assign({}, this.printConf, { printerId: this.tmpPrinter.id, copies: this.tmpPrinter.copies })
      })
    },

    /* ---------- KDS 阶段路由 / 打印模板（B5-12） ---------- */
    stageName(stage) {
      const hit = this.stageList.find((s) => s.key === stage)
      return hit ? this.$t('kds.settings.' + hit.nameKey) : this.$t('kds.settings.allStages')
    },
    stageIcon(stage) {
      const hit = this.stageList.find((s) => s.key === stage)
      return hit ? hit.icon : '🧭'
    },
    openStageRoutes() {
      this.modal = 'stageRoutes'
    },
    openRouteEdit(row) {
      this.tmpRoute = row
        ? { stage: row.stage, stallId: row.stallId || 0, printerId: row.printerId || 0, templateId: row.templateId || 0 }
        : { stage: 'prep', stallId: 0, printerId: 0, templateId: 0 }
      this.modal = 'routeEdit'
    },
    routePayload() {
      return this.stageRoutes.map((r) => ({
        stage: r.stage, stallId: r.stallId || 0, printerId: r.printerId || 0,
        templateId: r.templateId || 0, enabled: r.enabled !== false
      }))
    },
    async saveRoute() {
      const list = this.routePayload()
      const hit = list.findIndex((r) => r.stage === this.tmpRoute.stage && r.stallId === this.tmpRoute.stallId)
      const row = Object.assign({}, this.tmpRoute, { enabled: true })
      if (hit >= 0) list[hit] = row
      else list.push(row)
      await this.patchSave({ stageRoutes: list })
    },
    async deleteRoute(row) {
      const list = this.routePayload().filter((r) => !(r.stage === row.stage && r.stallId === row.stallId))
      await this.patchSave({ stageRoutes: list })
    },
    openTemplates() {
      this.modal = 'templates'
    },
    editTemplate(t) {
      this.tmpTemplate = t
        ? { id: t.id, name: t.name, stage: t.stage || '', title: t.title || '',
            subtitle: t.subtitle || '', footer: t.footer || '', enabled: t.enabled !== false }
        : { id: 0, name: '', stage: '', title: '', subtitle: '', footer: '', enabled: true }
      this.modal = 'templateEdit'
    },
    async saveTemplate() {
      const f = this.tmpTemplate
      if (!String(f.name).trim()) {
        uni.showToast({ title: this.$t('kds.settings.templateNameRequired'), icon: 'none' })
        return
      }
      try {
        const res = await api.templateSave({
          id: f.id || 0, name: f.name.trim(), stage: f.stage || '',
          title: f.title || '', subtitle: f.subtitle || '', footer: f.footer || '',
          enabled: !!f.enabled
        })
        this.device = Object.assign({}, this.device, { templates: res.templates || [] })
        storage.device.set(this.device)
        this.modal = 'templates'
        uni.showToast({ title: this.$t('kds.settings.saved'), icon: 'none' })
      } catch (e) { /* toast 已弹 */ }
    },
    async deleteTemplate(t) {
      try {
        const res = await api.templateDelete(t.id)
        this.device = Object.assign({}, this.device, { templates: res.templates || [] })
        storage.device.set(this.device)
      } catch (e) { /* toast 已弹 */ }
    },
    async toggleStallRoute() {
      await this.patchSave({ printConf: Object.assign({}, this.printConf, { stallRoute: !this.printConf.stallRoute }) })
    },
    /** 打印测试页：拉取一张待处理票行，以预览模式验证链路 */
    async testPrint() {
      uni.showLoading({ title: this.$t('kds.settings.sending') })
      try {
        const poll = await api.poll()
        const row = (poll.tickets || []).find((t) => t.state !== 'done')
        if (!row) {
          uni.hideLoading()
          uni.showToast({ title: this.$t('kds.settings.noPendingTest'), icon: 'none', duration: 2400 })
          return
        }
        const res = await api.print([{ id: row.id }], {
          stage: 'prep',
          printerId: this.printConf.printerId,
          copies: 1
        })
        uni.hideLoading()
        const printer = (res.printer && res.printer.name) || this.$t('kds.settings.selectedPrinter')
        if (res.success > 0) {
          uni.showToast({ title: this.$t('kds.settings.testSentTo', { printer }), icon: 'none', duration: 2600 })
        } else {
          const f = (res.results || [])[0] || {}
          uni.showModal({ title: this.$t('kds.settings.printFailed'), content: f.error || this.$t('kds.settings.unknownPrinterError'), showCancel: false })
        }
      } catch (e) {
        uni.hideLoading()
        uni.showModal({ title: this.$t('kds.settings.printFailed'), content: (e && e.message) || this.$t('kds.settings.requestError'), showCancel: false })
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
          uni.showLoading({ title: this.$t('kds.settings.detecting') })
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
            paperSpec: p.paperSpec || '80mm', enabled: p.enabled !== false, isDefault: !!p.isDefault,
            stallIds: (p.stallIds || []).slice()
          }
        : { id: 0, name: '', type: '小票机', connection: '网口', address: '', localName: '', paperSpec: '80mm', enabled: true, isDefault: false, stallIds: [] }
      this.modal = 'printerEdit'
    },
    togglePrinterStall(id) {
      const ids = (this.tmpPrinterForm.stallIds || []).slice()
      const i = ids.indexOf(id)
      if (i >= 0) ids.splice(i, 1)
      else ids.push(id)
      this.tmpPrinterForm = Object.assign({}, this.tmpPrinterForm, { stallIds: ids })
    },
    onConnChange(t) {
      this.tmpPrinterForm.connection = t
      if (t !== '网口') this.tmpPrinterForm.address = ''
      if (t === '网口') this.tmpPrinterForm.localName = ''
    },
    async savePrinterForm() {
      const f = this.tmpPrinterForm
      if (!String(f.name).trim()) { uni.showToast({ title: this.$t('kds.settings.fillDeviceName'), icon: 'none' }); return }
      if (f.connection === '网口' && !String(f.address).trim()) {
        uni.showToast({ title: this.$t('kds.settings.networkPrinterIpRequired'), icon: 'none' }); return
      }
      if (f.connection === 'USB' && !String(f.localName).trim()) {
        uni.showToast({ title: this.$t('kds.settings.usbPrinterNameRequired'), icon: 'none' }); return
      }
      try {
        const res = await api.printerSave({
          id: f.id || 0, name: f.name.trim(), type: f.type, connection: f.connection,
          address: f.address.trim(), localName: f.localName.trim(),
          paperSpec: f.paperSpec, enabled: !!f.enabled, isDefault: !!f.isDefault,
          stallIds: f.stallIds || []
        })
        const list = this.takeList(res)
        if (list) this.printerList = list
        else await this.loadPrinters()
        this.modal = null
        uni.showToast({ title: this.$t('kds.settings.saved'), icon: 'none' })
      } catch (e) { /* toast 已弹 */ }
    },
    async deletePrinter() {
      const self = this
      uni.showModal({
        title: this.$t('kds.settings.deletePrinterTitle'),
        content: this.$t('kds.settings.deletePrinterConfirm', { name: this.tmpPrinterForm.name }),
        confirmText: this.$t('kds.settings.delete'),
        cancelText: this.$t('kds.settings.cancel'),
        success: async (r) => {
          if (!r.confirm) return
          try {
            const res = await api.printerDelete(self.tmpPrinterForm.id)
            const list = self.takeList(res)
            if (list) self.printerList = list
            else await self.loadPrinters()
            self.modal = null
            await self.loadStalls()
            uni.showToast({ title: this.$t('kds.settings.deleted'), icon: 'none' })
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
        uni.showToast({ title: p.enabled ? this.$t('kds.settings.disabledSuccess') : this.$t('kds.settings.enabledSuccess'), icon: 'none' })
      } catch (e) { /* ignore */ }
    },
    async setDefaultPrinter(p) {
      try {
        const res = await api.printerSetDefault(p.id)
        const list = this.takeList(res)
        if (list) this.printerList = list
        else await this.loadPrinters()
        uni.showToast({ title: this.$t('kds.settings.defaultSet'), icon: 'none' })
      } catch (e) { /* ignore */ }
    },
    async testPrinter(p) {
      uni.showLoading({ title: this.$t('kds.settings.sending') })
      try {
        const res = await api.printerTest(p.id)
        uni.hideLoading()
        if (res && res.success === false) {
          uni.showModal({ title: this.$t('kds.settings.printFailed'), content: (res.message || this.$t('kds.settings.printerNoResponse')), showCancel: false })
        } else {
          uni.showToast({ title: (res && res.message) || this.$t('kds.settings.testPageSent'), icon: 'none', duration: 2600 })
        }
      } catch (e) {
        uni.hideLoading()
        uni.showModal({ title: this.$t('kds.settings.printFailed'), content: (e && e.message) || this.$t('kds.settings.requestError'), showCancel: false })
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
      const printerIds = s
        ? ((s.printerIds && s.printerIds.length) ? s.printerIds.slice() : (s.printerId ? [s.printerId] : []))
        : []
      this.tmpStallForm = s
        ? { id: s.id, name: s.name, code: s.code || '', printerIds, autoPrint: s.autoPrint !== false }
        : { id: 0, name: '', code: '', printerIds: [], autoPrint: true }
      this.modal = 'stallEdit'
    },
    toggleStallPrinter(id) {
      const ids = (this.tmpStallForm.printerIds || []).slice()
      const i = ids.indexOf(id)
      if (i >= 0) ids.splice(i, 1)
      else ids.push(id)
      this.tmpStallForm = Object.assign({}, this.tmpStallForm, { printerIds: ids })
    },
    async saveStallForm() {
      const f = this.tmpStallForm
      if (!String(f.name).trim()) { uni.showToast({ title: this.$t('kds.settings.fillStallName'), icon: 'none' }); return }
      try {
        const res = await api.stallSave({
          id: f.id || 0, name: f.name.trim(), code: String(f.code).trim(),
          printerIds: f.printerIds || [], autoPrint: !!f.autoPrint,
          operatorNo: (storage.user.get() && storage.user.get().phone) || ''
        })
        const list = this.takeList(res)
        if (list) this.stallList = list
        else await this.loadStalls()
        this.modal = null
        uni.showToast({ title: this.$t('kds.settings.saved'), icon: 'none' })
      } catch (e) { /* toast 已弹 */ }
    },
    async toggleStallAuto(s) {
      try {
        const res = await api.stallAuto(s.id, !s.autoPrint)
        const list = this.takeList(res)
        if (list) this.stallList = list
        else await this.loadStalls()
        uni.showToast({ title: s.autoPrint ? this.$t('kds.settings.stallPrintOff') : this.$t('kds.settings.stallPrintOn'), icon: 'none' })
      } catch (e) { /* ignore */ }
    },

    async toggleServeDirect() {
      const confKey = this.section + 'Conf'
      await this.patchSave({ [confKey]: Object.assign({}, this.conf, { drinkDirect: !(this.conf && this.conf.drinkDirect) }) })
    },
    editName() {
      const self = this
      uni.showModal({
        title: this.$t('kds.settings.kdsName'),
        editable: true,
        placeholderText: this.$t('kds.settings.kdsNamePlaceholder'),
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
      const opts = [1, 2, 4, 8].map((hours) => this.$t('kds.settings.recentHourOption', { hours }))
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
