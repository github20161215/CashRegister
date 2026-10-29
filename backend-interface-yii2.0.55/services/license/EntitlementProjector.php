<?php

declare(strict_types=1);

namespace app\services\license;

use DateTimeImmutable;

final class EntitlementProjector
{
    /**
     * @param list<array> $rows
     * @return array<string,array{status:string,quantity:int,validUntil:?string,sourceSequence:int}>
     */
    public function project(array $rows, ?DateTimeImmutable $now = null): array
    {
        $latest = [];
        foreach ($rows as $row) {
            $code = (string)($row['code'] ?? '');
            if ($code === '') {
                continue;
            }
            $seq = (int)($row['sourceSequence'] ?? 0);
            if (!isset($latest[$code]) || $seq > $latest[$code]['sourceSequence']) {
                $latest[$code] = $row;
            }
        }

        $out = [];
        foreach ($latest as $code => $row) {
            $status = (string)($row['status'] ?? 'active');
            $until = $row['validUntil'] ?? null;
            $out[$code] = [
                'status' => $status,
                'quantity' => max(0, (int)($row['quantity'] ?? 0)),
                'validUntil' => is_string($until) && $until !== '' ? $until : null,
                'sourceSequence' => (int)($row['sourceSequence'] ?? 0),
            ];
        }
        return $out;
    }
}
