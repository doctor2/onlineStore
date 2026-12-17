<?php

namespace App\Bundle\OrderBundle\Entity\Enum;

enum PaymentStatus: string
{
    case INITIATED = 'initiated';
    case AWAITING_RESULT = 'awaiting_result';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
}