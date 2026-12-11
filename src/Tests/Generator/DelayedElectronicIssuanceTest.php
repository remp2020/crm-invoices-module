<?php

namespace Crm\InvoicesModule\Tests\Generator;

use Crm\ApplicationModule\Models\Event\LazyEventEmitter;
use Crm\ApplicationModule\Repositories\ConfigsRepository;
use Crm\ApplicationModule\Tests\DatabaseTestCase;
use Crm\InvoicesModule\Commands\IssuePendingElectronicInvoicesCommand;
use Crm\InvoicesModule\Events\InvoiceIssueNotificationParamsHandler;
use Crm\InvoicesModule\Models\Generator\InvoicePendingConfirmationException;
use Crm\InvoicesModule\Models\Invoice\InvoiceChangedException;
use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssueModeEnum;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssuer;
use Crm\InvoicesModule\Models\Invoice\PaymentInvoiceStatusResolver;
use Crm\InvoicesModule\Models\Invoice\SkElectronicInvoicingPolicy;
use Crm\InvoicesModule\Repositories\InvoiceItemsRepository;
use Crm\InvoicesModule\Repositories\InvoiceNumbersRepository;
use Crm\InvoicesModule\Repositories\InvoicesRepository;
use Crm\InvoicesModule\Seeders\AddressTypesSeeder;
use Crm\InvoicesModule\Seeders\ConfigsSeeder;
use Crm\PaymentsModule\Models\Payment\PaymentStatusEnum;
use Crm\PaymentsModule\Models\PaymentItem\PaymentItemContainer;
use Crm\PaymentsModule\Repositories\PaymentGatewaysRepository;
use Crm\PaymentsModule\Repositories\PaymentItemsRepository;
use Crm\PaymentsModule\Repositories\PaymentMetaRepository;
use Crm\PaymentsModule\Repositories\PaymentMethodsRepository;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\PaymentsModule\Repositories\RecurrentPaymentsRepository;
use Crm\UsersModule\Events\NotificationEvent;
use Crm\UsersModule\Events\PreNotificationEvent;
use Crm\UsersModule\Models\Auth\UserManager;
use Crm\UsersModule\Repositories\AddressTypesRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\CountriesRepository;
use Crm\UsersModule\Repositories\UsersRepository;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Tomaj\Hermes\Dispatcher;
use Tomaj\Hermes\Driver\DriverInterface;
use Tomaj\Hermes\Handler\HandlerInterface;
use Tomaj\Hermes\MessageInterface;

class DelayedElectronicIssuanceTest extends DatabaseTestCase
{
    private ActiveRow $user;
    private ActiveRow $paymentGateway;

    private InvoiceIssuer $invoiceIssuer;
    private SkElectronicInvoicingPolicy $electronicInvoicingPolicy;
    private InvoiceDetailsConfirmation $invoiceDetailsConfirmation;

    private AddressesRepository $addressesRepository;
    private ConfigsRepository $configsRepository;
    private InvoiceNumbersRepository $invoiceNumbersRepository;
    private PaymentMetaRepository $paymentMetaRepository;
    private PaymentsRepository $paymentsRepository;
    private RecurrentPaymentsRepository $recurrentPaymentsRepository;
    private UsersRepository $usersRepository;

    protected function requiredRepositories(): array
    {
        return [
            AddressesRepository::class,
            AddressTypesRepository::class,
            ConfigsRepository::class,
            CountriesRepository::class,
            InvoiceItemsRepository::class,
            InvoiceNumbersRepository::class,
            InvoicesRepository::class,
            PaymentGatewaysRepository::class,
            PaymentItemsRepository::class,
            PaymentMetaRepository::class,
            PaymentMethodsRepository::class,
            PaymentsRepository::class,
            RecurrentPaymentsRepository::class,
            UsersRepository::class,
        ];
    }

