<?php

namespace Crm\InvoicesModule\Models\Invoice;

use DateTime;
use Nette\Database\Table\ActiveRow;

interface ElectronicInvoicingPolicyInterface
{
    /**
     * @return DateTime|null Earliest delivery date that can qualify, may be in the future. Null if disabled.
     */
    public function getEnabledFrom(): ?DateTime;

    /**
     * Must return false for delivery dates before getEnabledFrom().
     */
    public function appliesToAddress(ActiveRow $address, DateTime $deliveryDate): bool;
}
