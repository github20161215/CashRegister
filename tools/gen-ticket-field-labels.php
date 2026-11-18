<?php

declare(strict_types=1);

/**
 * 小票模板字段标签 23 语言生成器（2026-11-18）。
 *
 * 单一数据源：shared/i18n/ticket-field-labels.json
 * 产物：
 *   · backend-interface-yii2.0.55/print/TicketFieldLabels.php（PHP 预览/ESC-POS/编辑器）
 *   · CashRegister/UiStrings*.resx 的 TplField_* / TplType_* / TplGroup_* 键（C# GDI）
 *
 * 运行：php tools/gen-ticket-field-labels.php
 * 幂等：重复运行只会更新已有 Tpl* 键，不会产生重复。
 */

$root = dirname(__DIR__);
$locales = [
    'zh-CN', 'zh-TW', 'en-US', 'es-ES', 'ja-JP', 'ko-KR', 'th-TH', 'vi-VN',
    'ms-MY', 'id-ID', 'ar-SA', 'de-DE', 'fr-FR', 'pt-BR', 'it-IT', 'tr-TR',
    'ug-CN', 'ru-RU', 'lo-LA', 'km-KH', 'my-MM', 'fil-PH', 'bo-CN',
];

/** 可从既有 resx 复用的标签（语义一致） */
$seed = [
    'pickupNo' => 'PickupNo', 'tableNo' => 'TableLabel', 'people' => 'PersonCount',
    'orderNo' => 'OrderNoLabel', 'memberName' => 'Member', 'balance' => 'MemberBalance',
    'unitPrice' => 'ColumnUnitPrice', 'qty' => 'ColumnQty', 'itemNote' => 'RemarkLabel',
    'amountDue' => 'AmountDue', 'operator' => 'OperatorLabel', 'waiter' => 'Waiter',
    'address' => 'AddressLabel',
    // 单据标题/小票内动态标题：直接复用既有 Doc* 翻译
    'doc_cancel' => 'DocCancelShort', 'doc_refund' => 'DocRefund', 'doc_prebill' => 'DocPrebill',
    // 做法标签：TasteLabel 形如「做法：{0}」，去掉占位符和冒号
    'taste' => 'TasteLabel',
];

/** 每语言需要写入的标签（含对 seed 的覆盖） */
$T = [];

$T['zh-CN'] = [
    'image' => '顶部图片', 'docType' => '单据类型', 'shopName' => '店铺名称', 'subtitle' => '副标题',
    'pickupNo' => '取餐号', 'tableNo' => '桌台', 'people' => '就餐人数', 'source' => '来源',
    'orderNo' => '订单号', 'orderTime' => '订单时间',
    'memberCardNo' => '会员卡号', 'memberFaceNo' => '卡面号', 'memberName' => '会员姓名',
    'memberLevel' => '会员等级', 'memberPhone' => '手机号码', 'balance' => '账户余额', 'points' => '账户积分',
    'receiver' => '收货人', 'receiverPhone' => '联系电话', 'deliveryAddress' => '配送地址',
    'deliveryTime' => '指定时间',
    'items' => '菜品', 'unitPrice' => '单价', 'qty' => '数量', 'subtotal' => '小计',
    'itemNote' => '备注', 'itemNo' => '显示序号', 'itemNameOwnLine' => '菜品名称独占一行',
    'qtyUnit' => '数量显示单位', 'qtyBeforePrice' => '数量在单价前', 'comboDetail' => '套餐打印明细',
    'itemCount' => '菜品总数', 'total' => '消费合计', 'discount' => '优惠金额',
    'couponDiscount' => '优惠券抵扣', 'earnPoints' => '获得积分', 'amountDue' => '应付金额',
    'payment' => '支付信息', 'refundTotal' => '退款合计', 'refundMethod' => '退款方式',
    'rechargeAmount' => '充值金额', 'giftAmount' => '赠送金额', 'giftPoints' => '赠送积分',
    'creditedAmount' => '到账金额', 'remark' => '备注', 'operatedAt' => '操作时间',
    'operator' => '操作员', 'waiter' => '服务员', 'contact' => '联系方式', 'address' => '地址',
    'footer' => '脚注',
    'type_settle' => '结账单', 'type_recharge' => '充值单', 'type_exchange' => '兑换单',
    'type_guest' => '客单', 'type_cancel_refund' => '撤单/退单', 'type_kitchen' => '后厨单',
    'type_takeaway_merchant' => '外卖商家联', 'type_takeaway_customer' => '外卖顾客联',
    'type_takeaway_kitchen' => '外卖后厨联',
    'group_header' => '标题 / 单据区域', 'group_member' => '会员区域', 'group_items' => '菜品区域',
    'group_payment' => '支付 / 充值区域', 'group_bottom' => '底部区域',
    'people_line' => '{0} 人', 'item_count_line' => '共 {0} 件',
];

$T['zh-TW'] = [
    'image' => '頂部圖片', 'docType' => '單據類型', 'shopName' => '店鋪名稱', 'subtitle' => '副標題',
    'pickupNo' => '取餐號', 'tableNo' => '桌台', 'people' => '用餐人數', 'source' => '來源',
    'orderNo' => '訂單號', 'orderTime' => '訂單時間',
    'memberCardNo' => '會員卡號', 'memberFaceNo' => '卡面號', 'memberName' => '會員姓名',
    'memberLevel' => '會員等級', 'memberPhone' => '手機號碼', 'balance' => '帳戶餘額', 'points' => '帳戶積分',
    'receiver' => '收貨人', 'receiverPhone' => '聯絡電話', 'deliveryAddress' => '配送地址',
    'deliveryTime' => '指定時間',
    'items' => '菜品', 'unitPrice' => '單價', 'qty' => '數量', 'subtotal' => '小計',
    'itemNote' => '備註', 'itemNo' => '顯示序號', 'itemNameOwnLine' => '菜品名稱獨佔一行',
    'qtyUnit' => '數量顯示單位', 'qtyBeforePrice' => '數量在單價前', 'comboDetail' => '套餐列印明細',
    'itemCount' => '菜品總數', 'total' => '消費合計', 'discount' => '優惠金額',
    'couponDiscount' => '優惠券抵扣', 'earnPoints' => '獲得積分', 'amountDue' => '應付金額',
    'payment' => '支付資訊', 'refundTotal' => '退款合計', 'refundMethod' => '退款方式',
    'rechargeAmount' => '充值金額', 'giftAmount' => '贈送金額', 'giftPoints' => '贈送積分',
    'creditedAmount' => '到帳金額', 'remark' => '備註', 'operatedAt' => '操作時間',
    'operator' => '操作員', 'waiter' => '服務員', 'contact' => '聯絡方式', 'address' => '地址',
    'footer' => '腳註',
    'type_settle' => '結帳單', 'type_recharge' => '充值單', 'type_exchange' => '兌換單',
    'type_guest' => '客單', 'type_cancel_refund' => '撤單/退單', 'type_kitchen' => '後廚單',
    'type_takeaway_merchant' => '外賣商家聯', 'type_takeaway_customer' => '外賣顧客聯',
    'type_takeaway_kitchen' => '外賣後廚聯',
    'group_header' => '標題 / 單據區域', 'group_member' => '會員區域', 'group_items' => '菜品區域',
    'group_payment' => '支付 / 充值區域', 'group_bottom' => '底部區域',
    'people_line' => '{0} 人', 'item_count_line' => '共 {0} 件',
];

$T['en-US'] = [
    'image' => 'Top Image', 'docType' => 'Document Type', 'shopName' => 'Shop Name', 'subtitle' => 'Subtitle',
    'pickupNo' => 'Pickup No.', 'tableNo' => 'Table', 'people' => 'Guests', 'source' => 'Source',
    'orderNo' => 'Order No.', 'orderTime' => 'Order Time',
    'memberCardNo' => 'Member Card No.', 'memberFaceNo' => 'Card Face No.', 'memberName' => 'Member Name',
    'memberLevel' => 'Member Level', 'memberPhone' => 'Mobile Number', 'balance' => 'Account Balance',
    'points' => 'Account Points', 'receiver' => 'Recipient', 'receiverPhone' => 'Contact Phone',
    'deliveryAddress' => 'Delivery Address', 'deliveryTime' => 'Scheduled Time',
    'items' => 'Items', 'unitPrice' => 'Price', 'qty' => 'Qty', 'subtotal' => 'Subtotal',
    'itemNote' => 'Notes', 'itemNo' => 'Show Line No.', 'itemNameOwnLine' => 'Item Name on Own Line',
    'qtyUnit' => 'Show Quantity Unit', 'qtyBeforePrice' => 'Quantity Before Price',
    'comboDetail' => 'Print Combo Details', 'itemCount' => 'Item Count', 'total' => 'Total',
    'discount' => 'Discount', 'couponDiscount' => 'Coupon Discount', 'earnPoints' => 'Points Earned',
    'amountDue' => 'Amount Due', 'payment' => 'Payment', 'refundTotal' => 'Refund Total',
    'refundMethod' => 'Refund Method', 'rechargeAmount' => 'Recharge Amount', 'giftAmount' => 'Gift Amount',
    'giftPoints' => 'Gift Points', 'creditedAmount' => 'Credited Amount', 'remark' => 'Remark',
    'operatedAt' => 'Operation Time', 'operator' => 'Operator', 'waiter' => 'Server',
    'contact' => 'Contact', 'address' => 'Address', 'footer' => 'Footer',
    'type_settle' => 'Settlement Receipt', 'type_recharge' => 'Recharge Receipt',
    'type_exchange' => 'Exchange Receipt', 'type_guest' => 'Order Receipt',
    'type_cancel_refund' => 'Cancel / Refund', 'type_kitchen' => 'Kitchen Ticket',
    'type_takeaway_merchant' => 'Takeaway Merchant Copy', 'type_takeaway_customer' => 'Takeaway Customer Copy',
    'type_takeaway_kitchen' => 'Takeaway Kitchen Copy',
    'group_header' => 'Header / Document Area', 'group_member' => 'Member Area', 'group_items' => 'Items Area',
    'group_payment' => 'Payment / Recharge Area', 'group_bottom' => 'Footer Area',
    'people_line' => '{0} guests', 'item_count_line' => '{0} items',
];

