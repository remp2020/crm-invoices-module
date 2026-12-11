<?php

namespace Crm\InvoicesModule\Tests\Generator;

use Crm\ApplicationModule\Repositories\ConfigCategoriesRepository;
use Crm\ApplicationModule\Repositories\ConfigsRepository;
use Crm\ApplicationModule\Seeders\ConfigsSeeder as ApplicationConfigsSeeder;
use Crm\ApplicationModule\Tests\DatabaseTestCase;
use Crm\InvoicesModule\DataProviders\InvoicesUserDataProvider;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerationException;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerator;
use Crm\InvoicesModule\Models\Generator\PeppolInvoiceGenerator;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoicingPolicy;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssueModeEnum;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssuer;
use Crm\InvoicesModule\Models\Invoice\InvoiceMailAttachments;
use Crm\InvoicesModule\Models\Sandbox\InvoiceZipGenerator;
use Crm\InvoicesModule\Repositories\InvoiceItemsRepository;
use Crm\InvoicesModule\Repositories\InvoiceNumbersRepository;
use Crm\InvoicesModule\Repositories\InvoicesRepository;
use Crm\InvoicesModule\Seeders\AddressTypesSeeder;
use Crm\InvoicesModule\Seeders\ConfigsSeeder;
use Crm\PaymentsModule\Models\Gateways\BankTransfer;
use Crm\PaymentsModule\Models\Gateways\Comfortpay;
use Crm\PaymentsModule\Models\Payment\PaymentStatusEnum;
use Crm\PaymentsModule\Models\PaymentItem\DonationPaymentItem;
use Crm\PaymentsModule\Models\PaymentItem\PaymentItemContainer;
use Crm\PaymentsModule\Repositories\PaymentGatewaysRepository;
use Crm\PaymentsModule\Repositories\PaymentItemsRepository;
use Crm\PaymentsModule\Repositories\PaymentMetaRepository;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Models\Auth\UserManager;
use Crm\UsersModule\Repositories\AddressTypesRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\CountriesRepository;
use Crm\UsersModule\Repositories\UsersRepository;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use ZipArchive;

class PeppolInvoiceGeneratorTest extends DatabaseTestCase
{
    private InvoiceGenerator $invoiceGenerator;
    private InvoiceIssuer $invoiceIssuer;
    private PeppolInvoiceGenerator $peppolInvoiceGenerator;
    private ElectronicInvoicingPolicy $electronicInvoicingPolicy;
    private PaymentsRepository $paymentsRepository;
    private CountriesRepository $countriesRepository;

    protected function requiredRepositories(): array
    {
        return [
            AddressesRepository::class,
            AddressTypesRepository::class,
            ConfigCategoriesRepository::class,
            ConfigsRepository::class,
            CountriesRepository::class,
            InvoiceItemsRepository::class,
            InvoiceNumbersRepository::class,
            InvoicesRepository::class,
            PaymentGatewaysRepository::class,
            PaymentItemsRepository::class,
            PaymentMetaRepository::class,
            PaymentsRepository::class,
            UsersRepository::class,
        ];
    }

