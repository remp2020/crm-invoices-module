<?php

namespace Crm\InvoicesModule\Models\Generator;

use Nette\Database\Table\ActiveRow;

interface ElectronicInvoiceXmlGeneratorInterface
{
    /**
     * @return string XML document, generated once per invoice, then stored and delivered as the invoice.
     */
    public function generate(ActiveRow $invoice): string;
}
