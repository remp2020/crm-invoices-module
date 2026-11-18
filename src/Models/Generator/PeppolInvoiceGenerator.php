<?php

namespace Crm\InvoicesModule\Models\Generator;

use Crm\ApplicationModule\Models\Config\ApplicationConfig;
use Crm\PaymentsModule\Models\Gateways\PaymentInstrumentEnum;
use Crm\PaymentsModule\Models\PaymentInstrumentResolver;
use Crm\UsersModule\Repositories\CountriesRepository;
use DateTime;
use Nette\Database\Table\ActiveRow;
use NumNum\UBL\AccountingParty;
use NumNum\UBL\Address;
use NumNum\UBL\ClassifiedTaxCategory;
use NumNum\UBL\Country;
use NumNum\UBL\FinancialInstitutionBranch;
use NumNum\UBL\Generator;
use NumNum\UBL\Invoice;
use NumNum\UBL\InvoiceLine;
use NumNum\UBL\InvoicePeriod;
use NumNum\UBL\InvoiceTypeCode;
use NumNum\UBL\Item;
use NumNum\UBL\LegalEntity;
use NumNum\UBL\LegalMonetaryTotal;
use NumNum\UBL\Party;
use NumNum\UBL\PartyTaxScheme;
use NumNum\UBL\PayeeFinancialAccount;
use NumNum\UBL\PaymentMeans;
use NumNum\UBL\Price;
use NumNum\UBL\TaxCategory;
use NumNum\UBL\TaxScheme;
use NumNum\UBL\TaxSubTotal;
use NumNum\UBL\TaxTotal;
use NumNum\UBL\UNCL5305;
use NumNum\UBL\UnitCode;

/**
 * Generates electronic invoices in PEPPOL BIS Billing 3.0 (UBL 2.1) format.
 */
class PeppolInvoiceGenerator
{
    private const string CUSTOMIZATION_ID = 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0';
    private const string PROFILE_ID = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    // Slovak tax identification number (DIČ); not yet part of EASCode constants
    private const string EAS_SLOVAKIA_TAX_ID = '0245';

    // ISO 6523 ICD: Slovak identification number of economic subject (IČO)
    private const string ICD_SLOVAKIA_COMPANY_ID = '0158';

    private ?DateTime $enabledFrom = null;

    public function __construct(
        private readonly ApplicationConfig $applicationConfig,
        private readonly CountriesRepository $countriesRepository,
        private readonly PaymentInstrumentResolver $paymentInstrumentResolver,
    ) {
    }

    /**
     * Electronic invoice is generated only for invoices issued on or after this date. Disabled if not set.
     */
    public function setEnabledFrom(?string $enabledFrom): void
    {
        $this->enabledFrom = $enabledFrom !== null ? new DateTime($enabledFrom) : null;
    }

    public function getEnabledFrom(): ?DateTime
    {
        return $this->enabledFrom;
    }

    /**
     * Returns true if electronic invoice should be generated for the invoice; that is the feature is enabled for
     * invoice's issue date and the invoice is issued to a domestic company (buyer has company ID and DIČ). Foreign
     * buyers (including reverse-charge invoices) are excluded.
     */
    public function isApplicable(ActiveRow $invoice): bool
    {
        if ($this->enabledFrom === null || $invoice->created_date < $this->enabledFrom) {
            return false;
        }
        return $this->isDomesticCompany($invoice) && $this->buyerEndpoint($invoice) !== null;
    }