    protected function requiredSeeders(): array
    {
        return [
            AddressTypesSeeder::class,
            ApplicationConfigsSeeder::class,
            ConfigsSeeder::class,
        ];
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->invoiceGenerator = $this->inject(InvoiceGenerator::class);
        $this->invoiceIssuer = $this->inject(InvoiceIssuer::class);
        $this->peppolInvoiceGenerator = $this->inject(PeppolInvoiceGenerator::class);
        $this->electronicInvoicingPolicy = $this->inject(ElectronicInvoicingPolicy::class);
        $this->paymentsRepository = $this->getRepository(PaymentsRepository::class);
        $this->countriesRepository = $this->getRepository(CountriesRepository::class);

        if (!$this->countriesRepository->findByIsoCode('SK')) {
            $this->countriesRepository->add('SK', 'Slovensko', null);
        }
        if (!$this->countriesRepository->findByIsoCode('CZ')) {
            $this->countriesRepository->add('CZ', 'Česko', null);
        }

        $configsRepository = $this->getRepository(ConfigsRepository::class);
        $supplierConfigs = [
            'supplier_name' => 'Test supplier s.r.o.',
            'supplier_address' => 'Supplier street 1',
            'supplier_city' => 'Bratislava',
            'supplier_zip' => '81101',
            'supplier_id' => '12345678',
            'supplier_tax_id' => '2020123456',
            'supplier_vat_id' => 'SK2020123456',
            'supplier_iban' => 'SK31 1200 0000 1987 4263 7541',
            'business_register_detail' => 'Spoločnosť zapísaná v OR Mestského súdu Bratislava III, oddiel Sro, vložka č. 12345/B',
        ];
        foreach ($supplierConfigs as $name => $value) {
            $config = $configsRepository->findBy('name', $name);
            $configsRepository->update($config, ['value' => $value]);
        }
    }

    public function tearDown(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom(null);
        parent::tearDown();
    }

