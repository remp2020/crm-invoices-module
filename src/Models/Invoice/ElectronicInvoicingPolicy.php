<?php

namespace Crm\InvoicesModule\Models\Invoice;

use Crm\InvoicesModule\Models\Generator\PeppolEndpoint;
use Crm\UsersModule\Repositories\CountriesRepository;
use DateTime;
use Nette\Database\Table\ActiveRow;

class ElectronicInvoicingPolicy
{
    private ?DateTime $enabledFrom = null;

    public function __construct(
        private readonly CountriesRepository $countriesRepository,
    ) {
    }

    public function setEnabledFrom(?string $enabledFrom): void
    {
        $this->enabledFrom = $enabledFrom !== null ? new DateTime($enabledFrom) : null;
    }

    public function getEnabledFrom(): ?DateTime
    {
        return $this->enabledFrom;
    }

    public function appliesToInvoice(ActiveRow $invoice): bool
    {
        return $this->applies(
            issueDate: $invoice->created_date,
            companyId: $invoice->buyer_id,
            taxId: $invoice->buyer_tax_id,
            countryCode: $invoice->buyer_country->iso_code ?? $this->countriesRepository->defaultCountry()->iso_code,
        );
    }

    public function appliesToAddress(ActiveRow $address, DateTime $issueDate): bool
    {
        return $this->applies(
            issueDate: $issueDate,
            companyId: $address->company_id,
            taxId: $address->company_tax_id,
            countryCode: $address->country->iso_code,
        );
    }

    private function applies(DateTime $issueDate, ?string $companyId, ?string $taxId, string $countryCode): bool
    {
        if ($this->enabledFrom === null || $issueDate < $this->enabledFrom) {
            return false;
        }

        $isDomesticCompany = trim($companyId ?? '') !== ''
            && $countryCode === $this->countriesRepository->defaultCountry()->iso_code;

        return $isDomesticCompany && PeppolEndpoint::fromTaxId($countryCode, $taxId) !== null;
    }
}
