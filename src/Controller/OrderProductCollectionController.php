<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\Order;
use ControleOnline\Service\HydratorService;
use ControleOnline\Service\OrderProductService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /order_products. Read: false, so the #[ApiFilter] of the entity never run here: every filter the screens use is
 * applied by hand. Besides the order, the stock movement history (ui-products) filters by warehouse
 * (api-platform-orders#77): inInventory, outInventory, inventory (in OR out), exists[...], product, order type,
 * real status, order date range and order[id].
 */
class OrderProductCollectionController
{
    private const MAX_ITEMS_PER_PAGE = 500;

    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly HydratorService $hydratorService,
        private readonly OrderProductService $orderProductService,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $orderId = $this->resolveOrderId($request);
            $filters = $this->resolveFilters($request);
            $itemsPerPage = min(self::MAX_ITEMS_PER_PAGE, max(1, (int) $request->query->get('itemsPerPage', 50)));
            $page = max(1, (int) $request->query->get('page', 1));
            $offset = ($page - 1) * $itemsPerPage;

            $totalItems = (int) $this->createFilteredQueryBuilder($orderId, $filters)
                ->select('COUNT(DISTINCT orderProduct.id)')
                ->getQuery()
                ->getSingleScalarResult();

            $items = $this->createFilteredQueryBuilder($orderId, $filters)
                ->addOrderBy('orderProduct.id', $filters['direction'])
                ->setMaxResults($itemsPerPage)
                ->setFirstResult($offset)
                ->getQuery()
                ->getResult();

            return new JsonResponse(
                $this->hydratorService->collectionData(
                    $items,
                    OrderProduct::class,
                    'order_product:read',
                    [],
                    $totalItems,
                ),
                Response::HTTP_OK,
            );
        } catch (\Throwable $exception) {
            return new JsonResponse(
                $this->hydratorService->error(
                    new \Exception(
                        $exception->getMessage(),
                        (int) $exception->getCode(),
                        $exception,
                    ),
                ),
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    /** @param array<string, mixed> $filters */
    private function createFilteredQueryBuilder(?int $orderId, array $filters = []): QueryBuilder
    {
        $queryBuilder = $this->manager
            ->createQueryBuilder()
            ->select('orderProduct')
            ->from(OrderProduct::class, 'orderProduct');

        $this->orderProductService->securityFilter(
            $queryBuilder,
            OrderProduct::class,
            'collection',
            'orderProduct',
        );

        if (null !== $orderId) {
            $queryBuilder
                ->andWhere('orderProduct.order = :orderProductOrder')
                ->setParameter(
                    'orderProductOrder',
                    $this->manager->getReference(Order::class, $orderId),
                );
        }

        if (($filters['inInventory'] ?? []) !== []) {
            $queryBuilder
                ->andWhere('IDENTITY(orderProduct.inInventory) IN (:orderProductInInventory)')
                ->setParameter('orderProductInInventory', $filters['inInventory']);
        }

        if (($filters['outInventory'] ?? []) !== []) {
            $queryBuilder
                ->andWhere('IDENTITY(orderProduct.outInventory) IN (:orderProductOutInventory)')
                ->setParameter('orderProductOutInventory', $filters['outInventory']);
        }

        if (($filters['inventory'] ?? []) !== []) {
            $queryBuilder
                ->andWhere('(IDENTITY(orderProduct.inInventory) IN (:orderProductInventory) OR IDENTITY(orderProduct.outInventory) IN (:orderProductInventory))')
                ->setParameter('orderProductInventory', $filters['inventory']);
        }

        foreach (($filters['exists'] ?? []) as $field => $exists) {
            $queryBuilder->andWhere(sprintf('orderProduct.%s IS %s', $field, $exists ? 'NOT NULL' : 'NULL'));
        }

        if (($filters['product'] ?? []) !== []) {
            $queryBuilder
                ->andWhere('IDENTITY(orderProduct.product) IN (:orderProductProduct)')
                ->setParameter('orderProductProduct', $filters['product']);
        }

        $needsOrder = ($filters['orderType'] ?? []) !== [] || isset($filters['orderDateAfter']) || isset($filters['orderDateBefore']);
        if ($needsOrder) {
            $orderAlias = $this->orderAlias($queryBuilder);
            if (($filters['orderType'] ?? []) !== []) {
                $queryBuilder
                    ->andWhere(sprintf('%s.orderType IN (:orderProductOrderType)', $orderAlias))
                    ->setParameter('orderProductOrderType', $filters['orderType']);
            }
            if (isset($filters['orderDateAfter'])) {
                $queryBuilder
                    ->andWhere(sprintf('%s.orderDate >= :orderProductOrderDateAfter', $orderAlias))
                    ->setParameter('orderProductOrderDateAfter', $filters['orderDateAfter']);
            }
            if (isset($filters['orderDateBefore'])) {
                $queryBuilder
                    ->andWhere(sprintf('%s.orderDate <= :orderProductOrderDateBefore', $orderAlias))
                    ->setParameter('orderProductOrderDateBefore', $filters['orderDateBefore']);
            }
        }

        if (($filters['realStatus'] ?? []) !== []) {
            if (!in_array('orderProductFilterStatus', $queryBuilder->getAllAliases() ?: [], true)) {
                $queryBuilder->innerJoin('orderProduct.status', 'orderProductFilterStatus');
            }
            $queryBuilder
                ->andWhere('orderProductFilterStatus.realStatus IN (:orderProductRealStatus)')
                ->setParameter('orderProductRealStatus', $filters['realStatus']);
        }

        return $queryBuilder;
    }

    /** The securityFilter already joins the order as "orders"; join it when it did not. */
    private function orderAlias(QueryBuilder $queryBuilder): string
    {
        $aliases = $queryBuilder->getAllAliases() ?: [];
        if (in_array('orders', $aliases, true)) {
            return 'orders';
        }
        if (!in_array('orderProductFilterOrder', $aliases, true)) {
            $queryBuilder->innerJoin('orderProduct.order', 'orderProductFilterOrder');
        }

        return 'orderProductFilterOrder';
    }

    /** @return array<string, mixed> */
    private function resolveFilters(Request $request): array
    {
        $query = $request->query->all();

        $filters = [
            'inInventory' => $this->extractIds($query['inInventory'] ?? null),
            'outInventory' => $this->extractIds($query['outInventory'] ?? null),
            'inventory' => $this->extractIds($query['inventory'] ?? null),
            'product' => $this->extractIds($query['product'] ?? null),
            'orderType' => $this->extractWords($this->firstOf($query, ['orderType', 'order.orderType', 'order_orderType'])),
            'realStatus' => $this->extractWords($this->firstOf($query, ['status.realStatus', 'status_realStatus', 'realStatus'])),
            'exists' => [],
            'direction' => 'ASC',
        ];

        $exists = is_array($query['exists'] ?? null) ? $query['exists'] : [];
        foreach (['inInventory', 'outInventory'] as $field) {
            $value = $exists[$field] ?? (is_array($query[$field] ?? null) ? ($query[$field]['exists'] ?? null) : null);
            if ($value === null || $value === '') {
                continue;
            }
            $filters['exists'][$field] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        $orderDate = $this->firstOf($query, ['order.orderDate', 'order_orderDate', 'orderDate']);
        if (is_array($orderDate)) {
            $after = $this->parseDate($orderDate['after'] ?? $orderDate['strictly_after'] ?? null, false);
            $before = $this->parseDate($orderDate['before'] ?? $orderDate['strictly_before'] ?? null, true);
            if ($after !== null) {
                $filters['orderDateAfter'] = $after;
            }
            if ($before !== null) {
                $filters['orderDateBefore'] = $before;
            }
        }

        $order = $query['order'] ?? null;
        if (is_array($order) && isset($order['id']) && is_string($order['id'])) {
            $filters['direction'] = strtoupper($order['id']) === 'DESC' ? 'DESC' : 'ASC';
        }

        return $filters;
    }

    /** @param list<string> $keys */
    private function firstOf(array $query, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $query) && $query[$key] !== null && $query[$key] !== '') {
                return $query[$key];
            }
        }

        return null;
    }

    /** @return list<int> ids from "18", "/inventories/18", [18, "/inventories/20"]; "exists" sub-keys are not ids */
    private function extractIds(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $values = is_array($value) ? $value : explode(',', (string) $value);
        $ids = [];
        foreach ($values as $key => $item) {
            if ($key === 'exists' || is_array($item)) {
                continue;
            }
            $id = $this->extractNumericId($item);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /** @return list<string> */
    private function extractWords(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $values = is_array($value) ? $value : explode(',', (string) $value);
        $words = [];
        foreach ($values as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $word = trim((string) $item);
            if ($word !== '' && preg_match('/^[A-Za-z0-9 _-]{1,40}$/', $word) === 1) {
                $words[$word] = $word;
            }
        }

        return array_values($words);
    }

    private function parseDate(mixed $value, bool $endOfDay): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            $date = new \DateTimeImmutable(trim($value));
        } catch (\Exception) {
            return null;
        }
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1) {
            $date = $date->setTime(23, 59, 59);
        }

        return $date;
    }

    private function resolveOrderId(Request $request): ?int
    {
        $query = $request->query->all();

        $candidates = [
            $query['order_id'] ?? null,
            $query['orderId'] ?? null,
            $query['order.id'] ?? null,
            $query['order'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $resolvedId = $this->extractNumericId($candidate);
            if (null !== $resolvedId) {
                return $resolvedId;
            }
        }

        return null;
    }

    private function extractNumericId(mixed $value): ?int
    {
        if (is_array($value)) {
            foreach (['id', '@id', 'value'] as $key) {
                if (!array_key_exists($key, $value)) {
                    continue;
                }

                $resolvedId = $this->extractNumericId($value[$key]);
                if (null !== $resolvedId) {
                    return $resolvedId;
                }
            }

            return null;
        }

        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value)) {
            $digits = preg_replace('/\D+/', '', $value);
            if ($digits !== '') {
                return (int) $digits;
            }
        }

        return null;
    }
}