    public function testNotApplicableIfDisabled(): void
    {
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');

        $this->assertSame(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
    }

    public function testNotApplicableBeforeEnabledFrom(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('+1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');

        $this->assertSame(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
    }

    public function testTotalsMatchPaidAmount(): void
    {
        // 7.99 / 1.23 = 6.4959 => net 6.50; 6.50 * 23% = 1.495 would round VAT to 1.50 and total to 8.00
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(
            companyId: '87654321',
            companyTaxId: '2021987654',
            items: [new DonationPaymentItem('Subscription', 7.99, 23)],
        );

        $xml = $this->parse($this->peppolInvoiceGenerator->generate($invoice));

        $this->assertEquals(6.50, (float) $xml->xpath('//cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount')[0]);
        $this->assertEquals(1.49, (float) $xml->xpath('/inv:Invoice/cac:TaxTotal/cbc:TaxAmount')[0]);
        $this->assertEquals(7.99, (float) $xml->xpath('//cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount')[0]);
        $this->assertEquals(7.99, (float) $xml->xpath('//cac:LegalMonetaryTotal/cbc:PrepaidAmount')[0]);
    }

    public function testPaymentMeansFallback(): void
    {
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');

        $xml = $this->parse($this->peppolInvoiceGenerator->generate($invoice));

        $this->assertSame('ZZZ', (string) $xml->xpath('//cac:PaymentMeans/cbc:PaymentMeansCode')[0]);
        $this->assertSame($invoice->variable_symbol, (string) $xml->xpath('//cac:PaymentMeans/cbc:PaymentID')[0]);
        $this->assertEmpty($xml->xpath('//cac:PaymentMeans/cac:PayeeFinancialAccount'));
    }

    public function testPaymentMeansCard(): void
    {
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654', paymentGatewayCode: Comfortpay::GATEWAY_CODE);

        $xml = $this->parse($this->peppolInvoiceGenerator->generate($invoice));

        $this->assertSame('48', (string) $xml->xpath('//cac:PaymentMeans/cbc:PaymentMeansCode')[0]);
        $this->assertEmpty($xml->xpath('//cac:PaymentMeans/cac:PayeeFinancialAccount'));
    }

    public function testPaymentMeansCreditTransfer(): void
    {
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654', paymentGatewayCode: BankTransfer::GATEWAY_CODE);

        $xml = $this->parse($this->peppolInvoiceGenerator->generate($invoice));

        $this->assertSame('30', (string) $xml->xpath('//cac:PaymentMeans/cbc:PaymentMeansCode')[0]);
        $this->assertSame('SK3112000000198742637541', (string) $xml->xpath('//cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID')[0]);
    }

    public function testPaymentMeansCreditTransferWithoutIban(): void
    {
        $configsRepository = $this->getRepository(ConfigsRepository::class);
        $config = $configsRepository->findBy('name', 'supplier_iban');
        $configsRepository->update($config, ['value' => null]);

        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654', paymentGatewayCode: BankTransfer::GATEWAY_CODE);

        $xml = $this->parse($this->peppolInvoiceGenerator->generate($invoice));

        $this->assertSame('ZZZ', (string) $xml->xpath('//cac:PaymentMeans/cbc:PaymentMeansCode')[0]);
        $this->assertEmpty($xml->xpath('//cac:PaymentMeans/cac:PayeeFinancialAccount'));
    }

    public function testGenerateInvoiceXmlAsString(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');

        $xmlString = $this->invoiceGenerator->generateInvoiceXmlAsString($invoice->related('payments')->fetch());

        $xml = $this->parse($xmlString);
        $this->assertSame($invoice->invoice_number->number, (string) $xml->xpath('/inv:Invoice/cbc:ID')[0]);
        $this->assertSame($xmlString, $this->inject(InMemoryElectronicInvoiceXmlStorage::class)->load($invoice));
    }

    public function testGenerateInvoiceXmlAsStringReturnsStoredXml(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');
        $this->inject(InMemoryElectronicInvoiceXmlStorage::class)->store($invoice, '<Invoice>stored</Invoice>');

        $xmlString = $this->invoiceGenerator->generateInvoiceXmlAsString($invoice->related('payments')->fetch());

        $this->assertSame('<Invoice>stored</Invoice>', $xmlString);
    }

    public function testGenerateInvoiceXmlAsStringNotApplicable(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: null, companyTaxId: null);

        $this->expectException(InvoiceGenerationException::class);
        $this->invoiceGenerator->generateInvoiceXmlAsString($invoice->related('payments')->fetch());
    }

    public function testNotApplicableWithoutCompanyId(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: null, companyTaxId: '2021987654');

        $this->assertSame(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
    }

    public function testNotApplicableWithoutEndpoint(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: null);

        $this->assertSame(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
    }

    public function testGenerate(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654', companyVatId: 'SK2021987654');
        $this->assertSame(InvoiceIssueModeEnum::Electronic->value, $invoice->issue_mode);

        $xml = $this->parse($this->peppolInvoiceGenerator->generate($invoice));

        $this->assertSame($invoice->invoice_number->number, (string) $xml->xpath('/inv:Invoice/cbc:ID')[0]);
        $this->assertSame('380', (string) $xml->xpath('//cbc:InvoiceTypeCode')[0]);

        $supplierEndpoint = $xml->xpath('//cac:AccountingSupplierParty/cac:Party/cbc:EndpointID')[0];
        $this->assertSame('2020123456', (string) $supplierEndpoint);
        $this->assertSame('0245', (string) $supplierEndpoint['schemeID']);

        $buyerEndpoint = $xml->xpath('//cac:AccountingCustomerParty/cac:Party/cbc:EndpointID')[0];
        $this->assertSame('2021987654', (string) $buyerEndpoint);
        $this->assertSame('0245', (string) $buyerEndpoint['schemeID']);
        $supplierCompanyId = $xml->xpath('//cac:AccountingSupplierParty//cac:PartyLegalEntity/cbc:CompanyID')[0];
        $this->assertSame('12345678', (string) $supplierCompanyId);
        $this->assertSame('0158', (string) $supplierCompanyId['schemeID']);
        $this->assertSame(
            'Spoločnosť zapísaná v OR Mestského súdu Bratislava III, oddiel Sro, vložka č. 12345/B',
            (string) $xml->xpath('//cac:AccountingSupplierParty//cac:PartyLegalEntity/cbc:CompanyLegalForm')[0],
        );
        $this->assertEmpty($xml->xpath('//cac:AccountingCustomerParty//cac:PartyLegalEntity/cbc:CompanyLegalForm'));
        $buyerCompanyId = $xml->xpath('//cac:AccountingCustomerParty//cac:PartyLegalEntity/cbc:CompanyID')[0];
        $this->assertSame('87654321', (string) $buyerCompanyId);
        $this->assertSame('0158', (string) $buyerCompanyId['schemeID']);
        $this->assertSame('SK2021987654', (string) $xml->xpath('//cac:AccountingCustomerParty//cac:PartyTaxScheme/cbc:CompanyID')[0]);

        $lines = $xml->xpath('//cac:InvoiceLine');
        $this->assertCount(2, $lines);
        $this->assertSame('Support 1', (string) $xml->xpath('//cac:InvoiceLine[1]/cac:Item/cbc:Name')[0]);
        $this->assertSame('S', (string) $xml->xpath('//cac:InvoiceLine[1]//cac:ClassifiedTaxCategory/cbc:ID')[0]);

        // 2 x 10.00 net @ 23% + 1 x 5.00 net @ 0%
        $this->assertEquals(4.60, (float) $xml->xpath('/inv:Invoice/cac:TaxTotal/cbc:TaxAmount')[0]);
        $this->assertEquals(25.00, (float) $xml->xpath('//cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount')[0]);
        $this->assertEquals(29.60, (float) $xml->xpath('//cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount')[0]);
        $this->assertEquals(29.60, (float) $xml->xpath('//cac:LegalMonetaryTotal/cbc:PrepaidAmount')[0]);
        $this->assertEquals(0, (float) $xml->xpath('//cac:LegalMonetaryTotal/cbc:PayableAmount')[0]);
    }

    public function testNotApplicableForForeignBuyer(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(
            companyId: '12345678',
            companyTaxId: '1234567890',
            companyVatId: 'CZ12345678',
            countryCode: 'CZ',
        );

        $this->assertSame(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
    }

    public function testNotApplicableForReverseCharge(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(
            companyId: '12345678',
            companyTaxId: '1234567890',
            companyVatId: 'CZ12345678',
            countryCode: 'CZ',
            reverseCharge: true,
        );

        $this->assertSame(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
    }

    public static function appliesToAddressDataProvider(): array
    {
        return [
            'DomesticCompany' => [
                'companyId' => '87654321',
                'companyTaxId' => '2021987654',
                'countryCode' => 'SK',
                'deliveryDate' => 'now',
                'expected' => true,
            ],
            'BeforeEnabledFrom' => [
                'companyId' => '87654321',
                'companyTaxId' => '2021987654',
                'countryCode' => 'SK',
                'deliveryDate' => '-2 days',
                'expected' => false,
            ],
            'WithoutCompanyId' => [
                'companyId' => null,
                'companyTaxId' => '2021987654',
                'countryCode' => 'SK',
                'deliveryDate' => 'now',
                'expected' => false,
            ],
            'WithoutEndpoint' => [
                'companyId' => '87654321',
                'companyTaxId' => null,
                'countryCode' => 'SK',
                'deliveryDate' => 'now',
                'expected' => false,
            ],
            'ForeignBuyer' => [
                'companyId' => '12345678',
                'companyTaxId' => '1234567890',
                'countryCode' => 'CZ',
                'deliveryDate' => 'now',
                'expected' => false,
            ],
        ];
    }

    #[DataProvider('appliesToAddressDataProvider')]
    public function testAppliesToAddress(
        ?string $companyId,
        ?string $companyTaxId,
        string $countryCode,
        string $deliveryDate,
        bool $expected,
    ): void {
        $user = $this->inject(UserManager::class)->addNewUser('peppol@example.com', false, 'unknown', null, false);
        $address = $this->getRepository(AddressesRepository::class)->add(
            $user,
            'invoice',
            'Someone',
            'Somewhat',
            'Buyer street',
            '42',
            'Košice',
            '04001',
            $this->countriesRepository->findByIsoCode($countryCode)->id,
            null,
            'Buyer company s.r.o.',
            $companyId,
            $companyTaxId,
        );
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');

        $applies = $this->electronicInvoicingPolicy->appliesToAddress($address, new DateTime($deliveryDate));

        $this->assertSame($expected, $applies);
    }

    public static function mailAttachmentsDataProvider(): array
    {
        return [
            'PdfInvoice_ShouldAttachPdf' => [
                'companyTaxId' => null,
                'allowXml' => false,
                'allowPdfPreview' => false,
                'expectedExtensions' => ['pdf'],
            ],
            'ElectronicInvoice_ShouldAttachNothing' => [
                'companyTaxId' => '2021987654',
                'allowXml' => false,
                'allowPdfPreview' => false,
                'expectedExtensions' => [],
            ],
            'ElectronicInvoiceWithXml_ShouldAttachXml' => [
                'companyTaxId' => '2021987654',
                'allowXml' => true,
                'allowPdfPreview' => false,
                'expectedExtensions' => ['xml'],
            ],
            'ElectronicInvoiceWithPdfPreview_ShouldAttachPdfPreview' => [
                'companyTaxId' => '2021987654',
                'allowXml' => false,
                'allowPdfPreview' => true,
                'expectedExtensions' => ['pdf'],
            ],
            'ElectronicInvoiceWithBoth_ShouldAttachPdfPreviewAndXml' => [
                'companyTaxId' => '2021987654',
                'allowXml' => true,
                'allowPdfPreview' => true,
                'expectedExtensions' => ['pdf', 'xml'],
            ],
        ];
    }

    #[DataProvider('mailAttachmentsDataProvider')]
    public function testMailAttachments(
        ?string $companyTaxId,
        bool $allowXml,
        bool $allowPdfPreview,
        array $expectedExtensions,
    ): void {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: $companyTaxId);
        $payment = $invoice->related('payments')->fetch();

        $invoiceMailAttachments = new InvoiceMailAttachments($this->invoiceGenerator, $this->invoiceIssuer, $this->paymentsRepository);
        $invoiceMailAttachments->allowElectronicInvoiceXml($allowXml);
        $invoiceMailAttachments->allowElectronicInvoicePdfPreview($allowPdfPreview);
        $attachments = $invoiceMailAttachments->get($payment);

        $expectedFiles = [];
        foreach ($expectedExtensions as $extension) {
            $expectedFiles[] = $payment->variable_symbol . '.' . $extension;
        }
        $this->assertSame($expectedFiles, array_column($attachments, 'file'));
    }

    public function testMailAttachmentsWithoutXmlWhenStorageFails(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');
        $payment = $invoice->related('payments')->fetch();
        $this->inject(InMemoryElectronicInvoiceXmlStorage::class)->setFailing(true);

        $invoiceMailAttachments = new InvoiceMailAttachments($this->invoiceGenerator, $this->invoiceIssuer, $this->paymentsRepository);
        $invoiceMailAttachments->allowElectronicInvoiceXml(true);
        $attachments = $invoiceMailAttachments->get($payment);

        $this->assertSame([], $attachments);
    }

    public static function renderedPdfDataProvider(): array
    {
        return [
            'ElectronicInvoice_ShouldRenderPreview' => [
                'companyTaxId' => '2021987654',
                'expectedPreview' => true,
            ],
            'PdfInvoice_ShouldRenderRegularPdf' => [
                'companyTaxId' => null,
                'expectedPreview' => false,
            ],
        ];
    }

    #[DataProvider('renderedPdfDataProvider')]
    public function testRenderedPdfIsPreviewOnlyForElectronicInvoice(?string $companyTaxId, bool $expectedPreview): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: $companyTaxId);
        $payment = $invoice->related('payments')->fetch();

        $pdf = $this->invoiceGenerator->renderInvoicePDF($payment->user, $payment);

        $this->assertSame($expectedPreview, (bool) $pdf->getMPDF()->showWatermarkText);
    }

