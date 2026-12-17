<?php

namespace App\Bundle\OrderBundle\Entity\Enum;

interface PaymentStatusTransitions
{
    public const GRAPH = 'payment_state';
    public const TRANSITION_INIT = 'init';
    public const TRANSITION_COMPLETE = 'complete';
    public const TRANSITION_FAIL = 'fail';
}