$T['es-ES'] = [
    'image' => 'Imagen superior', 'docType' => 'Tipo de documento', 'shopName' => 'Nombre de la tienda',
    'subtitle' => 'Subtítulo', 'pickupNo' => 'N.º de recogida', 'tableNo' => 'Mesa', 'people' => 'Comensales',
    'source' => 'Origen', 'orderNo' => 'N.º de pedido', 'orderTime' => 'Hora del pedido',
    'memberCardNo' => 'N.º de tarjeta de socio', 'memberFaceNo' => 'N.º de cara de tarjeta',
    'memberName' => 'Nombre del socio', 'memberLevel' => 'Nivel de socio', 'memberPhone' => 'Número de móvil',
    'balance' => 'Saldo de la cuenta', 'points' => 'Puntos de la cuenta', 'receiver' => 'Destinatario',
    'receiverPhone' => 'Teléfono de contacto', 'deliveryAddress' => 'Dirección de entrega',
    'deliveryTime' => 'Hora programada', 'items' => 'Artículos', 'unitPrice' => 'Precio', 'qty' => 'Cant.',
    'subtotal' => 'Subtotal', 'itemNote' => 'Notas', 'itemNo' => 'Mostrar n.º de línea',
    'itemNameOwnLine' => 'Nombre del artículo en línea propia', 'qtyUnit' => 'Mostrar unidad de cantidad',
    'qtyBeforePrice' => 'Cantidad antes del precio', 'comboDetail' => 'Imprimir detalle del combo',
    'itemCount' => 'N.º de artículos', 'total' => 'Total', 'discount' => 'Descuento',
    'couponDiscount' => 'Descuento de cupón', 'earnPoints' => 'Puntos obtenidos', 'amountDue' => 'Importe a pagar',
    'payment' => 'Pago', 'refundTotal' => 'Total reembolsado', 'refundMethod' => 'Método de reembolso',
    'rechargeAmount' => 'Importe de recarga', 'giftAmount' => 'Importe de regalo', 'giftPoints' => 'Puntos de regalo',
    'creditedAmount' => 'Importe abonado', 'remark' => 'Observaciones', 'operatedAt' => 'Hora de operación',
    'operator' => 'Operador', 'waiter' => 'Camarero', 'contact' => 'Contacto', 'address' => 'Dirección',
    'footer' => 'Pie de página',
    'type_settle' => 'Recibo de cobro', 'type_recharge' => 'Recibo de recarga', 'type_exchange' => 'Recibo de canje',
    'type_guest' => 'Recibo de pedido', 'type_cancel_refund' => 'Cancelación / Reembolso',
    'type_kitchen' => 'Ticket de cocina', 'type_takeaway_merchant' => 'Copia del comercio (para llevar)',
    'type_takeaway_customer' => 'Copia del cliente (para llevar)', 'type_takeaway_kitchen' => 'Copia de cocina (para llevar)',
    'group_header' => 'Encabezado / Documento', 'group_member' => 'Socio', 'group_items' => 'Artículos',
    'group_payment' => 'Pago / Recarga', 'group_bottom' => 'Pie',
    'people_line' => '{0} personas', 'item_count_line' => '{0} artículos',
];

$T['ja-JP'] = [
    'image' => '上部画像', 'docType' => '伝票種別', 'shopName' => '店舗名', 'subtitle' => 'サブタイトル',
    'pickupNo' => '受け取り番号', 'tableNo' => 'テーブル', 'people' => '人数', 'source' => '出所',
    'orderNo' => '伝票番号', 'orderTime' => '注文時間', 'memberCardNo' => '会員カード番号',
    'memberFaceNo' => 'カード面番号', 'memberName' => '会員氏名', 'memberLevel' => '会員ランク',
    'memberPhone' => '携帯電話番号', 'balance' => '口座残高', 'points' => '口座ポイント',
    'receiver' => '受取人', 'receiverPhone' => '連絡先電話', 'deliveryAddress' => '配送先住所',
    'deliveryTime' => '指定時間', 'items' => '菜品', 'unitPrice' => '単価', 'qty' => '数量',
    'subtotal' => '小計', 'itemNote' => '備考', 'itemNo' => '行番号を表示',
    'itemNameOwnLine' => '品名を単独行に', 'qtyUnit' => '数量単位を表示',
    'qtyBeforePrice' => '数量を単価の前に', 'comboDetail' => 'セット明細を印刷',
    'itemCount' => '菜品数', 'total' => '合計', 'discount' => '割引額',
    'couponDiscount' => 'クーポン割引', 'earnPoints' => '獲得ポイント', 'amountDue' => '請求金額',
    'payment' => '支払情報', 'refundTotal' => '返金合計', 'refundMethod' => '返金方法',
    'rechargeAmount' => 'チャージ金額', 'giftAmount' => 'おまけ金額', 'giftPoints' => 'おまけポイント',
    'creditedAmount' => '入金額', 'remark' => '備考', 'operatedAt' => '操作時間',
    'operator' => '操作者', 'waiter' => 'ホール担当', 'contact' => '連絡先', 'address' => '住所',
    'footer' => 'フッター',
    'type_settle' => '会計レシート', 'type_recharge' => 'チャージレシート', 'type_exchange' => '交換レシート',
    'type_guest' => '注文レシート', 'type_cancel_refund' => '取消 / 返金', 'type_kitchen' => '厨房伝票',
    'type_takeaway_merchant' => 'テイクアウト店舗控え', 'type_takeaway_customer' => 'テイクアウト客控え',
    'type_takeaway_kitchen' => 'テイクアウト厨房控え',
    'group_header' => 'ヘッダー / 伝票', 'group_member' => '会員', 'group_items' => '菜品',
    'group_payment' => '支払 / チャージ', 'group_bottom' => 'フッター',
    'people_line' => '{0} 名', 'item_count_line' => '計 {0} 点',
];

$T['ko-KR'] = [
    'image' => '상단 이미지', 'docType' => '전표 유형', 'shopName' => '매장명', 'subtitle' => '부제목',
    'pickupNo' => '픽업 번호', 'tableNo' => '테이블', 'people' => '인원', 'source' => '출처',
    'orderNo' => '주문 번호', 'orderTime' => '주문 시간', 'memberCardNo' => '회원 카드 번호',
    'memberFaceNo' => '카드 앞면 번호', 'memberName' => '회원 이름', 'memberLevel' => '회원 등급',
    'memberPhone' => '휴대폰 번호', 'balance' => '계정 잔액', 'points' => '계정 포인트',
    'receiver' => '수령인', 'receiverPhone' => '연락처 전화', 'deliveryAddress' => '배송 주소',
    'deliveryTime' => '지정 시간', 'items' => '품목', 'unitPrice' => '단가', 'qty' => '수량',
    'subtotal' => '소계', 'itemNote' => '비고', 'itemNo' => '줄 번호 표시',
    'itemNameOwnLine' => '품목명 별도 줄', 'qtyUnit' => '수량 단위 표시',
    'qtyBeforePrice' => '수량을 단가 앞에', 'comboDetail' => '세트 상세 인쇄',
    'itemCount' => '품목 수', 'total' => '합계', 'discount' => '할인 금액',
    'couponDiscount' => '쿠폰 할인', 'earnPoints' => '적립 포인트', 'amountDue' => '결제 금액',
    'payment' => '결제 정보', 'refundTotal' => '환불 합계', 'refundMethod' => '환불 방법',
    'rechargeAmount' => '충전 금액', 'giftAmount' => '증정 금액', 'giftPoints' => '증정 포인트',
    'creditedAmount' => '입금 금액', 'remark' => '비고', 'operatedAt' => '처리 시간',
    'operator' => '처리자', 'waiter' => '서버', 'contact' => '연락처', 'address' => '주소',
    'footer' => '하단 문구',
    'type_settle' => '결제 영수증', 'type_recharge' => '충전 영수증', 'type_exchange' => '교환 영수증',
    'type_guest' => '주문 영수증', 'type_cancel_refund' => '취소 / 환불', 'type_kitchen' => '주방 전표',
    'type_takeaway_merchant' => '배달 매장용', 'type_takeaway_customer' => '배달 고객용',
    'type_takeaway_kitchen' => '배달 주방용',
    'group_header' => '머리글 / 전표', 'group_member' => '회원', 'group_items' => '품목',
    'group_payment' => '결제 / 충전', 'group_bottom' => '하단',
    'people_line' => '{0} 명', 'item_count_line' => '총 {0}개',
];

$T['th-TH'] = [
    'image' => 'ภาพด้านบน', 'docType' => 'ประเภทเอกสาร', 'shopName' => 'ชื่อร้าน', 'subtitle' => 'หัวข้อย่อย',
    'pickupNo' => 'หมายเลขรับอาหาร', 'tableNo' => 'โต๊ะ', 'people' => 'จำนวนท่าน', 'source' => 'แหล่งที่มา',
    'orderNo' => 'เลขที่ออเดอร์', 'orderTime' => 'เวลาสั่ง', 'memberCardNo' => 'หมายเลขบัตรสมาชิก',
    'memberFaceNo' => 'หมายเลขหน้าการ์ด', 'memberName' => 'ชื่อสมาชิก', 'memberLevel' => 'ระดับสมาชิก',
    'memberPhone' => 'หมายเลขมือถือ', 'balance' => 'ยอดคงเหลือบัญชี', 'points' => 'คะแนนบัญชี',
    'receiver' => 'ผู้รับ', 'receiverPhone' => 'โทรศัพท์ติดต่อ', 'deliveryAddress' => 'ที่อยู่จัดส่ง',
    'deliveryTime' => 'เวลาที่กำหนด', 'items' => 'รายการอาหาร', 'unitPrice' => 'ราคาต่อหน่วย',
    'qty' => 'จำนวน', 'subtotal' => 'ยอดย่อย', 'itemNote' => 'หมายเหตุ', 'itemNo' => 'แสดงลำดับ',
    'itemNameOwnLine' => 'ชื่อเมนูแยกบรรทัด', 'qtyUnit' => 'แสดงหน่วยจำนวน',
    'qtyBeforePrice' => 'จำนวนก่อนราคา', 'comboDetail' => 'พิมพ์รายละเอียดชุด',
    'itemCount' => 'จำนวนรายการ', 'total' => 'ยอดรวม', 'discount' => 'ส่วนลด',
    'couponDiscount' => 'ส่วนลดคูปอง', 'earnPoints' => 'คะแนนที่ได้รับ', 'amountDue' => 'ยอดที่ต้องชำระ',
    'payment' => 'ข้อมูลชำระเงิน', 'refundTotal' => 'ยอดคืนเงินรวม', 'refundMethod' => 'วิธีคืนเงิน',
    'rechargeAmount' => 'จำนวนเงินเติม', 'giftAmount' => 'จำนวนเงินแถม', 'giftPoints' => 'คะแนนแถม',
    'creditedAmount' => 'จำนวนเงินเข้าบัญชี', 'remark' => 'หมายเหตุ', 'operatedAt' => 'เวลาดำเนินการ',
    'operator' => 'ผู้ดำเนินการ', 'waiter' => 'พนักงานเสิร์ฟ', 'contact' => 'ช่องทางติดต่อ',
    'address' => 'ที่อยู่', 'footer' => 'ข้อความท้ายบิล',
    'type_settle' => 'ใบเสร็จชำระเงิน', 'type_recharge' => 'ใบเสร็จเติมเงิน', 'type_exchange' => 'ใบเสร็จแลกของ',
    'type_guest' => 'ใบเสร็จลูกค้า', 'type_cancel_refund' => 'ยกเลิก / คืนเงิน', 'type_kitchen' => 'ใบสั่งครัว',
    'type_takeaway_merchant' => 'สำเนาร้าน (เดลิเวอรี)', 'type_takeaway_customer' => 'สำเนาลูกค้า (เดลิเวอรี)',
    'type_takeaway_kitchen' => 'สำเนาครัว (เดลิเวอรี)',
    'group_header' => 'หัวบิล / เอกสาร', 'group_member' => 'สมาชิก', 'group_items' => 'รายการอาหาร',
    'group_payment' => 'ชำระเงิน / เติมเงิน', 'group_bottom' => 'ส่วนท้าย',
    'people_line' => '{0} ท่าน', 'item_count_line' => 'รวม {0} รายการ',
];