    public function testZipContainsXmlOfElectronicInvoice(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $pdfInvoice = $this->createInvoice(
            companyId: null,
            companyTaxId: null,
            paymentGatewayCode: BankTransfer::GATEWAY_CODE,
            email: 'pdf@example.com',
        );
        $electronicInvoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');
        $pdfPayment = $pdfInvoice->related('payments')->fetch();
        $electronicPayment = $electronicInvoice->related('payments')->fetch();

        $zipFile = $this->inject(InvoiceZipGenerator::class)->generate([$pdfPayment, $electronicPayment]);

        $zip = new ZipArchive();
        $zip->open($zipFile);

        $this->assertSame(2, $zip->numFiles);
        $this->assertNotFalse($zip->locateName('invoices/' . $pdfInvoice->invoice_number->number . '.pdf'));
        $this->assertSame(
            $this->invoiceGenerator->generateInvoiceXmlAsString($electronicPayment),
            $zip->getFromName('invoices/' . $electronicInvoice->invoice_number->number . '.xml'),
        );
        $zip->close();
        unlink($zipFile);
    }

    public function testUserDataDownloadContainsXmlOfElectronicInvoice(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom('-1 day');
        $invoice = $this->createInvoice(companyId: '87654321', companyTaxId: '2021987654');
        $payment = $invoice->related('payments')->fetch();
        $number = $invoice->invoice_number->number;

        $files = $this->inject(InvoicesUserDataProvider::class)->downloadAttachments($payment->user_id);

        $this->assertSame([$number . '.pdf', $number . '.xml'], array_keys($files));
        $this->assertSame(
            $this->invoiceGenerator->generateInvoiceXmlAsString($payment),
            file_get_contents($files[$number . '.xml']),
        );
    }

