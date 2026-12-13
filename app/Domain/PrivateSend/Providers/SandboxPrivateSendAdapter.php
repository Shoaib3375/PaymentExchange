<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\PrivateSend\Contracts\PrivateSendEstimatorInterface;
use App\Domain\PrivateSend\Contracts\PrivateSendProviderInterface;
use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\CreateResult;
use App\Domain\PrivateSend\Dto\Estimate;
use App\Domain\PrivateSend\Dto\EstimateRequest;
use App\Domain\PrivateSend\Dto\StatusSnapshot;
use App\Domain\PrivateSend\PrivateSendFlags;

/**
 * Hybrid for staging: realistic estimates from the real provider (GET only), mock create and mock status.
 * It is built from the read-only estimator interface, so it holds no reference that could issue a POST.
 * ChangeNOW has no sandbox; "sandbox" is AGIO's name for this hybrid.
 */
final class SandboxPrivateSendAdapter implements PrivateSendProviderInterface
{
    public function __construct(
        private readonly PrivateSendEstimatorInterface $estimator,
        private readonly MockPrivateSendAdapter $mock,
    ) {}

    public function identifier(): string
    {
        return 'changenow';
    }

    public function mode(): string
    {
        return PrivateSendFlags::MODE_SANDBOX;
    }

    public function estimate(EstimateRequest $request): Estimate
    {
        return $this->estimator->estimate($request);
    }

    public function create(CreateRequest $request): CreateResult
    {
        return $this->mock->create($request);
    }

    public function fetchStatus(string $providerTransferId): StatusSnapshot
    {
        return $this->mock->fetchStatus($providerTransferId);
    }

    /** Off in sandbox (owner decision 22): addresses are not disclosed to the provider. */
    public function validateAddress(string $ticker, string $address): ?bool
    {
        return null;
    }
}
