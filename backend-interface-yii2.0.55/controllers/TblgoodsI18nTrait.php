<?php

declare(strict_types=1);

namespace app\controllers;

use app\services\license\I18nLocaleCatalog;
use app\services\license\LicenseFailure;
use app\services\license\TranslationResolver;

trait TblgoodsI18nTrait
{
    public function actionBossI18nLocales()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $boss = $this->currentBoss();
        if (!$boss || !in_array((string)$boss->role, $this->bossRoles(), true)) {
            return $this->bossFail('登录已过期，请重新登录', 401);
        }
        return $this->bossOk(['locales' => $this->i18nLocaleCatalog()->all()]);
    }

    public function actionBossI18nMatrix()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $boss = $this->currentBoss();
        if (!$boss || !in_array((string)$boss->role, $this->bossRoles(), true)) {
            return $this->bossFail('登录已过期，请重新登录', 401);
        }
        $data = $this->i18nJsonBody();
        $entityType = (string)($data['entityType'] ?? '');
        $locale = $this->i18nLocaleCatalog()->normalize((string)($data['locale'] ?? ''));
        $entityIds = array_values(array_unique(array_filter(array_map('intval', (array)($data['entityIds'] ?? [])))));
        if (count($entityIds) > 200) {
            return $this->bossFail('单次最多读取 200 个对象');
        }
        try {
            $definition = $this->i18nEntityDefinition($entityType);
            $shopCode = (string)$boss->shop_code;
            $rows = $this->i18nSourceRows($definition, $shopCode, $entityIds);
            $translations = (new TranslationResolver(\Yii::$app->db->getMasterPdo()))
                ->rows($shopCode, $entityType, array_column($rows, 'id'), $locale);
            $byKey = [];
            foreach ($translations as $row) {
                $byKey[(int)$row['entity_id'] . '|' . (string)$row['field_name']] = $row;
            }
            $items = [];
            foreach ($rows as $row) {
                $fields = [];
                foreach ($definition['fields'] as $field => $label) {
                    $translation = $byKey[(int)$row['id'] . '|' . $field] ?? null;
                    $fields[] = [
                        'field' => $field,
                        'label' => $label,
                        'source' => (string)($row[$field] ?? ''),
                        'translation' => $translation ? (string)$translation['value'] : '',
                        'version' => $translation ? (int)$translation['version'] : 0,
                        'status' => $translation ? (string)$translation['status'] : 'missing',
                    ];
                }
                $items[] = ['id' => (int)$row['id'], 'fields' => $fields];
            }
            return $this->bossOk([
                'entityType' => $entityType,
                'locale' => $locale,
                'items' => $items,
            ]);
        } catch (LicenseFailure $e) {
            return $this->bossFail($e->getMessage(), 400, ['errorCode' => $e->errorCode()]);
        }
    }

    public function actionBossI18nSave()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $boss = $this->currentBoss();
        if (!$boss || !in_array((string)$boss->role, $this->bossRoles(), true)) {
            return $this->bossFail('登录已过期，请重新登录', 401);
        }
        $data = $this->i18nJsonBody();
        $items = (array)($data['items'] ?? []);
        if ($items === [] || count($items) > 500) {
            return $this->bossFail('单次需提交 1～500 条翻译');
        }
        $shopCode = (string)$boss->shop_code;
        $pdo = \Yii::$app->db->getMasterPdo();
        $catalog = $this->i18nLocaleCatalog();
        $sql = "INSERT INTO tbl_i18n_translations
                (shop_code,entity_type,entity_id,field_name,locale,value,version,status,
                 updated_by,created_at,updated_at)
                VALUES (:shop,:type,:id,:field,:locale,:value,1,'active',:operator,:now,:now)
                ON DUPLICATE KEY UPDATE
                  value=VALUES(value),version=version+1,status='active',
                  updated_by=VALUES(updated_by),updated_at=VALUES(updated_at)";
        $stmt = $pdo->prepare($sql);
        $saved = 0;
        $pdo->beginTransaction();
        try {
            foreach ($items as $item) {
                $entityType = (string)($item['entityType'] ?? '');
                $definition = $this->i18nEntityDefinition($entityType);
                $entityId = (int)($item['entityId'] ?? 0);
                $field = (string)($item['field'] ?? '');
                if ($entityId <= 0 || !isset($definition['fields'][$field])) {
                    throw new LicenseFailure('E_I18N_FIELD_INVALID', 'Invalid translation entity or field');
                }
                $locale = $catalog->normalize((string)($item['locale'] ?? ''));
                $value = mb_substr(trim((string)($item['value'] ?? '')), 0, 500);
                if (!$this->i18nEntityBelongsToShop($definition, $shopCode, $entityId)) {
                    throw new LicenseFailure('E_I18N_ENTITY_SCOPE', 'Translation entity does not belong to this shop');
                }
                if ($value === '') {
                    $pdo->prepare(
                        "UPDATE tbl_i18n_translations SET status='inactive',version=version+1,
                            updated_by=:operator,updated_at=:now
                          WHERE shop_code=:shop AND entity_type=:type AND entity_id=:id
                            AND field_name=:field AND locale=:locale"
                    )->execute([
                        ':operator' => (string)$boss->employee_no,
                        ':now' => date('Y-m-d H:i:s'),
                        ':shop' => $shopCode,
                        ':type' => $entityType,
                        ':id' => $entityId,
                        ':field' => $field,
                        ':locale' => $locale,
                    ]);
                    $saved++;
                    continue;
                }
                $stmt->execute([
                    ':shop' => $shopCode,
                    ':type' => $entityType,
                    ':id' => $entityId,
                    ':field' => $field,
                    ':locale' => $locale,
                    ':value' => $value,
                    ':operator' => (string)$boss->employee_no,
                    ':now' => date('Y-m-d H:i:s'),
                ]);
                $saved++;
            }
            $pdo->commit();
            $this->writeOpLog(
                $boss->employee_no,
                '保存业务翻译',
                $shopCode,
                "保存 {$saved} 条业务数据翻译",
                '一般',
                '老板助手',
                (string)$boss->name
            );
            return $this->bossOk(['saved' => $saved], '翻译已保存');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $this->bossFail($e->getMessage(), 400, [
                'errorCode' => $e instanceof LicenseFailure ? $e->errorCode() : 'E_I18N_SAVE_FAILED',
            ]);
        }
    }

    protected function requestLocale(): string
    {
        $header = trim((string)\Yii::$app->request->headers->get('X-Locale', ''));
        if ($header === '') {
            $body = $this->i18nJsonBody();
            $header = (string)($body['locale'] ?? '');
        }
        return $this->i18nLocaleCatalog()->normalize($header);
    }

    protected function localizeMenuData(
        string $shopCode,
        array $products,
        array $combos,
        string $locale
    ): array {
        if ($locale === 'zh-CN') {
            return [$products, $combos];
        }
        $resolver = new TranslationResolver(\Yii::$app->db->getMasterPdo());
        $productIds = array_map(static fn(array $row): int => (int)$row['id'], $products);
        $specGroupIds = [];
        $specItemIds = [];
        $addonGroupIds = [];
        $addonItemIds = [];
        foreach ($products as $product) {
            foreach ((array)($product['specGroups'] ?? []) as $group) {
                $specGroupIds[] = (int)($group['id'] ?? 0);
                foreach ((array)($group['items'] ?? []) as $item) {
                    $specItemIds[] = (int)($item['id'] ?? 0);
                }
            }
            foreach ((array)($product['addonGroups'] ?? []) as $group) {
                $addonGroupIds[] = (int)($group['id'] ?? 0);
                foreach ((array)($group['items'] ?? []) as $item) {
                    $addonItemIds[] = (int)($item['id'] ?? 0);
                }
            }
        }
        $comboIds = [];
        $comboGroupIds = [];
        foreach ($combos as $combo) {
            $comboIds[] = (int)($combo['id'] ?? 0);
            foreach ((array)($combo['groups'] ?? []) as $group) {
                $comboGroupIds[] = (int)($group['id'] ?? 0);
                foreach ((array)($group['items'] ?? []) as $item) {
                    $productIds[] = (int)($item['productId'] ?? 0);
                }
            }
        }
        $productNames = $resolver->map($shopCode, 'product', $productIds, 'name', $locale);
        $productCategories = $resolver->map($shopCode, 'product', $productIds, 'category', $locale);
        $specGroupNames = $resolver->map($shopCode, 'spec_group', $specGroupIds, 'name', $locale);
        $specItemNames = $resolver->map($shopCode, 'spec_item', $specItemIds, 'name', $locale);
        $addonGroupNames = $resolver->map($shopCode, 'addon_group', $addonGroupIds, 'name', $locale);
        $addonItemNames = $resolver->map($shopCode, 'addon_item', $addonItemIds, 'name', $locale);
        $comboNames = $resolver->map($shopCode, 'combo', $comboIds, 'name', $locale);
        $comboGroupNames = $resolver->map($shopCode, 'combo_group', $comboGroupIds, 'name', $locale);

        foreach ($products as &$product) {
            $id = (int)$product['id'];
            $product['name'] = $productNames[$id] ?? $product['name'];
            $product['category'] = $productCategories[$id] ?? $product['category'];
            foreach ($product['specGroups'] as &$group) {
                $gid = (int)$group['id'];
                $group['name'] = $specGroupNames[$gid] ?? $group['name'];
                foreach ($group['items'] as &$item) {
                    $item['name'] = $specItemNames[(int)$item['id']] ?? $item['name'];
                }
                unset($item);
            }
            unset($group);
            foreach ($product['addonGroups'] as &$group) {
                $gid = (int)$group['id'];
                $group['name'] = $addonGroupNames[$gid] ?? $group['name'];
                foreach ($group['items'] as &$item) {
                    $item['name'] = $addonItemNames[(int)$item['id']] ?? $item['name'];
                }
                unset($item);
            }
            unset($group);
        }
        unset($product);
        foreach ($combos as &$combo) {
            $cid = (int)$combo['id'];
            $combo['name'] = $comboNames[$cid] ?? $combo['name'];
            foreach ($combo['groups'] as &$group) {
                $gid = (int)$group['id'];
                $group['name'] = $comboGroupNames[$gid] ?? $group['name'];
                foreach ($group['items'] as &$item) {
                    $pid = (int)$item['productId'];
                    $item['name'] = $productNames[$pid] ?? $item['name'];
                }
                unset($item);
            }
            unset($group);
        }
        unset($combo);
        return [$products, $combos];
    }

    private function i18nLocaleCatalog(): I18nLocaleCatalog
    {
        return new I18nLocaleCatalog(
            dirname(\Yii::$app->basePath) . '/shared/i18n/locales.json'
        );
    }

    private function i18nJsonBody(): array
    {
        $data = json_decode((string)\Yii::$app->request->getRawBody(), true);
        return is_array($data) ? $data : [];
    }

    private function i18nEntityDefinition(string $entityType): array
    {
        $definitions = [
            'product' => [
                'table' => 'tbl_products', 'scope' => 'shop_code=:shop',
                'fields' => ['name' => '菜品名称', 'category' => '分类显示名', 'description' => '菜品描述'],
            ],
            'spec_group' => [
                'table' => 'tbl_goods_spec_group', 'scope' => 'shop_code=:shop',
                'fields' => ['name' => '规格组名称'],
            ],
            'spec_item' => [
                'table' => 'tbl_goods_spec_item',
                'scope' => 'group_id IN (SELECT id FROM tbl_goods_spec_group WHERE shop_code=:shop)',
                'fields' => ['name' => '规格项名称'],
            ],
            'addon_group' => [
                'table' => 'tbl_addon_group', 'scope' => 'shop_code=:shop',
                'fields' => ['name' => '加料组名称'],
            ],
            'addon_item' => [
                'table' => 'tbl_addon_item',
                'scope' => 'group_id IN (SELECT id FROM tbl_addon_group WHERE shop_code=:shop)',
                'fields' => ['name' => '加料项名称'],
            ],
            'combo' => [
                'table' => 'tbl_combos', 'scope' => 'shop_code=:shop',
                'fields' => ['name' => '套餐名称'],
            ],
            'combo_group' => [
                'table' => 'tbl_combo_groups',
                'scope' => 'combo_id IN (SELECT id FROM tbl_combos WHERE shop_code=:shop)',
                'fields' => ['name' => '套餐组名称'],
            ],
            'stall' => [
                'table' => 'tbl_stalls', 'scope' => 'shop_code=:shop',
                'fields' => ['name' => '档口名称'],
            ],
        ];
        if (!isset($definitions[$entityType])) {
            throw new LicenseFailure('E_I18N_ENTITY_INVALID', 'Unsupported translation entity type');
        }
        return $definitions[$entityType];
    }

    private function i18nSourceRows(array $definition, string $shopCode, array $entityIds): array
    {
        $fields = array_keys($definition['fields']);
        $select = implode(',', array_map(static fn($field) => '`' . $field . '`', $fields));
        $params = [':shop' => $shopCode];
        $where = $definition['scope'];
        if ($entityIds !== []) {
            $placeholders = [];
            foreach ($entityIds as $index => $id) {
                $key = ':id' . $index;
                $placeholders[] = $key;
                $params[$key] = $id;
            }
            $where .= ' AND id IN (' . implode(',', $placeholders) . ')';
        }
        $st = \Yii::$app->db->getMasterPdo()->prepare(
            'SELECT id,' . $select . ' FROM `' . $definition['table'] . '`
              WHERE ' . $where . ' ORDER BY id ASC LIMIT 200'
        );
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function i18nEntityBelongsToShop(array $definition, string $shopCode, int $entityId): bool
    {
        $st = \Yii::$app->db->getMasterPdo()->prepare(
            'SELECT 1 FROM `' . $definition['table'] . '`
              WHERE id=:id AND ' . $definition['scope'] . ' LIMIT 1'
        );
        $st->execute([':id' => $entityId, ':shop' => $shopCode]);
        return (bool)$st->fetchColumn();
    }
}
