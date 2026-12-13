<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\PrivateSend\Contracts\PrivateSendProviderInterface;
use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\CreateResult;
use App\Domain\PrivateSend\Dto\Estimate;
use App\Domain\PrivateSend\Dto\EstimateRequest;
use App\Domain\PrivateSend\Dto\StatusSnapshot;
use App\Domain\PrivateSend\PrivateSendFlags;
use LogicException;

/** Real HTTP adapter. Step 4 ships a stub so the resolver and lock can be proven first; step 5 implements it. */
final class ChangeNowPrivateSendAdapter implements PrivateSendProviderInterface
{
    public function identifier(): string
    {
        return 'changenow';
    }

    public function mode(): string
    {
        return PrivateSendFlags::MODE_LIVE;
    }

    public function estimate(EstimateRequest $request): Estimate
    {
        throw new LogicException('implemented in step 5');
    }

    public function create(CreateRequest $request): CreateResult
    {
        throw new LogicException('implemented in step 5');
    }

    public function fetchStatus(string $providerTransferId): StatusSnapshot
    {
        throw new LogicException('implemented in step 5');
    }

    public function validateAddress(string $ticker, string $address): ?bool
    {
        throw new LogicException('implemented in step 5');
    }
}