    protected function requiredSeeders(): array
    {
        return [
            AddressTypesSeeder::class,
            ConfigsSeeder::class,
        ];
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->invoiceIssuer = $this->inject(InvoiceIssuer::class);
        $this->electronicInvoicingPolicy = $this->inject(SkElectronicInvoicingPolicy::class);
        $this->invoiceDetailsConfirmation = $this->inject(InvoiceDetailsConfirmation::class);

        $this->addressesRepository = $this->getRepository(AddressesRepository::class);
        $this->configsRepository = $this->getRepository(ConfigsRepository::class);
        $this->invoiceNumbersRepository = $this->getRepository(InvoiceNumbersRepository::class);
        $this->paymentMetaRepository = $this->getRepository(PaymentMetaRepository::class);
        $this->paymentsRepository = $this->getRepository(PaymentsRepository::class);
        $this->recurrentPaymentsRepository = $this->getRepository(RecurrentPaymentsRepository::class);
        $this->usersRepository = $this->getRepository(UsersRepository::class);

        $this->user = $this->inject(UserManager::class)->addNewUser('example@example.com', false, 'unknown', null, false);
        $this->usersRepository->update($this->user, [
            'invoice' => true,
            'disable_auto_invoice' => false,
        ]);
        $this->paymentGateway = $this->getRepository(PaymentGatewaysRepository::class)->add('test', 'test', 10, true, true);

        $this->electronicInvoicingPolicy->setEnabledFrom('-1 month');
        $this->invoiceDetailsConfirmation->setIssueDelay('3 days');
    }

    public function tearDown(): void
    {
        $this->electronicInvoicingPolicy->setEnabledFrom(null);
        $this->invoiceDetailsConfirmation->setIssueDelay(null);
        parent::tearDown();
    }

    public function testScheduledIssueAt(): void
    {
        $paidAt = new DateTime('2027-01-10 23:30:00');
        $payment = $this->addPayment($paidAt);

        $this->assertEquals(new DateTime('2027-01-13 23:30:00'), $this->invoiceDetailsConfirmation->scheduledIssueAt($payment));

        $this->invoiceDetailsConfirmation->setIssueDelay(null);

        $this->assertEquals($paidAt, $this->invoiceDetailsConfirmation->scheduledIssueAt($payment));
    }

    public function testPendingElectronicInvoiceIsNotIssued(): void
    {
        $this->addInvoiceAddress();
        $payment = $this->addPayment(new DateTime('-1 hour'));

        $this->assertPending($payment);

        $payment = $this->paymentsRepository->find($payment->id);
        $this->assertNull($payment->invoice_id);
        $this->assertNull($payment->invoice_number_id);
    }

