<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Controller;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Access\TimeEntryEditGrant;
use Nowo\TimeTrackBundle\Calendar\CalendarConnectionService;
use Nowo\TimeTrackBundle\Calendar\CalendarSettings;
use Nowo\TimeTrackBundle\Calendar\CalendarSuggestionService;
use Nowo\TimeTrackBundle\Calendar\CalendarSyncResult;
use Nowo\TimeTrackBundle\Calendar\CalendarSyncService;
use Nowo\TimeTrackBundle\Client\ClientAllocationInput;
use Nowo\TimeTrackBundle\Client\ClientAllocationPresenter;
use Nowo\TimeTrackBundle\Client\ClientApiAuditor;
use Nowo\TimeTrackBundle\Client\ClientApiGuard;
use Nowo\TimeTrackBundle\Client\ClientApiPrincipal;
use Nowo\TimeTrackBundle\Client\ClientApiRateLimiter;
use Nowo\TimeTrackBundle\Client\ClientIdempotencyStore;
use Nowo\TimeTrackBundle\Client\ClientResponseFactory;
use Nowo\TimeTrackBundle\Entity\CalendarConnection;
use Nowo\TimeTrackBundle\Entity\TimeEntry;
use Nowo\TimeTrackBundle\Entity\TimeEntryRevision;
use Nowo\TimeTrackBundle\Entry\TimeEntryCorrection;
use Nowo\TimeTrackBundle\Entry\TimeEntryOperationsInterface;
use Nowo\TimeTrackBundle\Enum\ClientApiAuditAction;
use Nowo\TimeTrackBundle\Enum\ClientScope;
use Nowo\TimeTrackBundle\Enum\EntryChangeChannel;
use Nowo\TimeTrackBundle\Enum\TimeEntryChangeKind;
use Nowo\TimeTrackBundle\Enum\TimeEntrySource;
use Nowo\TimeTrackBundle\Exception\BillableChangeRefusedException;
use Nowo\TimeTrackBundle\Exception\IdempotentReplayException;
use Nowo\TimeTrackBundle\Exception\ManualEntryException;
use Nowo\TimeTrackBundle\Exception\PeriodLockedException;
use Nowo\TimeTrackBundle\Exception\PeriodWriteRefusedException;
use Nowo\TimeTrackBundle\Exception\TimeAllocationException;
use Nowo\TimeTrackBundle\Exception\TimeEntryCorrectionException;
use Nowo\TimeTrackBundle\Exception\TimeEntryVoidRefusedException;
use Nowo\TimeTrackBundle\Query\TimeEntryRecord;
use Nowo\TimeTrackBundle\Routing\TimeTrackRouteLoader;
use Nowo\TimeTrackBundle\Service\ManualEntryService;
use Nowo\TimeTrackBundle\Service\TeamAccessGuard;
use Nowo\TimeTrackBundle\Service\TimeEntryBillableService;
use Nowo\TimeTrackBundle\Service\TimeEntryHistory;
use Nowo\TimeTrackBundle\Service\TimeEntryVoidService;
use Nowo\TimeTrackBundle\Subject\AllocationLabels;
use Nowo\TimeTrackBundle\Subject\TimeAllocation;
use Nowo\TimeTrackBundle\Subject\TimeSubjectRef;
use Nowo\TimeTrackBundle\Support\CanonicalJson;
use Nowo\TimeTrackBundle\Support\Rfc3339;
use Nowo\TimeTrackBundle\Support\UserIdResolver;
use Nowo\TimeTrackBundle\Timesheet\TimesheetScope;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_sum;
use function bin2hex;
use function count;
use function hash;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function json_decode;
use function max;
use function mb_strlen;
use function preg_match;
use function random_bytes;
use function strlen;

use const DATE_ATOM;

/**
 * Since 1.14 (contract §6.6, §10.3): calendar suggestions and entries without a timer on the client API — `GET
 * calendar/connections`, `DELETE calendar/connections/{id}`, `GET suggestions` (`refresh=1` at most once per 5 minutes),
 * `POST suggestions/accept`, `POST suggestions/dismiss`, `POST suggestions/resolve-keys` (60 / min) and `POST entries`
 * (`manual_entries.enabled`, `Idempotency-Key`, 120 / h). Same guard as every client route; the 1.14 scopes need an
 * explicit grant. A feature that is off, a scope that is not the user's and other users' resources answer 404. No event
 * title ever reaches a response: only task ids, times and keyed ids.
 */
