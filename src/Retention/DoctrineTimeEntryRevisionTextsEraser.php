<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Retention;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Doctrine\DoctrineUserReferenceResolver;
use Nowo\TimeTrackBundle\Doctrine\OwnedRows;
use Nowo\TimeTrackBundle\Doctrine\RevisionTexts;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Transaction\TimeTrackTransactionRunner;

use function array_values;

/**
 * Since 2.6.0: the Doctrine implementation of {@see TimeEntryRevisionTextsEraserInterface} on the bundle's entity manager,
 * each call one unit of statements of the bundle's runner ({@see TimeTrackTransactionRunner::runStatements()}: a
 * savepoint inside an open transaction; nothing flushed; a transient failure leaves nothing of the call committed). The
 * statements are those of the bundle's own erasure ({@see RevisionTexts}). Stateless (FrankenPHP worker mode, kernel
 * reset false).
 *
 * @internal Hosts depend on the interface
 */
final readonly class DoctrineTimeEntryRevisionTextsEraser implements TimeEntryRevisionTextsEraserInterface
{
    /**
     * @param EntityManagerInterface $entityManager The bundle's entity manager
     * @param TimeTrackTransactionRunner $runner The bundle's transaction runner
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TimeTrackTransactionRunner $runner,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function erase(array $entryIds): int
    {
        if ($entryIds === []) {
            return 0;
        }

        return $this->run(fn (): int => RevisionTexts::erase($this->entityManager, array_values($entryIds)));
    }

    /**
     * {@inheritDoc}
     */
    public function eraseOwnedBy(string $ownerId): int
    {
        $this->assertUsable($ownerId, 'owner id');

        return $this->run(fn (): int => RevisionTexts::erase($this->entityManager, OwnedRows::ids($this->entityManager, TimeEntry::class, $ownerId)));
    }

    /**
     * {@inheritDoc}
     */
    public function eraseReasonsBy(string $actorRef): int
    {
        $this->assertUsable($actorRef, 'actor reference');

        return $this->run(fn (): int => RevisionTexts::eraseReasonsBy($this->entityManager, $actorRef));
    }

    /**
     * {@inheritDoc}
     */
    public function eraseActor(string $actorRef): int
    {
        $this->assertUsable($actorRef, 'actor reference');

        return $this->run(fn (): int => RevisionTexts::eraseActor($this->entityManager, $actorRef));
    }

    /**
     * One unit of statements of the bundle's runner.
     *
     * @param callable(): int $operation
     */
    private function run(callable $operation): int
    {
        /** @var int $changed */
        $changed = $this->runner->runStatements($operation);

        return $changed;
    }

    /**
     * @throws InvalidArgumentException When the id could reach a look-alike's rows
     */
    private function assertUsable(string $id, string $what): void
    {
        if ($id === '' || !DoctrineUserReferenceResolver::isExactId($id)) {
            throw new InvalidArgumentException('TimeTrack: the ' . $what . ' must be a non-empty exact id (no padding or invisible characters, at most 128 characters).');
        }
    }
}
