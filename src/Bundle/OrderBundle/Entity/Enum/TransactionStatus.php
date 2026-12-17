<?php

namespace App\Bundle\OrderBundle\Entity\Enum;

enum TransactionStatus: string
{
    case READY_TO_INIT = 'ready_to_init';
    case INIT_IN_FLIGHT = 'init_in_flight';
    case INIT_UNKNOWN = 'init_unknown';
    case INIT_SUCCESS = 'init_success';
    case INIT_FAILED = 'init_failed';
}