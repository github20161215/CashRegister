<script>
import nr from '@/utils/netResolver.js'

// 旧版本把收银机 IP 硬编码进了首启配置（api_base 永远有值 → 运行时探测/自愈全被短路）。
// 迁移：种子地址降级为「候选」（断连时自愈会探测它），配置本身交还给运行时探测。
const LEGACY_SEED = 'http://192.168.1.10:8081'

export default {
  onLaunch() {
    let config = uni.getStorageSync('app_config')
    if (!config) {
      config = { machineCode: '', deviceName: '点餐宝' }
      uni.setStorageSync('app_config', config)
    }
    if (config && config.api_base === LEGACY_SEED) {
      try { nr.addCandidate(config.api_base) } catch (e) { /* 记账失败不阻塞启动 */ }
      delete config.api_base
      uni.setStorageSync('app_config', config)
    }
  }
}
</script>

<style>
/* ===== 全局样式（安卓平板横屏 1024×768 设计基准） ===== */
page {
  font-family: -apple-system, BlinkMacSystemFont, "PingFang SC", "Microsoft YaHei", sans-serif;
  background: #F4F6FA;
  color: #1F2937;
  font-size: 14px;
}

/* 通用卡片 */
.card {
  background: #fff;
  border-radius: 14px;
  padding: 16px;
}

/* 主按钮 / 次按钮 */
.btn-primary {
  background: linear-gradient(135deg, #2563EB, #1D4ED8);
  color: #fff;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  font-weight: 600;
}
.btn-ghost {
  background: #EEF2F8;
  color: #475569;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
}

/* 状态徽标 */
.tag {
  display: inline-block;
  font-size: 11px;
  padding: 2px 8px;
  border-radius: 4px;
  line-height: 1.6;
}
.tag-blue   { background: #DBEAFE; color: #2563EB; }
.tag-green  { background: #CCFBF1; color: #0D9488; }
.tag-orange { background: #FED7AA; color: #EA580C; }
.tag-purple { background: #E9D5FF; color: #7C3AED; }
.tag-red    { background: #FEE2E2; color: #DC2626; }
.tag-gray   { background: #EEF2F8; color: #64748B; }

/* 输入框 */
.input {
  border: 1.5px solid #E1E6EF;
  border-radius: 10px;
  padding: 10px 14px;
  font-size: 15px;
  box-sizing: border-box;
}

/* 布局助手 */
.row { display: flex; align-items: center; }
.flex1 { flex: 1; }
.ellipsis { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
</style>
