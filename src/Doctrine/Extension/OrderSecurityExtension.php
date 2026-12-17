<?php

/*
 * Contract imported from MODOS_OPERACAO.md
 * - Order reads must be filtered through OrderService::securityFilter().
 * - The ApiPlatform extension keeps collection and item scoping aligned with the order domain service.
 */

namespace ControleOnline\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ControleOnline\Entity\Order;
use ControleOnline\Service\OrderService;
use Doctrine\ORM\QueryBuilder;

class OrderSecurityExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {
    }

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->applySecurityFilter($queryBuilder, $resourceClass);
        $this->hideAnonymousCarts($queryBuilder, $resourceClass, $context);
    }

    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $this->applySecurityFilter($queryBuilder, $resourceClass);
    }

    private function applySecurityFilter(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        if ($resourceClass !== Order::class) {
            return;
        }

        $this->orderService->securityFilter(
            $queryBuilder,
            $resourceClass,
            'api_platform',
            $queryBuilder->getRootAliases()[0] ?? null
        );
    }

    /**
     * The shop creates one cart per anonymous visitor. They are not sales, so lists and the summaries built from
     * them leave them out, unless one is asked for by its external code (api-platform-orders#61). A cart that got a
     * client or became an order is listed as usual.
     */
    private function hideAnonymousCarts(QueryBuilder $queryBuilder, string $resourceClass, array $context): void
    {
        if ($resourceClass !== Order::class || !empty($context['filters']['externalCode'])) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0] ?? 'o';
        $queryBuilder
            ->andWhere(sprintf(
                '(%1$s.orderType <> :anonymousCartType OR %1$s.client IS NOT NULL OR %1$s.externalCode IS NULL OR %1$s.externalCode NOT LIKE :anonymousCartCode)',
                $alias,
            ))
            ->setParameter('anonymousCartType', Order::ORDER_TYPE_CART)
            ->setParameter('anonymousCartCode', OrderService::ANONYMOUS_CART_EXTERNAL_CODE_PREFIX . '%');
    }
}
