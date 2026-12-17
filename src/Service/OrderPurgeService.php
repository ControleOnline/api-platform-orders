<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Permanently removes a company's sales orders that did not come from the kept apps (api-platform-orders#61).
 *
 * An order is only removed when nothing suggests it should stay. Anything doubtful is left alone and reported by
 * reason: any trace of a kept app, an unknown external code, a fiscal document, a payment, or a row of a table this
 * service does not own pointing to it. Orders tied by a main order, nested items or a shared invoice form one
 * family, which is removed as a whole or not at all.
 *
 * Every batch runs in one transaction: lock, re-check, write the rows to the backup, delete, verify. No table that
 * holds stock is written. restore() puts the rows of a backup back, and can be repeated.
 */
final class OrderPurgeService
{
    public const DEFAULT_ORDER_TYPES = ['sale', 'cart'];

    public const REASON_KEPT_APP = 'vinculo_app_mantido';
    public const REASON_EXTERNAL_CODE = 'codigo_externo';
    public const REASON_FISCAL = 'nota_fiscal';
    public const REASON_PAYMENT = 'pagamento';
    public const REASON_LINKED = 'ligado_a_pedido_mantido';
    public const REASON_REFERENCE = 'referenciado_por:';

    /** Rows that belong to an order: table => [parent table, owner column]. Also the insertion order (reversed to delete). */
    private const OWNED = [
        'order_product' => ['orders', 'order_id'],
        'order_product_queue' => ['order_product', 'order_product_id'],
        'order_product_adjustment' => ['orders', 'order_id'],
        'order_product_fulfillment' => ['orders', 'order_id'],
        'order_product_picking' => ['orders', 'order_id'],
        'order_invoice' => ['orders', 'order_id'],
        'order_file' => ['orders', 'order_id'],
        'order_log' => ['orders', 'order_id'],
        'order_logistic' => ['orders', 'order_id'],
        'order_package' => ['orders', 'order_id'],
        'order_tracking' => ['orders', 'order_id'],
        'order_qr_consume' => ['orders', 'order_id'],
    ];
    private const INSERT_ORDER = ['orders', 'order_product', 'order_product_queue', 'order_product_adjustment', 'order_product_fulfillment',
        'order_product_picking', 'invoice', 'order_invoice', 'order_file', 'order_log', 'order_logistic', 'order_package', 'order_tracking',
        'order_qr_consume', 'extra_data'];

    private const SELF_REFERENCES = ['orders' => 'main_order_id', 'order_product' => 'order_product_id', 'invoice' => 'installment_id'];
    /** Some tables point to an order without a declared foreign key. */
    private const CONVENTIONAL_COLUMNS = ['orders' => 'order_id', 'order_product' => 'order_product_id', 'invoice' => 'invoice_id'];
    private const FISCAL_TABLES = ['order_invoice_tax', 'service_invoice_tax'];
    private const ENTITY_NAMES = ['orders' => 'Order', 'order_product' => 'OrderProduct', 'invoice' => 'Invoice', 'order_invoice' => 'OrderInvoice'];
    /** An invoice in any other real_status counts as money received. */
    private const UNPAID_REAL_STATUS = ['open', 'pending', 'canceled', 'cancelled'];
    private const CHUNK = 500;