    private function createInvoice(
        ?string $companyId,
        ?string $companyTaxId,
        ?string $companyVatId = null,
        string $countryCode = 'SK',
        bool $reverseCharge = false,
        ?array $items = null,
        string $paymentGatewayCode = 'test',
        string $email = 'peppol@example.com',
    ): ActiveRow {
        $userManager = $this->inject(UserManager::class);
        $user = $userManager->addNewUser($email, false, 'unknown', null, false);
        $this->getRepository(UsersRepository::class)->update($user, ['invoice' => true]);

        $this->getRepository(AddressesRepository::class)->add(
            $user,
            'invoice',
            'Someone',
            'Somewhat',
            'Buyer street',
            '42',
            'Košice',
            '04001',
            $this->countriesRepository->findByIsoCode($countryCode)->id,
            null,
            'Buyer company s.r.o.',
            $companyId,
            $companyTaxId,
            $companyVatId,
        );

        $vat = $reverseCharge ? 0 : 23;
        $items ??= [
            new DonationPaymentItem('Support 1', $reverseCharge ? 10 : 12.30, $vat, count: 2),
            new DonationPaymentItem('Support 2', 5, 0),
        ];
        $paymentItemContainer = (new PaymentItemContainer())->addItems($items);

        $paymentGatewaysRepository = $this->getRepository(PaymentGatewaysRepository::class);
        $paymentGateway = $paymentGatewaysRepository->findByCode($paymentGatewayCode);
        if (!$paymentGateway) {
            $paymentGateway = $paymentGatewaysRepository->add($paymentGatewayCode, $paymentGatewayCode);
        }
        $payment = $this->paymentsRepository->add(
            null,
            $paymentGateway,
            $user,
            $paymentItemContainer,
            null,
            $paymentItemContainer->totalPrice(),
        );
        $this->paymentsRepository->updateStatus($payment, PaymentStatusEnum::Paid->value);
        $this->paymentsRepository->update($payment, ['paid_at' => new DateTime()]);
        $payment = $this->paymentsRepository->find($payment->id);

        if ($reverseCharge) {
            $this->getRepository(PaymentMetaRepository::class)->add($payment, 'vat_mode', 'b2b_reverse_charge');
        }

        $this->invoiceGenerator->generate($user, $this->paymentsRepository->find($payment->id));

        return $this->paymentsRepository->find($payment->id)->invoice;
    }

    private function parse(string $xml): SimpleXMLElement
    {
        $element = new SimpleXMLElement($xml);
        $element->registerXPathNamespace('inv', 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $element->registerXPathNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $element->registerXPathNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        return $element;
    }
}
