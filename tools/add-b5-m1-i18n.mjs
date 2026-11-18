#!/usr/bin/env node
'use strict'

/**
 * B5 M1 新增 i18n key（幂等）。
 * 原则：能复用现有 key 的文案直接复制，只有 4 个新概念需要逐语言翻译。
 * 运行：node tools/add-b5-m1-i18n.mjs
 */
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const dir = path.join(root, 'shared', 'i18n')
const metadata = JSON.parse(fs.readFileSync(path.join(dir, 'locales.json'), 'utf8'))

const copies = {
  'boss.goods.categoryManagement': 'boss.category.title',
  'boss.goods.comboManagement': 'boss.combo.manageTitle',
  'boss.spec.relateSaved': 'cashier.combo.saved',
  'boss.spec.deleteGroup': 'cashier.combo.deleteGroup',
  'boss.spec.deleted': 'cashier.combo.deleted',
  'boss.spec.operationFailed': 'cashier.combo.operationFailed',
  'boss.combo.addTitle': 'cashier.combo.newTitle',
  'boss.combo.addGroup': 'cashier.combo.addGroup',
  'boss.combo.delete': 'cashier.combo.delete',
  'boss.combo.deleteTitle': 'cashier.combo.delete',
  'boss.combo.deleteConfirm': 'cashier.combo.deleteConfirm',
  'boss.combo.deleted': 'cashier.combo.deleted',
  'boss.combo.deleteFailed': 'cashier.combo.deleteFailed',
  'boss.staff.roleManage': 'cashier.staff.roleMgmt',
  'boss.roles.title': 'cashier.staff.roleTitle',
  'boss.roles.tip': 'cashier.staff.permissionHint',
  'boss.roles.empty': 'cashier.staff.noRoles',
  'boss.roles.builtIn': 'cashier.staff.builtIn',
  'boss.roles.custom': 'boss.sales.custom',
  'boss.roles.staffCount': 'cashier.staff.staffUsing',
  'boss.roles.permissions': 'cashier.staff.permissions',
  'boss.roles.rename': 'cashier.products.rename',
  'boss.roles.renameTitle': 'cashier.products.rename',
  'boss.roles.copy': 'boss.shops.copy',
  'boss.roles.copyTitle': 'boss.shops.copy',
  'boss.roles.delete': 'cashier.staff.deleteRole',
  'boss.roles.deleteTitle': 'cashier.staff.deleteRole',
  'boss.roles.deleteConfirm': 'cashier.staff.deleteRoleConfirm',
  'boss.roles.deleted': 'cashier.combo.deleted',
  'boss.roles.deleteFailed': 'cashier.staff.deleteFailed',
  'boss.roles.addTitle': 'cashier.staff.newRole',
  'boss.roles.namePlaceholder': 'cashier.staff.roleNamePlaceholder',
  'boss.roles.nameRequired': 'cashier.staff.roleNameRequired',
  'boss.roles.save': 'boss.staff.save',
  'boss.roles.cancel': 'boss.staff.cancel',
  'boss.roles.saved': 'cashier.combo.saved',
  'boss.roles.created': 'cashier.combo.saved',
  'boss.roles.copied': 'cashier.settings.copied',
  'boss.roles.saveFailed': 'cashier.combo.saveFailed',
  'boss.roles.loadFailed': 'boss.permissions.loadFailed'
}