    /** @var array<string, array<string, string>> table => column => data type */
    private array $schema = [];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<string> $keepApps
     * @param list<string> $orderTypes
     * @param list<string> $codePrefixes external codes known to be created by the system itself
     * @param list<int>|null $onlyIds restricts the candidates (re-check of one batch)
     * @return array{orders: array<int, array<string, mixed>>, families: list<list<int>>, doubts: array<int, list<string>>, rows: array<string, array<int, int>>}
     */
    public function plan(int $companyId, array $keepApps, array $orderTypes, array $codePrefixes = [], ?array $onlyIds = null): array
    {
        $keepApps = self::normalizeList($keepApps);
        $orderTypes = self::normalizeList($orderTypes);
        if ($companyId <= 0 || $keepApps === [] || $orderTypes === []) {
            throw new \InvalidArgumentException('Informe a empresa, ao menos um app a manter e ao menos um tipo de pedido.');
        }
        if (in_array('purchase', array_map('strtolower', $orderTypes), true)) {
            throw new \InvalidArgumentException('Pedidos de compra não podem ser apagados por este comando.');
        }
        $this->loadSchema();

        $orders = $this->candidates($companyId, $keepApps, $orderTypes, $onlyIds);
        $reasons = [];
        foreach ($orders as $id => $order) {
            if ((int) $order['kept_trace'] === 1 || self::mentionsApp((string) $order['app'], $keepApps)) {
                $reasons[$id][self::REASON_KEPT_APP] = true;
            }
            if (!self::isKnownExternalCode($order['external_code'], $codePrefixes)) {
                $reasons[$id][self::REASON_EXTERNAL_CODE] = true;
            }
        }

        $owners = ['orders' => $orders === [] ? [] : array_combine(array_keys($orders), array_keys($orders))];
        $links = [];
        foreach (self::OWNED as $table => [$parent, $column]) {
            $owners[$table] = [];
            foreach ($this->pointers($table, $column, array_keys($owners[$parent] ?? [])) as [$rowId, $parentId]) {
                $owners[$table][$rowId] = $owners[$parent][$parentId];
            }
        }
        $owners['invoice'] = [];
        foreach ($this->pointersById('order_invoice', 'invoice_id', array_keys($owners['order_invoice'])) as [$rowId, $invoiceId]) {
            $orderId = $owners['order_invoice'][$rowId];
            if (isset($owners['invoice'][$invoiceId])) {
                $links[] = [$owners['invoice'][$invoiceId], $orderId];
            } else {
                $owners['invoice'][$invoiceId] = $orderId;
            }
        }

        // Pointers leaving the set: a sub-order, nested item or installment whose parent stays.
        foreach (self::SELF_REFERENCES as $table => $column) {
            foreach ($this->pointersById($table, $column, array_keys($owners[$table])) as [$rowId, $parentId]) {
                if (isset($owners[$table][$parentId])) {
                    $links[] = [$owners[$table][$rowId], $owners[$table][$parentId]];
                } else {
                    $reasons[$owners[$table][$rowId]][self::REASON_LINKED] = true;
                }
            }
        }

        // Pointers entering the set, from any table of the database.
        foreach ($owners as $parent => $rows) {
            foreach ($this->references($parent) as [$table, $column]) {
                foreach ($this->pointers($table, $column, array_keys($rows)) as [$rowId, $parentId]) {
                    $orderId = $rows[$parentId];
                    if ($rowId !== null && isset($owners[$table][$rowId])) {
                        $links[] = [$orderId, $owners[$table][$rowId]];
                        continue;
                    }
                    $reason = match (true) {
                        in_array($table, self::FISCAL_TABLES, true) => self::REASON_FISCAL,
                        isset($owners[$table]) => self::REASON_LINKED,
                        default => self::REASON_REFERENCE . $table,
                    };
                    $reasons[$orderId][$reason] = true;
                }
            }
        }

        foreach ($this->paidInvoiceIds(array_keys($owners['invoice'])) as $invoiceId) {
            // Shared invoices put their orders in one family, so marking the first owner is enough.
            $reasons[$owners['invoice'][$invoiceId]][self::REASON_PAYMENT] = true;
        }
        foreach (['orders', 'order_product'] as $table) {
            foreach ($this->entitiesWithKeptExtraData(self::ENTITY_NAMES[$table], array_keys($owners[$table]), $keepApps) as $entityId) {
                $reasons[$owners[$table][$entityId]][self::REASON_KEPT_APP] = true;
            }
        }

        [$families, $doubts] = self::splitFamilies(array_keys($orders), $links, $reasons);
        unset($owners['orders']);

        return ['orders' => $orders, 'families' => $families, 'doubts' => $doubts, 'rows' => $owners];
    }

    /**
     * Counts for the person deciding, without personal data.
     *
     * @param array{orders: array<int, array<string, mixed>>, families: list<list<int>>, doubts: array<int, list<string>>, rows: array<string, array<int, int>>} $plan
     * @return array<string, mixed>
     */
    public function summarize(array $plan): array
    {
        $selected = array_merge([], ...$plan['families']);
        $isSelected = array_flip($selected);
        $rows = ['orders' => count($selected)];
        foreach ($plan['rows'] as $table => $owners) {
            $rows[$table] = count(array_filter($owners, static fn (int $orderId): bool => isset($isSelected[$orderId])));
        }
        $doubtsByReason = [];
        foreach ($plan['doubts'] as $orderId => $reasons) {
            foreach ($reasons as $reason) {
                $doubtsByReason[$reason][] = $orderId;
            }
        }
        ksort($doubtsByReason);

        return [
            'to_delete' => count($selected),
            'to_delete_breakdown' => self::breakdown(array_intersect_key($plan['orders'], $isSelected)),
            'rows_to_delete' => array_filter($rows),
            'left_out' => count($plan['doubts']),
            'left_out_by_reason' => array_map(static fn (array $ids): array => ['orders' => count($ids), 'ids' => array_slice($ids, 0, 100)], $doubtsByReason),
            'left_out_breakdown' => self::breakdown(array_intersect_key($plan['orders'], $plan['doubts'])),
        ];
    }

