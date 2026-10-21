# -*- coding: utf-8 -*-
"""复现：结账选「会员余额」但不选会员，直接输金额收款 → 落库成什么样"""
import json
import urllib.request
import pymysql

BASE = 'http://127.0.0.1:8099/index.php?r=tblgoods/'
TOKEN = 'smoke-pay-local-2026'
HEADERS = {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + TOKEN}


_OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}))   # 绕开系统代理，直连本地


def api(route, payload):
    req = urllib.request.Request(BASE + route, data=json.dumps(payload).encode(), headers=HEADERS)
    with _OPENER.open(req, timeout=10) as resp:
        return json.loads(resp.read().decode())


def main():
    # 0. 本地库给店长发个临时 token（只动本地测试库）
    db = pymysql.connect(host='127.0.0.1', port=3306, user='wsluser', password='wsluser',
                         database='CashRegister', charset='utf8mb4', autocommit=True)
    cur = db.cursor()
    cur.execute("UPDATE tbl_cashiers SET token=%s, token_expires_at=DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id=4", (TOKEN,))

    # 1. 找两个在售商品
    cur.execute("SELECT id, name, price FROM tbl_products WHERE soldout=0 AND use_stock=0 ORDER BY id LIMIT 2")
    prods = cur.fetchall()
    print('商品:', prods)
    items = [{'productId': p[0], 'qty': 1} for p in prods]

    # 2. 开台 A05（id=37）
    r = api('table-open', {'tableId': 37, 'people': 2, 'operatorNo': 'GX0001'})
    print('开台:', r['success'], r.get('message', ''))
    order_id = (r.get('data') or {}).get('orderId') or (r.get('data') or {}).get('id')
    print('orderId:', order_id)

    # 3. 下单
    r = api('table-order-submit', {'orderId': order_id, 'items': items, 'operatorNo': 'GX0001'})
    print('下单:', r['success'], r.get('message', ''))

    cur.execute("SELECT Id, OrderNo, Status, Amount, Subtotal FROM tbl_orders WHERE Id=%s", (order_id,))
    print('订单:', cur.fetchone())

    # 4. 结账：支付方式选「会员余额」，但 memberId=0 / balanceUsed=0 / 不传任何会员信息，
    #    直接把应收金额当「现金实收」输进去（与截图操作一致）
    cur.execute("SELECT Amount FROM tbl_orders WHERE Id=%s", (order_id,))
    due = float(cur.fetchone()[0])
    r = api('table-checkout', {
        'orderId': order_id,
        'method': '会员余额',
        'amount': due,           # 右侧输入的实收金额
        'balanceUsed': 0,        # 没选会员 → 没有余额抵扣
        'operatorNo': 'GX0001',
        'remark': '复现：会员余额不选会员'
    })
    print('结账:', json.dumps(r, ensure_ascii=False)[:200])

    # 5. 看落库结果
    cur.execute("""SELECT Id, OrderNo, Status, PayMethod, ReceivedAmount, BalanceUsed,
                          MemberId, MemberName, Amount, ServiceFee
                     FROM tbl_orders WHERE Id=%s""", (order_id,))
    row = cur.fetchone()
    cols = [d[0] for d in cur.description]
    print('\n=== tbl_orders ===')
    print(dict(zip(cols, row)))

    cur.execute("""SELECT id, pay_seq, method, amount, balance_used, change_amount, member_id, member_name, status
                     FROM tbl_order_payment WHERE order_id=%s""", (order_id,))
    cols = [d[0] for d in cur.description]
    print('\n=== tbl_order_payment ===')
    for row in cur.fetchall():
        print(dict(zip(cols, row)))

    # 6. 订单详情接口怎么看这笔收款
    r = api('pos-order-detail', {'id': order_id})
    d = r.get('data') or {}
    print('\n=== pos-order-detail ===')
    print('memberName:', repr(d.get('memberName')), '| payMethod:', d.get('payMethod'))
    print('payments:', json.dumps(d.get('payments'), ensure_ascii=False))

    print('\n测试 orderId =', order_id, '（保留现场供核对，之后清理）')


if __name__ == '__main__':
    main()