$T['vi-VN'] = [
    'image' => 'Ảnh đầu trang', 'docType' => 'Loại chứng từ', 'shopName' => 'Tên cửa hàng',
    'subtitle' => 'Tiêu đề phụ', 'pickupNo' => 'Số nhận hàng', 'tableNo' => 'Bàn', 'people' => 'Số khách',
    'source' => 'Nguồn', 'orderNo' => 'Số đơn', 'orderTime' => 'Thời gian đặt hàng',
    'memberCardNo' => 'Số thẻ hội viên', 'memberFaceNo' => 'Số mặt thẻ', 'memberName' => 'Tên hội viên',
    'memberLevel' => 'Hạng hội viên', 'memberPhone' => 'Số điện thoại', 'balance' => 'Số dư tài khoản',
    'points' => 'Điểm tài khoản', 'receiver' => 'Người nhận', 'receiverPhone' => 'Điện thoại liên hệ',
    'deliveryAddress' => 'Địa chỉ giao hàng', 'deliveryTime' => 'Thời gian chỉ định',
    'items' => 'Món', 'unitPrice' => 'Đơn giá', 'qty' => 'SL', 'subtotal' => 'Tạm tính',
    'itemNote' => 'Ghi chú', 'itemNo' => 'Hiện số thứ tự', 'itemNameOwnLine' => 'Tên món riêng dòng',
    'qtyUnit' => 'Hiện đơn vị số lượng', 'qtyBeforePrice' => 'Số lượng trước đơn giá',
    'comboDetail' => 'In chi tiết combo', 'itemCount' => 'Tổng số món', 'total' => 'Tổng cộng',
    'discount' => 'Giảm giá', 'couponDiscount' => 'Giảm giá phiếu', 'earnPoints' => 'Điểm nhận được',
    'amountDue' => 'Số tiền phải trả', 'payment' => 'Thông tin thanh toán', 'refundTotal' => 'Tổng hoàn tiền',
    'refundMethod' => 'Phương thức hoàn tiền', 'rechargeAmount' => 'Số tiền nạp', 'giftAmount' => 'Số tiền tặng',
    'giftPoints' => 'Điểm tặng', 'creditedAmount' => 'Số tiền vào tài khoản', 'remark' => 'Ghi chú',
    'operatedAt' => 'Thời gian thao tác', 'operator' => 'Người thao tác', 'waiter' => 'Nhân viên phục vụ',
    'contact' => 'Liên hệ', 'address' => 'Địa chỉ', 'footer' => 'Chân trang',
    'type_settle' => 'Hóa đơn thanh toán', 'type_recharge' => 'Hóa đơn nạp tiền', 'type_exchange' => 'Hóa đơn đổi quà',
    'type_guest' => 'Hóa đơn khách', 'type_cancel_refund' => 'Hủy / Hoàn tiền', 'type_kitchen' => 'Phiếu bếp',
    'type_takeaway_merchant' => 'Bản lưu cửa hàng (mang đi)', 'type_takeaway_customer' => 'Bản lưu khách (mang đi)',
    'type_takeaway_kitchen' => 'Bản lưu bếp (mang đi)',
    'group_header' => 'Đầu trang / Chứng từ', 'group_member' => 'Hội viên', 'group_items' => 'Món ăn',
    'group_payment' => 'Thanh toán / Nạp tiền', 'group_bottom' => 'Cuối trang',
    'people_line' => '{0} người', 'item_count_line' => 'Tổng {0} món',
];

$T['ms-MY'] = [
    'image' => 'Imej atas', 'docType' => 'Jenis dokumen', 'shopName' => 'Nama kedai', 'subtitle' => 'Sari kata',
    'pickupNo' => 'No. ambil', 'tableNo' => 'Meja', 'people' => 'Bilangan tetamu', 'source' => 'Sumber',
    'orderNo' => 'No. pesanan', 'orderTime' => 'Masa pesanan', 'memberCardNo' => 'No. kad ahli',
    'memberFaceNo' => 'No. muka kad', 'memberName' => 'Nama ahli', 'memberLevel' => 'Tahap ahli',
    'memberPhone' => 'Nombor telefon bimbit', 'balance' => 'Baki akaun', 'points' => 'Mata akaun',
    'receiver' => 'Penerima', 'receiverPhone' => 'Telefon hubungan', 'deliveryAddress' => 'Alamat penghantaran',
    'deliveryTime' => 'Masa ditetapkan', 'items' => 'Item', 'unitPrice' => 'Harga', 'qty' => 'Kuantiti',
    'subtotal' => 'Jumlah kecil', 'itemNote' => 'Catatan', 'itemNo' => 'Tunjuk no. baris',
    'itemNameOwnLine' => 'Nama item baris sendiri', 'qtyUnit' => 'Tunjuk unit kuantiti',
    'qtyBeforePrice' => 'Kuantiti sebelum harga', 'comboDetail' => 'Cetak butiran set',
    'itemCount' => 'Bilangan item', 'total' => 'Jumlah', 'discount' => 'Diskaun',
    'couponDiscount' => 'Diskaun kupon', 'earnPoints' => 'Mata diperoleh', 'amountDue' => 'Jumlah perlu bayar',
    'payment' => 'Maklumat bayaran', 'refundTotal' => 'Jumlah bayaran balik', 'refundMethod' => 'Kaedah bayaran balik',
    'rechargeAmount' => 'Jumlah tambah nilai', 'giftAmount' => 'Jumlah hadiah', 'giftPoints' => 'Mata hadiah',
    'creditedAmount' => 'Jumlah dikreditkan', 'remark' => 'Catatan', 'operatedAt' => 'Masa operasi',
    'operator' => 'Pengendali', 'waiter' => 'Pelayan', 'contact' => 'Hubungan', 'address' => 'Alamat',
    'footer' => 'Pengaki',
    'type_settle' => 'Resit penyelesaian', 'type_recharge' => 'Resit tambah nilai', 'type_exchange' => 'Resit penukaran',
    'type_guest' => 'Resit pesanan', 'type_cancel_refund' => 'Batal / Bayar balik', 'type_kitchen' => 'Tiket dapur',
    'type_takeaway_merchant' => 'Salinan kedai (bawa pulang)', 'type_takeaway_customer' => 'Salinan pelanggan (bawa pulang)',
    'type_takeaway_kitchen' => 'Salinan dapur (bawa pulang)',
    'group_header' => 'Pengepala / Dokumen', 'group_member' => 'Ahli', 'group_items' => 'Item',
    'group_payment' => 'Bayaran / Tambah nilai', 'group_bottom' => 'Pengaki',
    'people_line' => '{0} orang', 'item_count_line' => '{0} item',
];

$T['id-ID'] = [
    'image' => 'Gambar atas', 'docType' => 'Jenis dokumen', 'shopName' => 'Nama toko', 'subtitle' => 'Subjudul',
    'pickupNo' => 'No. pengambilan', 'tableNo' => 'Meja', 'people' => 'Jumlah tamu', 'source' => 'Sumber',
    'orderNo' => 'No. pesanan', 'orderTime' => 'Waktu pesanan', 'memberCardNo' => 'No. kartu anggota',
    'memberFaceNo' => 'No. muka kartu', 'memberName' => 'Nama anggota', 'memberLevel' => 'Level anggota',
    'memberPhone' => 'Nomor ponsel', 'balance' => 'Saldo akun', 'points' => 'Poin akun',
    'receiver' => 'Penerima', 'receiverPhone' => 'Telepon kontak', 'deliveryAddress' => 'Alamat pengiriman',
    'deliveryTime' => 'Waktu ditentukan', 'items' => 'Item', 'unitPrice' => 'Harga', 'qty' => 'Jumlah',
    'subtotal' => 'Subtotal', 'itemNote' => 'Catatan', 'itemNo' => 'Tampilkan no. baris',
    'itemNameOwnLine' => 'Nama item baris sendiri', 'qtyUnit' => 'Tampilkan satuan jumlah',
    'qtyBeforePrice' => 'Jumlah sebelum harga', 'comboDetail' => 'Cetak detail paket',
    'itemCount' => 'Jumlah item', 'total' => 'Total', 'discount' => 'Diskon',
    'couponDiscount' => 'Diskon kupon', 'earnPoints' => 'Poin diperoleh', 'amountDue' => 'Jumlah harus dibayar',
    'payment' => 'Info pembayaran', 'refundTotal' => 'Total pengembalian', 'refundMethod' => 'Metode pengembalian',
    'rechargeAmount' => 'Jumlah isi ulang', 'giftAmount' => 'Jumlah hadiah', 'giftPoints' => 'Poin hadiah',
    'creditedAmount' => 'Jumlah dikreditkan', 'remark' => 'Catatan', 'operatedAt' => 'Waktu operasi',
    'operator' => 'Operator', 'waiter' => 'Pelayan', 'contact' => 'Kontak', 'address' => 'Alamat',
    'footer' => 'Catatan kaki',
    'type_settle' => 'Struk pembayaran', 'type_recharge' => 'Struk isi ulang', 'type_exchange' => 'Struk penukaran',
    'type_guest' => 'Struk pesanan', 'type_cancel_refund' => 'Batal / Pengembalian', 'type_kitchen' => 'Tiket dapur',
    'type_takeaway_merchant' => 'Salinan merchant (bawa pulang)', 'type_takeaway_customer' => 'Salinan pelanggan (bawa pulang)',
    'type_takeaway_kitchen' => 'Salinan dapur (bawa pulang)',
    'group_header' => 'Header / Dokumen', 'group_member' => 'Anggota', 'group_items' => 'Item',
    'group_payment' => 'Pembayaran / Isi ulang', 'group_bottom' => 'Kaki',
    'people_line' => '{0} orang', 'item_count_line' => '{0} item',
];

