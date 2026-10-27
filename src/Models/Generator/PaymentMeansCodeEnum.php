<?php

namespace Crm\InvoicesModule\Models\Generator;

/**
 * UNTDID 4461 payment means codes.
 */
enum PaymentMeansCodeEnum: string
{
    case CreditTransfer = '30';
    case Card = '48';
    case OnlinePaymentService = '68';
    case MutuallyDefined = 'ZZZ';
}
