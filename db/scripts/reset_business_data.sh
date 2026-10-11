#!/usr/bin/env bash
# ==============================================================================
# 立收富餐饮系统 —— 生产库业务数据重置脚本（「从 0 开始测试」）
# ------------------------------------------------------------------------------
# 运行位置：阿里云 ECS 宿主机（8.140.244.156），因为它要用 docker exec 连 cr-mysql
# 用法：
#     bash reset_business_data.sh                    # 干跑：只报告，不动数据（默认）
#     bash reset_business_data.sh --apply            # 真清；会先自动全库备份，再要求输入 YES
#     bash reset_business_data.sh --apply --yes      # 真清，不交互确认（脚本化调用用）
#     bash reset_business_data.sh --keep-products    # 保留商品目录（只清流水）
#     bash reset_business_data.sh --keep-staff       # 保留全部员工账号
#     bash reset_business_data.sh --keep-account GX1027   # 额外保留某个工号（可重复）
#     bash reset_business_data.sh --apply --allow-config-wipe   # 连配置一起清（危险，见下）
#
# 安全设计：
#   1) 默认干跑，不加 --apply 绝不动数据；
#   2) --apply 时先做全库备份到 _backup/db-<时间戳>.sql.gz，备份失败/为 0 字节则中止；
#   3) 备份成功前不执行任何 DDL/DML；
#   4) 结尾自检：支付方式非空、权限非空、至少留 1 个管理员账号，否则大声报警。
#
# ⚠️ 涉及生产库的真实数据，执行前请确认这是你想要的。
# ==============================================================================
set -uo pipefail

# ------------------------------- 配置区 --------------------------------------
DB_NAME="CashRegister"
DB_CONTAINER="cr-mysql"
BACKUP_DIR="/opt/cashregister/_backup"

# 保留哪些角色的员工账号（清员工时不会动这些角色）。
# 老板/店长/管理员 至少留一个，否则清完没人能登录系统。
KEEP_ADMIN_ROLES="'老板','店长','管理员'"

# 额外要保留的工号（不限角色），命令行用 --keep-account GX1027 追加。
# 例：KDS 后厨屏用手机号 13600005511 登录，该号属于 GX0001（店长），已由角色规则保留，无需在此重复。
EXTRA_KEEP_ACCOUNTS=()

# 组开关：1 = 清空该组，0 = 保留
CLEAR_ORDERS=1      # 订单 / 收款 / 退款 / 交接班 / KDS票 / 打印队列 / 叫号 / 挂账 / 订金
CLEAR_CATALOG=1     # 商品 / 分类 / 套餐 / 规格 / 加料 / 档口分类映射 / 营销活动
CLEAR_MEMBERS=1     # 会员 / 会员流水 / 卡券 / 寄存
CLEAR_TABLES=1      # 桌台 / 预订
CLEAR_STOCK=1       # 库存 / 盘点 / 出入库 / 供应商 / 仓库
CLEAR_LOGS=1        # 操作日志 / 短信 / BI 汇总
CLEAR_STAFF=1       # 员工账号（保留 KEEP_ADMIN_ROLES，可用 --keep-staff 整组跳过）
CLEAR_DEVICES=0     # 设备与绑定：收银机绑定 / KDS设备 / 打印机 / 绑定码（默认保留，清了要重配）
CLEAR_CONFIG=0      # 配置：支付方式 / 权限 / 角色 / 店铺与系统设置（默认保留，清了系统不能用）

# ------------------------------- 表清单 --------------------------------------
G_ORDERS=(tbl_orders tbl_order_items tbl_order_payment tbl_order_refunds tbl_order_keys \
  tbl_CheckoutRequest tbl_CheckoutResponse tbl_credits tbl_deposits tbl_group_coupons \
  tbl_cart tbl_takeout_orders tbl_shopconfig_onlineorders tbl_orders_tongji \
  tbl_pickups tbl_call_queue tbl_kds_tickets tbl_print_tasks \
  tbl_shift tbl_shifts tbl_shift_cashouts)

G_CATALOG=(tbl_goods tbl_goods_category tbl_goods_combo tbl_goods_addon \
  tbl_goods_spec_group tbl_goods_spec_item tbl_combos tbl_combo_groups tbl_combo_items \
  tbl_addon_item tbl_addon_group tbl_products tbl_product_categories \
  stall_category_map tbl_promotions tbl_marketing_campaign)

