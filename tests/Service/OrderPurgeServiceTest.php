<?php

namespace ControleOnline\Orders\Tests\Service;

use ControleOnline\Service\OrderPurgeService;
use PHPUnit\Framework\TestCase;

/** Rules without a database. The SQL is covered by OrderPurgeDatabaseTest. */
class OrderPurgeServiceTest extends TestCase
{
    public function testAnyTraceOfAKeptAppCounts(): void
    {
        self::assertTrue(OrderPurgeService::mentionsApp('Mercado Livre #1', ['MercadoLivre']));
        self::assertTrue(OrderPurgeService::mentionsApp('mercado-livre', ['iFood', 'MercadoLivre']));
        self::assertFalse(OrderPurgeService::mentionsApp('SHOP', ['MercadoLivre']));
        self::assertFalse(OrderPurgeService::mentionsApp('', ['MercadoLivre']));
    }

    public function testOnlyEmptyOrSystemExternalCodesAreKnown(): void
    {
        self::assertTrue(OrderPurgeService::isKnownExternalCode(null, []));
        self::assertTrue(OrderPurgeService::isKnownExternalCode('anonymous-cart:abc', ['anonymous-cart:']));
        self::assertFalse(OrderPurgeService::isKnownExternalCode('2000001', ['anonymous-cart:']));
        self::assertFalse(OrderPurgeService::isKnownExternalCode('2000001', ['', ' ']));
    }

    public function testAFamilyWithOneDoubtIsLeftOutCompletely(): void
    {
        [$clean, $doubts] = OrderPurgeService::splitFamilies([1, 2, 3, 4, 5], [[1, 2], [2, 3], [4, 5]], [3 => ['pagamento' => true]]);

        self::assertSame([[4, 5]], $clean);
        self::assertSame(['pagamento'], $doubts[3]);
        self::assertSame([OrderPurgeService::REASON_LINKED], $doubts[1]);
        self::assertSame([1, 2, 3], array_keys($doubts));
    }

    public function testBatchesNeverSplitAFamily(): void
    {
        self::assertSame([[1], [2, 3], [4, 5, 6], [7]], OrderPurgeService::batches([[1], [2, 3], [4, 5, 6], [7]], 2));
        self::assertSame([], OrderPurgeService::batches([], 2));
    }

    public function testLevelsPutParentsFirstAndSurviveALoop(): void
    {
        $rows = [['id' => 1, 'p' => 3], ['id' => 2, 'p' => 1], ['id' => 3, 'p' => null], ['id' => 4, 'p' => 99]];
        self::assertSame([[3, 4], [1], [2]], array_map(static fn (array $level): array => array_column($level, 'id'), OrderPurgeService::levels($rows, 'p')));
        self::assertCount(2, array_merge(...OrderPurgeService::levels([['id' => 1, 'p' => 2], ['id' => 2, 'p' => 1]], 'p')));
    }

    public function testBreakdownGroupsAndSums(): void
    {
        $order = ['app' => '', 'order_type' => 'cart', 'status' => 'open', 'real_status' => 'open', 'month' => '2026-01', 'price' => '1.10'];
        self::assertSame([['app' => '(vazio)', 'order_type' => 'cart', 'status' => 'open', 'real_status' => 'open', 'month' => '2026-01', 'orders' => 2, 'amount' => 2.2]],
            OrderPurgeService::breakdown([$order, $order]));
    }
}
