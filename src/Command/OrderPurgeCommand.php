<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\OrderPurgeService;
use ControleOnline\Service\SkyNetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Deletes a company's sales orders that did not come from the kept apps (api-platform-orders#61).
 *
 *   orders:purge-non-marketplace --domain=<t> --company=<id> --keep-app=<App> [--order-type=sale]... --dry-run
 *   orders:purge-non-marketplace --domain=<t> --restore=var/backups/orders-purge-....jsonl [--dry-run]
 */
#[AsCommand(name: 'orders:purge-non-marketplace', description: 'Apaga os pedidos de venda que não vieram dos apps mantidos, com prévia, backup e reversão. O que deixa dúvida fica e é listado.')]
class OrderPurgeCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly OrderPurgeService $purgeService,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('orders:purge-non-marketplace');
    }

    protected function configure(): void
    {
        $repeatable = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people) vendedora')
            ->addOption('keep-app', null, $repeatable, 'App cujos pedidos ficam (repetível)')
            ->addOption('order-type', null, $repeatable, 'Tipo de pedido a apagar (repetível; compra não é aceita)', OrderPurgeService::DEFAULT_ORDER_TYPES)
            ->addOption('external-code-prefix', null, $repeatable, 'Prefixo de código externo criado pelo próprio sistema; qualquer outro código deixa o pedido de fora', ['anonymous-cart:'])
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Pedidos por transação', '100')
            ->addOption('restore', null, InputOption::VALUE_REQUIRED, 'Devolve os pedidos de um backup deste comando')
            ->addOption('backup-dir', null, InputOption::VALUE_REQUIRED, 'Pasta do backup (padrão: var/backups)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que faria');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        $input = $this->input;
        $dryRun = (bool) $input->getOption('dry-run');
        if (!$dryRun && !$this->lock->acquire()) {
            $this->output->writeln('<error>Outra execução deste comando está em andamento.</error>');
            return Command::FAILURE;
        }
        try {
            $result = ($file = $input->getOption('restore'))
                ? $this->purgeService->restore((string) $file, $dryRun)
                : $this->purge($dryRun);
        } catch (\InvalidArgumentException $exception) {
            $this->output->writeln('<error>' . $exception->getMessage() . '</error>');
            return Command::INVALID;
        }
        $this->output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function purge(bool $dryRun): array
    {
        $input = $this->input;
        $company = (int) $input->getOption('company');
        $keepApps = (array) $input->getOption('keep-app');
        $orderTypes = (array) $input->getOption('order-type');
        $prefixes = (array) $input->getOption('external-code-prefix');

        $plan = $this->purgeService->plan($company, $keepApps, $orderTypes, $prefixes);
        $result = ['dry_run' => $dryRun, 'company_before' => $this->purgeService->snapshot($company)] + $this->purgeService->summarize($plan);
        if ($dryRun) {
            return $result;
        }
        $backupDir = (string) ($input->getOption('backup-dir') ?: getcwd() . '/var/backups');
        $result['applied'] = $this->purgeService->apply($company, $keepApps, $orderTypes, $prefixes, $plan['families'], $backupDir, (int) $input->getOption('batch'));
        $result['company_after'] = $this->purgeService->snapshot($company);

        return $result;
    }
}
