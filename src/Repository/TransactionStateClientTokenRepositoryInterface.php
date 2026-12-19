<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Repository;

use Nowo\TimeTrackBundle\Client\DesktopUpdateCredentials;

/**
 * Since 2.12.0 (audit ZNE-v-I2): optional store capability — whether the store's connection is inside an open
 * transaction of the caller. {@see DesktopUpdateCredentials::issueFor()} then rethrows a failure of its unit instead of
 * answering without the credential, so the caller's rollback is not hidden. The Doctrine store implements it.
 */
interface TransactionStateClientTokenRepositoryInterface
{
    /**
     * Whether a transaction is open on the store's connection.
     */
    public function isTransactionActive(): bool;
}
