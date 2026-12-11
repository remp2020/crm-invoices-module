<?php
declare(strict_types=1);

namespace Crm\InvoicesModule\Events;

use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use League\Event\AbstractListener;
use League\Event\EventInterface;

/**
 * The buyer entered the invoice details before paying, so the invoice can be issued as soon as the transfer arrives.
 */
final class ProformaInvoiceCreatedHandler extends AbstractListener
{
    public function __construct(
        private readonly InvoiceDetailsConfirmation $invoiceDetailsConfirmation,
    ) {
    }

    public function handle(EventInterface $event): void
    {
        if (!$event instanceof ProformaInvoiceCreatedEvent) {
            throw new \Exception('Invalid type of event. Expected: [' . ProformaInvoiceCreatedEvent::class . ']. Received: [' . get_class($event) . '].');
        }

        $this->invoiceDetailsConfirmation->confirmPayment($event->getPayment());
    }
}