const T = {
  'zh-CN': {
    relateDishes: '关联菜品',
    relateHint: '勾选需要此规格组的菜品，保存后立即同步到菜品编辑页',
    relateSave: '保存关联',
    deleteConfirm: '确定删除规格组「{name}」？被菜品引用时会被拒绝。'
  },
  'zh-TW': {
    relateDishes: '關聯菜品',
    relateHint: '勾選需要此規格組的菜品，儲存後立即同步到菜品編輯頁',
    relateSave: '儲存關聯',
    deleteConfirm: '確定刪除規格組「{name}」？被菜品引用時會被拒絕。'
  },
  'en-US': {
    relateDishes: 'Link dishes',
    relateHint: 'Select dishes that use this spec group; changes sync to the dish editor immediately.',
    relateSave: 'Save links',
    deleteConfirm: 'Delete spec group "{name}"? Deletion is rejected while dishes still reference it.'
  },
  'es-ES': {
    relateDishes: 'Vincular platos',
    relateHint: 'Marca los platos que usan este grupo de especificaciones; los cambios se sincronizan al instante.',
    relateSave: 'Guardar vínculos',
    deleteConfirm: '¿Eliminar el grupo "{name}"? Se rechazará si hay platos vinculados.'
  },
  'ja-JP': {
    relateDishes: '料理を関連付け',
    relateHint: 'この仕様グループを使う料理にチェックを入れてください。保存後すぐに料理編集画面へ同期されます。',
    relateSave: '関連付けを保存',
    deleteConfirm: '仕様グループ「{name}」を削除しますか？料理から参照されている場合は拒否されます。'
  },
  'ko-KR': {
    relateDishes: '요리 연결',
    relateHint: '이 옵션 그룹을 사용하는 요리를 선택하세요. 저장 후 요리 편집 화면에 즉시 반영됩니다.',
    relateSave: '연결 저장',
    deleteConfirm: '옵션 그룹 "{name}"을(를) 삭제하시겠습니까? 요리가 참조 중이면 거부됩니다.'
  },
  'th-TH': {
    relateDishes: 'เชื่อมโยงเมนู',
    relateHint: 'เลือกเมนูที่ใช้กลุ่มตัวเลือกนี้ การเปลี่ยนแปลงจะซิงค์ไปยังหน้าแก้ไขเมนูทันที',
    relateSave: 'บันทึกการเชื่อมโยง',
    deleteConfirm: 'ลบกลุ่มตัวเลือก "{name}"? ระบบจะปฏิเสธหากยังมีเมนูอ้างอิงอยู่'
  },
  'vi-VN': {
    relateDishes: 'Liên kết món',
    relateHint: 'Chọn món dùng nhóm thuộc tính này; thay đổi sẽ đồng bộ ngay sang trang sửa món.',
    relateSave: 'Lưu liên kết',
    deleteConfirm: 'Xóa nhóm thuộc tính "{name}"? Sẽ bị từ chối nếu còn món tham chiếu.'
  },
  'ms-MY': {
    relateDishes: 'Kaitkan hidangan',
    relateHint: 'Pilih hidangan yang menggunakan kumpulan spesifikasi ini; perubahan disegerakkan ke editor hidangan.',
    relateSave: 'Simpan pautan',
    deleteConfirm: 'Padam kumpulan spesifikasi "{name}"? Akan ditolak jika masih dirujuk oleh hidangan.'
  },
  'id-ID': {
    relateDishes: 'Tautkan hidangan',
    relateHint: 'Pilih hidangan yang memakai grup spesifikasi ini; perubahan langsung tersinkron ke editor hidangan.',
    relateSave: 'Simpan tautan',
    deleteConfirm: 'Hapus grup spesifikasi "{name}"? Akan ditolak jika masih dipakai hidangan.'
  },
  'ar-SA': {
    relateDishes: 'ربط الأطباق',
    relateHint: 'اختر الأطباق التي تستخدم مجموعة المواصفات هذه؛ ستتم المزامنة فورًا مع محرر الأطباق.',
    relateSave: 'حفظ الربط',
    deleteConfirm: 'حذف مجموعة المواصفات "{name}"؟ سيتم الرفض إذا كانت هناك أطباق مرتبطة بها.'
  },
  'de-DE': {
    relateDishes: 'Gerichte verknüpfen',
    relateHint: 'Wählen Sie Gerichte für diese Spezifikationsgruppe; Änderungen werden sofort im Gerichte-Editor übernommen.',
    relateSave: 'Verknüpfungen speichern',
    deleteConfirm: 'Spezifikationsgruppe „{name}" löschen? Wird abgelehnt, solange Gerichte darauf verweisen.'
  },
  'fr-FR': {
    relateDishes: 'Associer des plats',
    relateHint: 'Sélectionnez les plats utilisant ce groupe de spécifications ; les modifications sont synchronisées immédiatement.',
    relateSave: 'Enregistrer les associations',
    deleteConfirm: 'Supprimer le groupe de spécifications « {name} » ? La suppression est refusée tant que des plats y sont associés.'
  },
  'pt-BR': {
    relateDishes: 'Vincular pratos',
    relateHint: 'Selecione os pratos que usam este grupo de especificações; as alterações são sincronizadas imediatamente.',
    relateSave: 'Salvar vínculos',
    deleteConfirm: 'Excluir o grupo de especificações "{name}"? Será recusado enquanto houver pratos vinculados.'
  },
  'it-IT': {
    relateDishes: 'Collega piatti',
    relateHint: 'Seleziona i piatti che usano questo gruppo di specifiche; le modifiche vengono sincronizzate subito.',
    relateSave: 'Salva collegamenti',
    deleteConfirm: 'Eliminare il gruppo di specifiche "{name}"? Verrà rifiutato se ci sono piatti collegati.'
  },
  'tr-TR': {
    relateDishes: 'Yemekleri ilişkilendir',
    relateHint: 'Bu özellik grubunu kullanan yemekleri seçin; değişiklikler hemen yemek düzenleyiciye yansır.',
    relateSave: 'Bağlantıları kaydet',
    deleteConfirm: '"{name}" özellik grubu silinsin mi? Yemekler tarafından kullanılıyorsa reddedilir.'
  },
  'ug-CN': {
    relateDishes: 'تاماقلارنى باغلاش',
    relateHint: 'بۇ ئۆلچەم گۇرۇپپىسىنى ئىشلىتىدىغان تاماقلارنى تاللاڭ؛ ساقلانغاندىن كېيىن دەرھال تاماق تەھرىرلىگۈچكە ماسلىشىدۇ.',
    relateSave: 'باغلانمىنى ساقلاش',
    deleteConfirm: '«{name}» ئۆلچەم گۇرۇپپىسىنى ئۆچۈرەمسىز؟ تاماقلار باغلانغان بولسا رەت قىلىنىدۇ.'
  },
  'ru-RU': {
    relateDishes: 'Связать блюда',
    relateHint: 'Выберите блюда, использующие эту группу характеристик; изменения сразу синхронизируются с редактором блюд.',
    relateSave: 'Сохранить связи',
    deleteConfirm: 'Удалить группу характеристик «{name}»? Удаление будет отклонено, пока на неё ссылаются блюда.'
  },
  'lo-LA': {
    relateDishes: 'ເຊື່ອມໂຍງເມນູ',
    relateHint: 'ເລືອກເມນູທີ່ໃຊ້ກຸ່ມຕົວເລືອກນີ້; ການປ່ຽນແປງຈະຊິງຄ໌ໄປຫນ້າແກ້ໄຂເມນູທັນທີ.',
    relateSave: 'ບັນທຶກການເຊື່ອມໂຍງ',
    deleteConfirm: 'ລຶບກຸ່ມຕົວເລືອກ "{name}"? ຈະຖືກປະຕິເສດຫາກຍັງມີເມນູອ້າງອີງ.'
  },
  'km-KH': {
    relateDishes: 'ភ្ជាប់មុខម្ហូប',
    relateHint: 'ជ្រើសរើសមុខម្ហូបដែលប្រើក្រុមលក្ខណៈនេះ; ការផ្លាស់ប្តូរនឹងធ្វើសមកាលកម្មទៅកម្មវិធីកែសម្រួលមុខម្ហូបភ្លាមៗ។',
    relateSave: 'រក្សាទុកការភ្ជាប់',
    deleteConfirm: 'លុបក្រុមលក្ខណៈ "{name}"? នឹងត្រូវបដិសេធប្រសិនបើនៅមានមុខម្ហូបយោង។'
  },
  'my-MM': {
    relateDishes: 'ဟင်းပွဲများ ချိတ်ဆက်',
    relateHint: 'ဤအချက်အလက်အုပ်စုကို အသုံးပြုသော ဟင်းပွဲများကို ရွေးပါ။ ပြောင်းလဲမှုများကို ဟင်းပွဲတည်းဖြတ်ရာသို့ ချက်ချင်း ထပ်တူပြုပါမည်။',
    relateSave: 'ချိတ်ဆက်မှုများ သိမ်းဆည်း',
    deleteConfirm: 'အချက်အလက်အုပ်စု "{name}" ကို ဖျက်မလား? ဟင်းပွဲများ ရည်ညွှန်းနေပါက ပယ်ချမည်။'
  },
  'fil-PH': {
    relateDishes: 'I-link ang mga putahe',
    relateHint: 'Piliin ang mga putaheng gumagamit ng spec group na ito; agad na mag-sync sa dish editor.',
    relateSave: 'I-save ang mga link',
    deleteConfirm: 'Burahin ang spec group na "{name}"? Tatanggihan kung may mga putaheng gumagamit nito.'
  },
  'bo-CN': {
    relateDishes: 'ཟ་མ་འབྲེལ་སྦྱོར',
    relateHint: 'མཚན་ཉིད་ཚོགས་འདི་བེད་སྤྱོད་བྱེད་པའི་ཟ་མ་འདེམས་རོགས། ཉར་རྗེས་ཟ་མ་རྩོམ་སྒྲིག་ངོས་སུ་འཕྲལ་དུ་མཐུན་སྒྲིག་བྱེད།',
    relateSave: 'འབྲེལ་སྦྱོར་ཉར་གསོག',
    deleteConfirm: 'མཚན་ཉིད་ཚོགས་«{name}»བསུབ་དགོས་སམ། ཟ་མས་བཀོལ་སྤྱོད་བྱེད་ཀྱི་ཡོད་ན་བཀག་འགོག་བྱེད།'
  }
}

