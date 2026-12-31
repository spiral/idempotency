<?php

declare(strict_types=1);

namespace Spiral\Idempotency\Driver\Cycle\Internal;

use Cycle\Database\DatabaseProviderInterface;
use Spiral\Idempotency\Config\StorageConfig;
use Spiral\Idempotency\Driver\Cycle\CycleLeaseConfig;
use Spiral\Idempotency\Exception\MisconfigurationException;
use Spiral\Idempotency\Idempotency;
use Spiral\Idempotency\Internal\Lease\DefaultLeaseManager;
use Spiral\Idempotency\Internal\Lease\LeaseIdempotency;
use Spiral\Idempotency\Pipeline\Middleware\ClassifierMiddleware;
use Spiral\Idempotency\Pipeline\Middleware\FiberRenewalMiddleware;
use Spiral\Idempotency\Pipeline\Pipeline;
use Spiral\Idempotency\StorageFactory;
use Spiral\Idempotency\StorageServices;

/**
 * Builds the lease engine ({@see DefaultLeaseManager} + {@see LeaseIdempotency}) over a
 * {@see CycleLeaseStorage} from a {@see CycleLeaseConfig}.
 *
 * @internal Resolved from {@see CycleLeaseConfig::factory()} via the container; not part of the public API.
 */
final readonly class CycleLeaseFactory implements StorageFactory
{
    public function __construct(
        private DatabaseProviderInterface $databases,
    ) {}

    #[\Override]
    public function create(StorageConfig $config, StorageServices $services): Idempotency
    {
        if (!$config instanceof CycleLeaseConfig) {
            throw new MisconfigurationException(
                \sprintf('%s expects %s, got %s.', self::class, CycleLeaseConfig::class, $config::class),
                'A storage config and its factory() must pair up: CycleLeaseConfig → CycleLeaseFactory, '
                . 'CycleInboxConfig → CycleInboxFactory. Check the factory() method of the config class.',
            );
        }

        $database = $this->databases->database($config->connection);

        // FiberRenewalMiddleware is innermost (wraps the operation) so it catches the operation's
        // Fiber::suspend() checkpoints and fires a heartbeat; ClassifierMiddleware stays outside it.
        /** @var Pipeline<\Spiral\Idempotency\Pipeline\ExecutionCall> $execution */
        $execution = new Pipeline(
            new ClassifierMiddleware($services->classifier),
            new FiberRenewalMiddleware(),
        );

        return new LeaseIdempotency(
            new DefaultLeaseManager(
                new CycleLeaseStorage($database, $services->clock, $config->table),
                $services->clock,
                $services->tokens,
            ),
            $execution,
            $config->lockTtl,
            $config->retentionTtl,
            $services->serializer,
            $services->classifier,
            logger: $services->logger,
            clock: $services->clock,
            heartbeatThreshold: $config->heartbeatThreshold,
        );
    }
}
