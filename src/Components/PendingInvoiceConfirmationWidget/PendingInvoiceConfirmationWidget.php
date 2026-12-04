<?php

namespace Crm\InvoicesModule\Components\PendingInvoiceConfirmationWidget;

use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoicingPolicy;
use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\UsersRepository;

/**
 * Asks the user to confirm invoice details of electronic invoices waiting for the confirmation.
 */
final class PendingInvoiceConfirmationWidget extends BaseLazyWidget
{
    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        private readonly InvoiceDetailsConfirmation $invoiceDetailsConfirmation,
        private readonly ElectronicInvoicingPolicy $electronicInvoicingPolicy,
        private readonly UsersRepository $usersRepository,
        private readonly AddressesRepository $addressesRepository,
    ) {
        parent::__construct($lazyWidgetManager);
    }

    public function identifier()
    {
        return 'pendinginvoiceconfirmationwidget';
    }

    public function render()
    {
        $user = $this->usersRepository->find($this->getPresenter()->getUser()->getId());
        $payments = $this->invoiceDetailsConfirmation->pendingPayments($user);
        if (count($payments) === 0) {
            return;
        }

        $this->template->payments = $payments;
        $this->template->invoiceAddress = $this->addressesRepository->address($user, 'invoice');
        $this->template->electronicInvoicingPolicy = $this->electronicInvoicingPolicy;
        $this->template->setFile(__DIR__ . '/pending_invoice_confirmation_widget.latte');
        $this->template->render();
    }
}
