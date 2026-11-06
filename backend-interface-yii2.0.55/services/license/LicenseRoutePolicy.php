<?php

declare(strict_types=1);

namespace app\services\license;

final class LicenseRoutePolicy
{
    private array $groups;

    public function __construct(string $catalogPath)
    {
        $raw = @file_get_contents($catalogPath);
        $catalog = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($catalog) || (int)($catalog['catalogVersion'] ?? 0) !== 1) {
            throw new LicenseFailure('E_LICENSE_ROUTE_CATALOG', 'Invalid route catalog');
        }
        $this->groups = (array)($catalog['groups'] ?? []);
    }

    public function classify(string $actionId, string $channel): array
    {
        if ($this->has('exempt', $actionId)) {
            return ['kind' => 'exempt', 'feature' => null];
        }
        if ($this->has('recovery', $actionId)) {
            return ['kind' => 'recovery', 'feature' => null];
        }
        if ($this->has('exportReadOnly', $actionId)) {
            return ['kind' => 'exportReadOnly', 'feature' => null];
        }
        if ($this->has('h5Write', $actionId)) {
            return [
                'kind' => 'h5Write',
                'feature' => 'scan_order.shop',
                'channel' => 'h5',
                'requiresSession' => true,
            ];
        }
        if ($channel === 'h5' && $this->has('h5Existing', $actionId)) {
            return ['kind' => 'h5Existing', 'feature' => null, 'channel' => 'h5', 'requiresSession' => true];
        }
        if ($channel === 'kds' && $this->has('kds', $actionId)) {
            return ['kind' => 'kds', 'feature' => 'kds.basic', 'channel' => 'kds'];
        }
        if ($channel === 'tablet' && $this->has('cashier', $actionId)) {
            return ['kind' => 'tablet', 'feature' => 'tablet.basic', 'channel' => 'tablet'];
        }
        if ($channel === 'cashier' && $this->has('cashier', $actionId)) {
            return ['kind' => 'cashier', 'feature' => 'cashier.basic', 'channel' => 'cashier'];
        }
        throw new LicenseFailure('E_LICENSE_ROUTE_UNMAPPED', 'Action has no license policy', [
            'action' => $actionId,
            'channel' => $channel,
        ]);
    }

    private function has(string $group, string $actionId): bool
    {
        return in_array($actionId, (array)($this->groups[$group] ?? []), true);
    }
}