G_MEMBERS=(tbl_members tbl_member_logs tbl_member_coupons tbl_storages)

G_TABLES=(tbl_tables tbl_reservations)

G_STOCK=(tbl_stock tbl_stock_counts tbl_stock_count_items tbl_stock_flows tbl_stock_log \
  tbl_stock_purchases tbl_stock_purchase_items tbl_stock_suppliers tbl_warehouse)

G_LOGS=(tbl_op_logs tbl_oplogs_archive tbl_oplog_daily tbl_sms_codes tbl_sms_outbox \
  BI_FoodDeliveryTime BI_TableOccupancyRate BI_TakeoutOrders BI_employees BI_goods BI_marketing)

G_DEVICES=(tbl_device_binds tbl_kds_devices tbl_printers tbl_bind_codes)

G_CONFIG=(tbl_Branch tbl_store tbl_stalls tbl_member_level tbl_service_fee_config \
  tbl_receipt_templates tbl_payment_methods tbl_perms tbl_roles tbl_role \
  tbl_role_permission tbl_system_settings tbl_shop_settings tbl_shop_config tbl_sys_shop_info)

# ------------------------------- 参数解析 ------------------------------------
APPLY=0; ASSUME_YES=0; ALLOW_CONFIG_WIPE=0
while [ $# -gt 0 ]; do
  case "$1" in
    --apply)             APPLY=1 ;;
    --yes|-y)            ASSUME_YES=1 ;;
    --keep-account)      shift; [ $# -gt 0 ] || { echo "--keep-account 后面要跟工号" >&2; exit 2; }
                         EXTRA_KEEP_ACCOUNTS+=("$1") ;;
    --keep-products)     CLEAR_CATALOG=0 ;;
    --keep-staff)        CLEAR_STAFF=0 ;;
    --keep-members)      CLEAR_MEMBERS=0 ;;
    --keep-orders)       CLEAR_ORDERS=0 ;;
    --keep-tables)       CLEAR_TABLES=0 ;;
    --keep-stock)        CLEAR_STOCK=0 ;;
    --keep-logs)         CLEAR_LOGS=0 ;;
    --wipe-devices)      CLEAR_DEVICES=1 ;;
    --wipe-config)       CLEAR_CONFIG=1 ;;
    --allow-config-wipe) ALLOW_CONFIG_WIPE=1 ;;
    -h|--help)           sed -n '2,30p' "$0"; exit 0 ;;
    *) echo "未知参数：$1（--help 看用法）" >&2; exit 2 ;;
  esac
  shift
done

# 员工删除条件：非管理员角色 且 不在额外保留清单里
STAFF_WHERE="role NOT IN ($KEEP_ADMIN_ROLES)"
if [ "${#EXTRA_KEEP_ACCOUNTS[@]}" -gt 0 ]; then
  extra=""
  for no in "${EXTRA_KEEP_ACCOUNTS[@]}"; do
    extra="${extra}${extra:+,}'$(printf '%s' "$no" | sed "s/'/''/g")'"
  done
  STAFF_WHERE="$STAFF_WHERE AND employee_no NOT IN ($extra)"
fi

if [ "$CLEAR_CONFIG" = "1" ] && [ "$ALLOW_CONFIG_WIPE" != "1" ]; then
  echo "拒绝执行：CLEAR_CONFIG=1 会清掉支付方式/权限/角色/店铺设置，系统将无法使用。" >&2
  echo "          确认要这样做，请追加 --allow-config-wipe" >&2
  exit 2
fi

BOLD=$'\033[1m'; RED=$'\033[31m'; YEL=$'\033[33m'; GRN=$'\033[32m'; RST=$'\033[0m'

# ------------------------------- 连接与工具 ----------------------------------
command -v docker >/dev/null || { echo "${RED}找不到 docker，请在本脚本所在的 ECS 宿主机上运行。${RST}" >&2; exit 1; }
if ! docker ps --format '{{.Names}}' | grep -qx "$DB_CONTAINER"; then
  echo "${RED}容器 $DB_CONTAINER 未在运行，已中止。${RST}" >&2; exit 1
fi

PASS=$(docker inspect "$DB_CONTAINER" --format '{{range .Config.Env}}{{println .}}{{end}}' \
       | sed -n 's/^MYSQL_ROOT_PASSWORD=//p')