$T['ar-SA'] = [
    'image' => 'صورة علوية', 'docType' => 'نوع المستند', 'shopName' => 'اسم المتجر', 'subtitle' => 'عنوان فرعي',
    'pickupNo' => 'رقم الاستلام', 'tableNo' => 'الطاولة', 'people' => 'عدد الأشخاص', 'source' => 'المصدر',
    'orderNo' => 'رقم الطلب', 'orderTime' => 'وقت الطلب', 'memberCardNo' => 'رقم بطاقة العضوية',
    'memberFaceNo' => 'رقم وجه البطاقة', 'memberName' => 'اسم العضو', 'memberLevel' => 'مستوى العضوية',
    'memberPhone' => 'رقم الجوال', 'balance' => 'رصيد الحساب', 'points' => 'نقاط الحساب',
    'receiver' => 'المستلم', 'receiverPhone' => 'هاتف الاتصال', 'deliveryAddress' => 'عنوان التوصيل',
    'deliveryTime' => 'الوقت المحدد', 'items' => 'الأصناف', 'unitPrice' => 'سعر الوحدة', 'qty' => 'الكمية',
    'subtotal' => 'المجموع الفرعي', 'itemNote' => 'ملاحظات', 'itemNo' => 'إظهار رقم السطر',
    'itemNameOwnLine' => 'اسم الصنف في سطر مستقل', 'qtyUnit' => 'إظهار وحدة الكمية',
    'qtyBeforePrice' => 'الكمية قبل السعر', 'comboDetail' => 'طباعة تفاصيل الوجبة',
    'itemCount' => 'عدد الأصناف', 'total' => 'الإجمالي', 'discount' => 'الخصم',
    'couponDiscount' => 'خصم القسيمة', 'earnPoints' => 'النقاط المكتسبة', 'amountDue' => 'المبلغ المستحق',
    'payment' => 'معلومات الدفع', 'refundTotal' => 'إجمالي الاسترداد', 'refundMethod' => 'طريقة الاسترداد',
    'rechargeAmount' => 'مبلغ الشحن', 'giftAmount' => 'مبلغ الهدية', 'giftPoints' => 'نقاط الهدية',
    'creditedAmount' => 'المبلغ المقيد', 'remark' => 'ملاحظات', 'operatedAt' => 'وقت العملية',
    'operator' => 'المشغل', 'waiter' => 'النادل', 'contact' => 'جهة الاتصال', 'address' => 'العنوان',
    'footer' => 'تذييل',
    'type_settle' => 'إيصال التسوية', 'type_recharge' => 'إيصال إعادة الشحن', 'type_exchange' => 'إيصال الاستبدال',
    'type_guest' => 'إيصال الطلب', 'type_cancel_refund' => 'إلغاء / استرداد', 'type_kitchen' => 'تذكرة المطبخ',
    'type_takeaway_merchant' => 'نسخة المتجر (توصيل)', 'type_takeaway_customer' => 'نسخة العميل (توصيل)',
    'type_takeaway_kitchen' => 'نسخة المطبخ (توصيل)',
    'group_header' => 'الرأس / المستند', 'group_member' => 'العضوية', 'group_items' => 'الأصناف',
    'group_payment' => 'الدفع / الشحن', 'group_bottom' => 'التذييل',
    'people_line' => '{0} أشخاص', 'item_count_line' => '{0} أصناف',
];

$T['de-DE'] = [
    'image' => 'Kopfbild', 'docType' => 'Belegart', 'shopName' => 'Filialname', 'subtitle' => 'Untertitel',
    'pickupNo' => 'Abholnummer', 'tableNo' => 'Tisch', 'people' => 'Gäste', 'source' => 'Quelle',
    'orderNo' => 'Bestellnummer', 'orderTime' => 'Bestellzeit', 'memberCardNo' => 'Mitgliedskartennummer',
    'memberFaceNo' => 'Kartengesicht-Nr.', 'memberName' => 'Mitgliedsname', 'memberLevel' => 'Mitgliedsstufe',
    'memberPhone' => 'Mobilnummer', 'balance' => 'Kontostand', 'points' => 'Kontopunkte',
    'receiver' => 'Empfänger', 'receiverPhone' => 'Kontakttelefon', 'deliveryAddress' => 'Lieferadresse',
    'deliveryTime' => 'Geplante Zeit', 'items' => 'Artikel', 'unitPrice' => 'Preis', 'qty' => 'Menge',
    'subtotal' => 'Zwischensumme', 'itemNote' => 'Hinweise', 'itemNo' => 'Zeilennr. anzeigen',
    'itemNameOwnLine' => 'Artikelname in eigener Zeile', 'qtyUnit' => 'Mengeneinheit anzeigen',
    'qtyBeforePrice' => 'Menge vor Preis', 'comboDetail' => 'Kombi-Details drucken',
    'itemCount' => 'Artikelanzahl', 'total' => 'Gesamt', 'discount' => 'Rabatt',
    'couponDiscount' => 'Gutscheinrabatt', 'earnPoints' => 'Erhaltene Punkte', 'amountDue' => 'Zahlbetrag',
    'payment' => 'Zahlungsinfo', 'refundTotal' => 'Erstattungssumme', 'refundMethod' => 'Erstattungsart',
    'rechargeAmount' => 'Aufladebetrag', 'giftAmount' => 'Geschenkbetrag', 'giftPoints' => 'Geschenkpunkte',
    'creditedAmount' => 'Gutgeschriebener Betrag', 'remark' => 'Bemerkung', 'operatedAt' => 'Bedienzeit',
    'operator' => 'Bedienung', 'waiter' => 'Servicekraft', 'contact' => 'Kontakt', 'address' => 'Adresse',
    'footer' => 'Fußzeile',
    'type_settle' => 'Abrechnungsbon', 'type_recharge' => 'Aufladebon', 'type_exchange' => 'Umtauschbon',
    'type_guest' => 'Bestellbon', 'type_cancel_refund' => 'Storno / Erstattung', 'type_kitchen' => 'Küchenbon',
    'type_takeaway_merchant' => 'Händlerkopie (Außer Haus)', 'type_takeaway_customer' => 'Kundenkopie (Außer Haus)',
    'type_takeaway_kitchen' => 'Küchenkopie (Außer Haus)',
    'group_header' => 'Kopf / Beleg', 'group_member' => 'Mitglied', 'group_items' => 'Artikel',
    'group_payment' => 'Zahlung / Aufladung', 'group_bottom' => 'Fuß',
    'people_line' => '{0} Personen', 'item_count_line' => '{0} Artikel',
];

$T['fr-FR'] = [
    'image' => 'Image en haut', 'docType' => 'Type de document', 'shopName' => 'Nom du magasin',
    'subtitle' => 'Sous-titre', 'pickupNo' => 'N° de retrait', 'tableNo' => 'Table', 'people' => 'Convives',
    'source' => 'Source', 'orderNo' => 'N° de commande', 'orderTime' => 'Heure de commande',
    'memberCardNo' => 'N° de carte membre', 'memberFaceNo' => 'N° de face de carte', 'memberName' => 'Nom du membre',
    'memberLevel' => 'Niveau de membre', 'memberPhone' => 'Numéro de mobile', 'balance' => 'Solde du compte',
    'points' => 'Points du compte', 'receiver' => 'Destinataire', 'receiverPhone' => 'Téléphone de contact',
    'deliveryAddress' => 'Adresse de livraison', 'deliveryTime' => 'Heure prévue', 'items' => 'Articles',
    'unitPrice' => 'Prix', 'qty' => 'Qté', 'subtotal' => 'Sous-total', 'itemNote' => 'Remarques',
    'itemNo' => 'Afficher le n° de ligne', 'itemNameOwnLine' => "Nom de l'article sur sa propre ligne",
    'qtyUnit' => "Afficher l'unité de quantité", 'qtyBeforePrice' => 'Quantité avant le prix',
    'comboDetail' => 'Imprimer le détail du menu', 'itemCount' => "Nombre d'articles", 'total' => 'Total',
    'discount' => 'Remise', 'couponDiscount' => 'Remise coupon', 'earnPoints' => 'Points gagnés',
    'amountDue' => 'Montant à payer', 'payment' => 'Paiement', 'refundTotal' => 'Total remboursé',
    'refundMethod' => 'Mode de remboursement', 'rechargeAmount' => 'Montant de recharge',
    'giftAmount' => 'Montant offert', 'giftPoints' => 'Points offerts', 'creditedAmount' => 'Montant crédité',
    'remark' => 'Remarque', 'operatedAt' => "Heure de l'opération", 'operator' => 'Opérateur',
    'waiter' => 'Serveur', 'contact' => 'Contact', 'address' => 'Adresse', 'footer' => 'Pied de page',
    'type_settle' => 'Ticket de règlement', 'type_recharge' => 'Reçu de recharge', 'type_exchange' => "Reçu d'échange",
    'type_guest' => 'Reçu de commande', 'type_cancel_refund' => 'Annulation / Remboursement', 'type_kitchen' => 'Ticket de cuisine',
    'type_takeaway_merchant' => 'Copie commerçant (à emporter)', 'type_takeaway_customer' => 'Copie client (à emporter)',
    'type_takeaway_kitchen' => 'Copie cuisine (à emporter)',
    'group_header' => 'En-tête / Document', 'group_member' => 'Membre', 'group_items' => 'Articles',
    'group_payment' => 'Paiement / Recharge', 'group_bottom' => 'Pied',
    'people_line' => '{0} personnes', 'item_count_line' => '{0} articles',
];

