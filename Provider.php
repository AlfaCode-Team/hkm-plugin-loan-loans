<?php

declare(strict_types=1);

namespace Plugins\LoanLoans;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Contracts\ModuleContract;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Cli\CliPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\HttpPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Worker\WorkerPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\LoanLoans\API\Contracts\LoanServiceContract;
use Plugins\LoanLoans\Application\Services\LoanLedger;
use Plugins\LoanLoans\Application\Services\LoanService;
use Plugins\LoanLoans\Infrastructure\Http\Controllers\LoanController;
use Plugins\LoanLoans\Infrastructure\Persistence\LegacyIdAllocator;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanInstallmentRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanRepository;
use Plugins\LoanLoans\Infrastructure\Persistence\LoanTimelineRepository;
use Plugins\LoanSync\API\Contracts\SyncRevisionContract;

/**
 * Loans — owns 'loans.management'.
 *
 * Every binding is resolved per request, against the REQUEST's DatabasePort, so
 * on a tenancy host the loans written are that business's own. The revision
 * counter comes from sync.offline through its published contract; this module
 * never reaches into that module's internals.
 */
final class Provider implements ModuleContract
{
    public function solves(): string
    {
        return 'loans.management';
    }

    /** @return list<string> */
    public function requires(): array
    {
        return ['database.management', 'sync.offline'];
    }

    /** @return list<class-string> */
    public function exposes(): array
    {
        return [LoanServiceContract::class];
    }

    public function register(ModuleContainer $container): void
    {
        $container->bindInternal(
            LoanRepository::class,
            static fn($c): LoanRepository => new LoanRepository($c->make(DatabasePort::class)),
        );

        $container->bindInternal(
            LoanInstallmentRepository::class,
            static fn($c): LoanInstallmentRepository => new LoanInstallmentRepository($c->make(DatabasePort::class)),
        );

        $container->bindInternal(
            LoanTimelineRepository::class,
            static fn($c): LoanTimelineRepository => new LoanTimelineRepository($c->make(DatabasePort::class)),
        );

        $container->bindInternal(
            LegacyIdAllocator::class,
            static fn($c): LegacyIdAllocator => new LegacyIdAllocator($c->make(DatabasePort::class)),
        );

        $container->bind(
            LoanServiceContract::class,
            static fn($c): LoanService => new LoanService(
                loans:        $c->make(LoanRepository::class),
                installments: $c->make(LoanInstallmentRepository::class),
                timeline:     $c->make(LoanTimelineRepository::class),
                ids:          $c->make(LegacyIdAllocator::class),
                revisions:    $c->make(SyncRevisionContract::class),
                transaction:  $c->make(TransactionManager::class),
                clock:        $c->has(ClockPort::class) ? $c->make(ClockPort::class) : new SystemClock(),
                identity:     $c->make(Identity::class),
                ledger:       $c->make(LoanLedger::class),
            ),
        );

        $container->bindInternal(
            LoanLedger::class,
            static fn($c): LoanLedger => new LoanLedger(
                loans:        $c->make(LoanRepository::class),
                installments: $c->make(LoanInstallmentRepository::class),
                timeline:     $c->make(LoanTimelineRepository::class),
                ids:          $c->make(LegacyIdAllocator::class),
                revisions:    $c->make(SyncRevisionContract::class),
                transaction:  $c->make(TransactionManager::class),
                clock:        $c->has(ClockPort::class) ? $c->make(ClockPort::class) : new SystemClock(),
                identity:     $c->make(Identity::class),
            ),
        );

        $container->bind(
            LoanController::class,
            static fn($c): LoanController => new LoanController($c->make(LoanServiceContract::class)),
        );
    }

    public function boot(HttpPipeline $http, CliPipeline $cli, WorkerPipeline $worker, EventBus $events): void
    {
        // Routes are declared in module.json; nothing to hook.
    }
}