[ -n "$PASS" ] || { echo "${RED}取不到 MySQL root 口令，已中止。${RST}" >&2; exit 1; }

MYSQL() { docker exec -e MYSQL_PWD="$PASS" "$DB_CONTAINER" mysql -uroot --default-character-set=utf8mb4 -N -B "$@"; }

# 统计一张表的行数
rowcount() { MYSQL "$DB_NAME" -e "SELECT COUNT(*) FROM \`$1\`;" 2>/dev/null || echo "-"; }

# 按当前开关算出「要清空的表」清单
declare -a TARGETS=()
add_group() { local flag="$1"; shift; [ "$flag" = "1" ] && TARGETS+=("$@"); }
add_group "$CLEAR_ORDERS"   "${G_ORDERS[@]}"
add_group "$CLEAR_CATALOG"  "${G_CATALOG[@]}"
add_group "$CLEAR_MEMBERS"  "${G_MEMBERS[@]}"
add_group "$CLEAR_TABLES"   "${G_TABLES[@]}"
add_group "$CLEAR_STOCK"    "${G_STOCK[@]}"
add_group "$CLEAR_LOGS"     "${G_LOGS[@]}"
add_group "$CLEAR_DEVICES"  "${G_DEVICES[@]}"
add_group "$CLEAR_CONFIG"   "${G_CONFIG[@]}"

# 只保留确实存在于库里的表
declare -a EXIST=()
for t in "${TARGETS[@]}"; do
  [ "$(MYSQL -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME' AND table_name='$t';" 2>/dev/null)" = "1" ] \
    && EXIST+=("$t")
done

# ------------------------------- 报告 ----------------------------------------
echo "${BOLD}=== 立收富 生产库业务数据重置 ================${RST}"
echo "库：$DB_NAME @ 容器 $DB_CONTAINER"
echo "模式：$([ "$APPLY" = "1" ] && echo "${RED}【真清 APPLY】${RST}" || echo "${GRN}【干跑 DRY-RUN，不会改数据】${RST}")"
echo "组开关：订单=$CLEAR_ORDERS 商品=$CLEAR_CATALOG 会员=$CLEAR_MEMBERS 桌台=$CLEAR_TABLES"
echo "        库存=$CLEAR_STOCK 日志=$CLEAR_LOGS 员工=$CLEAR_STAFF 设备=$CLEAR_DEVICES 配置=$CLEAR_CONFIG"
echo
printf "${BOLD}%-34s %10s${RST}\n" "表名" "现有行数"
total=0
for t in "${EXIST[@]}"; do
  n=$(rowcount "$t"); printf "%-34s %10s\n" "$t" "$n"
  [[ "$n" =~ ^[0-9]+$ ]] && total=$((total + n))
done
echo "-------------------------------------------------------"
printf "${BOLD}%-34s %10s${RST}\n" "共 ${#EXIST[@]} 张表 / 合计" "$total"

if [ "$CLEAR_STAFF" = "1" ]; then
  echo
  echo "${BOLD}员工账号：保留 $KEEP_ADMIN_ROLES${EXTRA_KEEP_ACCOUNTS:+ + ${EXTRA_KEEP_ACCOUNTS[*]}}${RST}"
  MYSQL "$DB_NAME" -e "SELECT employee_no, name, role, status, phone FROM tbl_cashiers ORDER BY role, employee_no;" \
    | awk -F'\t' '{printf "   %-10s %-12s %-8s %-6s %s\n", $1, $2, $3, $4, $5}'
  echo "   将执行：DELETE FROM tbl_cashiers WHERE $STAFF_WHERE;"
fi
if [ "$CLEAR_CONFIG" = "0" ]; then
  echo
  echo "${GRN}保留（不清）：${RST}支付方式 tbl_payment_methods / 权限 tbl_perms / 角色 tbl_roles,tbl_role /"
  echo "              店铺与系统设置 / 档口 tbl_stalls / 会员等级 tbl_member_level"
fi
if [ "$CLEAR_DEVICES" = "0" ]; then
  echo "${GRN}保留（不清）：${RST}收银机绑定 tbl_device_binds / KDS设备 tbl_kds_devices / 打印机 tbl_printers / 绑定码 tbl_bind_codes"
fi

if [ "$APPLY" != "1" ]; then
  echo
  echo "${YEL}这是干跑。确认无误后执行：${RST}"
  echo "    bash $0 --apply"
  exit 0
