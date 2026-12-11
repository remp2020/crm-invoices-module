<?php

namespace Crm\InvoicesModule\Hermes;

use Crm\InvoicesModule\Models\Generator\PaymentNotInvoiceableException;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssuer;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Tomaj\Hermes\Handler\HandlerInterface;
use Tomaj\Hermes\Handler\RetryTrait;
use Tomaj\Hermes\MessageInterface;
use Tracy\Debugger;

final class IssueInvoiceHandler implements HandlerInterface
{
    use RetryTrait;

    public function __construct(
        private readonly InvoiceIssuer $invoiceIssuer,
        private readonly PaymentsRepository $paymentsRepository,
    ) {
    }

    public function handle(MessageInterface $message): bool
    {
        $payload = $message->getPayload();
        if (!isset($payload['payment_id'])) {
            Debugger::log('Unable to issue invoice, event is missing `payment_id`.', Debugger::ERROR);
            return false;
        }
        $payment = $this->paymentsRepository->find($payload['payment_id']);
        if (!$payment) {
            Debugger::log("Unable to find payment to issue invoice for payment_id [{$payload['payment_id']}.", Debugger::ERROR);
            return false;
        }

        // invoice exists, no need to issue it
        if ($payment->invoice_id !== null) {
            return true;
        }

        try {
            $this->invoiceIssuer->issue($payment);
        } catch (PaymentNotInvoiceableException $exception) {
            // eg. payment is not invoiceable / user doesn't have invoice address / today is outside of invoice period for payment
            // this is not an error, no need to log it / throw it
            return true;
        }
        return true;
    }
}
