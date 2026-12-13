<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Tests\Feature\Support;

use Closure;
use CodeMode\Exceptions\ToolCallFailed;

/**
 * Fake tools of a small shop for the glue program tests. Data is in
 * Fixtures/shop.json. Fixtures/shop-tools.js has the same tools in
 * JavaScript, for node as oracle.
 */
final class ShopTools
{
    /** @var array<string, mixed> */
    private array $data;

    private int $flakyCalls = 0;

    /** @var list<array<string, mixed>> */
    public array $reports = [];

    public function __construct()
    {
        $this->data = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/shop.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, Closure(array<string, mixed>): mixed> */
    public function tools(): array
    {
        return [
            'get_context' => fn (array $a) => ['today' => $this->data['today'], 'currency' => 'EUR'],
            'list_orders' => function (array $a) {
                $perPage = $a['perPage'] ?? 10;
                $page = $a['page'] ?? 1;
                $orders = $this->data['orders'];

                return [
                    'data' => array_slice($orders, ($page - 1) * $perPage, $perPage),
                    'page' => $page,
                    'totalPages' => (int) ceil(count($orders) / $perPage),
                ];
            },
            'list_orders_after' => function (array $a) {
                $limit = $a['limit'] ?? 8;
                $orders = $this->data['orders'];
                $start = 0;
                if (isset($a['cursor'])) {
                    $start = (int) array_search((int) substr((string) $a['cursor'], 2), array_column($orders, 'id'), true) + 1;
                }
                $items = array_slice($orders, $start, $limit);
                $more = $start + $limit < count($orders);

                return ['items' => $items, 'nextCursor' => $more ? 'o-'.end($items)['id'] : null];
            },
            'list_customers' => fn (array $a) => ['customers' => $this->data['customers']],
            'get_customer' => function (array $a) {
                foreach ($this->data['customers'] as $customer) {
                    if ($customer['id'] === $a['id']) {
                        return $customer;
                    }
                }
                throw new ToolCallFailed("Customer {$a['id']} not found.");
            },
            'get_product' => function (array $a) {
                foreach ($this->data['products'] as $product) {
                    if ($product['sku'] === $a['sku']) {
                        return $product;
                    }
                }
                throw new ToolCallFailed("Product {$a['sku']} not found.");
            },
            'get_exchange_rate' => function (array $a) {
                $rates = ['EUR' => 1, 'USD' => 1.0825, 'GBP' => 0.8571];
                if (! isset($rates[$a['to']])) {
                    throw new ToolCallFailed("Unknown currency {$a['to']}.");
                }

                return ['from' => $a['from'], 'to' => $a['to'], 'rate' => $rates[$a['to']]];
            },
            'sync_inventory' => function (array $a) {
                $this->flakyCalls++;
                if ($this->flakyCalls < 3) {
                    throw new ToolCallFailed('Service busy, try again.');
                }

                return ['synced' => count($a['skus'] ?? []), 'attempt' => $this->flakyCalls];
            },
            'send_report' => function (array $a) {
                $this->reports[] = $a;

                return ['id' => 'rep-'.count($this->reports), 'accepted' => true, 'lines' => count($a['lines'] ?? [])];
            },
        ];
    }
}
