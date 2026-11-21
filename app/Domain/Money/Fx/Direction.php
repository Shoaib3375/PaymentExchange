<?php

namespace App\Domain\Money\Fx;

/**
 * Direction of an exchange from the customer's point of view, on the base asset.
 * BUY: customer receives base and pays quote at the ask. SELL: customer gives base
 * and receives quote at the bid.
 */
enum Direction: string
{
    case BUY = 'BUY';
    case SELL = 'SELL';
}
