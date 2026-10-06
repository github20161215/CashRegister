<script>
export default {
  onLaunch() {
    // 初始化全局配置（后端地址 / 机器码 / 设备名）
    const config = uni.getStorageSync('app_config')
    if (!config) {
      uni.setStorageSync('app_config', {
        api_base: 'http://192.168.1.10:8081',
        machineCode: '',
        deviceName: '点餐宝'
      })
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
