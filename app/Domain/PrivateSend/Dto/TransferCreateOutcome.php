<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

use App\Domain\PrivateSend\Models\PrivateSendTransfer;

/** The transfer plus the HTTP status the controller should answer with: 201 new, 200 replay, 202 unconfirmed. */
final readonly class TransferCreateOutcome
{
    public function __construct(public PrivateSendTransfer $transfer, public int $httpStatus) {}
}
