<?php

namespace Crm\InvoicesModule\Models\Generator;

final class InvoicePendingConfirmationException extends PaymentNotInvoiceableException
{
    public function __construct($paymentId)
    {
        parent::__construct($paymentId);
        $this->message = "Electronic invoice of payment [{$paymentId}] is waiting for the confirmation of invoice details.";
    }
}
