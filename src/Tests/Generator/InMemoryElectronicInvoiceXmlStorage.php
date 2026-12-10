<?php

namespace Crm\InvoicesModule\Tests\Generator;

use Crm\ApplicationModule\Models\ResettableInterface;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoiceXmlStorageException;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoiceXmlStorageInterface;
use Nette\Database\Table\ActiveRow;

final class InMemoryElectronicInvoiceXmlStorage implements ElectronicInvoiceXmlStorageInterface, ResettableInterface
{
    /** @var array<int, string> */
    private array $xmls = [];

    private bool $failing = false;

    public function setFailing(bool $failing): void
    {
        $this->failing = $failing;
    }

    public function load(ActiveRow $invoice): ?string
    {
        if ($this->failing) {
            throw new ElectronicInvoiceXmlStorageException("Unable to load XML of invoice [{$invoice->id}].");
        }

        return $this->xmls[$invoice->id] ?? null;
    }

    public function store(ActiveRow $invoice, string $xml): void
    {
        $this->xmls[$invoice->id] = $xml;
    }

    public function reset(): void
    {
        $this->xmls = [];
        $this->failing = false;
    }
}