$T['pt-BR'] = [
    'image' => 'Imagem superior', 'docType' => 'Tipo de documento', 'shopName' => 'Nome da loja',
    'subtitle' => 'Subtítulo', 'pickupNo' => 'N.º de retirada', 'tableNo' => 'Mesa', 'people' => 'Pessoas',
    'source' => 'Origem', 'orderNo' => 'N.º do pedido', 'orderTime' => 'Hora do pedido',
    'memberCardNo' => 'N.º do cartão de membro', 'memberFaceNo' => 'N.º da face do cartão',
    'memberName' => 'Nome do membro', 'memberLevel' => 'Nível de membro', 'memberPhone' => 'Número do celular',
    'balance' => 'Saldo da conta', 'points' => 'Pontos da conta', 'receiver' => 'Destinatário',
    'receiverPhone' => 'Telefone de contato', 'deliveryAddress' => 'Endereço de entrega',
    'deliveryTime' => 'Horário agendado', 'items' => 'Itens', 'unitPrice' => 'Preço', 'qty' => 'Qtd.',
    'subtotal' => 'Subtotal', 'itemNote' => 'Observações', 'itemNo' => 'Mostrar n.º da linha',
    'itemNameOwnLine' => 'Nome do item em linha própria', 'qtyUnit' => 'Mostrar unidade de quantidade',
    'qtyBeforePrice' => 'Quantidade antes do preço', 'comboDetail' => 'Imprimir detalhes do combo',
    'itemCount' => 'N.º de itens', 'total' => 'Total', 'discount' => 'Desconto',
    'couponDiscount' => 'Desconto do cupom', 'earnPoints' => 'Pontos ganhos', 'amountDue' => 'Valor a pagar',
    'payment' => 'Pagamento', 'refundTotal' => 'Total reembolsado', 'refundMethod' => 'Método de reembolso',
    'rechargeAmount' => 'Valor da recarga', 'giftAmount' => 'Valor do bônus', 'giftPoints' => 'Pontos de bônus',
    'creditedAmount' => 'Valor creditado', 'remark' => 'Observação', 'operatedAt' => 'Hora da operação',
    'operator' => 'Operador', 'waiter' => 'Garçom', 'contact' => 'Contato', 'address' => 'Endereço',
    'footer' => 'Rodapé',
    'type_settle' => 'Recibo de fechamento', 'type_recharge' => 'Recibo de recarga', 'type_exchange' => 'Recibo de troca',
    'type_guest' => 'Recibo de pedido', 'type_cancel_refund' => 'Cancelamento / Reembolso', 'type_kitchen' => 'Bilhete de cozinha',
    'type_takeaway_merchant' => 'Via do estabelecimento (delivery)', 'type_takeaway_customer' => 'Via do cliente (delivery)',
    'type_takeaway_kitchen' => 'Via da cozinha (delivery)',
    'group_header' => 'Cabeçalho / Documento', 'group_member' => 'Membro', 'group_items' => 'Itens',
    'group_payment' => 'Pagamento / Recarga', 'group_bottom' => 'Rodapé',
    'people_line' => '{0} pessoas', 'item_count_line' => '{0} itens',
];

$T['it-IT'] = [
    'image' => 'Immagine superiore', 'docType' => 'Tipo di documento', 'shopName' => 'Nome negozio',
    'subtitle' => 'Sottotitolo', 'pickupNo' => 'N. ritiro', 'tableNo' => 'Tavolo', 'people' => 'Coperti',
    'source' => 'Origine', 'orderNo' => 'N. ordine', 'orderTime' => 'Ora ordine',
    'memberCardNo' => 'N. carta socio', 'memberFaceNo' => 'N. faccia carta', 'memberName' => 'Nome socio',
    'memberLevel' => 'Livello socio', 'memberPhone' => 'Numero cellulare', 'balance' => 'Saldo conto',
    'points' => 'Punti conto', 'receiver' => 'Destinatario', 'receiverPhone' => 'Telefono di contatto',
    'deliveryAddress' => 'Indirizzo di consegna', 'deliveryTime' => 'Ora programmata', 'items' => 'Articoli',
    'unitPrice' => 'Prezzo', 'qty' => 'Qtà', 'subtotal' => 'Subtotale', 'itemNote' => 'Note',
    'itemNo' => 'Mostra n. riga', 'itemNameOwnLine' => 'Nome articolo su riga propria',
    'qtyUnit' => 'Mostra unità quantità', 'qtyBeforePrice' => 'Quantità prima del prezzo',
    'comboDetail' => 'Stampa dettagli combo', 'itemCount' => 'Numero articoli', 'total' => 'Totale',
    'discount' => 'Sconto', 'couponDiscount' => 'Sconto coupon', 'earnPoints' => 'Punti guadagnati',
    'amountDue' => 'Importo dovuto', 'payment' => 'Pagamento', 'refundTotal' => 'Totale rimborso',
    'refundMethod' => 'Metodo di rimborso', 'rechargeAmount' => 'Importo ricarica', 'giftAmount' => 'Importo omaggio',
    'giftPoints' => 'Punti omaggio', 'creditedAmount' => 'Importo accreditato', 'remark' => 'Nota',
    'operatedAt' => 'Ora operazione', 'operator' => 'Operatore', 'waiter' => 'Cameriere',
    'contact' => 'Contatto', 'address' => 'Indirizzo', 'footer' => 'Piè di pagina',
    'type_settle' => 'Scontrino di chiusura', 'type_recharge' => 'Ricevuta di ricarica', 'type_exchange' => 'Ricevuta di cambio',
    'type_guest' => 'Scontrino ordine', 'type_cancel_refund' => 'Annullamento / Rimborso', 'type_kitchen' => 'Biglietto cucina',
    'type_takeaway_merchant' => 'Copia esercente (asporto)', 'type_takeaway_customer' => 'Copia cliente (asporto)',
    'type_takeaway_kitchen' => 'Copia cucina (asporto)',
    'group_header' => 'Intestazione / Documento', 'group_member' => 'Socio', 'group_items' => 'Articoli',
    'group_payment' => 'Pagamento / Ricarica', 'group_bottom' => 'Piè di pagina',
    'people_line' => '{0} persone', 'item_count_line' => '{0} articoli',
];

$T['tr-TR'] = [
    'image' => 'Üst görsel', 'docType' => 'Belge türü', 'shopName' => 'Mağaza adı', 'subtitle' => 'Alt başlık',
    'pickupNo' => 'Teslim no', 'tableNo' => 'Masa', 'people' => 'Kişi sayısı', 'source' => 'Kaynak',
    'orderNo' => 'Sipariş no', 'orderTime' => 'Sipariş zamanı', 'memberCardNo' => 'Üye kart no',
    'memberFaceNo' => 'Kart yüz no', 'memberName' => 'Üye adı', 'memberLevel' => 'Üye seviyesi',
    'memberPhone' => 'Cep telefonu', 'balance' => 'Hesap bakiyesi', 'points' => 'Hesap puanı',
    'receiver' => 'Alıcı', 'receiverPhone' => 'İletişim telefonu', 'deliveryAddress' => 'Teslimat adresi',
    'deliveryTime' => 'Belirtilen saat', 'items' => 'Ürünler', 'unitPrice' => 'Birim fiyat', 'qty' => 'Adet',
    'subtotal' => 'Ara toplam', 'itemNote' => 'Notlar', 'itemNo' => 'Satır no göster',
    'itemNameOwnLine' => 'Ürün adı ayrı satırda', 'qtyUnit' => 'Miktar birimi göster',
    'qtyBeforePrice' => 'Miktar fiyattan önce', 'comboDetail' => 'Menü detayını yazdır',
    'itemCount' => 'Ürün sayısı', 'total' => 'Toplam', 'discount' => 'İndirim',
    'couponDiscount' => 'Kupon indirimi', 'earnPoints' => 'Kazanılan puan', 'amountDue' => 'Ödenecek tutar',
    'payment' => 'Ödeme bilgisi', 'refundTotal' => 'İade toplamı', 'refundMethod' => 'İade yöntemi',
    'rechargeAmount' => 'Yükleme tutarı', 'giftAmount' => 'Hediye tutarı', 'giftPoints' => 'Hediye puanı',
    'creditedAmount' => 'Hesaba geçen tutar', 'remark' => 'Not', 'operatedAt' => 'İşlem zamanı',
    'operator' => 'İşletmen', 'waiter' => 'Garson', 'contact' => 'İletişim', 'address' => 'Adres',
    'footer' => 'Alt bilgi',
    'type_settle' => 'Ödeme fişi', 'type_recharge' => 'Yükleme fişi', 'type_exchange' => 'Değişim fişi',
    'type_guest' => 'Sipariş fişi', 'type_cancel_refund' => 'İptal / İade', 'type_kitchen' => 'Mutfak fişi',
    'type_takeaway_merchant' => 'İşletme kopyası (paket)', 'type_takeaway_customer' => 'Müşteri kopyası (paket)',
    'type_takeaway_kitchen' => 'Mutfak kopyası (paket)',
    'group_header' => 'Başlık / Belge', 'group_member' => 'Üye', 'group_items' => 'Ürünler',
    'group_payment' => 'Ödeme / Yükleme', 'group_bottom' => 'Alt bilgi',
    'people_line' => '{0} kişi', 'item_count_line' => '{0} ürün',
];

$T['ru-RU'] = [
    'image' => 'Изображение сверху', 'docType' => 'Тип документа', 'shopName' => 'Название магазина',
    'subtitle' => 'Подзаголовок', 'pickupNo' => 'Номер выдачи', 'tableNo' => 'Стол', 'people' => 'Гостей',
    'source' => 'Источник', 'orderNo' => 'Номер заказа', 'orderTime' => 'Время заказа',
    'memberCardNo' => 'Номер карты участника', 'memberFaceNo' => 'Номер лицевой стороны',
    'memberName' => 'Имя участника', 'memberLevel' => 'Уровень участника', 'memberPhone' => 'Номер мобильного',
    'balance' => 'Баланс счёта', 'points' => 'Баллы счёта', 'receiver' => 'Получатель',
    'receiverPhone' => 'Контактный телефон', 'deliveryAddress' => 'Адрес доставки',
    'deliveryTime' => 'Указанное время', 'items' => 'Блюда', 'unitPrice' => 'Цена', 'qty' => 'Кол-во',
    'subtotal' => 'Подытог', 'itemNote' => 'Примечания', 'itemNo' => 'Показать номер строки',
    'itemNameOwnLine' => 'Название блюда отдельной строкой', 'qtyUnit' => 'Показать единицу количества',
    'qtyBeforePrice' => 'Количество перед ценой', 'comboDetail' => 'Печать состава набора',
    'itemCount' => 'Количество блюд', 'total' => 'Итого', 'discount' => 'Скидка',
    'couponDiscount' => 'Скидка по купону', 'earnPoints' => 'Начисленные баллы', 'amountDue' => 'К оплате',
    'payment' => 'Информация об оплате', 'refundTotal' => 'Сумма возврата', 'refundMethod' => 'Способ возврата',
    'rechargeAmount' => 'Сумма пополнения', 'giftAmount' => 'Сумма подарка', 'giftPoints' => 'Подарочные баллы',
    'creditedAmount' => 'Зачисленная сумма', 'remark' => 'Примечание', 'operatedAt' => 'Время операции',
    'operator' => 'Оператор', 'waiter' => 'Официант', 'contact' => 'Контакт', 'address' => 'Адрес',
    'footer' => 'Подвал',
    'type_settle' => 'Чек оплаты', 'type_recharge' => 'Чек пополнения', 'type_exchange' => 'Чек обмена',
    'type_guest' => 'Чек заказа', 'type_cancel_refund' => 'Отмена / Возврат', 'type_kitchen' => 'Кухонный чек',
    'type_takeaway_merchant' => 'Копия заведения (на вынос)', 'type_takeaway_customer' => 'Копия клиента (на вынос)',
    'type_takeaway_kitchen' => 'Копия кухни (на вынос)',
    'group_header' => 'Шапка / Документ', 'group_member' => 'Участник', 'group_items' => 'Блюда',
    'group_payment' => 'Оплата / Пополнение', 'group_bottom' => 'Подвал',
    'people_line' => '{0} чел.', 'item_count_line' => '{0} позиций',
];

