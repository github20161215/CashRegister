import fs from 'node:fs'
import path from 'node:path'

const dir = 'CashRegister'
const values = {
  'UiStrings.resx': ['退菜单', '撤菜单'],
  'UiStrings.zh-TW.resx': ['退菜單', '撤菜單'],
  'UiStrings.en-US.resx': ['Refund Ticket', 'Cancellation Ticket'],
  'UiStrings.es-ES.resx': ['Ticket de devolución', 'Ticket de cancelación'],
  'UiStrings.ja-JP.resx': ['返品伝票', '取消伝票'],
  'UiStrings.ko-KR.resx': ['반품 전표', '취소 전표'],
  'UiStrings.th-TH.resx': ['ใบคืนสินค้า', 'ใบยกเลิก'],
  'UiStrings.vi-VN.resx': ['Phiếu trả hàng', 'Phiếu hủy'],
  'UiStrings.ms-MY.resx': ['Tiket bayar balik', 'Tiket pembatalan'],
  'UiStrings.id-ID.resx': ['Tiket refund', 'Tiket pembatalan'],
  'UiStrings.ar-SA.resx': ['تذكرة استرداد', 'تذكرة إلغاء'],
  'UiStrings.de-DE.resx': ['Rückerstattungsbeleg', 'Stornobeleg'],
  'UiStrings.fr-FR.resx': ['Ticket de remboursement', 'Ticket d’annulation'],
  'UiStrings.pt-BR.resx': ['Cupom de reembolso', 'Cupom de cancelamento'],
  'UiStrings.it-IT.resx': ['Scontrino rimborso', 'Scontrino annullamento'],
  'UiStrings.tr-TR.resx': ['İade fişi', 'İptal fişi'],
  'UiStrings.ug-CN.resx': ['قايتۇرۇش تالونى', 'بىكار قىلىش تالونى'],
  'UiStrings.ru-RU.resx': ['Чек возврата', 'Чек отмены'],
  'UiStrings.lo-LA.resx': ['ໃບຄືນເງິນ', 'ໃບຍົກເລີກ'],
  'UiStrings.km-KH.resx': ['វិក្កយបត្រសងប្រាក់វិញ', 'វិក្កយបត្របោះបង់'],
  'UiStrings.my-MM.resx': ['ပြန်အမ်းပြေစာ', 'ပယ်ဖျက်ပြေစာ'],
  'UiStrings.fil-PH.resx': ['Resibo ng refund', 'Resibo ng pagkansela'],
  'UiStrings.bo-CN.resx': ['ཕྱིར་སྤྲོད་བྱང་བུ་', 'བཟོ་བཤོལ་བྱང་བུ་']
}
for (const [file, [refund, cancel]] of Object.entries(values)) {
  const p = path.join(dir, file)
  let s = fs.readFileSync(p, 'utf8')
  if (s.includes('<data name="DocRefund">')) continue
  const needle = '  <data name="DocMake"><value>'
  const i = s.indexOf(needle)
  if (i < 0) throw new Error('DocMake missing in ' + file)
  const lineEnd = s.indexOf('\n', i)
  if (lineEnd < 0) throw new Error('line missing in ' + file)
  const add = `\n  <data name="DocRefund"><value>${refund}</value></data>\n  <data name="DocCancel"><value>${cancel}</value></data>`
  s = s.slice(0, lineEnd) + add + s.slice(lineEnd)
  fs.writeFileSync(p, s, 'utf8')
}
console.log('resx titles added', Object.keys(values).length)
