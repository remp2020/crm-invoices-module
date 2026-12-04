<?php

namespace Crm\InvoicesModule\Models\Invoice;

use Crm\InvoicesModule\Models\Generator\PeppolEndpoint;
use Crm\UsersModule\Repositories\CountriesRepository;
use DateTime;
use Nette\Database\Table\ActiveRow;

class ElectronicInvoicingPolicy
{
    private ?DateTime $enabledFrom = null;

    private ?string $issueDelay = null;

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

    /**
     * Gives the buyer time to check the invoice details before the electronic invoice is issued. It can't be changed
     * afterward.
     *
     * @param string|null $issueDelay Relative time format, e.g. '3 days'.
     */
    public function setIssueDelay(?string $issueDelay): void
    {
        $this->issueDelay = $issueDelay;
    }

    public function scheduledIssueAt(ActiveRow $payment): DateTime
    {
        $issueAt = clone $payment->paid_at;
        if ($this->issueDelay !== null) {
            $issueAt->modify('+' . $this->issueDelay);
        }
        return $issueAt;
    }

    /**
     * The obligation depends on the date of the supply (or of the payment received before it):
     * "platiteľ ..., ktorý počnúc 1. januárom 2027 dodal ... alebo prijal platbu pred týmto dodaním ...,
     * je povinný vyhotoviť elektronickú faktúru" (§ 85o ods. 2 of 222/2004 Z. z.).
     *
     * @see https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2004/222/?ucinnost=01.01.2027#paragraf-85o.odsek-2
     */
    public function appliesToAddress(ActiveRow $address, DateTime $deliveryDate): bool
    {
        return $this->applies(
            deliveryDate: $deliveryDate,
            companyId: $address->company_id,
            taxId: $address->company_tax_id,
            countryCode: $address->country->iso_code,
        );
    }

    private function applies(DateTime $deliveryDate, ?string $companyId, ?string $taxId, string $countryCode): bool
    {
        if ($this->enabledFrom === null || $deliveryDate < $this->enabledFrom) {
            return false;
        }

        $isDomesticCompany = trim($companyId ?? '') !== ''
            && $countryCode === $this->countriesRepository->defaultCountry()->iso_code;

        return $isDomesticCompany && PeppolEndpoint::fromTaxId($countryCode, $taxId) !== null;
    }
}