#[Route(requirements: TimeTrackRouteLoader::REQUIREMENTS)]
final readonly class TimeTrackCalendarApiController
{
    /** `refresh=1` of `GET suggestions`: once per window per token. */
    public const REFRESH_WINDOW_SECONDS = 300;

    /** `resolve-keys` calls per minute per token. */
    public const RESOLVE_KEYS_PER_MINUTE = 60;

    /** `POST entries` calls per hour per token. */
    public const ENTRIES_PER_HOUR = 120;

    /** Since 2.5.0: `POST entries/{id}/void` and `unvoid` calls per hour per token (one budget for both). */
    public const ENTRIES_VOID_PER_HOUR = 120;

    /** Since 2.5.0: the keys a correction body (`PATCH entries/{id}`) may hold. */
    public const CORRECTION_KEYS = ['version', 'startedAt', 'endedAt', 'note', 'description', 'subject', 'activityTypeKey', 'reason'];

    /** `Idempotency-Key` characters. */
    public const IDEMPOTENCY_KEY_PATTERN = '/^[\x21-\x7E]{1,64}$/D';

    private ClockInterface $clock;

    /**
     * Receives the client API collaborators and the calendar and entry services.
     */
    public function __construct(
        private ClientApiGuard $guard,
        private ClientResponseFactory $responseFactory,
        private ClientApiRateLimiter $rateLimiter,
        private ClientIdempotencyStore $idempotency,
        private CalendarConnectionService $connections,
        private CalendarSuggestionService $suggestions,
        private CalendarSyncService $sync,
        private ManualEntryService $entries,
        private CalendarSettings $settings,
        // Since 1.21: `PATCH entries/{id}` (`billable`).
        private TimeEntryBillableService $billable,
        ?ClockInterface $clock = null,
        // Since 2.1.0 (contract v0.4): the subject and activity type of the returned entries (null = masked).
        private ?ClientAllocationPresenter $allocations = null,
        // Since 2.1.0 (§9): `subject_allocated` (the subject type, never the id) and `subject_forbidden` denials.
        private ?ClientApiAuditor $auditor = null,
        // Since 2.5.0: corrections (`PATCH entries/{id}`), voids and the history of own entries (null = those routes answer 404).
        private ?TimeEntryOperationsInterface $operations = null,
        private ?TimeEntryVoidService $voids = null,
        private ?TimeEntryHistory $history = null,
        // Since 2.5.0 (audit ZEL-TT-M1): the host's edit grant of a correction.
        private ?TeamAccessGuard $accessGuard = null,
        // Since 2.5.0 (audit ZEL-TT-L2): `client_api.corrections.enabled` (false = the correction branch answers 404).
        private bool $correctionsEnabled = true,
    ) {
        $this->clock = $clock ?? new NativeClock();
    }

    /**
     * GET calendar/connections `?scope`: the user's connections in the scope and the host *Connect* link per provider.
     */
    #[Route('/api/time-track/calendar/connections', name: 'nowo_time_track_api_calendar_connections', methods: ['GET', 'OPTIONS'])]
    public function connections(Request $request): Response
    {
        return $this->noStore($this->doConnections($request));
    }

    /**
     * Answer of {@see self::connections()}.
     */
    private function doConnections(Request $request): Response
    {
        $principal = $this->authorize($request, ClientScope::SuggestionsRead);
        if ($principal instanceof Response) {
            return $principal;
        }
        $scope = $this->scope($principal, $request->query->getString('scope') ?: null);
        if (!$scope instanceof TimesheetScope) {
            return $this->notFound($request);
        }

        return $this->responseFactory->json([
            'scopeKey'    => $scope->key,
            'connections' => array_map(static fn (CalendarConnection $c): array => $c->toArray(), $this->connections->connectionsOf($principal->user, $scope->key)),
            'connectUrls' => $this->connections->connectUrls($principal->user, $scope->key),
        ], Response::HTTP_OK, $request);
    }

    /**
     * DELETE calendar/connections/{id}: revokes one of the user's connections (host token and grant first, then the
     * connection, its suggestions and the user's rules in its scope).
     */
    #[Route('/api/time-track/calendar/connections/{id}', name: 'nowo_time_track_api_calendar_connection_revoke', methods: ['DELETE', 'OPTIONS'])]
    public function connectionRevoke(Request $request, string $id): Response
    {
        return $this->noStore($this->doConnectionRevoke($request, $id));
    }

    /**
     * Answer of {@see self::connectionRevoke()}.
     */
    private function doConnectionRevoke(Request $request, string $id): Response
    {
        $principal = $this->authorize($request, ClientScope::SuggestionsWrite);
        if ($principal instanceof Response) {
            return $principal;
        }

        return $this->connections->revoke($principal->user, $id) ? $this->responseFactory->empty(Response::HTTP_NO_CONTENT, $request) : $this->notFound($request);
    }

    /**
     * GET suggestions `?scope&from&to&refresh`: pending suggestions grouped (dailies) and single, ended in the last
     * `calendar.lookback_days`. `refresh=1` syncs the user's server-mode connections first (once per 5 minutes).
     */
    #[Route('/api/time-track/suggestions', name: 'nowo_time_track_api_suggestions', methods: ['GET', 'OPTIONS'])]
    public function suggestions(Request $request): Response
    {
        return $this->noStore($this->doSuggestions($request));
    }

    /**
     * Answer of {@see self::suggestions()}.
     */
    private function doSuggestions(Request $request): Response
    {
        $principal = $this->authorize($request, ClientScope::SuggestionsRead);
        if ($principal instanceof Response) {
            return $principal;
        }
        $scope = $this->scope($principal, $request->query->getString('scope') ?: null);
        if (!$scope instanceof TimesheetScope) {
            return $this->notFound($request);
        }
        $now    = $this->clock->now();
        $oldest = $now->modify('-' . $this->settings->lookbackDays . ' days');
        $from   = $this->optionalTime($request->query->get('from'), $oldest);
        $to     = $this->optionalTime($request->query->get('to'), $now);
        if (!$from instanceof DateTimeImmutable || !$to instanceof DateTimeImmutable || $to <= $from) {
            return $this->responseFactory->error('invalid_request', 'from and to must be RFC 3339 date-times with from before to.', Response::HTTP_BAD_REQUEST, $request);
        }
        $ignored = null;
        if ($request->query->getBoolean('refresh')) {
            $retry = $this->rateLimiter->hit('suggestions_refresh', $principal->token->getTokenHash(), 1, self::REFRESH_WINDOW_SECONDS);
            if ($retry > 0) {
                return $this->tooManyRequests($request, $retry);
            }
            $ignored = array_sum(array_map(static fn (CalendarSyncResult $r): int => $r->counts['ignored'], $this->sync->syncUser($principal->user, $scope->key)));
        }
        $from = max($from, $oldest);

        return $this->responseFactory->json([
            'scopeKey' => $scope->key,
            'from'     => $from->format(DATE_ATOM),
            'to'       => $to->format(DATE_ATOM),
            ...$this->suggestions->pending($principal->user, $scope->key, $from, $to),
            'ignored' => $ignored,
        ], Response::HTTP_OK, $request);
    }

    /**
     * POST suggestions/accept `{ids | groupKey, taskId?, note?}` (scopes `suggestions:write` and `entries:write`): one
     * `calendar` entry per occurrence; per-occurrence outcomes `{id, entryId?, error?}`.
     */
    #[Route('/api/time-track/suggestions/accept', name: 'nowo_time_track_api_suggestions_accept', methods: ['POST', 'OPTIONS'])]
    public function accept(Request $request): Response
    {
        return $this->noStore($this->doAccept($request));
    }

    /**
     * Answer of {@see self::accept()}.
     */
    private function doAccept(Request $request): Response
    {
        $principal = $this->authorize($request, ClientScope::SuggestionsWrite);
        if ($principal instanceof Response) {
            return $principal;
        }
        if (!in_array(ClientScope::EntriesWrite->value, $principal->scopeValues(), true)) {
            return $this->responseFactory->error('insufficient_scope', 'The token lacks the "entries:write" scope.', Response::HTTP_FORBIDDEN, $request, [
                'WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="entries:write"',
            ]);
        }
        if (!$this->connections->isEnabled()) {
            return $this->notFound($request);
        }
        $payload   = $this->payload($request);
        $selection = $this->selection($payload);
        $taskId    = $payload['taskId'] ?? null;
        $note      = $payload['note'] ?? null;
        if ($selection === null || ($taskId !== null && (!is_string($taskId) || $taskId === '' || strlen($taskId) > 36)) || ($note !== null && !is_string($note))) {
            return $this->invalidSelection($request);
        }

        return $this->responseFactory->json(['outcomes' => $this->suggestions->accept($principal->user, $selection[0], $selection[1], $taskId, $note)], Response::HTTP_OK, $request);
    }

    /**
     * POST suggestions/dismiss `{ids | groupKey}`: the dismissed ids.
     */
    #[Route('/api/time-track/suggestions/dismiss', name: 'nowo_time_track_api_suggestions_dismiss', methods: ['POST', 'OPTIONS'])]
    public function dismiss(Request $request): Response
    {
        return $this->noStore($this->doDismiss($request));
    }

    /**
     * Answer of {@see self::dismiss()}.
     */
    private function doDismiss(Request $request): Response
    {
        $principal = $this->authorize($request, ClientScope::SuggestionsWrite);
        if ($principal instanceof Response) {
            return $principal;
        }
        if (!$this->connections->isEnabled()) {
            return $this->notFound($request);
        }
        $selection = $this->selection($this->payload($request));
        if ($selection === null) {
            return $this->invalidSelection($request);
        }

        return $this->responseFactory->json(['dismissed' => $this->suggestions->dismiss($principal->user, $selection[0], $selection[1])], Response::HTTP_OK, $request);
    }

    /**
     * POST suggestions/resolve-keys `{scopeKey?, keys}` (local mode): `{matches: {key: {taskId, title, boardId,
     * trackable}}}`. Keys only reach the server (≤ 50, each ≤ 32 characters); 60 calls per minute per token.
     */
    #[Route('/api/time-track/suggestions/resolve-keys', name: 'nowo_time_track_api_suggestions_resolve_keys', methods: ['POST', 'OPTIONS'])]
    public function resolveKeys(Request $request): Response
    {
        return $this->noStore($this->doResolveKeys($request));
    }

    /**
     * Answer of {@see self::resolveKeys()}.
     */
    private function doResolveKeys(Request $request): Response
    {
        $principal = $this->authorize($request, ClientScope::SuggestionsRead);
        if ($principal instanceof Response) {
            return $principal;
        }
        $payload  = $this->payload($request);
        $scopeKey = $payload['scopeKey'] ?? null;
        $scope    = $this->scope($principal, is_string($scopeKey) ? $scopeKey : null);
        if (!$scope instanceof TimesheetScope) {
            return $this->notFound($request);
        }
        $keys = $payload['keys'] ?? null;
        if (!is_array($keys) || $keys === [] || count($keys) > CalendarSuggestionService::MAX_KEYS || !array_is_list($keys) || $this->hasInvalidKey($keys)) {
            return $this->responseFactory->error('invalid_request', 'keys must be a list of 1-50 strings of 1-32 characters.', Response::HTTP_BAD_REQUEST, $request);
        }
        $retry = $this->rateLimiter->hit('resolve_keys', $principal->token->getTokenHash(), self::RESOLVE_KEYS_PER_MINUTE, 60);
        if ($retry > 0) {
            return $this->tooManyRequests($request, $retry);
        }

        /* @var list<string> $keys */
        return $this->responseFactory->json(['matches' => (object) $this->suggestions->resolveKeys($principal->user, $scope->key, $keys)], Response::HTTP_OK, $request);
    }

    /**
     * POST entries `{taskId, startedAt, endedAt, source: manual|calendar, note?, billable?}` with `Idempotency-Key`: 201
     * entry; 409 `period_locked` / `period_submitted` / `overlap`; 422 for the times; 403 `task_forbidden`. Since 1.21 an
     * absent or null `billable` takes the host default. Since 2.1.0 (contract v0.4) `taskId` or `subject: {type, id}` (or
     * both when the type allows tasks), `activityTypeKey?` and, for a subject alone, `scopeKey?` (one of the user's; the
     * current one by default); the body hash of the `Idempotency-Key` covers them. 403 `subject_forbidden`, 422
     * `allocation_conflict` / `activity_type_unknown` / `activity_type_inactive` / `activity_type_required`, 409
     * `allocation_required` (never reached with a task or a subject). POST only: its CORS preflight (`OPTIONS`) is
     * answered by `GET entries` (`nowo_time_track_api_entries`, `GET|OPTIONS`, same path), because no two routes share a
     * method and path (audit SO P4); a host whose browser client creates entries routes both.
     */
    #[Route('/api/time-track/entries', name: 'nowo_time_track_api_entries_create', methods: ['POST'])]
    public function createEntry(Request $request): Response
    {
        return $this->noStore($this->doCreateEntry($request));
    }

    /**
     * Answer of {@see self::createEntry()}.
     */
    private function doCreateEntry(Request $request): Response
    {
        $principal = $this->authorize($request, ClientScope::EntriesWrite);
        if ($principal instanceof Response) {
            return $principal;
        }
        if (!$this->entries->isEnabled()) {
            return $this->notFound($request);
        }
        $key = (string) $request->headers->get('Idempotency-Key', '');
        if (preg_match(self::IDEMPOTENCY_KEY_PATTERN, $key) !== 1) {
            return $this->responseFactory->error('invalid_request', 'The Idempotency-Key header (1-64 visible characters) is required.', Response::HTTP_BAD_REQUEST, $request);
        }
        $payload  = $this->payload($request);
        $userId   = UserIdResolver::getId($principal->user);
        $bodyHash = ClientIdempotencyStore::contextHash(hash('sha256', 'entries' . "\0" . CanonicalJson::encode($payload)), $principal->contextKey);
        $replay   = $this->idempotency->find($userId, 'entries:' . $key, $bodyHash);
        if ($replay === false) {
            return $this->responseFactory->error('idempotency_mismatch', 'This Idempotency-Key was used with another request.', Response::HTTP_UNPROCESSABLE_ENTITY, $request);
        }
        // Since 1.27.0: a stored 201 whose entry is not visible (yet) is checked again under the user's lock below.
        if ($replay !== null && $this->isReplayable($replay)) {
            return $this->responseFactory->json($replay['body'], $replay['status'], $request);
        }
        $taskId = $payload['taskId'] ?? null;
        try {
            // Since 2.1.0: the subject, activity type and scope of the entry (malformed values: 400 before any provider).
            [, $subject]  = ClientAllocationInput::subject($payload);
            [, $activity] = ClientAllocationInput::activityTypeKey($payload);
            $scopeKey     = ClientAllocationInput::scopeKey($payload);
        } catch (InvalidArgumentException) {
            return $this->responseFactory->error('invalid_request', 'subject must be {"type", "id"}, activityTypeKey a key and scopeKey one of your scope keys.', Response::HTTP_BAD_REQUEST, $request);
        }
        $start  = Rfc3339::parse($payload['startedAt'] ?? null);
        $end    = Rfc3339::parse($payload['endedAt'] ?? null);
        $source = TimeEntrySource::tryFrom(is_string($payload['source'] ?? null) ? $payload['source'] : '');
        $note   = $payload['note'] ?? null;
        // Since 1.21: an optional `billable` (true / false; null or absent = the host default).
        $billable = $payload['billable'] ?? null;
        $hasTask  = !$subject instanceof TimeSubjectRef || $taskId !== null;
        if (($hasTask && (!is_string($taskId) || $taskId === '' || strlen($taskId) > 36)) || !$start instanceof DateTimeImmutable || !$end instanceof DateTimeImmutable
            || !in_array($source, [TimeEntrySource::Manual, TimeEntrySource::Calendar], true) || ($note !== null && !is_string($note)) || ($billable !== null && !is_bool($billable))) {
            return $this->responseFactory->error('invalid_request', 'taskId, startedAt and endedAt (RFC 3339) and source (manual or calendar) are required.', Response::HTTP_BAD_REQUEST, $request);
        }
        $allocation = $hasTask ? TimeAllocation::task((string) $taskId, $subject, $activity) : TimeAllocation::subject($subject, $activity);
        $retry      = $this->rateLimiter->hit('entries_create', $principal->token->getTokenHash(), self::ENTRIES_PER_HOUR, 3600);
        if ($retry > 0) {
            return $this->tooManyRequests($request, $retry);
        }

        $idempotencyKey = 'entries:' . $key;
        $stored         = false;
        $nonce          = bin2hex(random_bytes(16));
        try {
            // GG-L1: under the user's lock, a request with the same key whose answer is already stored is replayed.
            // Since 1.27.0 (Beacon spec 239) the 201 is stored inside the transaction, before its commit, so a request
            // with the same key that gets the lock right after the commit finds it (up to 1.26 it was stored after the
            // commit: such a request wrote a second entry for an agent, or answered `overlap` and stored that for the
            // key). Under the lock a stored 201 is replayed only when its entry is committed (a failed commit is
            // treated as never stored), and a failed request drops the answer it stored.
            // @igor-ignore - Request-scoped closure passed to a per-request call; nothing is stored on the service.
            $entry = $this->entries->create($principal->user, $allocation, $start, $end, $source, $note, ['origin' => $source->value], null, function () use ($userId, $idempotencyKey, $bodyHash): void {
                $again = $this->idempotency->find($userId, $idempotencyKey, $bodyHash);
                if ($again === false) {
                    throw new IdempotentReplayException(Response::HTTP_UNPROCESSABLE_ENTITY, ['error' => 'idempotency_mismatch', 'message' => 'This Idempotency-Key was used with another request.']);
                }
                if ($again !== null && $this->isReplayable($again)) {
                    throw new IdempotentReplayException($again['status'], $again['body']);
                }
                // @igor-ignore - Request-scoped closure passed to a per-request call; nothing is stored on the service.
            }, function (TimeEntry $entry) use ($userId, $idempotencyKey, $bodyHash, $nonce, $principal, $request, &$stored): void {
                // Audit QO-L2: pending until the commit; confirmed right after it (then replayed unconditionally). Audit
                // ZBQ-L5: no host port under the owner's lock: the pending body has no subject label (masked shape); the
                // labelled body replaces it at the confirmation, after the commit.
                $this->idempotency->savePending($userId, $idempotencyKey, $bodyHash, Response::HTTP_CREATED, ['entry' => $this->entryBody($principal, $entry, $request, false)], $nonce);
                $stored = true;
            }, $billable, scopeKey: $scopeKey);
            $body = ['entry' => $this->entryBody($principal, $entry, $request)];
            $this->idempotency->confirm($userId, $idempotencyKey, $nonce, $body);
            if ($subject instanceof TimeSubjectRef) {
                $this->auditor?->record(ClientApiAuditAction::SubjectAllocated, $principal->user, $principal->token->getCredentialId(), $principal->token->getClientType(), $request->getClientIp(), $subject->type, $principal->token->getScopeFamily());
            }

            return $this->responseFactory->json($body, Response::HTTP_CREATED, $request);
        } catch (IdempotentReplayException $replay) {
            return $this->responseFactory->json($replay->body, $replay->status, $request);
        } catch (ManualEntryException $e) {
            if ($e->errorCode === ManualEntryException::NOT_TRACKABLE) {
                return $this->responseFactory->error('task_forbidden', 'You may not track time on this task.', Response::HTTP_FORBIDDEN, $request);
            }
            $status = $e->httpStatus();
            $body   = ['error' => $e->errorCode, 'message' => 'The entry was refused.'];
        } catch (TimeAllocationException $e) {
            // Since 2.1.0: unknown type, unknown id and no access share one answer (no oracle).
            if ($e->errorCode === TimeAllocationException::SUBJECT_FORBIDDEN) {
                $this->auditor?->denied('subject_forbidden', $principal->token, $request->getClientIp());
            }
            $status = $e->httpStatus();
            $body   = ['error' => $e->errorCode, 'message' => $e->errorCode === TimeAllocationException::SUBJECT_FORBIDDEN ? 'You may not log time on this subject.' : 'The allocation of this entry was refused.'];
        } catch (PeriodWriteRefusedException $e) {
            $status = Response::HTTP_CONFLICT;
            $body   = ['error' => $e->errorCode(), 'message' => 'The period is locked or submitted.'];
            if ($e instanceof PeriodLockedException) {
                $body['lockedThrough'] = $e->getLockedThrough();
            }
        } catch (Throwable $failure) {
            if ($stored) {
                // The commit failed after the answer was stored: it must never be replayed (a retry writes the entry).
                $this->idempotency->forget($userId, $idempotencyKey, $nonce);
            }

            throw $failure;
        }
        $this->idempotency->save($userId, $idempotencyKey, $bodyHash, $status, $body);

        return $this->responseFactory->json($body, $status, $request);
    }

    /**
     * Since 1.27.0: whether a stored answer may be replayed: a committed answer always (as in 1.26, also after its entry
     * was deleted); a pending one (stored inside a transaction not confirmed yet, audit QO-L2) only when its entry is
     * committed.
     *
     * @param array{status: int, body: array<string, mixed>, pending?: string} $stored
     */
    private function isReplayable(array $stored): bool
    {
        if (!isset($stored['pending'])) {
            return true;
        }
        $entry = $stored['body']['entry'] ?? null;
        $id    = is_array($entry) ? ($entry['id'] ?? null) : null;

        return !is_string($id) || $this->entries->isRecorded($id);
    }

    /**
     * Since 1.21: PATCH entries/{id} `{billable: true|false|null}` — changes the `billable` flag of one of the caller's own
     * live entries (scope `entries:write`): 200 entry; 400 `invalid_request` (no `billable`, not a boolean or null, or
     * another field); 404 `not_found` (no such entry, or another user's, or `manual_entries.enabled` is false); 409 `read_only` (imported), `period_locked` /
     * `period_submitted`; 403 `forbidden` (a host `edit` access-check listener said no). Audited by
     * {@see TimeEntryBillableService}.
     */
    #[Route('/api/time-track/entries/{id}', name: 'nowo_time_track_api_entries_update', methods: ['PATCH', 'OPTIONS'])]
    public function updateEntry(Request $request, string $id): Response
    {
        return $this->noStore($this->doUpdateEntry($request, $id));
    }

    /**
     * Answer of {@see self::updateEntry()}.
     */
    private function doUpdateEntry(Request $request, string $id): Response
    {
        $principal = $this->authorize($request, ClientScope::EntriesWrite);
        if ($principal instanceof Response) {
            return $principal;
        }
        $payload = $this->payload($request);
        // Since 2.5.0: a body without `billable` is a correction (start, end, note, description, allocation).
        if (!array_key_exists('billable', $payload) && $payload !== []) {
            return $this->correctEntry($principal, $payload, $request, $id);
        }
        // Audit MV-T-L2: like POST entries, off while `manual_entries.enabled` is false.
        if (!$this->entries->isEnabled()) {
            return $this->notFound($request);
        }
        if (!array_key_exists('billable', $payload) || array_keys($payload) !== ['billable'] || ($payload['billable'] !== null && !is_bool($payload['billable']))) {
            return $this->responseFactory->error('invalid_request', 'Send {"billable": true, false or null}; no other field can be changed.', Response::HTTP_BAD_REQUEST, $request);
        }
        $retry = $this->rateLimiter->hit('entries_update', $principal->token->getTokenHash(), self::ENTRIES_PER_HOUR, 3600);
        if ($retry > 0) {
            return $this->tooManyRequests($request, $retry);
        }
        $entry = $this->billable->find($id);
        // Own entries only: another user's entry looks like an unknown one.
        if (!$entry instanceof TimeEntry || $entry->getUserId() !== UserIdResolver::getId($principal->user)) {
            return $this->notFound($request);
        }

        try {
            $entry = $this->billable->change($principal->user, $entry, $payload['billable'], 'api');
        } catch (BillableChangeRefusedException $e) {
            return $this->responseFactory->error($e->errorCode, 'The billable flag of this entry cannot be changed.', $e->httpStatus(), $request);
        } catch (PeriodWriteRefusedException $e) {
            $extra = $e instanceof PeriodLockedException ? ['lockedThrough' => $e->getLockedThrough()] : [];

            return $this->responseFactory->json(['error' => $e->errorCode(), 'message' => 'The period is locked or submitted.'] + $extra, Response::HTTP_CONFLICT, $request);
        }

        return $this->responseFactory->json(['entry' => $this->entryBody($principal, $entry, $request)], Response::HTTP_OK, $request);
    }

    /**
     * Since 2.5.0: the correction branch of PATCH entries/{id} — `{version, startedAt?, endedAt?, note?, description?,
     * subject?, activityTypeKey?, reason?}` on one of the caller's own entries, through
     * {@see TimeEntryOperationsInterface::correct()} (marked as corrected, one revision row, channel by token client type).
     * Not tied to `manual_entries.enabled`. Shares the `PATCH` budget (120 per hour per token).
     *
     * @param array<string, mixed> $payload
     */
    private function correctEntry(ClientApiPrincipal $principal, array $payload, Request $request, string $id): JsonResponse
    {
        if (!$this->correctionsEnabled || !$this->operations instanceof TimeEntryOperationsInterface) {
            return $this->notFound($request);
        }
        $correction = $this->correction($payload, $principal);
        if (!$correction instanceof TimeEntryCorrection) {
            return $this->responseFactory->error('invalid_request', $correction, Response::HTTP_BAD_REQUEST, $request);
        }
        $retry = $this->rateLimiter->hit('entries_update', $principal->token->getTokenHash(), self::ENTRIES_PER_HOUR, 3600);
        if ($retry > 0) {
            return $this->tooManyRequests($request, $retry);
        }
        // Audit ZEL-TT-M1: own entries only (by exact id), then the host's edit grant, as void and billable do. An imported
        // entry is left to correct() (409 read_only).
        $entry = $this->billable->find($id);
        if (!$entry instanceof TimeEntry || $entry->getUserId() !== UserIdResolver::getId($principal->user)) {
            return $this->notFound($request);
        }
        // Since 2.6.0 the check says `correct`, and a correction window a listener answered replaces
        // `manual_entries.max_age_days` for this correction.
        if (!$entry->isReadOnly()) {
            $grant = $this->accessGuard?->editGrant($principal->user, $entry, TimeEntryChangeKind::Correct);
            if (!$grant instanceof TimeEntryEditGrant || !$grant->granted) {
                return $this->responseFactory->error('forbidden', 'This entry cannot be corrected.', Response::HTTP_FORBIDDEN, $request);
            }
            $correction = $correction->withMaxAgeDays($grant->maxAgeDays);
        }

        try {
            $this->operations->correct(UserIdResolver::getId($principal->user), $id, (string) $payload['version'], $correction);
        } catch (TimeEntryCorrectionException $e) {
            // read_only is a conflict on the client API, as on the billable branch.
            $status = $e->errorCode === TimeEntryCorrectionException::READ_ONLY ? Response::HTTP_CONFLICT : $e->httpStatus();

            return $this->responseFactory->error($e->errorCode, $e->errorCode === TimeEntryCorrectionException::NOT_FOUND ? 'Not found.' : 'The correction was refused.', $status, $request);
        } catch (TimeAllocationException $e) {
            if ($e->errorCode === TimeAllocationException::SUBJECT_FORBIDDEN) {
                $this->auditor?->denied('subject_forbidden', $principal->token, $request->getClientIp());
            }

            return $this->responseFactory->error($e->errorCode, $e->errorCode === TimeAllocationException::SUBJECT_FORBIDDEN ? 'You may not log time on this subject.' : 'The allocation of this entry was refused.', $e->httpStatus(), $request);
        } catch (PeriodWriteRefusedException $e) {
            return $this->periodRefused($e, $request);
        }
        $entry = $this->billable->find($id);

        return $this->responseFactory->json(['entry' => $entry instanceof TimeEntry ? $this->entryBody($principal, $entry, $request) : null], Response::HTTP_OK, $request);
    }

    /**
     * The correction of a body, or the message of a 400 answer.
     *
     * @param array<string, mixed> $payload
     */
    private function correction(array $payload, ClientApiPrincipal $principal): TimeEntryCorrection|string
    {
        if (array_diff(array_keys($payload), self::CORRECTION_KEYS) !== []) {
            return 'A correction takes version, startedAt, endedAt, note, description, subject, activityTypeKey and reason only (send billable alone).';
        }
        if (!isset($payload['version']) || !is_string($payload['version']) || preg_match('/^[0-9a-f]{64}$/D', $payload['version']) !== 1) {
            return 'version must be the entry\'s version (64 hexadecimal characters) as you read it.';
        }
        $times = [];
        foreach (['startedAt', 'endedAt'] as $key) {
            $times[$key] = isset($payload[$key]) ? Rfc3339::parse($payload[$key]) : null;
            if (array_key_exists($key, $payload) && !$times[$key] instanceof DateTimeImmutable) {
                return $key . ' must be an RFC 3339 date-time.';
            }
        }
        foreach (['note', 'description'] as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null && (!is_string($payload[$key]) || mb_strlen($payload[$key]) > 500)) {
                return $key . ' must be plain text of at most 500 characters, or null.';
            }
        }
        if (!TimeEntryVoidService::isValidReason($payload['reason'] ?? null)) {
            return 'reason must be plain text of at most 255 characters, or null.';
        }

        try {
            $correction = new TimeEntryCorrection($times['startedAt'], $times['endedAt'], allocation: ClientAllocationInput::patch($payload));
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        if (array_key_exists('note', $payload)) {
            /** @var string|null $note */
            $note       = $payload['note'];
            $correction = $correction->withNote($note);
        }
        if (array_key_exists('description', $payload)) {
            /** @var string|null $description */
            $description = $payload['description'];
            $correction  = $correction->withDescription($description);
        }
        /** @var string|null $reason */
        $reason = $payload['reason'] ?? null;

        return $correction->by(EntryChangeChannel::fromClientType($principal->token->getClientType()), null, $reason);
    }

    /**
     * Since 2.5.0 (UXA-20, "Discard" of a too-short timer entry): POST entries/{id}/void `{reason?}` — voids one of the
     * caller's own entries (scope `entries:write`, 120 per hour per token with unvoid): it is kept, listed and exported,
     * and counts in no total. 200 `{entry}`; 404 `not_found` (unknown or another user's); 409 `timer_running`,
     * `read_only`, `already_voided`, `period_locked` (+ `lockedThrough`) / `period_submitted`, `unavailable` +
     * `CONFLICT_001`; 403 `forbidden` (the host's `edit` access check); 400 `invalid_request` (another key, a reason over
     * 255 characters).
     */
    #[Route('/api/time-track/entries/{id}/void', name: 'nowo_time_track_api_entries_void', methods: ['POST', 'OPTIONS'])]
    public function voidEntry(Request $request, string $id): Response
    {
        return $this->noStore($this->doVoid($request, $id, true));
    }

    /**
     * Since 2.5.0: POST entries/{id}/unvoid `{reason?}` — makes one of the caller's voided entries count again (same
     * answers as void, with `not_voided` instead of `already_voided`, and `overlap` when it would overlap another counting
     * entry or the running timer).
     */
    #[Route('/api/time-track/entries/{id}/unvoid', name: 'nowo_time_track_api_entries_unvoid', methods: ['POST', 'OPTIONS'])]
    public function unvoidEntry(Request $request, string $id): Response
    {
        return $this->noStore($this->doVoid($request, $id, false));
    }

    /**
     * Answer of {@see self::voidEntry()} and {@see self::unvoidEntry()}.
     */
    private function doVoid(Request $request, string $id, bool $void): Response
    {
        $principal = $this->authorize($request, ClientScope::EntriesWrite);
        if ($principal instanceof Response) {
            return $principal;
        }
        if (!$this->voids instanceof TimeEntryVoidService) {
            return $this->notFound($request);
        }
        $payload = $this->payload($request);
        if (array_diff(array_keys($payload), ['reason']) !== [] || !TimeEntryVoidService::isValidReason($payload['reason'] ?? null)) {
            return $this->responseFactory->error('invalid_request', 'Send {} or {"reason": "<plain text, at most 255 characters>"}.', Response::HTTP_BAD_REQUEST, $request);
        }
        $retry = $this->rateLimiter->hit('entries_void', $principal->token->getTokenHash(), self::ENTRIES_VOID_PER_HOUR, 3600);
        if ($retry > 0) {
            return $this->tooManyRequests($request, $retry);
        }
        /** @var string|null $reason */
        $reason  = $payload['reason'] ?? null;
        $channel = EntryChangeChannel::fromClientType($principal->token->getClientType());

        try {
            $entry = $void ? $this->voids->voidOwn($principal->user, $id, $channel, $reason) : $this->voids->unvoidOwn($principal->user, $id, $channel, $reason);
        } catch (TimeEntryVoidRefusedException $e) {
            return $this->responseFactory->error($e->errorCode, match ($e->errorCode) {
                TimeEntryVoidRefusedException::NOT_FOUND     => 'Not found.',
                TimeEntryVoidRefusedException::TIMER_RUNNING => 'This is the running timer. Stop it first, then void the entry the stop returned.',
                default                                      => $void ? 'This entry cannot be voided.' : 'This entry cannot be unvoided.',
            }, $e->httpStatus(), $request);
        } catch (PeriodWriteRefusedException $e) {
            return $this->periodRefused($e, $request);
        }

        return $this->responseFactory->json(['entry' => $this->entryBody($principal, $entry, $request)], Response::HTTP_OK, $request);
    }

    /**
     * Since 2.5.0: GET entries/{id}/revisions — the history of one of the token user's own entries (audit ZEL-TT-L3:
     * another user's entry is 404 whatever the host grants; the web page keeps the wider rule): `{revisions: [{seq, kind, changes, actorId, actorErased, channel, reason,
     * correlationId, occurredAt}]}` in timeline order. Scope `entries:read`; 404 `not_found` for an unknown entry or one
     * of another user.
     */
    #[Route('/api/time-track/entries/{id}/revisions', name: 'nowo_time_track_api_entries_revisions', methods: ['GET', 'OPTIONS'])]
    public function entryRevisions(Request $request, string $id): Response
    {
        return $this->noStore($this->doEntryRevisions($request, $id));
    }

    /**
     * Answer of {@see self::entryRevisions()}.
     */
    private function doEntryRevisions(Request $request, string $id): Response
    {
        $principal = $this->authorize($request, ClientScope::EntriesRead);
        if ($principal instanceof Response) {
            return $principal;
        }
        $history = $this->history?->forViewer($principal->user, $id);
        // Audit ZEL-TT-L3: like every client route, the token user's own entries only (the web page keeps the wider rule).
        if ($history === null || $history['entry']->getUserId() !== UserIdResolver::getId($principal->user)) {
            return $this->notFound($request);
        }

        return $this->responseFactory->json(['revisions' => array_map(static fn (TimeEntryRevision $revision): array => $revision->toArray(), $history['revisions'])], Response::HTTP_OK, $request);
    }

    /**
     * 409 `period_locked` (with `lockedThrough`) or `period_submitted`.
     */
    private function periodRefused(PeriodWriteRefusedException $e, Request $request): JsonResponse
    {
        $extra = $e instanceof PeriodLockedException ? ['lockedThrough' => $e->getLockedThrough()] : [];

        return $this->responseFactory->json(['error' => $e->errorCode(), 'message' => 'The period is locked or submitted.'] + $extra, Response::HTTP_CONFLICT, $request);
    }

    /**
     * Since 2.1.0: the wire shape of a written entry, with its subject and activity type (the token's user as viewer).
     *
     * @param bool $labelled false = without asking the host ports (the masked subject, the activity type by key): the
     *                       body stored under the owner's lock
     *
     * @return array<string, mixed>
     */
    private function entryBody(ClientApiPrincipal $principal, TimeEntry $entry, Request $request, bool $labelled = true): array
    {
        $labels = $labelled ? $this->allocations?->single($principal->user, $entry, $request) : null;

        return $entry->toArray() + ['locked' => false, 'version' => TimeEntryRecord::fromEntry($entry)->version()] + ($labels ?? ['subject' => AllocationLabels::none()->subject($entry->getScopeKey(), $entry->subject()), 'activityType' => AllocationLabels::none()->activityType($entry->getScopeKey(), $entry->getActivityTypeKey())]);
    }

    /**
     * The `{ids}` or `{groupKey}` of an accept / dismiss request: `[ids, null]`, `[null, groupKey]`, or null when invalid.
     *
     * @param array<string, mixed> $payload
     *
     * @return array{0: list<string>|null, 1: string|null}|null
     */
    private function selection(array $payload): ?array
    {
        $ids      = $payload['ids'] ?? null;
        $groupKey = $payload['groupKey'] ?? null;
        if (is_array($ids) && $groupKey === null && $ids !== [] && count($ids) <= CalendarSuggestionService::MAX_IDS && array_is_list($ids)) {
            foreach ($ids as $id) {
                if (!is_string($id) || $id === '' || strlen($id) > 36) {
                    return null;
                }
            }

            /* @var list<string> $ids */
            return [$ids, null];
        }
        if ($ids === null && is_string($groupKey) && $groupKey !== '' && strlen($groupKey) <= 48) {
            return [null, $groupKey];
        }

        return null;
    }

    /**
     * @param array<mixed> $keys
     */
    private function hasInvalidKey(array $keys): bool
    {
        foreach ($keys as $key) {
            if (!is_string($key) || $key === '' || mb_strlen($key) > 32) {
                return true;
            }
        }

        return false;
    }

    private function optionalTime(mixed $value, DateTimeImmutable $default): ?DateTimeImmutable
    {
        return $value === null || $value === '' ? $default : Rfc3339::parse($value);
    }

    private function scope(ClientApiPrincipal $principal, ?string $requested): ?TimesheetScope
    {
        return $this->connections->scopeOf($principal->user, $requested);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        $decoded = json_decode((string) $request->getContent(), true);

        /** @var array<string, mixed> $payload */
        $payload = is_array($decoded) ? $decoded : [];

        return $payload;
    }

    private function authorize(Request $request, ClientScope $scope): ClientApiPrincipal|Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $this->responseFactory->empty(Response::HTTP_NO_CONTENT, $request);
        }

        return $this->guard->authenticate($request, $scope);
    }

    private function invalidSelection(Request $request): JsonResponse
    {
        return $this->responseFactory->error('invalid_request', 'Send ids (1-100 suggestion ids) or groupKey, an optional taskId and note.', Response::HTTP_BAD_REQUEST, $request);
    }

    private function tooManyRequests(Request $request, int $retryAfter): JsonResponse
    {
        return $this->responseFactory->error('rate_limited', 'Too many requests. Try again later.', Response::HTTP_TOO_MANY_REQUESTS, $request, ['Retry-After' => (string) $retryAfter]);
    }

    /**
     * GG-I1: personal data on these routes; nothing keeps a copy.
     */
    private function noStore(Response $response): Response
    {
        // @igor-ignore - Request-scoped value or I/O delegate (response, clock value, repository call); no worker state.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function notFound(Request $request): JsonResponse
    {
        return $this->responseFactory->error('not_found', 'Not found.', Response::HTTP_NOT_FOUND, $request);
    }
}
