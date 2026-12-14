<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Enums;

enum QuoteStatus: string
{
    case Active = 'active';
    case Consumed = 'consumed';
    case Expired = 'expired';
}