fi

# ------------------------------- 交互确认 ------------------------------------
if [ "$ASSUME_YES" != "1" ]; then
  echo
  echo "${RED}${BOLD}⚠️  即将清空上述 ${#EXIST[@]} 张表的全部数据（恢复需用备份，且期间任何客户端写入会丢失）。${RST}"
  printf "确认请输入大写 YES 后回车："
  read -r ans
  [ "$ans" = "YES" ] || { echo "已取消。"; exit 1; }
fi

# ------------------------------- 备份 ----------------------------------------
mkdir -p "$BACKUP_DIR"
TS=$(date +%Y%m%d-%H%M%S)
BK="$BACKUP_DIR/db-$TS.sql.gz"
echo
echo "${BOLD}[1/4] 全库备份 → $BK${RST}"
if ! docker exec "$DB_CONTAINER" sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" \
      --single-transaction --routines --triggers --databases '"$DB_NAME" | gzip > "$BK"; then
  echo "${RED}备份失败，未做任何改动，已中止。${RST}" >&2; rm -f "$BK"; exit 1
fi
if ! gzip -t "$BK" 2>/dev/null || [ ! -s "$BK" ]; then
  echo "${RED}备份文件校验不通过，未做任何改动，已中止。${RST}" >&2; exit 1
fi
echo "    备份完成：$(du -h "$BK" | cut -f1)"

# ------------------------------- 执行 ----------------------------------------
echo "${BOLD}[2/4] 清空 ${#EXIST[@]} 张表${RST}"
{
  echo "SET FOREIGN_KEY_CHECKS=0;"
  for t in "${EXIST[@]}"; do echo "TRUNCATE TABLE \`$t\`;"; done
  if [ "$CLEAR_STAFF" = "1" ]; then
    echo "DELETE FROM tbl_cashiers WHERE $STAFF_WHERE;"
  fi
  echo "SET FOREIGN_KEY_CHECKS=1;"
} | docker exec -i -e MYSQL_PWD="$PASS" "$DB_CONTAINER" mysql -uroot --default-character-set=utf8mb4 "$DB_NAME" \
  || { echo "${RED}执行出错（备份仍在 $BK，可手工恢复）。${RST}" >&2; exit 1; }
echo "    完成。"

# ------------------------------- 自检 ----------------------------------------
echo "${BOLD}[3/4] 自检${RST}"
fail=0
pm=$(MYSQL "$DB_NAME" -e "SELECT COUNT(*) FROM tbl_payment_methods;" 2>/dev/null || echo 0)
pe=$(MYSQL "$DB_NAME" -e "SELECT COUNT(*) FROM tbl_perms;" 2>/dev/null || echo 0)
adm=$(MYSQL "$DB_NAME" -e "SELECT COUNT(*) FROM tbl_cashiers WHERE role IN ($KEEP_ADMIN_ROLES);" 2>/dev/null || echo 0)
chk() { if [ "$2" -gt 0 ] 2>/dev/null; then echo "    ${GRN}OK${RST}   $1 = $2"; else echo "    ${RED}异常${RST} $1 = $2"; fail=1; fi; }
chk "支付方式 tbl_payment_methods" "$pm"
chk "权限清单 tbl_perms"            "$pe"
chk "可用管理员账号 tbl_cashiers"    "$adm"
if [ "$adm" -gt 0 ] 2>/dev/null; then
  echo "    保留的管理员："
  MYSQL "$DB_NAME" -e "SELECT employee_no,name,role FROM tbl_cashiers ORDER BY role;" | awk -F'\t' '{printf "      %-12s %-10s %s\n",$1,$2,$3}'
fi

echo
echo "${BOLD}[4/4] 结果${RST}"
printf "%-34s %10s\n" "表名" "剩余行数"
for t in "${EXIST[@]}"; do printf "%-34s %10s\n" "$t" "$(rowcount "$t")"; done
echo
echo "备份：$BK"
if [ "$fail" = "1" ]; then
  echo "${RED}${BOLD}自检未通过，请立即检查（备份可用于回滚）。${RST}"; exit 1
fi
echo "${GRN}${BOLD}完成：数据已重置，系统仍可登录与收款。${RST}"
echo "提示：客户端若缓存了旧数据，重启收银端并清 WebView2 的 Cache（保留 Local Storage）。"
