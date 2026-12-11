<?php

namespace Crm\InvoicesModule\Events;

use Crm\InvoicesModule\Models\Invoice\ElectronicInvoicingPolicyInterface;
use Crm\InvoicesModule\Models\Invoice\PaymentInvoiceStatusResolver;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Events\PreNotificationEvent;
use League\Event\AbstractListener;
use League\Event\EventInterface;

/**
 * Tells payment notifications how the payment's invoice is (or will be) issued, so the template can mention
 * electronic delivery and the issue time of an invoice waiting for the confirmation of invoice details.
 *
 * Register after PreNotificationEventHandler, which may issue the invoice while attaching it.
 */
final class InvoiceIssueNotificationParamsHandler extends AbstractListener
{
    public function __construct(
        private readonly PaymentsRepository $paymentsRepository,
        private readonly PaymentInvoiceStatusResolver $paymentInvoiceStatusResolver,
        private readonly ElectronicInvoicingPolicyInterface $electronicInvoicingPolicy,
    ) {
    }

    public function handle(EventInterface $event)
    {
        if (!($event instanceof PreNotificationEvent)) {
            throw new \Exception('PreNotificationEvent object expected, instead ' . get_class($event) . ' received');
        }

        if ($this->electronicInvoicingPolicy->getEnabledFrom() === null) {
            return;
        }

        $notificationEvent = $event->getNotificationEvent();
        $params = $notificationEvent->getParams();
        if (!isset($params['payment']['id'])) {
            return;
        }

        $payment = $this->paymentsRepository->find($params['payment']['id']);
        if (!$payment) {
            return;
        }

        $status = $this->paymentInvoiceStatusResolver->resolve($payment);

        $params['invoice'] = [
            'issue_mode' => $status->getIssueMode()?->value,
            'issue_at' => $status->pendingConfirmationUntil?->format(DATE_RFC3339),
        ];
        $notificationEvent->setParams($params);
    }
}