// 既有 license 页面引用了 8 个未入库的 key（HEAD 上就已缺失）。
// 这里一并补齐，保证 i18n-tests 的 key 集合/占位符校验通过；只加文案，不改页面逻辑。
const licenseT = {
  'zh-CN': ['离线备份', '手动执行一次加密备份，用于换机或灾备演练', '备份中…', '立即备份', '备份成功（{container}）', '备份失败', '备份任务已排队', '备份仍在进行中，请稍后查看'],
  'zh-TW': ['離線備份', '手動執行一次加密備份，用於換機或災難復原演練', '備份中…', '立即備份', '備份成功（{container}）', '備份失敗', '備份任務已排隊', '備份仍在進行中，請稍後查看'],
  'en-US': ['Offline backup', 'Run an encrypted backup now for device migration or disaster recovery', 'Backing up…', 'Back up now', 'Backup succeeded ({container})', 'Backup failed', 'Backup queued', 'Backup still running, please check later'],
  'es-ES': ['Copia de seguridad sin conexión', 'Ejecuta una copia cifrada ahora para migración o recuperación', 'Copiando…', 'Copiar ahora', 'Copia completada ({container})', 'Error en la copia', 'Copia en cola', 'La copia sigue en curso, revisa más tarde'],
  'ja-JP': ['オフラインバックアップ', '機種変更や災害復旧用に暗号化バックアップを今すぐ実行します', 'バックアップ中…', '今すぐバックアップ', 'バックアップ成功（{container}）', 'バックアップ失敗', 'バックアップをキューに追加しました', 'バックアップはまだ実行中です。後で確認してください'],
  'ko-KR': ['오프라인 백업', '기기 이전이나 재해 복구를 위해 암호화 백업을 지금 실행합니다', '백업 중…', '지금 백업', '백업 성공({container})', '백업 실패', '백업 대기열에 추가됨', '백업이 아직 진행 중입니다. 나중에 확인하세요'],
  'th-TH': ['สำรองข้อมูลออฟไลน์', 'เรียกใช้การสำรองข้อมูลเข้ารหัสทันทีสำหรับการย้ายเครื่องหรือกู้ภัย', 'กำลังสำรอง…', 'สำรองข้อมูลทันที', 'สำรองข้อมูลสำเร็จ ({container})', 'สำรองข้อมูลล้มเหลว', 'สำรองข้อมูลอยู่ในคิว', 'กำลังสำรองข้อมูลอยู่ โปรดตรวจสอบภายหลัง'],
  'vi-VN': ['Sao lưu ngoại tuyến', 'Chạy sao lưu mã hóa ngay để chuyển máy hoặc khôi phục thảm họa', 'Đang sao lưu…', 'Sao lưu ngay', 'Sao lưu thành công ({container})', 'Sao lưu thất bại', 'Đã xếp hàng sao lưu', 'Sao lưu vẫn đang chạy, vui lòng kiểm tra sau'],
  'ms-MY': ['Sandaran luar talian', 'Jalankan sandaran disulitkan sekarang untuk pemindahan peranti atau pemulihan bencana', 'Menyandarkan…', 'Sandar sekarang', 'Sandaran berjaya ({container})', 'Sandaran gagal', 'Sandaran dalam baris gilir', 'Sandaran masih berjalan, sila semak kemudian'],
  'id-ID': ['Cadangan offline', 'Jalankan cadangan terenkripsi sekarang untuk migrasi perangkat atau pemulihan bencana', 'Mencadangkan…', 'Cadangkan sekarang', 'Cadangan berhasil ({container})', 'Cadangan gagal', 'Cadangan dalam antrean', 'Cadangan masih berjalan, periksa nanti'],
  'ar-SA': ['نسخة احتياطية دون اتصال', 'نفّذ نسخة احتياطية مشفرة الآن لترحيل الجهاز أو التعافي من الكوارث', 'جارٍ النسخ…', 'انسخ الآن', 'نجحت النسخة الاحتياطية ({container})', 'فشلت النسخة الاحتياطية', 'النسخة الاحتياطية في قائمة الانتظار', 'النسخة الاحتياطية لا تزال قيد التنفيذ، تحقق لاحقًا'],
  'de-DE': ['Offline-Sicherung', 'Jetzt eine verschlüsselte Sicherung für Gerätewechsel oder Notfallwiederherstellung ausführen', 'Sicherung läuft…', 'Jetzt sichern', 'Sicherung erfolgreich ({container})', 'Sicherung fehlgeschlagen', 'Sicherung eingereiht', 'Sicherung läuft noch, bitte später prüfen'],
  'fr-FR': ['Sauvegarde hors ligne', 'Lancer maintenant une sauvegarde chiffrée pour migration ou reprise après sinistre', 'Sauvegarde en cours…', 'Sauvegarder maintenant', 'Sauvegarde réussie ({container})', 'Échec de la sauvegarde', "Sauvegarde en file d'attente", 'Sauvegarde toujours en cours, vérifiez plus tard'],
  'pt-BR': ['Backup offline', 'Executar agora um backup criptografado para migração ou recuperação', 'Fazendo backup…', 'Fazer backup agora', 'Backup concluído ({container})', 'Falha no backup', 'Backup na fila', 'Backup ainda em andamento, verifique mais tarde'],
  'it-IT': ['Backup offline', 'Esegui ora un backup cifrato per migrazione o disaster recovery', 'Backup in corso…', 'Esegui backup ora', 'Backup riuscito ({container})', 'Backup non riuscito', 'Backup in coda', 'Backup ancora in corso, controlla più tardi'],
  'tr-TR': ['Çevrimdışı yedekleme', 'Cihaz taşıma veya felaket kurtarma için şimdi şifreli yedek alın', 'Yedekleniyor…', 'Şimdi yedekle', 'Yedekleme başarılı ({container})', 'Yedekleme başarısız', 'Yedekleme sıraya alındı', 'Yedekleme hâlâ sürüyor, sonra kontrol edin'],
  'ug-CN': ['تورسىز زاپاسلاش', 'ئۈسكۈنە يۆتكەش ياكى ئاپەتتىن ئەسلىگە كەلتۈرۈش ئۈچۈن شىفىرلانغان زاپاسنى ھازىر ئىجرا قىلىڭ', 'زاپاسلىنىۋاتىدۇ…', 'ھازىر زاپاسلا', 'زاپاسلاش مۇۋەپپەقىيەتلىك ({container})', 'زاپاسلاش مەغلۇپ بولدى', 'زاپاسلاش تەرتىپكە قويۇلدى', 'زاپاسلاش داۋاملىشىۋاتىدۇ، كېيىن تەكشۈرۈڭ'],
  'ru-RU': ['Офлайн-резервная копия', 'Запустить зашифрованную резервную копию для переноса или восстановления', 'Создание копии…', 'Создать копию', 'Копия создана ({container})', 'Ошибка копирования', 'Копия поставлена в очередь', 'Копирование ещё выполняется, проверьте позже'],
  'lo-LA': ['ສຳຮອງຂໍ້ມູນແບບອອບລາຍ', 'ດຳເນີນການສຳຮອງຂໍ້ມູນແບບເຂົ້າລະຫັດດຽວນີ້ ສຳລັບການຍ້າຍເຄື່ອງ ຫຼື ການກູ້ຄືນຈາກໄພພິບັດ', 'ກຳລັງສຳຮອງ…', 'ສຳຮອງດຽວນີ້', 'ສຳຮອງສຳເລັດ ({container})', 'ສຳຮອງລົ້ມເຫຼວ', 'ສຳຮອງຢູ່ໃນຄິວ', 'ກຳລັງສຳຮອງຢູ່ ກະລຸນາກວດພາຍຫຼັງ'],
  'km-KH': ['បម្រុងទុកឯកសារក្រៅបណ្តាញ', 'ដំណើរការបម្រុងទុកដែលបានអ៊ិនគ្រីបឥឡូវនេះ សម្រាប់ការផ្លាស់ប្តូរឧបករណ៍ ឬការសង្គ្រោះគ្រោះមហន្តរាយ', 'កំពុងបម្រុងទុក…', 'បម្រុងទុកឥឡូវនេះ', 'បម្រុងទុកជោគជ័យ ({container})', 'បម្រុងទុកបរាជ័យ', 'បម្រុងទុកក្នុងជួរ', 'កំពុងបម្រុងទុកនៅឡើយ សូមពិនិត្យពេលក្រោយ'],
  'my-MM': ['အော့ဖ်လိုင်း အရန်သိမ်းဆည်းမှု', 'စက်ပြောင်းရွှေ့ သို့မဟုတ် ဘေးအန္တရာယ် ပြန်လည်ထူထောင်ရန်အတွက် ကုဒ်ဝှက်ထားသော အရန်သိမ်းဆည်းမှုကို ယခု လုပ်ဆောင်ပါ', 'အရန်သိမ်းဆည်းနေသည်…', 'ယခု အရန်သိမ်းဆည်း', 'အရန်သိမ်းဆည်းမှု အောင်မြင်သည် ({container})', 'အရန်သိမ်းဆည်းမှု မအောင်မြင်ပါ', 'အရန်သိမ်းဆည်းမှုကို တန်းစီထားသည်', 'အရန်သိမ်းဆည်းမှု ဆက်လက်လုပ်ဆောင်နေဆဲ ဖြစ်သည်၊ နောက်မှ စစ်ဆေးပါ'],
  'fil-PH': ['Offline backup', 'Magpatakbo ng naka-encrypt na backup ngayon para sa paglilipat ng device o disaster recovery', 'Nagba-backup…', 'Mag-backup ngayon', 'Tagumpay ang backup ({container})', 'Nabigo ang backup', 'Nakapila ang backup', 'Nagpapatuloy pa ang backup, tingnan mamaya'],
  'bo-CN': ['ཨོཕ་ལའིན་ཉར་ཚགས།', 'སྒྲིག་ཆས་སྤོ་བ་དང་འཚབ་རྒུགས་སྐྱབས་སྐྱོབ་ཆེད་དུ་གསང་སྡོམ་ཉར་ཚགས་ད་ལྟ་རྒྱུག་རོགས།', 'ཉར་ཚགས་བྱེད་བཞིན་པ…', 'ད་ལྟ་ཉར་ཚགས་རྒྱུག', 'ཉར་ཚགས་ལེགས་གྲུབ ({container})', 'ཉར་ཚགས་ཕམ་པ', 'ཉར་ཚགས་ལ་བསྒྲིགས་ཟིན', 'ཉར་ཚགས་མུ་མཐུད་བྱེད་བཞིན་པ། ཡུན་ཙམ་རྗེས་བལྟ་རོགས།']
}
const licenseKeys = ['backupTitle', 'backupHint', 'backingUp', 'backupNow', 'backupSuccess', 'backupFailed', 'backupQueued', 'backupStillRunning']

