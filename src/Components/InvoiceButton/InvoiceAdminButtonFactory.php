<?php

namespace Crm\InvoicesModule\Components\InvoiceButton;

use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\ApplicationModule\Models\Widget\WidgetFactoryInterface;
use Crm\ApplicationModule\Models\Widget\WidgetInterface;
use Crm\InvoicesModule\Models\Generator\PeppolInvoiceGenerator;
use Crm\InvoicesModule\Models\Invoice\PaymentInvoiceStatusResolver;

class InvoiceAdminButtonFactory implements WidgetFactoryInterface
{
    public function __construct(
        private readonly LazyWidgetManager $lazyWidgetManager,
        private readonly PaymentInvoiceStatusResolver $paymentInvoiceStatusResolver,
        private readonly PeppolInvoiceGenerator $peppolInvoiceGenerator,
    ) {
    }

    public function create(): WidgetInterface
    {
        $invoiceButton = new InvoiceButton(
            lazyWidgetManager: $this->lazyWidgetManager,
            paymentInvoiceStatusResolver: $this->paymentInvoiceStatusResolver,
            peppolInvoiceGenerator: $this->peppolInvoiceGenerator,
        );
        $invoiceButton->setAdmin();
        return $invoiceButton;
    }
}
