<?php

namespace Crm\InvoicesModule\Components\PaymentInvoiceDetailWidget;

use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\InvoicesModule\Models\Invoice\PaymentInvoiceStatusResolver;
use Crm\UsersModule\Repositories\AddressesRepository;
use Nette\Database\Table\ActiveRow;

class PaymentInvoiceDetailWidget extends BaseLazyWidget
{
    private string $templateName = 'payment_invoice_detail_widget.latte';

    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        private readonly PaymentInvoiceStatusResolver $paymentInvoiceStatusResolver,
        private readonly AddressesRepository $addressesRepository,
    ) {
        parent::__construct($lazyWidgetManager);
    }

    public function render(ActiveRow $payment): void
    {
        $this->template->payment = $payment;
        $this->template->invoice = $payment->invoice;
        $status = $this->paymentInvoiceStatusResolver->resolve($payment);
        $this->template->status = $status;
        $this->template->invoiceAddress = null;
        if ($status->pendingConfirmationUntil !== null) {
            $this->template->invoiceAddress = $this->addressesRepository->address($payment->user, 'invoice');
        }
        $this->template->setFile(__DIR__ . '/' . $this->templateName);
        $this->template->render();
    }
}
