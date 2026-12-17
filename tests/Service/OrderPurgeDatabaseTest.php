<?php

namespace ControleOnline\Orders\Tests\Service;

use ControleOnline\Service\OrderPurgeService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Dry-run, delete and restore against a real MySQL (workflow order-purge-tests.yml). Needs an EMPTY database:
 * ORDERS_PURGE_TEST_HOST, _USER, _PASSWORD and _DATABASE.
 */
class OrderPurgeDatabaseTest extends TestCase
{
    private const COMPANY = 1;
    private const KEEP = ['MercadoLivre'];
    private const PREFIXES = ['anonymous-cart:'];
    /** Orders that nothing ties to the marketplace, a note or a payment. */
    private const REMOVABLE = [10, 11, 12, 13, 14, 15];

    private Connection $connection;
    private OrderPurgeService $service;
    private string $backupDir;

    protected function setUp(): void
    {
        if (!getenv('ORDERS_PURGE_TEST_HOST')) {
            self::markTestSkipped('No MySQL for this test.');
        }
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_mysql', 'charset' => 'utf8mb4', 'host' => getenv('ORDERS_PURGE_TEST_HOST'), 'user' => getenv('ORDERS_PURGE_TEST_USER'),
            'password' => getenv('ORDERS_PURGE_TEST_PASSWORD'), 'dbname' => getenv('ORDERS_PURGE_TEST_DATABASE'),
        ]);
        $this->createSchema();
        $this->createData();
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection);
        $this->service = new OrderPurgeService($manager);
        $this->backupDir = sys_get_temp_dir() . '/order-purge-' . bin2hex(random_bytes(6));
    }

    public function testDryRunSelectsOnlyOrdersWithoutAnyDoubtAndChangesNothing(): void
    {
        $before = $this->dump();
        $plan = $this->plan();
        $summary = $this->service->summarize($plan);

        self::assertSame(self::REMOVABLE, $this->ids($plan));
        self::assertSame([
            20 => [OrderPurgeService::REASON_KEPT_APP],
            21 => [OrderPurgeService::REASON_KEPT_APP],
            22 => [OrderPurgeService::REASON_EXTERNAL_CODE],
            23 => [OrderPurgeService::REASON_FISCAL],
            24 => [OrderPurgeService::REASON_PAYMENT],
            25 => [OrderPurgeService::REASON_LINKED],
            26 => [OrderPurgeService::REASON_LINKED],
            27 => [OrderPurgeService::REASON_REFERENCE . 'tasks'],
            28 => [OrderPurgeService::REASON_KEPT_APP],
            29 => [OrderPurgeService::REASON_REFERENCE . 'labels'],
            30 => [OrderPurgeService::REASON_LINKED],
        ], $plan['doubts']);
        self::assertSame(6, $summary['to_delete']);
        self::assertSame(11, $summary['left_out']);
        self::assertSame(['orders' => 6, 'order_product' => 4, 'order_product_queue' => 1, 'order_invoice' => 3, 'order_log' => 1, 'invoice' => 2], $summary['rows_to_delete']);
        self::assertSame($before, $this->dump());
    }

    public function testApplyThenRestoreBringsEveryRowBack(): void
    {
        $before = $this->dump();
        $snapshot = $this->service->snapshot(self::COMPANY);

        $result = $this->apply($this->plan(), 2);
        $after = $this->dump();

        self::assertSame([], $result['skipped']);
        self::assertGreaterThan(1, $result['batches']);
        self::assertSame(array_values(array_diff(array_column($before['orders'], 'id'), self::REMOVABLE)), array_column($after['orders'], 'id'));
        self::assertSame([103, 104, 105, 106, 107, 108, 109], array_column($after['order_product'], 'id'));
        self::assertSame([203, 204], array_column($after['invoice'], 'id'));
        self::assertSame([2, 3], array_column($after['extra_data'], 'id'));
        foreach (['product_inventory', 'order_invoice_tax', 'tasks', 'labels', 'status', 'extra_fields'] as $table) {
            self::assertSame($before[$table], $after[$table], $table);
        }
        self::assertSame($snapshot['stock'], $this->service->snapshot(self::COMPANY)['stock']);
        self::assertSame('0600', substr(sprintf('%o', fileperms($result['backup'])), -4));

        // Again: nothing left to delete, no new backup.
        self::assertSame([], $this->plan()['families']);
        self::assertNull($this->apply($this->plan())['backup']);

        $preview = $this->service->restore($result['backup'], true);
        self::assertSame(6, $preview['restored']['orders']);
        self::assertSame($after, $this->dump());

        $restored = $this->service->restore($result['backup']);
        self::assertTrue($restored['complete']);
        self::assertSame($result['deleted'], array_filter($restored['restored']));
        self::assertSame($before, $this->dump());

        // Again: everything is there, nothing is written.
        self::assertSame(0, array_sum($this->service->restore($result['backup'])['restored']));
        self::assertSame($before, $this->dump());
    }

    public function testAPaymentAfterThePreviewKeepsTheOrder(): void
    {
        $plan = $this->plan();
        $this->connection->executeStatement('UPDATE invoice SET status_id = 3 WHERE id = 202');

        $result = $this->apply($plan);

        self::assertSame([13, 14], $result['skipped']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM orders WHERE id IN (13, 14)'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM orders WHERE id IN (10, 11, 12, 15)'));
    }

    public function testAFailedBatchIsUndone(): void
    {
        $before = $this->dump();
        $this->connection->executeStatement("CREATE TRIGGER refuse_delete BEFORE DELETE ON orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
        try {
            $this->apply($this->plan());
            self::fail('The delete should have failed.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('backup', $exception->getMessage());
        }
        self::assertSame($before, $this->dump());
        self::assertSame(0, array_sum($this->service->restore((string) glob($this->backupDir . '/*.jsonl')[0])['restored']));
    }

    public function testPurchasesAndOtherCompaniesAreOutOfReach(): void
    {
        self::assertArrayNotHasKey(40, $this->plan()['orders']);
        self::assertArrayNotHasKey(41, $this->plan()['orders']);
        $this->expectException(\InvalidArgumentException::class);
        $this->service->plan(self::COMPANY, self::KEEP, ['sale', 'Purchase'], self::PREFIXES);
    }

    public function testAnAppToKeepIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->plan(self::COMPANY, [], ['sale'], self::PREFIXES);
    }

    public function testRestoreRefusesABackupOfAnotherDatabase(): void
    {
        mkdir($this->backupDir);
        file_put_contents($file = $this->backupDir . '/x.jsonl', json_encode(['type' => 'header', 'database' => 'other']) . "\n");
        $this->expectException(\InvalidArgumentException::class);
        $this->service->restore($file);
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return $this->service->plan(self::COMPANY, self::KEEP, OrderPurgeService::DEFAULT_ORDER_TYPES, self::PREFIXES);
    }

    /** @return array<string, mixed> */
    private function apply(array $plan, int $batch = 100): array
    {
        return $this->service->apply(self::COMPANY, self::KEEP, OrderPurgeService::DEFAULT_ORDER_TYPES, self::PREFIXES, $plan['families'], $this->backupDir, $batch);
    }

    /** @return list<int> */
    private function ids(array $plan): array
    {
        $ids = array_merge([], ...$plan['families']);
        sort($ids);

        return $ids;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function dump(): array
    {
        $dump = [];
        foreach ($this->connection->fetchFirstColumn('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME') as $table) {
            $dump[$table] = $this->connection->fetchAllAssociative("SELECT * FROM `$table` ORDER BY id");
        }

        return $dump;
    }

    private function createSchema(): void
    {
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->connection->fetchFirstColumn('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as $table) {
            $this->connection->executeStatement("DROP TABLE `$table`");
        }
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $order = 'FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE ON UPDATE CASCADE';
        foreach ([
            'status (id INT PRIMARY KEY, status VARCHAR(64) NOT NULL, real_status VARCHAR(64) NOT NULL)',
            'orders (id INT PRIMARY KEY AUTO_INCREMENT, external_code VARCHAR(255), order_type VARCHAR(64), app TEXT, main_order_id INT, provider_id INT NOT NULL,
                order_date DATETIME NOT NULL, alter_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, status_id INT NOT NULL, comments TEXT,
                other_informations LONGTEXT, operational_snapshot JSON, price DECIMAL(15,2),
                FOREIGN KEY (main_order_id) REFERENCES orders (id) ON DELETE CASCADE ON UPDATE CASCADE, FOREIGN KEY (status_id) REFERENCES status (id))',
            "order_product (id INT PRIMARY KEY AUTO_INCREMENT, order_id INT NOT NULL, order_product_id INT, quantity FLOAT NOT NULL, total FLOAT NOT NULL, $order,
                FOREIGN KEY (order_product_id) REFERENCES order_product (id) ON DELETE SET NULL ON UPDATE CASCADE)",
            'order_product_queue (id INT PRIMARY KEY AUTO_INCREMENT, order_product_id INT NOT NULL, FOREIGN KEY (order_product_id) REFERENCES order_product (id) ON DELETE CASCADE)',
            "order_log (id INT PRIMARY KEY AUTO_INCREMENT, order_id INT NOT NULL, note TEXT NOT NULL, $order)",
            'invoice (id INT PRIMARY KEY AUTO_INCREMENT, installment_id INT, status_id INT NOT NULL, price DECIMAL(15,2), invoice_bank_id VARCHAR(30),
                FOREIGN KEY (installment_id) REFERENCES invoice (id) ON UPDATE CASCADE)',
            "order_invoice (id INT PRIMARY KEY AUTO_INCREMENT, order_id INT NOT NULL, invoice_id INT NOT NULL, real_price DECIMAL(15,2), $order,
                FOREIGN KEY (invoice_id) REFERENCES invoice (id) ON DELETE CASCADE ON UPDATE CASCADE)",
            "order_invoice_tax (id INT PRIMARY KEY AUTO_INCREMENT, order_id INT NOT NULL, invoice_tax_id INT NOT NULL, $order)",
            "tasks (id INT PRIMARY KEY AUTO_INCREMENT, order_id INT, $order)",
            'labels (id INT PRIMARY KEY AUTO_INCREMENT, order_id INT NOT NULL)',
            'extra_fields (id INT PRIMARY KEY, context VARCHAR(64) NOT NULL)',
            'extra_data (id INT PRIMARY KEY AUTO_INCREMENT, extra_fields_id INT NOT NULL, entity_id INT NOT NULL, entity_name VARCHAR(60) NOT NULL, data_value VARCHAR(255) NOT NULL, source VARCHAR(64))',
            'product_inventory (id INT PRIMARY KEY, available FLOAT NOT NULL, sales FLOAT NOT NULL, purchases FLOAT NOT NULL, transit FLOAT NOT NULL)',
        ] as $table) {
            $this->connection->executeStatement("CREATE TABLE $table ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    }

    private function createData(): void
    {
        foreach ([[1, 'open', 'open'], [2, 'waiting payment', 'pending'], [3, 'paid', 'closed']] as [$id, $status, $real]) {
            $this->connection->insert('status', ['id' => $id, 'status' => $status, 'real_status' => $real]);
        }
        $orders = [
            // Kept: the marketplace.
            [1, 'MercadoLivre', 'sale', '2000001', null], [2, 'MercadoLivre', 'sale', '2000002', null],
            // Removable: plain, NULL app, anonymous cart, two sharing an invoice, sub-order of 10 with a lower-level id order.
            [10, 'SHOP', 'sale', null, 15], [11, null, 'sale', null, null], [12, 'SHOP', 'cart', 'anonymous-cart:abc', null],
            [13, 'POS', 'sale', null, null], [14, 'POS', 'sale', null, null], [15, 'SHOP', 'sale', null, null],
            // Doubtful.
            [20, 'SHOP', 'sale', null, null], [21, 'POS', 'sale', null, null], [22, 'SHOP', 'sale', '2000003', null], [23, 'POS', 'sale', null, null],
            [24, 'POS', 'sale', null, null], [25, 'POS', 'sale', null, 1], [26, 'POS', 'sale', null, null], [27, 'POS', 'sale', null, null],
            [28, 'Mercado Livre', 'sale', null, null], [29, 'POS', 'sale', null, null], [30, 'POS', 'sale', null, null],
            // Purchase, and another company.
            [40, 'POS', 'purchase', null, null], [41, 'POS', 'sale', null, null],
        ];
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($orders as [$id, $app, $type, $code, $main]) {
            $this->connection->insert('orders', [
                'id' => $id, 'app' => $app, 'order_type' => $type, 'external_code' => $code, 'main_order_id' => $main, 'provider_id' => $id === 41 ? 2 : self::COMPANY,
                'order_date' => '2026-01-02 03:04:05', 'alter_date' => '2026-01-03 04:05:06', 'status_id' => 1, 'comments' => "Observação \"ç\"\nlinha 2 🙂",
                'other_informations' => $id === 20 ? '{"MercadoLivre":{"order_id":"1"}}' : '{"a":1}', 'operational_snapshot' => '{"b": [1, 2.5]}', 'price' => '10.10',
            ]);
        }
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        // 100 is nested in 102 (its parent has a higher id); 106 belongs to a kept order and hangs on an item of order 30.
        $this->connection->executeStatement('INSERT INTO order_product (id, order_id, order_product_id, quantity, total) VALUES
            (99, 10, NULL, 1.1, 3.3), (102, 10, NULL, 1, 1), (100, 10, 102, 0.333, 7.77), (101, 11, NULL, 2, 4), (103, 1, NULL, 1, 1), (104, 21, NULL, 1, 1),
            (105, 30, NULL, 1, 1), (106, 2, 105, 1, 1), (107, 40, NULL, 1, 1), (108, 41, NULL, 1, 1), (109, 24, NULL, 1, 1)');
        $this->connection->executeStatement('INSERT INTO order_product_queue (id, order_product_id) VALUES (1, 100), (2, 103)');
        $this->connection->executeStatement("INSERT INTO order_log (id, order_id, note) VALUES (1, 10, 'x'), (2, 1, 'y')");
        // 201 is an installment of 202, shared by 13 and 14; 203 is paid; 204 is shared with a kept order.
        $this->connection->executeStatement('INSERT INTO invoice (id, installment_id, status_id, price) VALUES (202, NULL, 2, 5), (201, 202, 1, 5), (203, NULL, 3, 10), (204, NULL, 1, 10)');
        $this->connection->executeStatement('INSERT INTO order_invoice (id, order_id, invoice_id, real_price) VALUES (1, 13, 202, 5), (2, 14, 202, 5), (3, 13, 201, NULL), (4, 24, 203, 10), (5, 26, 204, 5), (6, 1, 204, 5)');
        $this->connection->executeStatement('INSERT INTO order_invoice_tax (id, order_id, invoice_tax_id) VALUES (1, 23, 1)');
        $this->connection->executeStatement('INSERT INTO tasks (id, order_id) VALUES (1, 27)');
        $this->connection->executeStatement('INSERT INTO labels (id, order_id) VALUES (1, 29)');
        $this->connection->executeStatement("INSERT INTO extra_fields (id, context) VALUES (1, 'MercadoLivre'), (2, 'shop')");
        $this->connection->executeStatement("INSERT INTO extra_data (id, extra_fields_id, entity_id, entity_name, data_value) VALUES
            (1, 2, 10, 'Order', 'v'), (2, 1, 104, 'OrderProduct', 'v'), (3, 1, 10, 'Product', 'v'), (4, 2, 201, 'Invoice', 'v')");
        $this->connection->executeStatement('INSERT INTO product_inventory VALUES (1, 5, 1, 0, 0), (2, 1.5, 0, 2, 0)');
    }
}