    public function generate(ActiveRow $invoice): string
    {
        $invoiceNumber = $invoice->invoice_number->number;
        $currency = $invoice->related('invoice_items')->fetch()->currency ?? $this->applicationConfig->get('currency');

        // Peppol UBL wrapper
        $xmlInvoice = (new Invoice())
            ->setCustomizationId(self::CUSTOMIZATION_ID)
            ->setProfileId(self::PROFILE_ID)
            ->setId($invoiceNumber)
            ->setIssueDate($invoice->created_date)
            ->setDueDate($invoice->payment_date)
            ->setTaxPointDate($invoice->delivery_date)
            ->setInvoiceTypeCode(InvoiceTypeCode::INVOICE)
            ->setDocumentCurrencyCode($currency)
            ->setBuyerReference($invoice->variable_symbol)
            ->setAccountingSupplierParty((new AccountingParty())->setParty($this->supplierParty($invoice)))
            ->setAccountingCustomerParty((new AccountingParty())->setParty($this->buyerParty($invoice)));

        $payment = $invoice->related('payments')->fetch();
        if ($payment?->subscription) {
            $xmlInvoice->setInvoicePeriod(
                (new InvoicePeriod())
                    ->setStartDate($payment->subscription->start_time)
                    ->setEndDate($payment->subscription->end_time),
            );
        }

        $xmlInvoice->setPaymentMeans([$this->paymentMeans($invoice, $payment)]);

        $vatScheme = (new TaxScheme())->setId('VAT');
        $invoiceLines = [];
        $taxBreakdown = [];
        $totalNet = 0.0;

        foreach ($invoice->related('invoice_items')->order('id') as $item) {
            $vatRate = (float) $item->vat;
            $taxCategoryId = $this->taxCategoryId($vatRate);
            $lineNet = round($item->count * $item->price_without_vat, 2);

            $classifiedTaxCategory = (new ClassifiedTaxCategory())
                ->setId($taxCategoryId)
                ->setPercent($vatRate)
                ->setTaxScheme($vatScheme);

            $invoiceLines[] = (new InvoiceLine())
                ->setId((string) (count($invoiceLines) + 1))
                ->setInvoicedQuantity($item->count)
                ->setUnitCode(UnitCode::UNIT)
                ->setLineExtensionAmount($lineNet)
                ->setItem(
                    (new Item())
                        ->setName($this->itemName($item->text))
                        ->setClassifiedTaxCategory($classifiedTaxCategory),
                )
                ->setPrice(
                    (new Price())
                        ->setPriceAmount((float) $item->price_without_vat)
                        ->setBaseQuantity(1)
                        ->setUnitCode(UnitCode::UNIT),
                );

            $taxBreakdownKey = $taxCategoryId . '_' . $vatRate;
            $taxBreakdown[$taxBreakdownKey] ??= [
                'category' => $taxCategoryId,
                'rate' => $vatRate,
                'taxable' => 0.0,
                'gross' => 0.0,
            ];
            $taxBreakdown[$taxBreakdownKey]['taxable'] += $lineNet;
            $taxBreakdown[$taxBreakdownKey]['gross'] += $item->count * $item->price;
            $totalNet += $lineNet;
        }

        $xmlInvoice->setInvoiceLines($invoiceLines);

        $taxTotal = new TaxTotal();
        $totalVat = 0.0;
        foreach ($taxBreakdown as $breakdown) {
            // prices are VAT inclusive; VAT is the difference to keep totals equal to the paid amount, rules allow
            // deviation from `taxable * rate` up to 1 currency unit (BR-S-09)
            $taxable = round($breakdown['taxable'], 2);
            $taxAmount = round($breakdown['gross'] - $taxable, 2);
            $totalVat += $taxAmount;

            $taxCategory = (new TaxCategory())
                ->setId($breakdown['category'], [])
                ->setPercent($breakdown['rate'])
                ->setTaxScheme($vatScheme);

            $taxTotal->addTaxSubTotal(
                (new TaxSubTotal())
                    ->setTaxableAmount($taxable)
                    ->setTaxAmount($taxAmount)
                    ->setTaxCategory($taxCategory),
            );
        }
        $totalNet = round($totalNet, 2);
        $totalVat = round($totalVat, 2);
        $taxTotal->setTaxAmount($totalVat);
        $xmlInvoice->setTaxTotal($taxTotal);

        // invoices are issued for paid payments only, the whole amount is prepaid
        $totalGross = round($totalNet + $totalVat, 2);
        $xmlInvoice->setLegalMonetaryTotal(
            (new LegalMonetaryTotal())
                ->setLineExtensionAmount($totalNet)
                ->setTaxExclusiveAmount($totalNet)
                ->setTaxInclusiveAmount($totalGross)
                ->setPrepaidAmount($totalGross)
                ->setPayableAmount(0),
        );

        return Generator::invoice($xmlInvoice, $currency);
    }

    private function paymentMeans(ActiveRow $invoice, ?ActiveRow $payment): PaymentMeans
    {
        $paymentInstrument = $payment !== null ? $this->paymentInstrumentResolver->resolve($payment) : null;
        $paymentMeansCode = match ($paymentInstrument) {
            PaymentInstrumentEnum::Card => PaymentMeansCodeEnum::Card,
            PaymentInstrumentEnum::BankTransfer => PaymentMeansCodeEnum::CreditTransfer,
            PaymentInstrumentEnum::OnlinePaymentService => PaymentMeansCodeEnum::OnlinePaymentService,
            default => PaymentMeansCodeEnum::MutuallyDefined,
        };
        $paymentMeans = (new PaymentMeans())->setPaymentId($invoice->variable_symbol);

        if ($paymentMeansCode === PaymentMeansCodeEnum::CreditTransfer) {
            $iban = $this->normalize($this->applicationConfig->get('supplier_iban'));
            // credit transfer requires payee's account (BR-61)
            if ($iban === null) {
                return $paymentMeans->setPaymentMeansCode(PaymentMeansCodeEnum::MutuallyDefined->value, []);
            }

            $financialAccount = (new PayeeFinancialAccount())
                ->setId(str_replace(' ', '', $iban))
                ->setName($this->normalize($this->applicationConfig->get('supplier_name')));

            $swift = $this->normalize($this->applicationConfig->get('supplier_swift'));
            if ($swift !== null) {
                $financialAccount->setFinancialInstitutionBranch((new FinancialInstitutionBranch())->setId($swift));
            }
            $paymentMeans->setPayeeFinancialAccount($financialAccount);
        }

        return $paymentMeans->setPaymentMeansCode($paymentMeansCode->value, []);
    }

