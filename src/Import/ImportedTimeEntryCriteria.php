<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Import;

use Nowo\TimeTrackBundle\Doctrine\DoctrineUserReferenceResolver;
use Nowo\TimeTrackBundle\Service\ImportedTimeEntryVoidService;
use Nowo\TimeTrackBundle\Timesheet\ScopeKeys;

use function preg_match;

/**
 * Since 2.9.0 (TT-VOID-IMPORTED): which imported entries a bulk void or unvoid ({@see ImportedTimeEntryVoidService})
 * targets — every imported entry of exactly one external source (never a prefix match), optionally only those of one
 * task, of one owner (user id) or of one person (an ownerless entry's reference), and (audit ZHK-L3) only those of one
 * tenant scope (`scopeKey`, compared byte for byte; an entry without a scope never matches a scoped criteria). The filters
 * combine (AND); an owner and a person together match nothing, so they are refused. Validated on construction;
 * framework-free value object.
 */
final readonly class ImportedTimeEntryCriteria
{
    /**
     * @param string $externalSource The source, as {@see ImportedTimeEntryWriter::SOURCE_PATTERN}
     * @param string|null $taskId Only the entries of this task ({@see ImportedTimeEntryWriter::TASK_ID_PATTERN})
     * @param string|null $ownerId Only the entries this user owns (the user id, compared byte for byte)
     * @param string|null $personRef Only the ownerless entries of this person ({@see ImportedTimeEntryPerson::REF_PATTERN})
     * @param string|null $scopeKey Audit ZHK-L3: only the entries of this tenant scope ({@see ScopeKeys::isUsable()})
     *
     * @throws InvalidImportedTimeEntryException When a value breaks its pattern, or both an owner and a person are given
     */
    public function __construct(
        public string $externalSource,
        public ?string $taskId = null,
        public ?string $ownerId = null,
        public ?string $personRef = null,
        public ?string $scopeKey = null,
    ) {
        if (preg_match(ImportedTimeEntryWriter::SOURCE_PATTERN, $externalSource) !== 1) {
            throw new InvalidImportedTimeEntryException('externalSource', 'pattern');
        }
        if ($taskId !== null && preg_match(ImportedTimeEntryWriter::TASK_ID_PATTERN, $taskId) !== 1) {
            throw new InvalidImportedTimeEntryException('taskId', 'pattern');
        }
        if ($ownerId !== null && ($ownerId === '' || !DoctrineUserReferenceResolver::isExactId($ownerId))) {
            throw new InvalidImportedTimeEntryException('ownerId', 'pattern');
        }
        if ($personRef !== null && preg_match(ImportedTimeEntryPerson::REF_PATTERN, $personRef) !== 1) {
            throw new InvalidImportedTimeEntryException('personRef', 'pattern');
        }
        if ($scopeKey !== null && !ScopeKeys::isUsable($scopeKey)) {
            throw new InvalidImportedTimeEntryException('scopeKey', 'pattern');
        }
        if ($ownerId !== null && $personRef !== null) {
            throw new InvalidImportedTimeEntryException('personRef', 'exclusive');
        }
    }

    /**
     * The kind of the narrowest filter: `person`, `owner`, `task` or `source` (for events and logs).
     */
    public function kind(): string
    {
        return match (true) {
            $this->personRef !== null => 'person',
            $this->ownerId !== null   => 'owner',
            $this->taskId !== null    => 'task',
            default                   => 'source',
        };
    }

    /**
     * Whether the values of a row match, byte for byte.
     *
     * @param string|null $scopeKey The row's tenant scope (since audit ZHK-L3; null never matches a scoped criteria)
     */
    public function matches(?string $externalSource, ?string $taskId, ?string $ownerId, ?string $personRef, ?string $scopeKey = null): bool
    {
        return $externalSource === $this->externalSource
            && ($this->scopeKey === null || $scopeKey === $this->scopeKey)
            && ($this->taskId === null || $taskId === $this->taskId)
            && ($this->ownerId === null || $ownerId === $this->ownerId)
            && ($this->personRef === null || ($ownerId === null && $personRef === $this->personRef));
    }

    /**
     * A stable string of the criteria (what a signed cursor is bound to).
     */
    public function fingerprint(): string
    {
        return "source\0" . $this->externalSource . "\0task\0" . ($this->taskId ?? "\1") . "\0owner\0" . ($this->ownerId ?? "\1") . "\0person\0" . ($this->personRef ?? "\1") . "\0scope\0" . ($this->scopeKey ?? "\1");
    }
}
