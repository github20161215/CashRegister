import fs from 'node:fs'
import path from 'node:path'

const dir = 'shared/i18n'
const labels = {
  'zh-CN': ['顾客实交', '优惠合计', '实际收入', '净收入', '退款菜品', '没有可退款菜品', '请填写部分退款的菜品数量', '入账', '现金/人工退款', '原路退回（未接入）', '绑定收银机机器码'],
  'zh-TW': ['顧客實交', '優惠合計', '實際收入', '淨收入', '退款菜品', '沒有可退款菜品', '請填寫部分退款的菜品數量', '入帳', '現金/人工退款', '原路退回（未接入）', '綁定收銀機機器碼'],
  'en-US': ['Customer tendered', 'Total discounts', 'Actual income', 'Net income', 'Refund items', 'No refundable items', 'Enter the quantity for the partial refund', 'Posted', 'Cash / manual refund', 'Original-route refund (not connected)', 'Bound cashier machine code'],
  'es-ES': ['Entregado por el cliente', 'Descuentos totales', 'Ingresos reales', 'Ingresos netos', 'Artículos a reembolsar', 'No hay artículos reembolsables', 'Introduce la cantidad del reembolso parcial', 'Registrado', 'Reembolso en efectivo/manual', 'Reembolso por vía original (no conectado)', 'Código de máquina de caja vinculado'],
  'ja-JP': ['顧客支払額', '割引合計', '実収入', '純収入', '返品商品', '返金可能な商品がありません', '一部返金の数量を入力してください', '入金', '現金/手動返金', '元の経路で返金（未接続）', '紐付けられたレジ端末コード'],
  'ko-KR': ['고객 결제액', '총 할인', '실제 수입', '순 수입', '환불 품목', '환불 가능한 품목 없음', '부분 환불 수량을 입력하세요', '입금', '현금/수동 환불', '원결제수단 환불(미연동)', '연결된 POS 단말 코드'],
  'th-TH': ['ยอดที่ลูกค้าจ่าย', 'ส่วนลดรวม', 'รายได้จริง', 'รายได้สุทธิ', 'รายการคืนเงิน', 'ไม่มีรายการที่คืนได้', 'กรอกจำนวนที่คืนบางส่วน', 'เข้าบัญชี', 'เงินสด/คืนเงินด้วยมือ', 'คืนตามช่องทางเดิม (ยังไม่เชื่อมต่อ)', 'รหัสเครื่องเก็บเงินที่ผูก'],
  'vi-VN': ['Khách đã trả', 'Tổng giảm giá', 'Thu nhập thực tế', 'Thu nhập ròng', 'Món hoàn tiền', 'Không có món có thể hoàn', 'Nhập số lượng hoàn một phần', 'Đã ghi nhận', 'Hoàn tiền mặt/thủ công', 'Hoàn về kênh gốc (chưa kết nối)', 'Mã máy thu ngân được liên kết'],
  'ms-MY': ['Pelanggan bayar', 'Jumlah diskaun', 'Pendapatan sebenar', 'Pendapatan bersih', 'Item bayaran balik', 'Tiada item boleh dibayar balik', 'Masukkan kuantiti bayaran balik sebahagian', 'Direkod', 'Bayaran balik tunai/manual', 'Bayaran balik laluan asal (belum disambung)', 'Kod mesin juruwang terikat'],
  'id-ID': ['Pelanggan membayar', 'Total diskon', 'Pendapatan aktual', 'Pendapatan bersih', 'Item refund', 'Tidak ada item yang dapat direfund', 'Masukkan jumlah refund sebagian', 'Dicatat', 'Refund tunai/manual', 'Refund jalur asli (belum terhubung)', 'Kode mesin kasir terikat'],
  'ar-SA': ['إجمالي دفع العميل', 'إجمالي الخصومات', 'الإيرادات الفعلية', 'صافي الإيرادات', 'أصناف الاسترداد', 'لا توجد أصناف قابلة للاسترداد', 'أدخل كمية الاسترداد الجزئي', 'تم الترحيل', 'استرداد نقدي/يدوي', 'استرداد عبر المسار الأصلي (غير متصل)', 'رمز جهاز الصندوق المرتبط'],
  'de-DE': ['Kundenbetrag', 'Gesamtrabatte', 'Tatsächliche Einnahmen', 'Nettoeinnahmen', 'Rückerstattungspositionen', 'Keine erstattbaren Positionen', 'Menge für Teilerstattung eingeben', 'Verbucht', 'Bar-/manuelle Rückerstattung', 'Rückerstattung über Originalweg (nicht verbunden)', 'Gebundener Kassen-Maschinencode'],
  'fr-FR': ['Montant remis par le client', 'Remises totales', 'Revenu réel', 'Revenu net', 'Articles à rembourser', 'Aucun article remboursable', 'Saisir la quantité du remboursement partiel', 'Comptabilisé', 'Remboursement espèces/manuel', 'Remboursement par voie d’origine (non connecté)', 'Code machine de caisse lié'],
  'pt-BR': ['Valor pago pelo cliente', 'Descontos totais', 'Receita real', 'Receita líquida', 'Itens de reembolso', 'Nenhum item reembolsável', 'Informe a quantidade do reembolso parcial', 'Lançado', 'Reembolso em dinheiro/manual', 'Reembolso pela via original (não conectado)', 'Código da máquina do caixa vinculado'],
  'it-IT': ['Importo pagato dal cliente', 'Sconti totali', 'Ricavo effettivo', 'Ricavo netto', 'Articoli da rimborsare', 'Nessun articolo rimborsabile', 'Inserisci la quantità del rimborso parziale', 'Registrato', 'Rimborso contanti/manuale', 'Rimborso sul canale originale (non connesso)', 'Codice macchina cassa associato'],
  'tr-TR': ['Müşteri ödemesi', 'Toplam indirim', 'Gerçek gelir', 'Net gelir', 'İade kalemleri', 'İade edilebilir kalem yok', 'Kısmi iade miktarını girin', 'Kaydedildi', 'Nakit/manuel iade', 'Orijinal kanaldan iade (bağlı değil)', 'Bağlı kasa makine kodu'],
  'ug-CN': ['خېرىدار تاپشۇرغان پۇل', 'جەمئىي ئىتىبار', 'ھەقىقىي كىرىم', 'ساپ كىرىم', 'قايتۇرما تائاملار', 'قايتۇرغىلى بولىدىغان تائام يوق', 'قىسمەن قايتۇرۇش مىقدارىنى كىرگۈزۈڭ', 'كىرگۈزۈلدى', 'نەق پۇل/قولدا قايتۇرۇش', 'ئەسلى يول بويىچە قايتۇرۇش (ئۇلانمىغان)', 'باغلانغان كاشىيە ماشىنا كودى'],
  'ru-RU': ['Сумма от клиента', 'Всего скидок', 'Фактический доход', 'Чистый доход', 'Позиции возврата', 'Нет позиций для возврата', 'Введите количество для частичного возврата', 'Проведено', 'Возврат наличными/вручную', 'Возврат по исходному каналу (не подключён)', 'Код привязанной кассы'],
  'lo-LA': ['ລູກຄ້າຈ່າຍ', 'ສ່ວນຫຼຸດລວມ', 'ລາຍຮັບຕົວຈິງ', 'ລາຍຮັບສຸດທິ', 'ລາຍການຄືນເງິນ', 'ບໍ່ມີລາຍການທີ່ຄືນໄດ້', 'ໃສ່ຈຳນວນຄືນບາງສ່ວນ', 'ບັນທຶກແລ້ວ', 'ຄືນເງິນສົດ/ຄືນດ້ວຍມື', 'ຄືນຕາມເສັ້ນທາງເດີມ (ຍັງບໍ່ເຊື່ອມຕໍ່)', 'ລະຫັດເຄື່ອງຄິດເງິນທີ່ຜູກ'],
  'km-KH': ['អតិថិជនបានបង់', 'បញ្ចុះតម្លៃសរុប', 'ចំណូលពិត', 'ចំណូលសុទ្ធ', 'ទំនិញសងប្រាក់វិញ', 'គ្មានទំនិញអាចសងវិញ', 'បញ្ចូលចំនួនសងមួយផ្នែក', 'បានកត់ត្រា', 'សងប្រាក់សុទ្ធ/ដោយដៃ', 'សងតាមផ្លូវដើម (មិនបានភ្ជាប់)', 'លេខកូដម៉ាស៊ីនគិតលុយដែលភ្ជាប់'],
  'my-MM': ['ဖောက်သည်ပေးချေငွေ', 'စုစုပေါင်းလျှော့စျေး', 'အမှန်တကယ်ဝင်ငွေ', 'အသားတင်ဝင်ငွေ', 'ပြန်အမ်းပစ္စည်းများ', 'ပြန်အမ်းနိုင်သောပစ္စည်းမရှိ', 'အပိုင်းအစပြန်အမ်းအရေအတွက်ထည့်ပါ', 'မှတ်တမ်းတင်ပြီး', 'ငွေသား/လက်ဖြင့်ပြန်အမ်း', 'မူလလမ်းကြောင်းပြန်အမ်း (မချိတ်ဆက်ရသေး)', 'ချိတ်ဆက်ထားသော ငွေကိုင်စက်ကုဒ်'],
  'fil-PH': ['Bayad ng customer', 'Kabuuang diskwento', 'Aktwal na kita', 'Netong kita', 'Mga item na ire-refund', 'Walang maire-refund na item', 'Ilagay ang dami ng partial refund', 'Naitala', 'Cash/manwal na refund', 'Refund sa orihinal na ruta (hindi konektado)', 'Bound na machine code ng cashier'],
  'bo-CN': ['སྒོ་ཚོང་གིས་སྤྲད་པའི་དངུལ་', 'སྤྲོད་ཆད་ཁྱོན་', 'དངོས་རྣམས་ཀྱི་ཡོང་འབབ་', 'བཙན་གྱི་ཡོང་འབབ་', 'ཕྱིར་སྤྲོད་རྒྱུའི་རྣམ་གྲངས་', 'ཕྱིར་སྤྲོད་རུང་བའི་རྣམ་གྲངས་མེད་', 'ཕྱིར་སྤྲོད་ཆ་ཤས་ཀྱི་གྲངས་འབོར་འཇུག་རོགས་', 'ཐོ་འགོད་བྱས་', 'དངུལ་དམར་/ལག་བཟོའི་ཕྱིར་སྤྲོད་', 'ཐོག་མའི་ལམ་ནས་ཕྱིར་སྤྲོད (མ་སྦྲེལ་བ་)', 'མཐུད་པའི་དངུལ་ཁང་གི་འཕྲུལ་ཆས་ཀྱི་ཨང་རྟགས་']
}
const keys = ['tenderedTotal', 'discountTotal', 'actualIncome', 'netIncome', 'refundItems', 'noRefundableItems', 'refundQtyRequired', 'payIncome', 'manualRefund', 'originUnavailable', 'boundMachineCode']
const hints = {
  'zh-CN': '不勾选=整单退款；勾选后可部分退款',
  'zh-TW': '不勾選=整單退款；勾選後可部分退款',
  'en-US': 'Leave unchecked for a full refund; check items for a partial refund'
}
const boundHints = {
  'zh-CN': '仅前台 USB 小票机需要；填写后 local 任务固定投给该收银机，留空则使用最近心跳代理。',
  'zh-TW': '僅前台 USB 小票機需要；填寫後 local 任務固定投給該收銀機，留空則使用最近心跳代理。',
  'en-US': 'Required for the front USB receipt printer; when set, local tasks target this cashier; leave blank to use the latest heartbeat agent.'
}
for (const code of Object.keys(labels)) {
  const p = path.join(dir, code + '.json')
  const j = JSON.parse(fs.readFileSync(p, 'utf8'))
  j.cashier = j.cashier || {}
  j.cashier.orders = j.cashier.orders || {}
  j.cashier.printer = j.cashier.printer || {}
  keys.forEach((k, i) => {
    if (!(k in j.cashier.orders)) j.cashier.orders[k] = labels[code][i]
  })
  if (!('refundItemsHint' in j.cashier.orders)) {
    j.cashier.orders.refundItemsHint = hints[code] || hints['en-US']
  }
  if (!('boundMachineHint' in j.cashier.printer)) {
    j.cashier.printer.boundMachineHint = boundHints[code] || boundHints['en-US']
  }
  fs.writeFileSync(p, JSON.stringify(j, null, 2) + '\n', 'utf8')
}
console.log('updated locales', Object.keys(labels).length)
