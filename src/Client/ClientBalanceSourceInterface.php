<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Client;

use InvalidArgumentException;
use Nowo\TimeTrackBundle\ValueObject\TimeTrackUserRef;
use Nowo\TimeTrackBundle\WorkingTime\BalanceReport;
use Nowo\TimeTrackBundle\WorkingTime\WorkingTimeBalanceService;

/**
 * Since 2.8.0 (TT-4, Beacon Desktop D-20261201-24): host port of the client API hours balance
 * (`client_api.balance_provider`). With it, `GET balance` and `GET me.features.balance` ask the host's own register
 * instead of the bundle's {@see WorkingTimeBalanceService} (which may stay off): the client shows exactly the figures
 * the host's web shows. The context is the request's (`client_api.context.policy`, the context header; the user's
 * default context without a header; `''` without a context policy); a `?scope=` is ignored.
 *
 * A host without a running balance returns `balanceSeconds: null` and an empty `ledger` / `overtime.annual`-style
 * counter (contract §10.2: null = the host shows no running balance). Read-only, never more than the user may see in
 * that context, and stateless between calls (FrankenPHP worker mode, kernel reset false).
 */
interface ClientBalanceSourceInterface
{
    /**
     * Whether a balance exists for the user in the context (`GET me.features.balance`).
     */
    public function isAvailable(TimeTrackUserRef $user, string $contextKey): bool;

    /**
     * The report of [$from, $to] (`Y-m-d`, inclusive, at most 92 days; checked by the bundle first) in the context, or
     * null (404 `not_found`).
     *
     * @throws InvalidArgumentException A range the host refuses (400 `invalid_request`)
     */
    public function report(TimeTrackUserRef $user, string $contextKey, string $from, string $to): ?BalanceReport;
}