    /**
     * The whole company by app and type, and the stock balance: compared before and after.
     *
     * @return array{orders: list<array<string, mixed>>, stock: array<string, mixed>|null}
     */
    public function snapshot(int $companyId): array
    {
        $this->loadSchema();
        $connection = $this->connection();

        return [
            'orders' => $connection->fetchAllAssociative(
                "SELECT COALESCE(app, '') AS app, COALESCE(order_type, '') AS order_type, COUNT(*) AS orders FROM orders
                  WHERE provider_id = ? GROUP BY COALESCE(app, ''), COALESCE(order_type, '') ORDER BY app, order_type",
                [$companyId],
            ),
            'stock' => isset($this->schema['product_inventory']) ? ($connection->fetchAssociative(
                'SELECT COUNT(*) AS `rows`, ROUND(SUM(available), 3) AS available, ROUND(SUM(sales), 3) AS sales,
                        ROUND(SUM(purchases), 3) AS purchases, ROUND(SUM(transit), 3) AS transit FROM product_inventory',
            ) ?: null) : null,
        ];
    }

    /**
     * @param list<list<int>> $families from plan()
     * @param list<string> $keepApps
     * @param list<string> $orderTypes
     * @param list<string> $codePrefixes
     * @return array{backup: ?string, deleted: array<string, int>, skipped: list<int>, batches: int}
     */
    public function apply(int $companyId, array $keepApps, array $orderTypes, array $codePrefixes, array $families, string $backupDir, int $batchSize = 100): array
    {
        $result = ['backup' => null, 'deleted' => [], 'skipped' => [], 'batches' => 0];
        if ($families === []) {
            return $result;
        }
        $connection = $this->connection();
        $database = (string) $connection->getDatabase();
        [$result['backup'], $handle] = $this->openBackup($backupDir, $database);
        try {
            $this->writeLine($handle, ['type' => 'header', 'created_at' => date('c'), 'database' => $database, 'company' => $companyId,
                'keep_apps' => self::normalizeList($keepApps), 'order_types' => self::normalizeList($orderTypes)]);
            foreach (self::batches($families, max(1, $batchSize)) as $ids) {
                $connection->beginTransaction();
                try {
                    // READ after the lock: whatever changed since the plan (a payment, a note) is seen here.
                    $connection->fetchFirstColumn('SELECT id FROM orders WHERE id IN (?) FOR UPDATE', [$ids], [ArrayParameterType::INTEGER]);
                    $plan = $this->plan($companyId, $keepApps, $orderTypes, $codePrefixes, $ids);
                    $selected = array_merge([], ...$plan['families']);
                    array_push($result['skipped'], ...array_values(array_diff($ids, $selected)));
                    $othersBefore = $this->countOthers($selected);
                    $rows = $this->collect($selected, $plan['rows']);
                    if ($selected !== []) {
                        $this->writeLine($handle, ['type' => 'batch', 'tables' => $rows]);
                        foreach (array_reverse($rows, true) as $table => $tableRows) {
                            $this->deleteRows($table, $tableRows);
                        }
                        if ($this->countOthers($selected) !== $othersBefore) {
                            throw new \RuntimeException('Outros pedidos seriam afetados; o lote foi desfeito.');
                        }
                    }
                    $connection->commit();
                } catch (\Throwable $exception) {
                    $connection->rollBack();
                    throw new \RuntimeException(sprintf('Lote %d desfeito (os anteriores continuam apagados; backup em %s): %s', $result['batches'] + 1, $result['backup'], $exception->getMessage()), 0, $exception);
                }
                ++$result['batches'];
                foreach ($rows as $table => $tableRows) {
                    $result['deleted'][$table] = ($result['deleted'][$table] ?? 0) + count($tableRows);
                }
            }
            $this->writeLine($handle, ['type' => 'end', 'deleted' => $result['deleted']]);
        } finally {
            fclose($handle);
        }

        return $result;
    }

