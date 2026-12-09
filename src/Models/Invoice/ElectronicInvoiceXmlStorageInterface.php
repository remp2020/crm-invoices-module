<?php

namespace Crm\InvoicesModule\Models\Invoice;

use Nette\Database\Table\ActiveRow;

/**
 * Stores XML of issued electronic invoices. The XML is generated only once and never regenerated afterwards, since
 * it's the legally valid document.
 */
interface ElectronicInvoiceXmlStorageInterface
{
    /**
     * @return string|null Stored XML, or null if nothing is stored for the invoice yet.
     * @throws ElectronicInvoiceXmlStorageException if the XML cannot be loaded or its integrity cannot be verified
     */
    public function load(ActiveRow $invoice): ?string;

    /**
     * @throws ElectronicInvoiceXmlStorageException if the XML cannot be stored
     */
    public function store(ActiveRow $invoice, string $xml): void;
}