// P1：老板角色明确展示「全部权限」，不再显示 0/18
const allPermissionsT = {
  'zh-CN': '全部权限',
  'zh-TW': '全部權限',
  'en-US': 'All permissions',
  'es-ES': 'Todos los permisos',
  'ja-JP': 'すべての権限',
  'ko-KR': '모든 권한',
  'th-TH': 'สิทธิ์ทั้งหมด',
  'vi-VN': 'Toàn quyền',
  'ms-MY': 'Semua kebenaran',
  'id-ID': 'Semua izin',
  'ar-SA': 'كل الصلاحيات',
  'de-DE': 'Alle Berechtigungen',
  'fr-FR': 'Toutes les permissions',
  'pt-BR': 'Todas as permissões',
  'it-IT': 'Tutti i permessi',
  'tr-TR': 'Tüm izinler',
  'ug-CN': 'بارلىق ھوقۇقلار',
  'ru-RU': 'Все права',
  'lo-LA': 'ສິດທັງໝົດ',
  'km-KH': 'សិទ្ធិទាំងអស់',
  'my-MM': 'ခွင့်ပြုချက်အားလုံး',
  'fil-PH': 'Lahat ng pahintulot',
  'bo-CN': 'དབང་ཆ་ཚང་མ'
}

function get(obj, dotted) {
  return dotted.split('.').reduce((o, k) => (o && typeof o === 'object' ? o[k] : undefined), obj)
}