    /**
     * Reinserts the rows of a backup that are not in the database. Rows that exist are never overwritten.
     *
     * @return array{dry_run: bool, complete: bool, restored: array<string, int>, already_there: array<string, int>}
     */
    public function restore(string $file, bool $dryRun = false): array
    {
        $handle = is_file($file) ? @fopen($file, 'rb') : false;
        if ($handle === false) {
            throw new \InvalidArgumentException('Backup não encontrado: ' . $file);
        }
        $this->loadSchema();
        $connection = $this->connection();
        $result = ['dry_run' => $dryRun, 'complete' => false, 'restored' => [], 'already_there' => []];
        try {
            $header = json_decode((string) fgets($handle), true);
            if (!is_array($header) || ($header['type'] ?? '') !== 'header') {
                throw new \InvalidArgumentException('Backup inválido: ' . $file);
            }
            if (($header['database'] ?? null) !== $connection->getDatabase()) {
                throw new \InvalidArgumentException('Este backup é de outro banco de dados.');
            }
            while (($line = fgets($handle)) !== false) {
                $entry = json_decode($line, true);
                if (!is_array($entry)) {
                    if (feof($handle) || !str_ends_with($line, "\n")) {
                        break; // Cut while being written: that batch was never committed.
                    }
                    throw new \InvalidArgumentException('Backup corrompido: ' . $file);
                }
                if (($entry['type'] ?? '') === 'end') {
                    $result['complete'] = true;
                    break;
                }
                $connection->beginTransaction();
                try {
                    foreach (self::INSERT_ORDER as $table) {
                        $rows = $entry['tables'][$table] ?? [];
                        if ($rows === []) {
                            continue;
                        }
                        $present = array_flip($this->existingIds($table, array_column($rows, 'id')));
                        $missing = array_values(array_filter($rows, static fn (array $row): bool => !isset($present[(int) $row['id']])));
                        $result['already_there'][$table] = ($result['already_there'][$table] ?? 0) + count($present);
                        $result['restored'][$table] = ($result['restored'][$table] ?? 0) + count($missing);
                        if ($dryRun) {
                            continue;
                        }
                        foreach (self::levels($missing, self::SELF_REFERENCES[$table] ?? null) as $level) {
                            foreach ($level as $row) {
                                $columns = array_map(self::identifier(...), array_keys($row));
                                $connection->executeStatement(
                                    sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $table, implode('`, `', $columns), implode(', ', array_fill(0, count($columns), '?'))),
                                    array_values($row),
                                );
                            }
                        }
                    }
                    $connection->commit();
                } catch (\Throwable $exception) {
                    $connection->rollBack();
                    throw $exception;
                }
            }
        } finally {
            fclose($handle);
        }