$T['ug-CN'] = [
    'image' => 'ئۈستى رەسىم', 'docType' => 'ھۆججەت تۈرى', 'shopName' => 'دۇكان نامى', 'subtitle' => 'قوش تېما',
    'pickupNo' => 'ئېلىش نومۇرى', 'tableNo' => 'ئۈستەل', 'people' => 'كىشى سانى', 'source' => 'مەنبە',
    'orderNo' => 'زاكاز نومۇرى', 'orderTime' => 'زاكاز ۋاقتى', 'memberCardNo' => 'ئەزا كارتىسى نومۇرى',
    'memberFaceNo' => 'كارتا يۈزى نومۇرى', 'memberName' => 'ئەزا ئىسمى', 'memberLevel' => 'ئەزا دەرىجىسى',
    'memberPhone' => 'يانفون نومۇرى', 'balance' => 'ھېسابات قالدۇقى', 'points' => 'ھېسابات نومۇرى',
    'receiver' => 'تاپشۇرۇۋالغۇچى', 'receiverPhone' => 'ئالاقە تېلېفونى', 'deliveryAddress' => 'يەتكۈزۈش ئادرېسى',
    'deliveryTime' => 'بەلگىلەنگەن ۋاقىت', 'items' => 'تائاملار', 'unitPrice' => 'بىرلىك باھاسى',
    'qty' => 'مىقدار', 'subtotal' => 'كىچىك جەمئىي', 'itemNote' => 'ئىزاھات', 'itemNo' => 'قۇر نومۇرىنى كۆرسەت',
    'itemNameOwnLine' => 'تائام نامى ئايرىم قۇردا', 'qtyUnit' => 'مىقدار بىرلىكىنى كۆرسەت',
    'qtyBeforePrice' => 'مىقدار باھادىن ئىلگىرى', 'comboDetail' => 'تۈر تەپسىلاتىنى بېسىش',
    'itemCount' => 'تائام سانى', 'total' => 'ئومۇمىي سومما', 'discount' => 'ئېتىبار',
    'couponDiscount' => 'كوپون ئېتىبارى', 'earnPoints' => 'ئېرىشكەن نومۇر', 'amountDue' => 'تۆلىنىدىغان سومما',
    'payment' => 'تۆلەم ئۇچۇرى', 'refundTotal' => 'قايتۇرۇش جەمئىيى', 'refundMethod' => 'قايتۇرۇش ئۇسۇلى',
    'rechargeAmount' => 'تولۇقلىما سوممىسى', 'giftAmount' => 'سوۋغات سوممىسى', 'giftPoints' => 'سوۋغات نومۇرى',
    'creditedAmount' => 'كىرگۈزۈلگەن سومما', 'remark' => 'ئىزاھات', 'operatedAt' => 'مەشغۇلات ۋاقتى',
    'operator' => 'مەشغۇلاتچى', 'waiter' => 'تائام تارقاتقۇچى', 'contact' => 'ئالاقە', 'address' => 'ئادرېس',
    'footer' => 'ئاستى قىسىم',
    'type_settle' => 'ھېسابات چېكى', 'type_recharge' => 'تولۇقلىما چېكى', 'type_exchange' => 'ئالماشتۇرۇش چېكى',
    'type_guest' => 'زاكاز چېكى', 'type_cancel_refund' => 'بىكار قىلىش / قايتۇرۇش', 'type_kitchen' => 'ئاشخانا چېكى',
    'type_takeaway_merchant' => 'سېتىۋېلىش دۇكىنى كۆچۈرمىسى', 'type_takeaway_customer' => 'خېرىدار كۆچۈرمىسى',
    'type_takeaway_kitchen' => 'ئاشخانا كۆچۈرمىسى',
    'group_header' => 'باش / ھۆججەت', 'group_member' => 'ئەزا', 'group_items' => 'تائاملار',
    'group_payment' => 'چىقىم / تولۇقلىما', 'group_bottom' => 'ئاستى',
    'people_line' => '{0} ئادەم', 'item_count_line' => 'جەمئىي {0} دانە',
];

$T['lo-LA'] = [
    'image' => 'ຮູບດ້ານເທິງ', 'docType' => 'ປະເພດເອກະສານ', 'shopName' => 'ຊື່ຮ້ານ', 'subtitle' => 'ຫົວຂໍ້ຍ່ອຍ',
    'pickupNo' => 'ເລກຮັບອາຫານ', 'tableNo' => 'ໂຕະ', 'people' => 'ຈຳນວນຄົນ', 'source' => 'ແຫຼ່ງທີ່ມາ',
    'orderNo' => 'ເລກອໍເດີ', 'orderTime' => 'ເວລາສັ່ງ', 'memberCardNo' => 'ເລກບັດສະມາຊິກ',
    'memberFaceNo' => 'ເລກໜ້າບັດ', 'memberName' => 'ຊື່ສະມາຊິກ', 'memberLevel' => 'ລະດັບສະມາຊິກ',
    'memberPhone' => 'ເບີໂທລະສັບ', 'balance' => 'ຍອດເງິນບັນຊີ', 'points' => 'ຄະແນນບັນຊີ',
    'receiver' => 'ຜູ້ຮັບ', 'receiverPhone' => 'ເບີຕິດຕໍ່', 'deliveryAddress' => 'ທີ່ຢູ່ສົ່ງ',
    'deliveryTime' => 'ເວລາທີ່ກຳນົດ', 'items' => 'ອາຫານ', 'unitPrice' => 'ລາຄາຕໍ່ໜ່ວຍ',
    'qty' => 'ຈຳນວນ', 'subtotal' => 'ລວມຍ່ອຍ', 'itemNote' => 'ໝາຍເຫດ', 'itemNo' => 'ສະແດງເລກແຖວ',
    'itemNameOwnLine' => 'ຊື່ອາຫານແຖວດຽວ', 'qtyUnit' => 'ສະແດງຫົວໜ່ວຍຈຳນວນ',
    'qtyBeforePrice' => 'ຈຳນວນກ່ອນລາຄາ', 'comboDetail' => 'ພິມລາຍລະອຽດຊຸດ',
    'itemCount' => 'ຈຳນວນລາຍການ', 'total' => 'ລວມທັງໝົດ', 'discount' => 'ສ່ວນຫຼຸດ',
    'couponDiscount' => 'ສ່ວນຫຼຸດຄູປອງ', 'earnPoints' => 'ຄະແນນທີ່ໄດ້ຮັບ', 'amountDue' => 'ຍອດຕ້ອງຈ່າຍ',
    'payment' => 'ຂໍ້ມູນຊຳລະ', 'refundTotal' => 'ຍອດຄືນເງິນລວມ', 'refundMethod' => 'ວິທີຄືນເງິນ',
    'rechargeAmount' => 'ຈຳນວນເງິນເຕີມ', 'giftAmount' => 'ຈຳນວນເງິນແຖມ', 'giftPoints' => 'ຄະແນນແຖມ',
    'creditedAmount' => 'ຈຳນວນເງິນເຂົ້າບັນຊີ', 'remark' => 'ໝາຍເຫດ', 'operatedAt' => 'ເວລາດຳເນີນການ',
    'operator' => 'ຜູ້ດຳເນີນການ', 'waiter' => 'ພະນັກງານເສີບ', 'contact' => 'ຕິດຕໍ່', 'address' => 'ທີ່ຢູ່',
    'footer' => 'ຂໍ້ຄວາມທ້າຍ',
    'type_settle' => 'ບິນຈ່າຍເງິນ', 'type_recharge' => 'ບິນເຕີມເງິນ', 'type_exchange' => 'ບິນແລກປ່ຽນ',
    'type_guest' => 'ບິນລູກຄ້າ', 'type_cancel_refund' => 'ຍົກເລີກ / ຄືນເງິນ', 'type_kitchen' => 'ບິນຄົວ',
    'type_takeaway_merchant' => 'ສຳເນົາຮ້ານ (ສົ່ງ)', 'type_takeaway_customer' => 'ສຳເນົາລູກຄ້າ (ສົ່ງ)',
    'type_takeaway_kitchen' => 'ສຳເນົາຄົວ (ສົ່ງ)',
    'group_header' => 'ຫົວບິນ / ເອກະສານ', 'group_member' => 'ສະມາຊິກ', 'group_items' => 'ອາຫານ',
    'group_payment' => 'ຊຳລະ / ເຕີມເງິນ', 'group_bottom' => 'ທ້າຍບິນ',
    'people_line' => '{0} ຄົນ', 'item_count_line' => 'ລວມ {0} ລາຍການ',
];