function put(obj, dotted, value) {
  const parts = dotted.split('.')
  let cur = obj
  for (let i = 0; i < parts.length - 1; i++) {
    const k = parts[i]
    if (!cur[k] || typeof cur[k] !== 'object') cur[k] = {}
    cur = cur[k]
  }
  cur[parts[parts.length - 1]] = value
}

let changed = 0
for (const locale of metadata.locales) {
  const file = path.join(dir, `${locale.code}.json`)
  const data = JSON.parse(fs.readFileSync(file, 'utf8'))
  const tr = T[locale.code]
  if (!tr) throw new Error(`missing translations for ${locale.code}`)

  for (const [target, source] of Object.entries(copies)) {
    const value = get(data, source)
    if (typeof value !== 'string' || value === '') {
      throw new Error(`${locale.code}: source key ${source} missing`)
    }
    if (get(data, target) !== value) {
      put(data, target, value)
      changed++
    }
  }

  for (const [leaf, value] of Object.entries(tr)) {
    const target = `boss.spec.${leaf}`
    if (get(data, target) !== value) {
      put(data, target, value)
      changed++
    }
  }

  const lic = licenseT[locale.code]
  if (!lic || lic.length !== licenseKeys.length) {
    throw new Error(`missing license translations for ${locale.code}`)
  }
  licenseKeys.forEach((key, i) => {
    const target = `boss.license.${key}`
    if (get(data, target) !== lic[i]) {
      put(data, target, lic[i])
      changed++
    }
  })

  const allPerm = allPermissionsT[locale.code]
  if (!allPerm) throw new Error(`missing allPermissions translation for ${locale.code}`)
  if (get(data, 'boss.roles.allPermissions') !== allPerm) {
    put(data, 'boss.roles.allPermissions', allPerm)
    changed++
  }

  // my-MM 原文件使用 4 空格缩进，保持原格式以缩小 diff；其余 locale 为 2 空格
  const indent = locale.code === 'my-MM' ? 4 : 2
  fs.writeFileSync(file, JSON.stringify(data, null, indent) + '\n')
}

console.log(`B5_M1_I18N_WRITTEN locales=${metadata.locales.length} changes=${changed}`)