    private function supplierParty(ActiveRow $invoice): Party
    {
        $countryCode = $this->countriesRepository->defaultCountry()->iso_code;

        $party = $this->party(
            name: $invoice->supplier_name,
            address: $invoice->supplier_address,
            city: $invoice->supplier_city,
            zip: $invoice->supplier_zip,
            countryCode: $countryCode,
            companyId: $invoice->supplier_id,
            vatId: $invoice->supplier_vat_id,
            legalForm: strip_tags($this->applicationConfig->get('business_register_detail') ?? ''),
        );

        $endpoint = $this->endpoint($countryCode, $invoice->supplier_tax_id);
        if ($endpoint !== null) {
            $party->setEndpointId($endpoint['id'], $endpoint['scheme']);
        }

        return $party;
    }

    private function buyerParty(ActiveRow $invoice): Party
    {
        $party = $this->party(
            name: $invoice->buyer_name,
            address: $invoice->buyer_address,
            city: $invoice->buyer_city,
            zip: $invoice->buyer_zip,
            countryCode: $this->buyerCountryCode($invoice),
            companyId: $invoice->buyer_id,
            vatId: $invoice->buyer_vat_id,
        );

        $endpoint = $this->buyerEndpoint($invoice);
        if ($endpoint !== null) {
            $party->setEndpointId($endpoint['id'], $endpoint['scheme']);
        }

        return $party;
    }

    private function party(
        ?string $name,
        ?string $address,
        ?string $city,
        ?string $zip,
        string $countryCode,
        ?string $companyId,
        ?string $vatId,
        ?string $legalForm = null,
    ): Party {
        $postalAddress = (new Address())
            ->setStreetName($this->normalize($address))
            ->setCityName($this->normalize($city))
            ->setPostalZone($this->normalize($zip))
            ->setCountry((new Country())->setIdentificationCode($countryCode));

        $companyIdAttributes = $countryCode === 'SK' ? ['schemeID' => self::ICD_SLOVAKIA_COMPANY_ID] : null;
        $legalEntity = (new LegalEntity())
            ->setRegistrationName($this->normalize($name))
            ->setCompanyId($this->normalize($companyId), $companyIdAttributes)
            ->setCompanyLegalForm($this->normalize($legalForm));

        $party = (new Party())
            ->setName($this->normalize($name))
            ->setPostalAddress($postalAddress)
            ->setLegalEntity($legalEntity);

        $vatId = $this->normalize($vatId);
        if ($vatId !== null) {
            $party->setPartyTaxScheme(
                (new PartyTaxScheme())
                    ->setCompanyId($vatId)
                    ->setTaxScheme((new TaxScheme())->setId('VAT')),
            );
        }

        return $party;
    }

    /**
     * @return array{id: string, scheme: string}|null
     */
    private function buyerEndpoint(ActiveRow $invoice): ?array
    {
        return $this->endpoint($this->buyerCountryCode($invoice), $invoice->buyer_tax_id);
    }

    /**
     * Only Slovak entities, addressed by DIČ, are supported.
     *
     * @return array{id: string, scheme: string}|null
     */
    private function endpoint(string $countryCode, ?string $taxId): ?array
    {
        $taxId = $this->normalize($taxId);
        if ($countryCode !== 'SK' || $taxId === null) {
            return null;
        }

        return ['id' => $taxId, 'scheme' => self::EAS_SLOVAKIA_TAX_ID];
    }

    private function isDomesticCompany(ActiveRow $invoice): bool
    {
        return $this->normalize($invoice->buyer_id) !== null
            && $this->buyerCountryCode($invoice) === $this->countriesRepository->defaultCountry()->iso_code;
    }

    private function buyerCountryCode(ActiveRow $invoice): string
    {
        return $invoice->buyer_country->iso_code ?? $this->countriesRepository->defaultCountry()->iso_code;
    }

    private function taxCategoryId(float $vatRate): string
    {
        return $vatRate > 0 ? UNCL5305::STANDARD_RATE : UNCL5305::ZERO_RATED_GOODS;
    }

    /**
     * Invoice item texts may contain HTML (e.g. subscription period on a new line).
     */
    private function itemName(string $text): string
    {
        $text = preg_replace('/<br\s*\/?>/i', ' ', $text);
        return trim(preg_replace('/\s+/', ' ', strip_tags($text)));
    }

    private function normalize(?string $value): ?string
    {
        $value = trim($value ?? '');
        return $value === '' ? null : $value;
    }
}
