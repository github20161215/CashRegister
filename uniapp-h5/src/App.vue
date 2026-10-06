<script>
import { useOrderStore } from '@/store/index.js'

export default {
  onLaunch: function() {
    // 初始化全局配置（API 地址可在 storage 里覆盖，默认自动探测）
    try {
      if (!uni.getStorageSync('app_config')) {
        uni.setStorageSync('app_config', {
          language: 'zh-CN'
          // api_base 不预设 → request.js 按运行环境自动探测（同源 / 8081）
        })
      }
    } catch (e) { /* ignore */ }
    // 恢复会员登录态
    try {
      useOrderStore().restoreMember()
    } catch (e) { /* pinia 可能未就绪，页面里会再恢复 */ }
  }
}
</script>

<style>
page {
  background-color: #F6F7FA;
  font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif;
  color: #0F172A;
  font-size: 14px;
  -webkit-font-smoothing: antialiased;
}

/* ===== 通用 ===== */
.card {
  background: #fff;
  border-radius: 14px;
  border: 1px solid #E8EDF5;
  padding: 16px;
  box-sizing: border-box;
}
.mt { margin-top: 12px; }
.row { display: flex; align-items: center; }
.between { display: flex; align-items: center; justify-content: space-between; }
.grow { flex: 1; min-width: 0; }

/* 主色按钮（食欲橙，与收银端蓝区分） */
.btn-orange {
  height: 50px;
  border-radius: 14px;
  background: linear-gradient(135deg, #FB923C, #EA580C);
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 16px;
  font-weight: 600;
  border: none;
  line-height: 50px;
}
.btn-orange.off {
  background: #E2E8F0;
  color: #94A3B8;
}
.btn-orange.btn-plain {
  background: #fff;
  color: #EA580C;
  border: 1.5px solid #FBD9B5;
}
.btn-orange::after { border: none; }

/* 文字 */
.t1 { color: #0F172A; }
.t2 { color: #475569; }
.t3 { color: #8A94A6; }
.dim { font-size: 12px; color: #8A94A6; }
.price { color: #EA580C; font-weight: 700; font-variant-numeric: tabular-nums; }

/* 标签 */
.tag {
  display: inline-block;
  font-size: 11px;
  border-radius: 6px;
  padding: 2.5px 8px;
  font-weight: 500;
  white-space: nowrap;
}
.tag-orange { background: #FEF2E7; color: #C2410C; }
.tag-green { background: #E7F8F1; color: #059669; }
.tag-gray { background: #F1F5F9; color: #64748B; }
.tag-amber { background: #FEF6E4; color: #B45309; }
.tag-red { background: #FEF2F2; color: #DC2626; }

/* 顶部导航栏（custom nav） */
.navbar {
  height: 50px;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 0 14px;
  background: #fff;
  border-bottom: 1px solid #E8EDF5;
}
.navbar .back {
  width: 22px;
  height: 22px;
  font-size: 20px;
  color: #0F172A;
  line-height: 22px;
}
.navbar h1 {
  font-size: 17px;
  font-weight: 600;
  letter-spacing: -0.3px;
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.navbar .rt { margin-left: auto; font-size: 13.5px; color: #8A94A6; }

/* 状态条 */
.statusbar { height: 24px; }

/* 店铺 logo（橙色渐变块 + 店字） */
.shoplogo {
  width: 46px;
  height: 46px;
  border-radius: 14px;
  background: linear-gradient(135deg, #F97316, #EA580C);
  display: flex;
  align-items: center;
  justify-content: center;
  color: #fff;
  font-size: 22px;
  font-weight: 600;
  flex: 0 0 auto;
}

/* 提示条 */
.hint {
  display: flex;
  gap: 8px;
  align-items: flex-start;
  background: #FFFBEB;
  border: 1px solid #FDE9B8;
  border-radius: 11px;
  padding: 11px 13px;
  font-size: 12px;
  color: #92700C;
  line-height: 1.6;
}
.hint.blue { background: #EFF5FF; border-color: #D3E2FD; color: #1D4ED8; }
.hint .ico { font-size: 14px; line-height: 1.5; }

/* 数量步进器 */
.stepper { display: flex; align-items: center; gap: 11px; flex: 0 0 auto; }
.stepper .sp {
  width: 26px;
  height: 26px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1.5px solid #E2E8F0;
  color: #64748B;
  font-size: 15px;
  line-height: 24px;
  text-align: center;
  background: #fff;
}
.stepper .sp.plus { background: #F97316; border-color: #F97316; color: #fff; }
.stepper .sp.mini { width: 22px; height: 22px; font-size: 13px; line-height: 20px; }
.stepper .num {
  font-size: 14.5px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  min-width: 16px;
  text-align: center;
}
</style>
