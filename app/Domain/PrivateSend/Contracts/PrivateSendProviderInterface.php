<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Contracts;

use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\CreateResult;
use App\Domain\PrivateSend\Dto\StatusSnapshot;

/**
 * The provider port. The state machine never sees a provider string: only normalized DTOs cross this boundary.
 */
interface PrivateSendProviderInterface extends PrivateSendEstimatorInterface
{
    public function identifier(): string;

    /** mock | sandbox | live. Stored on quotes and transfers so a mock quote is never consumed by a live adapter. */
    public function mode(): string;

    /** POST create. Single attempt, never retried. */
    public function create(CreateRequest $request): CreateResult;

    /** Status of a provider transfer id. Not found is a snapshot with found=false, not an exception. */
    public function fetchStatus(string $providerTransferId): StatusSnapshot;
}
