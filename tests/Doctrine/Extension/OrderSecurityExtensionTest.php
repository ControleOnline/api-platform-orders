<?php

namespace ControleOnline\Tests\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ControleOnline\Doctrine\Extension\OrderSecurityExtension;
use ControleOnline\Entity\Invoice;
use ControleOnline\Entity\Order;
use ControleOnline\Service\OrderService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;

class OrderSecurityExtensionTest extends TestCase
{
    public function testAppliesSecurityFilterToOrderCollection(): void
    {
        $orderService = $this->createMock(OrderService::class);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRootAliases')->willReturn(['orders']);
        $queryNameGenerator = $this->createStub(QueryNameGeneratorInterface::class);

        $orderService
            ->expects(self::once())
            ->method('securityFilter')
            ->with($queryBuilder, Order::class, 'api_platform', 'orders');

        $extension = new OrderSecurityExtension($orderService);
        $extension->applyToCollection(
            $queryBuilder,
            $queryNameGenerator,
            Order::class
        );
    }

    public function testAppliesSecurityFilterToOrderItem(): void
    {
        $orderService = $this->createMock(OrderService::class);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRootAliases')->willReturn(['orders']);
        $queryNameGenerator = $this->createStub(QueryNameGeneratorInterface::class);

        $orderService
            ->expects(self::once())
            ->method('securityFilter')
            ->with($queryBuilder, Order::class, 'api_platform', 'orders');

        $extension = new OrderSecurityExtension($orderService);
        $extension->applyToItem(
            $queryBuilder,
            $queryNameGenerator,
            Order::class,
            ['id' => 1]
        );
    }

    public function testIgnoresOtherResources(): void
    {
        $orderService = $this->createMock(OrderService::class);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryNameGenerator = $this->createStub(QueryNameGeneratorInterface::class);

        $orderService
            ->expects(self::never())
            ->method('securityFilter');

        $extension = new OrderSecurityExtension($orderService);
        $extension->applyToCollection(
            $queryBuilder,
            $queryNameGenerator,
            Invoice::class
        );
    }

    public function testCollectionHidesAnonymousCarts(): void
    {
        $queryBuilder = $this->applyToOrders([]);

        self::assertStringContainsString(
            '(o.orderType <> :anonymousCartType OR o.client IS NOT NULL OR o.externalCode IS NULL OR o.externalCode NOT LIKE :anonymousCartCode)',
            $queryBuilder->getDQL()
        );
        self::assertSame('cart', $queryBuilder->getParameter('anonymousCartType')->getValue());
        self::assertSame('anonymous-cart:%', $queryBuilder->getParameter('anonymousCartCode')->getValue());
    }

    public function testAnonymousCartIsFoundByItsExternalCode(): void
    {
        $queryBuilder = $this->applyToOrders(['filters' => ['externalCode' => 'anonymous-cart:1:abc']]);

        self::assertStringNotContainsString('anonymousCart', $queryBuilder->getDQL());
    }

    private function applyToOrders(array $context): QueryBuilder
    {
        $queryBuilder = (new QueryBuilder($this->createStub(EntityManagerInterface::class)))->select('o')->from(Order::class, 'o');
        (new OrderSecurityExtension($this->createStub(OrderService::class)))->applyToCollection(
            $queryBuilder,
            $this->createStub(QueryNameGeneratorInterface::class),
            Order::class,
            null,
            $context
        );

        return $queryBuilder;
    }
}
