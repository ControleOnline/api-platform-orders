<?php

namespace ControleOnline\Orders\Tests\Service;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\WebsocketClient;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\OrderProductQueueService;
use ControleOnline\Service\OrderService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The new order push has a single entry point for every sales channel: the Order postPersist. */
class OrderNewSalePushDispatchTest extends TestCase
{
    #[DataProvider('channels')]
    public function testNewSaleOfAnyChannelAsksForOnePush(string $app): void
    {
        $integration = $this->createMock(IntegrationService::class);
        $integration->expects(self::once())->method('addManagerPushIntegrations')
            ->with(self::callback(static fn (string $body): bool => str_contains($body, '"orderId":"901"')));

        $this->service($integration)->postPersist($this->sale($app));
    }

    public static function channels(): array
    {
        return array_map(
            static fn (string $app): array => [$app],
            ['MercadoLivre' => 'MercadoLivre', 'Shopee' => 'Shopee', 'Amazon' => 'Amazon', 'iFood' => 'iFood', 'Food99' => 'Food99', 'POS' => 'POS', 'SHOP' => 'SHOP'],
        );
    }

    public function testOrderUpdateDoesNotPush(): void
    {
        $integration = $this->createMock(IntegrationService::class);
        $integration->expects(self::never())->method('addManagerPushIntegrations');

        $this->service($integration)->postUpdate($this->sale('MercadoLivre'));
    }

    private function sale(string $app): Order
    {
        $provider = $this->createStub(People::class);
        $provider->method('getId')->willReturn(1);
        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn(901);
        $order->method('getApp')->willReturn($app);
        $order->method('getOrderType')->willReturn('sale');
        $order->method('getProvider')->willReturn($provider);

        return $order;
    }

    private function service(IntegrationService $integration): OrderService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);

        $class = new \ReflectionClass(OrderService::class);
        $service = $class->newInstanceWithoutConstructor();
        foreach ([
            'manager' => $manager,
            'integrationService' => $integration,
            'websocketClient' => $this->createStub(WebsocketClient::class),
            'orderProductQueueService' => $this->createStub(OrderProductQueueService::class),
        ] as $name => $value) {
            $class->getProperty($name)->setValue($service, $value);
        }

        return $service;
    }
}