$T['km-KH'] = [
    'image' => 'រូបភាពខាងលើ', 'docType' => 'ប្រភេទឯកសារ', 'shopName' => 'ឈ្មោះហាង', 'subtitle' => 'ចំណងជើងរង',
    'pickupNo' => 'លេខទទួល', 'tableNo' => 'តុ', 'people' => 'ចំនួនភ្ញៀវ', 'source' => 'ប្រភព',
    'orderNo' => 'លេខកម្ម៉ង់', 'orderTime' => 'ពេលវេលាកម្ម៉ង់', 'memberCardNo' => 'លេខកាតសមាជិក',
    'memberFaceNo' => 'លេខមុខកាត', 'memberName' => 'ឈ្មោះសមាជិក', 'memberLevel' => 'កម្រិតសមាជិក',
    'memberPhone' => 'លេខទូរស័ព្ទ', 'balance' => 'សមតុល្យគណនី', 'points' => 'ពិន្ទុគណនី',
    'receiver' => 'អ្នកទទួល', 'receiverPhone' => 'ទូរស័ព្ទទំនាក់ទំនង', 'deliveryAddress' => 'អាសយដ្ឋានដឹកជញ្ជូន',
    'deliveryTime' => 'ពេលវេលាកំណត់', 'items' => 'មុខម្ហូប', 'unitPrice' => 'តម្លៃឯកតា',
    'qty' => 'ចំនួន', 'subtotal' => 'សរុបរង', 'itemNote' => 'កំណត់ចំណាំ', 'itemNo' => 'បង្ហាញលេខជួរ',
    'itemNameOwnLine' => 'ឈ្មោះមុខម្ហូបជួរដោយឡែក', 'qtyUnit' => 'បង្ហាញឯកតាចំនួន',
    'qtyBeforePrice' => 'ចំនួនមុនតម្លៃ', 'comboDetail' => 'បោះពុម្ពព័ត៌មានលម្អិតឈុត',
    'itemCount' => 'ចំនួនមុខ', 'total' => 'សរុប', 'discount' => 'បញ្ចុះតម្លៃ',
    'couponDiscount' => 'បញ្ចុះតម្លៃគូប៉ុង', 'earnPoints' => 'ពិន្ទុដែលទទួលបាន', 'amountDue' => 'ចំនួនត្រូវបង់',
    'payment' => 'ព័ត៌មានទូទាត់', 'refundTotal' => 'សរុបសងប្រាក់វិញ', 'refundMethod' => 'វិធីសងប្រាក់វិញ',
    'rechargeAmount' => 'ចំនួនទឹកប្រាក់បញ្ចូល', 'giftAmount' => 'ចំនួនទឹកប្រាក់ជូន', 'giftPoints' => 'ពិន្ទុជូន',
    'creditedAmount' => 'ចំនួនទឹកប្រាក់ចូលគណនី', 'remark' => 'កំណត់ចំណាំ', 'operatedAt' => 'ពេលវេលាប្រតិបត្តិការ',
    'operator' => 'អ្នកប្រតិបត្តិ', 'waiter' => 'អ្នករត់តុ', 'contact' => 'ទំនាក់ទំនង', 'address' => 'អាសយដ្ឋាន',
    'footer' => 'អត្ថបទបាត',
    'type_settle' => 'បង្កាន់ដៃទូទាត់', 'type_recharge' => 'បង្កាន់ដៃបញ្ចូលប្រាក់', 'type_exchange' => 'បង្កាន់ដៃប្តូរ',
    'type_guest' => 'បង្កាន់ដៃកម្ម៉ង់', 'type_cancel_refund' => 'បោះបង់ / សងប្រាក់វិញ', 'type_kitchen' => 'សំបុត្រផ្ទះបាយ',
    'type_takeaway_merchant' => 'ច្បាប់ចម្លងហាង (ដឹកជញ្ជូន)', 'type_takeaway_customer' => 'ច្បាប់ចម្លងអតិថិជន (ដឹកជញ្ជូន)',
    'type_takeaway_kitchen' => 'ច្បាប់ចម្លងផ្ទះបាយ (ដឹកជញ្ជូន)',
    'group_header' => 'ក្បាលបង្កាន់ដៃ / ឯកសារ', 'group_member' => 'សមាជិក', 'group_items' => 'មុខម្ហូប',
    'group_payment' => 'ការទូទាត់ / បញ្ចូលប្រាក់', 'group_bottom' => 'បាតបង្កាន់ដៃ',
    'people_line' => '{0} នាក់', 'item_count_line' => 'សរុប {0} មុខ',
];

$T['my-MM'] = [
    'image' => 'ထိပ်ပုံ', 'docType' => 'စာရွက်အမျိုးအစား', 'shopName' => 'ဆိုင်အမည်', 'subtitle' => 'ခေါင်းစဉ်ခွဲ',
    'pickupNo' => 'အစားအသောက်ယူမည့် နံပါတ်', 'tableNo' => 'စားပွဲ', 'people' => 'ဧည့်သည်အရေအတွက်', 'source' => 'ရင်းမြစ်',
    'orderNo' => 'အော်ဒါနံပါတ်', 'orderTime' => 'မှာယူချိန်', 'memberCardNo' => 'အဖွဲ့ဝင်ကတ်နံပါတ်',
    'memberFaceNo' => 'ကတ်မျက်နှာနံပါတ်', 'memberName' => 'အဖွဲ့ဝင်အမည်', 'memberLevel' => 'အဖွဲ့ဝင်အဆင့်',
    'memberPhone' => 'မိုဘိုင်းနံပါတ်', 'balance' => 'အကောင့်လက်ကျန်ငွေ', 'points' => 'အကောင့်အမှတ်',
    'receiver' => 'လက်ခံသူ', 'receiverPhone' => 'ဆက်သွယ်ရေးဖုန်း', 'deliveryAddress' => 'ပို့ဆောင်ရေးလိပ်စာ',
    'deliveryTime' => 'သတ်မှတ်ချိန်', 'items' => 'ဟင်းများ', 'unitPrice' => 'တစ်ခုစျေး', 'qty' => 'အရေအတွက်',
    'subtotal' => 'ကျပန်းစုစုပေါင်း', 'itemNote' => 'မှတ်ချက်', 'itemNo' => 'လိုင်းနံပါတ်ပြ',
    'itemNameOwnLine' => 'ဟင်းအမည်ကိုလိုင်းသီးခြား', 'qtyUnit' => 'အရေအတွက်ယူနစ်ပြ',
    'qtyBeforePrice' => 'အရေအတွက်ကိုစျေးနှုန်းရှေ့', 'comboDetail' => 'အစုံအသေးစိတ်ပရင့်',
    'itemCount' => 'ဟင်းအရေအတွက်', 'total' => 'စုစုပေါင်း', 'discount' => 'လျှော့စျေး',
    'couponDiscount' => 'ကူပွန်လျှော့စျေး', 'earnPoints' => 'ရရှိသောအမှတ်', 'amountDue' => 'ကျသင့်ငွေ',
    'payment' => 'ငွေပေးချေမှုအချက်အလက်', 'refundTotal' => 'ငွေပြန်အမ်းစုစုပေါင်း', 'refundMethod' => 'ငွေပြန်အမ်းနည်း',
    'rechargeAmount' => 'ဖြည့်သွင်းငွေ', 'giftAmount' => 'လက်ဆောင်ငွေ', 'giftPoints' => 'လက်ဆောင်အမှတ်',
    'creditedAmount' => 'အကောင့်ဝင်ငွေ', 'remark' => 'မှတ်ချက်', 'operatedAt' => 'လုပ်ဆောင်ချိန်',
    'operator' => 'လုပ်ဆောင်သူ', 'waiter' => 'စားပွဲထိုး', 'contact' => 'ဆက်သွယ်ရန်', 'address' => 'လိပ်စာ',
    'footer' => 'အောက်ခြေစာ',
    'type_settle' => 'ငွေရှင်းဘောက်ချာ', 'type_recharge' => 'ဖြည့်သွင်းငွေဘောက်ချာ', 'type_exchange' => 'လဲလှယ်ဘောက်ချာ',
    'type_guest' => 'မှာယူဘောက်ချာ', 'type_cancel_refund' => 'ပယ်ဖျက် / ပြန်အမ်း', 'type_kitchen' => 'မီးဖိုချောင်တိုကင်',
    'type_takeaway_merchant' => 'ဆိုင်မိတ္တူ (ပို့ဆောင်)', 'type_takeaway_customer' => 'ဖောက်သည်မိတ္တူ (ပို့ဆောင်)',
    'type_takeaway_kitchen' => 'မီးဖိုချောင်မိတ္တူ (ပို့ဆောင်)',
    'group_header' => 'ခေါင်းစီး / စာရွက်', 'group_member' => 'အဖွဲ့ဝင်', 'group_items' => 'ဟင်းများ',
    'group_payment' => 'ငွေပေးချေမှု / ဖြည့်သွင်း', 'group_bottom' => 'အောက်ခြေ',
    'people_line' => '{0} ဦး', 'item_count_line' => 'စုစုပေါင်း {0} ခု',
];

$T['fil-PH'] = [
    'image' => 'Tuktok na larawan', 'docType' => 'Uri ng dokumento', 'shopName' => 'Pangalan ng tindahan',
    'subtitle' => 'Subtitle', 'pickupNo' => 'Numero ng pagkuha', 'tableNo' => 'Mesa', 'people' => 'Mga bisita',
    'source' => 'Pinagmulan', 'orderNo' => 'Numero ng order', 'orderTime' => 'Oras ng order',
    'memberCardNo' => 'Numero ng miyembro card', 'memberFaceNo' => 'Numero ng mukha ng card',
    'memberName' => 'Pangalan ng miyembro', 'memberLevel' => 'Antas ng miyembro', 'memberPhone' => 'Numero ng cellphone',
    'balance' => 'Balanse ng account', 'points' => 'Puntos ng account', 'receiver' => 'Tatanggap',
    'receiverPhone' => 'Telepono sa pakikipag-ugnayan', 'deliveryAddress' => 'Address ng paghahatid',
    'deliveryTime' => 'Itinakdang oras', 'items' => 'Mga item', 'unitPrice' => 'Presyo', 'qty' => 'Dami',
    'subtotal' => 'Subtotal', 'itemNote' => 'Mga tala', 'itemNo' => 'Ipakita ang numero ng linya',
    'itemNameOwnLine' => 'Pangalan ng item sa sariling linya', 'qtyUnit' => 'Ipakita ang yunit ng dami',
    'qtyBeforePrice' => 'Dami bago ang presyo', 'comboDetail' => 'I-print ang detalye ng combo',
    'itemCount' => 'Bilang ng item', 'total' => 'Kabuuan', 'discount' => 'Diskwento',
    'couponDiscount' => 'Diskwento sa kupon', 'earnPoints' => 'Mga puntos na nakuha', 'amountDue' => 'Halagang babayaran',
    'payment' => 'Impormasyon ng bayad', 'refundTotal' => 'Kabuuang refund', 'refundMethod' => 'Paraan ng refund',
    'rechargeAmount' => 'Halaga ng recharge', 'giftAmount' => 'Halaga ng regalo', 'giftPoints' => 'Mga puntos ng regalo',
    'creditedAmount' => 'Halagang na-kredito', 'remark' => 'Tala', 'operatedAt' => 'Oras ng operasyon',
    'operator' => 'Operator', 'waiter' => 'Serbidor', 'contact' => 'Makipag-ugnayan', 'address' => 'Address',
    'footer' => 'Footer',
    'type_settle' => 'Resibo ng bayad', 'type_recharge' => 'Resibo ng recharge', 'type_exchange' => 'Resibo ng palitan',
    'type_guest' => 'Resibo ng order', 'type_cancel_refund' => 'Kansela / Refund', 'type_kitchen' => 'Tiket ng kusina',
    'type_takeaway_merchant' => 'Kopya ng tindahan (takeout)', 'type_takeaway_customer' => 'Kopya ng customer (takeout)',
    'type_takeaway_kitchen' => 'Kopya ng kusina (takeout)',
    'group_header' => 'Header / Dokumento', 'group_member' => 'Miyembro', 'group_items' => 'Mga item',
    'group_payment' => 'Bayad / Recharge', 'group_bottom' => 'Footer',
    'people_line' => '{0} tao', 'item_count_line' => '{0} item',
];