    public function testPendingElectronicInvoicePreRegistersNumberForBackdatedPdf(): void
    {
        $config = $this->configsRepository->findBy('name', 'generate_invoice_number_for_paid_payment');
        $this->configsRepository->update($config, ['value' => true]);
        $address = $this->addInvoiceAddress();
        $payment = $this->addPayment(new DateTime('-1 hour'));

        $this->assertPending($payment);
        $this->assertPending($payment);

        $payment = $this->paymentsRepository->find($payment->id);
        $preRegisteredNumberId = $payment->invoice_number_id;
        $this->assertNotNull($preRegisteredNumberId);
        $this->assertEquals(1, $this->invoiceNumbersRepository->totalCount());

        $this->addressesRepository->update($address, ['company_tax_id' => null]);
        $invoice = $this->invoiceIssuer->issue($payment);

        $this->assertEquals(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
        $this->assertEquals($preRegisteredNumberId, $invoice->invoice_number_id);
    }

    public function testDueElectronicInvoiceIsIssued(): void
    {
        $this->addInvoiceAddress();
        $payment = $this->addPayment(new DateTime('-4 days'));

        $invoice = $this->invoiceIssuer->issue($payment);

        $this->assertEquals(InvoiceIssueModeEnum::Electronic->value, $invoice->issue_mode);
        $this->assertEqualsWithDelta(new DateTime(), $invoice->created_date, 5);
    }

    public function testPdfInvoiceIsNotDelayed(): void
    {
        $this->addInvoiceAddress(taxId: null);
        $payment = $this->addPayment(new DateTime('-1 hour'));

        $invoice = $this->invoiceIssuer->issue($payment);

        $this->assertEquals(InvoiceIssueModeEnum::Pdf->value, $invoice->issue_mode);
    }

    public function testConfirmedElectronicInvoiceIsIssued(): void
    {
        $this->addInvoiceAddress();
        $payment = $this->addPayment(new DateTime('-1 hour'));
        $this->invoiceDetailsConfirmation->confirmPayment($payment);

        $invoice = $this->invoiceIssuer->issue($payment);

        $this->assertEquals(InvoiceIssueModeEnum::Electronic->value, $invoice->issue_mode);
    }

    public function testPdfInvoiceReplacedByElectronicInvoice(): void
    {
        $address = $this->addInvoiceAddress(taxId: null);
        $payment = $this->addPayment(new DateTime('-1 hour'));
        $pdfInvoice = $this->invoiceIssuer->issue($payment);
        $this->addressesRepository->update($address, ['company_tax_id' => '2012345678']);

        $this->invoiceDetailsConfirmation->confirmPayment($payment);
        $invoice = $this->invoiceIssuer->reissueAsElectronic($this->paymentsRepository->find($payment->id));

        $this->assertEquals(InvoiceIssueModeEnum::Pdf->value, $pdfInvoice->issue_mode);
        $this->assertEquals(InvoiceIssueModeEnum::Electronic->value, $invoice->issue_mode);
        $this->assertNotEquals($pdfInvoice->invoice_number_id, $invoice->invoice_number_id);
        $this->assertEquals($pdfInvoice->invoice_number_id, $this->getRepository(InvoicesRepository::class)->find($pdfInvoice->id)->invoice_number_id);
        $this->assertEquals($invoice->id, $this->paymentsRepository->find($payment->id)->invoice_id);
    }

    public function testElectronicInvoiceIsNotReplaced(): void
    {
        $this->addInvoiceAddress();
        $payment = $this->addPayment(new DateTime('-1 hour'));
        $this->invoiceDetailsConfirmation->confirmPayment($payment);
        $invoice = $this->invoiceIssuer->issue($payment);
        $payment = $this->paymentsRepository->find($payment->id);

        try {
            $this->invoiceIssuer->reissueAsElectronic($payment);
            $this->fail('Electronic invoice should never be replaced.');
        } catch (\LogicException) {
        }

        $this->assertEquals(InvoiceIssueModeEnum::Electronic->value, $invoice->issue_mode);
        $this->assertEquals($invoice->id, $this->paymentsRepository->find($payment->id)->invoice_id);
    }

    public function testPdfInvoiceReplacementRefusedWhenInvoiceChanged(): void
    {
        $address = $this->addInvoiceAddress(taxId: null);
        $payment = $this->addPayment(new DateTime('-1 hour'));
        $this->invoiceIssuer->issue($payment);
        $this->addressesRepository->update($address, ['company_tax_id' => '2012345678']);
        $this->invoiceDetailsConfirmation->confirmPayment($payment);
        $payment = $this->paymentsRepository->find($payment->id);

        $this->paymentsRepository->getTable()->where('id', $payment->id)->update(['invoice_id' => null]);

        try {
            $this->invoiceIssuer->reissueAsElectronic($payment);
            $this->fail('Replacement of a changed invoice should be refused.');
        } catch (InvoiceChangedException) {
        }

        $this->assertNull($this->paymentsRepository->find($payment->id)->invoice_id);
        $this->assertEquals(1, $this->getRepository(InvoicesRepository::class)->totalCount());
    }

    public function testPdfInvoiceRelinkedWhenReplacementFails(): void
    {
        $address = $this->addInvoiceAddress(taxId: null);
        $payment = $this->addPayment(new DateTime('-1 hour'));
        $pdfInvoice = $this->invoiceIssuer->issue($payment);
        $payment = $this->paymentsRepository->find($payment->id);

        $this->addressesRepository->update($address, ['company_tax_id' => '2012345678']);

        try {
            $this->invoiceIssuer->reissueAsElectronic($payment);
            $this->fail('Replacement with unconfirmed invoice details should fail.');
        } catch (InvoicePendingConfirmationException) {
        }

        $payment = $this->paymentsRepository->find($payment->id);
        $this->assertEquals($pdfInvoice->id, $payment->invoice_id);
        $this->assertEquals($pdfInvoice->invoice_number_id, $payment->invoice_number_id);
    }

    public static function recurrentChargeDataProvider(): array
    {
        return [
            'SameCompanyIds_ShouldIssue' => [
                'parentInvoiced' => true,
                'changedTaxId' => null,
                'shouldIssue' => true,
            ],
            'ChangedTaxId_ShouldWait' => [
                'parentInvoiced' => true,
                'changedTaxId' => '2099999999',
                'shouldIssue' => false,
            ],
            'ParentWithoutInvoice_ShouldWait' => [
                'parentInvoiced' => false,
                'changedTaxId' => null,
                'shouldIssue' => false,
            ],
        ];
    }

    #[DataProvider('recurrentChargeDataProvider')]
    public function testRecurrentCharge(bool $parentInvoiced, ?string $changedTaxId, bool $shouldIssue): void
    {
        $address = $this->addInvoiceAddress();
        $parentPayment = $this->addPayment(new DateTime('-10 days'));
        if ($parentInvoiced) {
            $this->invoiceIssuer->issue($parentPayment);
        }

        $payment = $this->addPayment(new DateTime('-1 hour'));
        $this->addRecurrentCharge($parentPayment, $payment);

        if ($changedTaxId !== null) {
            $this->addressesRepository->update($address, ['company_tax_id' => $changedTaxId]);
        }

        if (!$shouldIssue) {
            $this->expectException(InvoicePendingConfirmationException::class);
        }
        $invoice = $this->invoiceIssuer->issue($payment);

        $this->assertEquals(InvoiceIssueModeEnum::Electronic->value, $invoice->issue_mode);
    }

    public function testConfirmOnlyPendingPayments(): void
    {
        $this->addInvoiceAddress();
        $pendingPayment = $this->addPayment(new DateTime('-1 hour'));
        $duePayment = $this->addPayment(new DateTime('-4 days'));
        $beforeEnabledFromPayment = $this->addPayment(new DateTime('-2 months'));

        $dispatcher = new Dispatcher($this->inject(DriverInterface::class));
        $issueInvoiceHandler = $this->createMock(HandlerInterface::class);
        $issueInvoiceHandler->expects($this->once())
            ->method('handle')
            ->with($this->callback(function (MessageInterface $message) use ($pendingPayment) {
                return $message->getPayload()['payment_id'] === $pendingPayment->id;
            }))
            ->willReturn(true);
        $dispatcher->registerHandler('generate_invoice', $issueInvoiceHandler);

        $this->invoiceDetailsConfirmation->confirm($this->user);
        $dispatcher->handle();

        $this->assertTrue($this->paymentMetaRepository->exists($pendingPayment, InvoiceDetailsConfirmation::PAYMENT_META_KEY));
        $this->assertFalse($this->paymentMetaRepository->exists($duePayment, InvoiceDetailsConfirmation::PAYMENT_META_KEY));
        $this->assertFalse($this->paymentMetaRepository->exists($beforeEnabledFromPayment, InvoiceDetailsConfirmation::PAYMENT_META_KEY));
    }

    public function testStatusOfPendingElectronicInvoice(): void
    {
        $this->addInvoiceAddress();
        $paidAt = new DateTime('-1 hour');
        $payment = $this->addPayment($paidAt);
        $resolver = $this->inject(PaymentInvoiceStatusResolver::class);

        $status = $resolver->resolve($payment);

        $this->assertEquals(InvoiceIssueModeEnum::Electronic, $status->getIssueMode());
        $this->assertEqualsWithDelta($paidAt->modifyClone('+3 days'), $status->pendingConfirmationUntil, 1);
        $this->assertFalse($status->isGeneratable());

        $this->invoiceDetailsConfirmation->confirmPayment($payment);
        $status = $resolver->resolve($payment);

        $this->assertNull($status->pendingConfirmationUntil);
        $this->assertTrue($status->isGeneratable());
    }

    public function testCommandIssuesDueInvoices(): void
    {
        $this->addInvoiceAddress();
        $pendingPayment = $this->addPayment(new DateTime('-1 hour'));
        $duePayment = $this->addPayment(new DateTime('-4 days'));

        $tester = new CommandTester($this->inject(IssuePendingElectronicInvoicesCommand::class));
        $tester->execute([]);

        $this->assertNull($this->paymentsRepository->find($pendingPayment->id)->invoice_id);
        $invoice = $this->paymentsRepository->find($duePayment->id)->invoice;
        $this->assertEquals(InvoiceIssueModeEnum::Electronic->value, $invoice->issue_mode);
        $this->assertStringContainsString('Issued: 1, pending: 1', $tester->getDisplay());
    }

    public function testCommandSkipsPdfInvoices(): void
    {
        $this->addInvoiceAddress(taxId: null);
        $payment = $this->addPayment(new DateTime('-4 days'));

        $tester = new CommandTester($this->inject(IssuePendingElectronicInvoicesCommand::class));
        $tester->execute([]);

        $this->assertNull($this->paymentsRepository->find($payment->id)->invoice_id);
    }

    public function testNotificationParams(): void
    {
        $this->addInvoiceAddress();
        $paidAt = new DateTime('-1 hour');
        $payment = $this->addPayment($paidAt);
        $notificationEvent = new NotificationEvent(
            $this->inject(LazyEventEmitter::class),
            $this->user,
            'payment_received',
            ['payment' => ['id' => $payment->id]],
        );

        $this->inject(InvoiceIssueNotificationParamsHandler::class)->handle(new PreNotificationEvent($notificationEvent));

        $this->assertEquals([
            'issue_mode' => InvoiceIssueModeEnum::Electronic->value,
            'issue_at' => $paidAt->modifyClone('+3 days')->format(DATE_RFC3339),
        ], $notificationEvent->getParams()['invoice']);
    }

    private function assertPending(ActiveRow $payment): void
    {
        try {
            $this->invoiceIssuer->issue($payment);
            $this->fail('Electronic invoice should wait for the confirmation.');
        } catch (InvoicePendingConfirmationException) {
        }
    }

    private function addPayment(DateTime $paidAt): ActiveRow
    {
        $payment = $this->paymentsRepository->add(
            null,
            $this->paymentGateway,
            $this->user,
            new PaymentItemContainer(),
            null,
            1,
            $paidAt,
        );
        $this->paymentsRepository->updateStatus($payment, PaymentStatusEnum::Paid->value);
        $this->paymentsRepository->update($payment, ['paid_at' => $paidAt]);

        return $this->paymentsRepository->find($payment->id);
    }

    private function addRecurrentCharge(ActiveRow $parentPayment, ActiveRow $payment): void
    {
        $paymentMethod = $this->getRepository(PaymentMethodsRepository::class)
            ->add($this->user->id, $this->paymentGateway->id, 'token');
        $recurrentPayment = $this->recurrentPaymentsRepository->add(
            $paymentMethod,
            $parentPayment,
            $payment->paid_at,
            null,
            0,
        );
        $this->recurrentPaymentsRepository->update($recurrentPayment, ['payment_id' => $payment->id]);
    }

    private function addInvoiceAddress(?string $taxId = '2012345678'): ActiveRow
    {
        $countriesRepository = $this->getRepository(CountriesRepository::class);
        $country = $countriesRepository->findByIsoCode('SK');
        if (!$country) {
            $country = $countriesRepository->add('SK', 'Slovensko', null);
        }

        return $this->addressesRepository->add(
            $this->user,
            'invoice',
            'Someone',
            'Somewhat',
            'Very Long Street',
            '42',
            'Neverville',
            '13579',
            $country->id,
            '+99987654321',
            'Acme Corporation',
            '12345678',
            $taxId,
        );
    }
}
