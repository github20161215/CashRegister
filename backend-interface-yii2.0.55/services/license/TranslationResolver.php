<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class TranslationResolver
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param int[] $entityIds
     * @return array<int,string>
     */
    public function map(
        string $shopCode,
        string $entityType,
        array $entityIds,
        string $field,
        string $locale
    ): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $entityIds))));
        if ($ids === [] || $locale === '') {
            return [];
        }
        $placeholders = [];
        $params = [
            ':shop' => $shopCode,
            ':type' => $entityType,
            ':field' => $field,
            ':locale' => $locale,
        ];
        foreach ($ids as $index => $id) {
            $key = ':id' . $index;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $st = $this->pdo->prepare(
            "SELECT entity_id,value FROM tbl_i18n_translations
              WHERE shop_code=:shop AND entity_type=:type AND field_name=:field
                AND locale=:locale AND status='active'
                AND entity_id IN (" . implode(',', $placeholders) . ')'
        );
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int)$row['entity_id']] = (string)$row['value'];
        }
        return $out;
    }

    public function rows(
        string $shopCode,
        string $entityType,
        array $entityIds,
        string $locale
    ): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $entityIds))));
        if ($ids === []) {
            return [];
        }
        $placeholders = [];
        $params = [':shop' => $shopCode, ':type' => $entityType, ':locale' => $locale];
        foreach ($ids as $index => $id) {
            $key = ':id' . $index;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $st = $this->pdo->prepare(
            "SELECT entity_id,field_name,value,version,status,updated_by,updated_at
               FROM tbl_i18n_translations
              WHERE shop_code=:shop AND entity_type=:type AND locale=:locale
                AND entity_id IN (" . implode(',', $placeholders) . ')
              ORDER BY entity_id,field_name'
        );
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
