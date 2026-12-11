<?php
declare(strict_types=1);

namespace Crm\InvoicesModule\DataProviders;

use Crm\ApplicationModule\Models\DataProvider\DataProviderInterface;
use Nette\Database\Table\ActiveRow;

interface InvoiceDetailsConfirmedDataProviderInterface extends DataProviderInterface
{
    public const PATH = 'invoices.dataprovider.invoice_details_confirmed';

    /**
     * Return true only if the buyer already accepted these invoice details some other way. Called on every
     * invoice status check, keep it cheap.
     */
    public function isConfirmed(ActiveRow $payment, ActiveRow $invoiceAddress): bool;
}