$T['bo-CN'] = [
    'image' => 'རྩེ་མོའི་པར་རིས།', 'docType' => 'ཡིག་ཆའི་རིགས།', 'shopName' => 'ཚོང་ཁང་གི་མིང་།',
    'subtitle' => 'ཞོར་མིང་།', 'pickupNo' => 'ལེན་པའི་ཨང་།', 'tableNo' => 'ཅོག་ཙེ།', 'people' => 'མི་གྲངས།',
    'source' => 'འབྱུང་ཁུངས།', 'orderNo' => 'མངག་འདོན་ཨང་།', 'orderTime' => 'མངག་འདོན་དུས་ཚོད།',
    'memberCardNo' => 'ཚོགས་མིའི་བྱང་བུའི་ཨང་།', 'memberFaceNo' => 'བྱང་བུའི་ངོས་ཨང་།',
    'memberName' => 'ཚོགས་མིའི་མིང་།', 'memberLevel' => 'ཚོགས་མིའི་རིམ་པ།', 'memberPhone' => 'ལག་ཐོགས་ཁ་པར་ཨང་།',
    'balance' => 'རྩིས་ཁྲའི་ལྷག་དངུལ།', 'points' => 'རྩིས་ཁྲའི་སྐར་མ།', 'receiver' => 'ལེན་མཁན།',
    'receiverPhone' => 'འབྲེལ་གཏུགས་ཁ་པར།', 'deliveryAddress' => 'སྤྲོད་སྟངས་ཁ་བྱང་།',
    'deliveryTime' => 'གཏན་འབེབས་དུས་ཚོད།', 'items' => 'བཟའ་བཅའ།', 'unitPrice' => 'རེའི་གོང་།',
    'qty' => 'གྲངས་འབོར།', 'subtotal' => 'ཆུང་བསྡོམས།', 'itemNote' => 'ཟུར་བཤད།', 'itemNo' => 'གྲལ་གྱི་ཨང་སྟོན།',
    'itemNameOwnLine' => 'བཟའ་བཅའི་མིང་གྲལ་རང་བཙན།', 'qtyUnit' => 'གྲངས་འབོར་གྱི་ཚད་གཞི་སྟོན།',
    'qtyBeforePrice' => 'གོང་ལས་སྔོན་གྲངས་འབོར།', 'comboDetail' => 'ཚོགས་བཅའི་ཞིབ་ཕྲ་པར་འདེབས།',
    'itemCount' => 'བཟའ་བཅའི་གྲངས།', 'total' => 'སྤྱི་བསྡོམས།', 'discount' => 'གོང་ཆག',
    'couponDiscount' => 'ཕྱག་བྱང་གོང་ཆག', 'earnPoints' => 'ཐོབ་པའི་སྐར་མ།', 'amountDue' => 'སྤྲོད་དགོས་དངུལ།',
    'payment' => 'དངུལ་སྤྲོད་ཆ་འཕྲིན།', 'refundTotal' => 'དངུལ་ཕྱིར་སྤྲོད་བསྡོམས།', 'refundMethod' => 'དངུལ་ཕྱིར་སྤྲོད་ཐབས།',
    'rechargeAmount' => 'བསྐང་དངུལ་བཅུག་ཚད།', 'giftAmount' => 'བྱིན་རྔན་དངུལ།', 'giftPoints' => 'བྱིན་རྔན་སྐར་མ།',
    'creditedAmount' => 'འཛུལ་བའི་དངུལ།', 'remark' => 'ཟུར་བཤད།', 'operatedAt' => 'བཀོལ་སྤྱོད་དུས་ཚོད།',
    'operator' => 'བཀོལ་སྤྱོད་པ།', 'waiter' => 'ཞབས་ཞུ་བ།', 'contact' => 'འབྲེལ་གཏུགས།', 'address' => 'ཁ་བྱང་།',
    'footer' => 'རྒྱབ་ཡིག',
    'type_settle' => 'རྩིས་གཅོད་བྱུང་ཡིག', 'type_recharge' => 'བསྐང་དངུལ་བྱུང་ཡིག', 'type_exchange' => 'བརྗེ་ལེན་བྱུང་ཡིག',
    'type_guest' => 'མངག་འདོན་བྱུང་ཡིག', 'type_cancel_refund' => 'བཤོལ་བ / དངུལ་ཕྱིར་སྤྲོད', 'type_kitchen' => 'ཐབ་ཚང་གི་བྱུང་ཡིག',
    'type_takeaway_merchant' => 'ཕྱི་ཚོང་ཚོང་ཁང་གི་ཤོག་བྱང་།', 'type_takeaway_customer' => 'ཕྱི་ཚོང་མིག་མཁན་གྱི་ཤོག་བྱང་།',
    'type_takeaway_kitchen' => 'ཕྱི་ཚོང་ཐབ་ཚང་གི་ཤོག་བྱང་།',
    'group_header' => 'མགོ་བྱང་ / ཡིག་ཆ།', 'group_member' => 'ཚོགས་མི།', 'group_items' => 'བཟའ་བཅའ།',
    'group_payment' => 'དངུལ་སྤྲོད / བསྐང་དངུལ།', 'group_bottom' => 'རྒྱབ་ཡིག',
    'people_line' => '{0} མི།', 'item_count_line' => 'བསྡོམས་ {0} ཅན།',
];

// ---------- 组装 ----------
$labels = [];
foreach ($locales as $locale) {
    $labels[$locale] = [];
    $file = $locale === 'zh-CN'
        ? $root . '/CashRegister/UiStrings.resx'
        : $root . '/CashRegister/UiStrings.' . $locale . '.resx';
    $xml = @simplexml_load_file($file);
    $vals = [];
    if ($xml !== false) {
        foreach ($xml->data as $d) $vals[(string)$d['name']] = (string)$d->value;
    }
    foreach ($seed as $key => $resxKey) {
        if (isset($vals[$resxKey]) && trim($vals[$resxKey]) !== '') {
            $v = $vals[$resxKey];
            if ($key === 'taste') {
                $v = trim(str_replace('{0}', '', $v));
                $v = rtrim($v, " :：");
            }
            $labels[$locale][$key] = $v;
        }
    }
    foreach (($T[$locale] ?? []) as $k => $v) {
        $labels[$locale][$k] = $v;
    }
}

// 完整性检查：所有语言必须覆盖所有键
$allKeys = array_values(array_unique(array_merge(array_keys($T['zh-CN']), array_keys($seed))));
$missing = [];
foreach ($locales as $locale) {
    foreach ($allKeys as $k) {
        if (!isset($labels[$locale][$k]) || trim((string)$labels[$locale][$k]) === '') {
            $missing[] = $locale . ':' . $k;
        }
    }
}
if ($missing) {
    fwrite(STDERR, "MISSING LABELS:\n" . implode("\n", $missing) . "\n");
    exit(1);
}

ksort($allKeys);
$json = json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
file_put_contents($root . '/shared/i18n/ticket-field-labels.json', $json . "\n");

// ---------- 生成 PHP 类 ----------
$phpLabels = preg_replace('/[ \t]+$/m', '', var_export($labels, true));
$php = "<?php\n\ndeclare(strict_types=1);\n\nnamespace app\\print;\n\n"
    . "/**\n * 小票模板字段标签（23 语言）。\n *\n"
    . " * 自动生成：php tools/gen-ticket-field-labels.php\n"
    . " * 数据源：shared/i18n/ticket-field-labels.json\n"
    . " * 禁止手工修改本文件；修改数据源后重新生成。\n */\n"
    . "final class TicketFieldLabels\n{\n"
    . "    public const DEFAULT_LOCALE = 'zh-CN';\n\n"
    . "    public const LABELS = " . $phpLabels . ";\n\n"
    . "    public static function normalizeLocale(string \$locale): string\n    {\n"
    . "        \$locale = trim(\$locale);\n"
    . "        if (isset(self::LABELS[\$locale])) return \$locale;\n"
    . "        \$base = strtolower((string)preg_split('/[-_]/', \$locale)[0]);\n"
    . "        foreach (array_keys(self::LABELS) as \$code) {\n"
    . "            if (strtolower((string)preg_split('/[-_]/', \$code)[0]) === \$base) return \$code;\n"
    . "        }\n"
    . "        return self::DEFAULT_LOCALE;\n"
    . "    }\n\n"
    . "    public static function label(string \$key, string \$locale = self::DEFAULT_LOCALE): string\n    {\n"
    . "        \$locale = self::normalizeLocale(\$locale);\n"
    . "        return (string)(self::LABELS[\$locale][\$key] ?? self::LABELS[self::DEFAULT_LOCALE][\$key] ?? \$key);\n"
    . "    }\n\n"
    . "    public static function typeName(string \$type, string \$locale = self::DEFAULT_LOCALE): string\n    {\n"
    . "        return self::label('type_' . \$type, \$locale);\n"
    . "    }\n\n"
    . "    public static function groupName(string \$group, string \$locale = self::DEFAULT_LOCALE): string\n    {\n"
    . "        return self::label('group_' . \$group, \$locale);\n"
    . "    }\n\n"
    . "    public static function peopleLine(int \$count, string \$locale = self::DEFAULT_LOCALE): string\n    {\n"
    . "        return str_replace('{0}', (string)\$count, self::label('people_line', \$locale));\n"
    . "    }\n\n"
    . "    public static function itemCountLine(int \$count, string \$locale = self::DEFAULT_LOCALE): string\n    {\n"
    . "        return str_replace('{0}', (string)\$count, self::label('item_count_line', \$locale));\n"
    . "    }\n}\n";
file_put_contents($root . '/backend-interface-yii2.0.55/print/TicketFieldLabels.php', $php);

// ---------- 写入 resx ----------
$resxMap = [];
foreach ($allKeys as $k) {
    if (str_starts_with($k, 'type_')) $resxMap[$k] = 'TplType_' . substr($k, 5);
    elseif (str_starts_with($k, 'group_')) $resxMap[$k] = 'TplGroup_' . substr($k, 6);
    elseif ($k === 'people_line') $resxMap[$k] = 'TplPeopleLine';
    elseif ($k === 'item_count_line') $resxMap[$k] = 'TplItemCountLine';
    else $resxMap[$k] = 'TplField_' . $k;
}
foreach ($locales as $locale) {
    $file = $locale === 'zh-CN'
        ? $root . '/CashRegister/UiStrings.resx'
        : $root . '/CashRegister/UiStrings.' . $locale . '.resx';
    $xml = file_get_contents($file);
    foreach ($resxMap as $srcKey => $resxKey) {
        $value = htmlspecialchars($labels[$locale][$srcKey], ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $node = '  <data name="' . $resxKey . '"><value>' . $value . '</value></data>';
        $pattern = '/\s*<data name="' . preg_quote($resxKey, '/') . '"><value>.*?<\/value><\/data>/s';
        if (preg_match($pattern, $xml)) {
            $xml = preg_replace($pattern, "\n" . $node, $xml, 1);
        } else {
            $xml = preg_replace('/<\/root>\s*$/', $node . "\n</root>", $xml, 1);
        }
    }
    file_put_contents($file, $xml);
}

echo "Generated " . count($allKeys) . " keys × " . count($locales) . " locales\n";
echo "  shared/i18n/ticket-field-labels.json\n";
echo "  backend-interface-yii2.0.55/print/TicketFieldLabels.php\n";
echo "  CashRegister/UiStrings*.resx\n";
