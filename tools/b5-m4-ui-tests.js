#!/usr/bin/env node
'use strict'

/**
 * B5 M4 UI/接线静态测试：
 * - KDS 设置：五阶段开关、档口/打印机多选、阶段路由、打印模板。
 * - 收银端：档口多选打印机、打印机多选档口并回显既有关系。
 * - API/路由/迁移接线存在。
 *
 * 运行：node tools/b5-m4-ui-tests.js
 */

const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')
let pass = 0
let fail = 0
function check(name, ok, detail = '') {
  if (ok) {
    pass++
    console.log(`PASS ${name}`)
  } else {
    fail++
    console.log(`FAIL ${name}${detail ? ' — ' + detail : ''}`)
  }
}
function read(rel) {
  return fs.readFileSync(path.join(root, rel), 'utf8')
}

const kds = read('uniapp-kds/src/pages/settings/settings.vue')
check('KDS 五阶段开关定义完整',
  ['order', 'prep', 'cook', 'serve', 'return'].every((k) => kds.includes(`key: '${k}'`)))
check('KDS 保存时提交 stagePrint 五个开关',
  /stagePrint\s*:\s*\{[\s\S]*?order:[\s\S]*?prep:[\s\S]*?cook:[\s\S]*?serve:[\s\S]*?return:/.test(kds))
check('KDS 打印配置以 stagePrint 优先并兼容旧 printConf', kds.includes('this.device.stagePrint') && kds.includes('p.auto'))
check('KDS 档口编辑使用 printerIds 多选', kds.includes('tmpStallForm.printerIds') && kds.includes('toggleStallPrinter'))
check('KDS 档口保存提交 printerIds', /stallSave\(\{[\s\S]*?printerIds:/.test(kds))
check('KDS 打印机编辑使用 stallIds 多选', kds.includes('tmpPrinterForm.stallIds') && kds.includes('togglePrinterStall'))
check('KDS 打印机保存提交 stallIds', /stallIds:\s*f\.stallIds/.test(kds))
check('KDS 阶段路由列表/新增/删除接线', kds.includes('openStageRoutes') && kds.includes('saveRoute') && kds.includes('deleteRoute') && kds.includes('stageRoutes: list'))
check('KDS 打印模板新增/编辑/删除接线', kds.includes('openTemplates') && kds.includes('saveTemplate') && kds.includes('deleteTemplate'))
check('KDS API 封装模板接口', read('uniapp-kds/src/utils/api.js').includes("kds-template-list") &&
  read('uniapp-kds/src/utils/api.js').includes("kds-template-save") &&
  read('uniapp-kds/src/utils/api.js').includes("kds-template-delete"))

const stallHtml = read('CashRegister/wwwroot/stall.html')
const stallJs = read('CashRegister/wwwroot/stall.js')
const printerJs = read('CashRegister/wwwroot/printer.js')
check('收银端档口页打印机多选控件', /id="fPrinter"[^>]*multiple/.test(stallHtml))
check('收银端档口页回显 printerIds', stallJs.includes('s.printerIds') && stallJs.includes('printerText'))
check('收银端档口页提交 printerIds', stallJs.includes('printerIds: printerIds'))
check('收银端打印机页读取 printerIds 回显关联档口', printerJs.includes('s.printerIds') && printerJs.includes('stallPrinterIds'))
check('收银端打印机页提交 stallIds', printerJs.includes('stallIds: pickedStallIds()'))

const routes = read('backend-interface-yii2.0.55/controllers/TblgoodsController.php')
check('后端注册 stall-delete', routes.includes("'stall-delete'"))
check('后端注册 KDS 模板接口', routes.includes("'kds-template-list'") && routes.includes("'kds-template-save'") && routes.includes("'kds-template-delete'"))

const planner = read('backend-interface-yii2.0.55/print/PrintPlanner.php')
check('Planner 读取阶段路由并优先匹配', planner.includes('loadStageRoutes') && planner.includes('matchStageRoute'))
check('Planner 生成 skipped_no_printer 任务', planner.includes("'skipped_no_printer'"))
check('Planner 回写阶段/档口/模板/配置来源/幂等键',
  planner.includes("'stage'") && planner.includes('template_name') && planner.includes('config_source') && planner.includes('task_key'))

const migration = read('db/migrations/20261107_02_m4_stall_print_kds.sql')
check('迁移建四张 M4 表', ['stall_printer_map', 'kds_print_config', 'kds_stage_route', 'print_templates']
  .every((t) => migration.includes('CREATE TABLE IF NOT EXISTS `' + t + '`')))
check('迁移扩展打印任务字段与唯一键',
  ['stage', 'stall_id', 'template_id', 'template_name', 'config_source', 'task_key'].every((c) => migration.includes('`' + c + '`')) &&
  migration.includes('uk_shop_task_key'))
check('迁移处理档口空编号与同店唯一', migration.includes('SET `code` = NULL') && migration.includes('uk_shop_code'))
check('迁移放宽桌台 People=0（撤单释放桌台兼容）',
  migration.includes('chk_tables_people_range') && migration.includes('BETWEEN 0 AND 99'))

console.log(`\nB5_M4_UI PASS=${pass} FAIL=${fail}`)
process.exit(fail === 0 ? 0 : 1)