        return $result;
    }

    /** @return list<string> */
    public static function normalizeList(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            foreach (explode(',', (string) $value) as $part) {
                if (($part = trim($part)) !== '') {
                    $out[$part] = $part;
                }
            }
        }

        return array_values($out);
    }

    /** "Mercado Livre", "mercadolivre" and "mercado-livre" are all traces of MercadoLivre. */
    public static function mentionsApp(string $text, array $keepApps): bool
    {
        $text = self::compact($text);
        foreach ($keepApps as $app) {
            if (($needle = self::compact((string) $app)) !== '' && str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    public static function isKnownExternalCode(mixed $code, array $prefixes): bool
    {
        $code = trim((string) $code);
        if ($code === '') {
            return true;
        }
        foreach (self::normalizeList($prefixes) as $prefix) {
            if (str_starts_with($code, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groups tied orders. A family with one doubtful order is left out completely.
     *
     * @param list<int> $orderIds
     * @param list<array{0: int, 1: int}> $links
     * @param array<int, array<string, true>> $reasons
     * @return array{0: list<list<int>>, 1: array<int, list<string>>}
     */
    public static function splitFamilies(array $orderIds, array $links, array $reasons): array
    {
        $root = $orderIds === [] ? [] : array_combine($orderIds, $orderIds);
        $find = static function (int $id) use (&$root): int {
            while ($root[$id] !== $id) {
                $id = $root[$id] = $root[$root[$id]];
            }

            return $id;
        };
        foreach ($links as [$a, $b]) {
            $root[$find($a)] = $find($b);
        }
        $families = [];
        foreach ($orderIds as $id) {
            $families[$find($id)][] = $id;
        }

        $clean = $doubts = [];
        foreach ($families as $family) {
            $doubtful = array_filter($family, static fn (int $id): bool => ($reasons[$id] ?? []) !== []);
            if ($doubtful === []) {
                $clean[] = $family;
                continue;
            }
            foreach ($family as $id) {
                $doubts[$id] = array_keys($reasons[$id] ?? []) ?: [self::REASON_LINKED];
            }
        }
        ksort($doubts);

        return [$clean, $doubts];
    }

    /**
     * Whole families per batch; a family larger than the size gets its own batch.
     *
     * @param list<list<int>> $families
     * @return list<list<int>>
     */
    public static function batches(array $families, int $size): array
    {
        $batches = [];
        $current = [];
        foreach ($families as $family) {
            if ($current !== [] && count($current) + count($family) > $size) {
                $batches[] = $current;
                $current = [];
            }
            array_push($current, ...$family);
        }
        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * @param iterable<array<string, mixed>> $orders
     * @return list<array<string, mixed>>
     */
    public static function breakdown(iterable $orders): array
    {
        $groups = [];
        foreach ($orders as $order) {
            $group = ['app' => (string) ($order['app'] ?? '') ?: '(vazio)'];
            foreach (['order_type', 'status', 'real_status', 'month'] as $field) {
                $group[$field] = (string) ($order[$field] ?? '');
            }
            $key = implode('|', $group);
            $groups[$key] ??= $group + ['orders' => 0, 'amount' => 0.0];
            ++$groups[$key]['orders'];
            $groups[$key]['amount'] = round($groups[$key]['amount'] + (float) ($order['price'] ?? 0), 2);
        }
        ksort($groups);

        return array_values($groups);
    }

    /**
     * Rows grouped so that every parent comes in an earlier level than its children.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<list<array<string, mixed>>>
     */
    public static function levels(array $rows, ?string $parentColumn): array
    {
        if ($parentColumn === null || $rows === []) {
            return $rows === [] ? [] : [$rows];
        }
        $byId = array_column($rows, null, 'id');
        $levels = [];
        foreach ($rows as $row) {
            $depth = 0;
            $seen = [(int) $row['id'] => true];
            $parent = (int) ($row[$parentColumn] ?? 0);
            while (isset($byId[$parent]) && !isset($seen[$parent])) {
                $seen[$parent] = true;
                ++$depth;
                $parent = (int) ($byId[$parent][$parentColumn] ?? 0);
            }
            $levels[$depth][] = $row;
        }
        ksort($levels);

        return array_values($levels);
    }

    /**
     * @param list<string> $keepApps
     * @param list<string> $orderTypes
     * @param list<int>|null $onlyIds
     * @return array<int, array<string, mixed>>
     */
    private function candidates(int $companyId, array $keepApps, array $orderTypes, ?array $onlyIds): array
    {
        if ($onlyIds === []) {
            return [];
        }
        $params = ['company' => $companyId, 'keep' => $keepApps, 'types' => $orderTypes];
        $types = ['keep' => ArrayParameterType::STRING, 'types' => ArrayParameterType::STRING];
        $traces = [];
        foreach ($keepApps as $index => $app) {
            $traces[] = "REPLACE(LOWER(CONCAT_WS(' ', o.comments, o.other_informations)), ' ', '') LIKE :trace" . $index;
            $params['trace' . $index] = '%' . addcslashes(self::compact($app), '%_\\') . '%';
        }
        $only = '';
        if ($onlyIds !== null) {
            $only = ' AND o.id IN (:ids)';
            $params['ids'] = $onlyIds;
            $types['ids'] = ArrayParameterType::INTEGER;
        }
        $orders = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT o.id, COALESCE(o.app, \'\') AS app, o.order_type, o.external_code, s.status, s.real_status,
                    DATE_FORMAT(o.order_date, \'%Y-%m\') AS month, o.price, (' . implode(' OR ', $traces) . ') AS kept_trace
               FROM orders o LEFT JOIN status s ON s.id = o.status_id
              WHERE o.provider_id = :company AND (o.app IS NULL OR o.app NOT IN (:keep)) AND o.order_type IN (:types)' . $only . '
              ORDER BY o.id',
            $params,
            $types,
        ) as $row) {
            $orders[(int) $row['id']] = $row;
        }

        return $orders;
    }

    /**
     * @param list<int> $invoiceIds
     * @return list<int>
     */
    private function paidInvoiceIds(array $invoiceIds): array
    {
        $paid = [];
        foreach (array_chunk($invoiceIds, self::CHUNK) as $chunk) {
            array_push($paid, ...array_map('intval', $this->connection()->fetchFirstColumn(
                "SELECT i.id FROM invoice i LEFT JOIN status s ON s.id = i.status_id
                  WHERE i.id IN (:ids) AND (COALESCE(i.invoice_bank_id, '') <> ''
                     OR (COALESCE(i.price, 0) <> 0 AND (s.id IS NULL OR s.status = 'paid' OR s.real_status NOT IN (:unpaid))))",
                ['ids' => $chunk, 'unpaid' => self::UNPAID_REAL_STATUS],
                ['ids' => ArrayParameterType::INTEGER, 'unpaid' => ArrayParameterType::STRING],
            )));
        }

        return $paid;
    }

    /**
     * @param list<int> $entityIds
     * @param list<string> $keepApps
     * @return list<int>
     */
    private function entitiesWithKeptExtraData(string $entity, array $entityIds, array $keepApps): array
    {
        $found = [];
        foreach (array_chunk($entityIds, self::CHUNK) as $chunk) {
            foreach ($this->connection()->fetchAllAssociative(
                'SELECT DISTINCT ed.entity_id, ef.context, ed.source FROM extra_data ed JOIN extra_fields ef ON ef.id = ed.extra_fields_id
                  WHERE ed.entity_name = :entity AND ed.entity_id IN (:ids)',
                ['entity' => $entity, 'ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            ) as $row) {
                if (self::mentionsApp($row['context'] . ' ' . $row['source'], $keepApps)) {
                    $found[(int) $row['entity_id']] = (int) $row['entity_id'];
                }
            }
        }

        return array_values($found);
    }

    /** Rows of $table whose $column is one of $values. @param list<int> $values @return list<array{0: ?int, 1: int}> row id, pointed id */
    private function pointers(string $table, string $column, array $values): array
    {
        return $this->fetchPointers($table, $column, $column, $values);
    }

    /** Where the given rows point to. @param list<int> $ids @return list<array{0: ?int, 1: int}> row id, pointed id */
    private function pointersById(string $table, string $column, array $ids): array
    {
        return $this->fetchPointers($table, $column, 'id', $ids);
    }

    /** @param list<int> $values @return list<array{0: ?int, 1: int}> */
    private function fetchPointers(string $table, string $column, string $filter, array $values): array
    {
        if (!isset($this->schema[$table][$column], $this->schema[$table][$filter])) {
            return [];
        }
        $id = isset($this->schema[$table]['id']) ? '`id`' : 'NULL';
        $out = [];
        foreach (array_chunk($values, self::CHUNK) as $chunk) {
            foreach ($this->connection()->fetchAllNumeric(
                sprintf('SELECT %s, `%s` FROM `%s` WHERE `%s` IN (?) AND `%s` IS NOT NULL', $id, self::identifier($column), self::identifier($table), self::identifier($filter), self::identifier($column)),
                [$chunk],
                [ArrayParameterType::INTEGER],
            ) as [$rowId, $pointed]) {
                $out[] = [$rowId === null ? null : (int) $rowId, (int) $pointed];
            }
        }

        return $out;
    }

    /** Declared foreign keys to $parent plus the conventional column name. @return list<array{0: string, 1: string}> */
    private function references(string $parent): array
    {
        $references = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = 'id'",
            [$parent],
        ) as $row) {
            $references[$row['t'] . '.' . $row['c']] = [(string) $row['t'], (string) $row['c']];
        }
        $conventional = self::CONVENTIONAL_COLUMNS[$parent] ?? null;
        foreach ($conventional === null ? [] : $this->schema as $table => $columns) {
            if (str_contains($columns[$conventional] ?? '', 'int')) {
                $references[$table . '.' . $conventional] = [$table, $conventional];
            }
        }

        return array_values($references);
    }

    private function loadSchema(): void
    {
        $this->schema = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT c.TABLE_NAME AS t, c.COLUMN_NAME AS c, c.DATA_TYPE AS d FROM information_schema.COLUMNS c
               JOIN information_schema.TABLES b ON b.TABLE_SCHEMA = c.TABLE_SCHEMA AND b.TABLE_NAME = c.TABLE_NAME AND b.TABLE_TYPE = 'BASE TABLE'
              WHERE c.TABLE_SCHEMA = DATABASE()",
        ) as $row) {
            $this->schema[(string) $row['t']][(string) $row['c']] = strtolower((string) $row['d']);
        }
    }

    /**
     * Full rows of the selected orders, parents before children.
     *
     * @param list<int> $orderIds
     * @param array<string, array<int, int>> $owners table => row id => order id
     * @return array<string, list<array<string, mixed>>>
     */
    private function collect(array $orderIds, array $owners): array
    {
        $isSelected = array_flip($orderIds);
        $ids = ['orders' => $orderIds];
        foreach ($owners as $table => $rows) {
            $ids[$table] = array_keys(array_filter($rows, static fn (int $orderId): bool => isset($isSelected[$orderId])));
        }
        $collected = [];
        foreach (self::INSERT_ORDER as $table) {
            $rows = [];
            if ($table === 'extra_data') {
                foreach (self::ENTITY_NAMES as $entityTable => $entity) {
                    array_push($rows, ...$this->fetchRows('SELECT * FROM extra_data WHERE entity_id IN (?) AND entity_name = ?', $ids[$entityTable] ?? [], [$entity]));
                }
            } else {
                $rows = $this->fetchRows(sprintf('SELECT * FROM `%s` WHERE id IN (?)', $table), $ids[$table] ?? []);
            }
            if ($rows !== []) {
                $collected[$table] = $rows;
            }
        }

        return $collected;
    }

    /** @param list<int> $ids @param list<mixed> $params @return list<array<string, mixed>> */
    private function fetchRows(string $sql, array $ids, array $params = []): array
    {
        $rows = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            array_push($rows, ...$this->connection()->fetchAllAssociative($sql, [$chunk, ...$params], [ArrayParameterType::INTEGER]));
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows */
    private function deleteRows(string $table, array $rows): void
    {
        foreach (array_reverse(self::levels($rows, self::SELF_REFERENCES[$table] ?? null)) as $level) {
            foreach (array_chunk(array_map('intval', array_column($level, 'id')), self::CHUNK) as $ids) {
                $count = (int) $this->connection()->executeStatement(sprintf('DELETE FROM `%s` WHERE id IN (?)', $table), [$ids], [ArrayParameterType::INTEGER]);
                if ($count !== count($ids)) {
                    throw new \RuntimeException(sprintf('%s: esperava apagar %d linhas, apagou %d.', $table, count($ids), $count));
                }
            }
        }
    }

    /** @param list<mixed> $ids @return list<int> */
    private function existingIds(string $table, array $ids): array
    {
        return array_map('intval', array_column($this->fetchRows(sprintf('SELECT id FROM `%s` WHERE id IN (?)', $table), array_map('intval', $ids)), 'id'));
    }

    /** @param list<int> $orderIds */
    private function countOthers(array $orderIds): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM orders WHERE id NOT IN (?)', [$orderIds ?: [0]], [ArrayParameterType::INTEGER]);
    }

    /** @return array{0: string, 1: resource} */
    private function openBackup(string $directory, string $database): array
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Não consegui criar a pasta de backup ' . $directory);
        }
        $file = sprintf('%s/orders-purge-%s-%s.jsonl', rtrim($directory, '/'), preg_replace('/[^A-Za-z0-9_.-]/', '_', $database), date('Ymd-His'));
        $handle = @fopen($file, 'xb');
        if ($handle === false || !chmod($file, 0600)) {
            throw new \RuntimeException('Não consegui criar o backup ' . $file);
        }

        return [$file, $handle];
    }

    /** On disk before the delete is committed. Invalid data throws instead of being saved changed. @param resource $handle */
    private function writeLine($handle, array $data): void
    {
        $line = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($handle, $line) !== strlen($line) || !fflush($handle) || !fsync($handle)) {
            throw new \RuntimeException('Não consegui gravar o backup.');
        }
    }

    private static function compact(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($text));
    }

    private static function identifier(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \InvalidArgumentException('Identificador inválido: ' . $name);
        }

        return $name;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
