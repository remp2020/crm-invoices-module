<?php

namespace Crm\InvoicesModule\Tests\Events;

use Crm\ApplicationModule\Tests\DatabaseTestCase;
use Crm\InvoicesModule\Events\AddressChangedHandler;
use Crm\InvoicesModule\Hermes\GenerateInvoiceHandler;
use Crm\InvoicesModule\Seeders\AddressTypesSeeder;
use Crm\PaymentsModule\Models\Payment\PaymentStatusEnum;
use Crm\PaymentsModule\Models\PaymentItem\PaymentItemContainer;
use Crm\PaymentsModule\Repositories\PaymentGatewaysRepository;
use Crm\PaymentsModule\Repositories\PaymentItemsRepository;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Events\AddressChangedEvent;
use Crm\UsersModule\Events\UserMetaEvent;
use Crm\UsersModule\Models\Auth\UserManager;
use Crm\UsersModule\Repositories\AddressTypesRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\CountriesRepository;
use Crm\UsersModule\Repositories\UsersRepository;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\DateTime;
use Tomaj\Hermes\Dispatcher;
use Tomaj\Hermes\Driver\DriverInterface;
use Tomaj\Hermes\MessageInterface;

class AddressChangedHandlerTest extends DatabaseTestCase
{
    private AddressChangedHandler $addressChangedHandler;

    private Dispatcher $dispatcher;

    private ?ActiveRow $paymentGateway = null;
    private ?ActiveRow $user = null;

    protected function requiredRepositories(): array
    {
        return [
            AddressesRepository::class,
            AddressTypesRepository::class,
            CountriesRepository::class,
            PaymentGatewaysRepository::class,
            PaymentsRepository::class,
            PaymentItemsRepository::class,
            UsersRepository::class,
        ];
    }

    protected function requiredSeeders(): array
    {
        return [
            AddressTypesSeeder::class,
        ];
    }

    public function setUp(): void
    {
        parent::setUp();

        // register own dispatcher because dispatcher initialized by Nette's DI keeps all registered handlers (no way to remove them)
        $this->dispatcher = new Dispatcher($this->inject(DriverInterface::class));
        $this->addressChangedHandler = $this->inject(AddressChangedHandler::class);
    }

    public function testSuccessUser()
    {
        $user = $this->getUser();

        $payment = $this->addPayment($user, new DateTime(), new DateTime());
        $address = $this->addUserAddress('invoice');

        $event = new AddressChangedEvent($address);

        // set observer (mocked handler) to observe hermes handler
        // whole GenerateInvoiceHandler is tested by separate class GenerateInvoiceHandlerTest
        $generateInvoiceHandlerObserver = $this->createMock(GenerateInvoiceHandler::class);
        // handler should be received only once and should contain correct payment id
        $generateInvoiceHandlerObserver->expects($this->once())
            ->method('handle')
            ->with(
                $this->callback(function (MessageInterface $hermesMessage) use ($payment) {
                    if ($hermesMessage->getType() !== 'generate_invoice') {
                        return false;
                    }
                    $payload = $hermesMessage->getPayload();
                    if (!isset($payload['payment_id'])) {
                        return false;
                    }

                    if ($payload['payment_id'] !== $payment->id) {
                        return false;
                    }
                    return true;
                }),
            );

        // register observer as hermes handler
        $this->dispatcher->registerHandler(
            'generate_invoice',
            $generateInvoiceHandlerObserver,
        );

        // handle league & hermes events
        $this->addressChangedHandler->handle($event);
        $this->dispatcher->handle();
    }

    public function testIncorrectTypeAddress()
    {
        $user = $this->getUser();

        // add address that is not an invoice address type
        /** @var AddressTypesRepository $addressTypesRepository */
        $addressTypesRepository = $this->inject(AddressTypesRepository::class);
        $addressTypesRepository->add('not-an-invoice-type', 'Not an invoice address type');
        $address = $this->addUserAddress('not-an-invoice-type');

        // set observer (mocked handler) to observe hermes handler
        // whole GenerateInvoiceHandler is tested by separate class GenerateInvoiceHandlerTest
        $generateInvoiceHandlerObserver = $this->createMock(GenerateInvoiceHandler::class);
        // handler shouldn't be called
        $generateInvoiceHandlerObserver->expects($this->never())
            ->method('handle');

        // register observer as hermes handler
        $this->dispatcher->registerHandler(
            'generate_invoice',
            $generateInvoiceHandlerObserver,
        );

        // USER
        $event = new AddressChangedEvent($address, false);
        // handle league & hermes events
        $this->addressChangedHandler->handle($event);
        $this->dispatcher->handle();

        // ADMIN
        $event = new AddressChangedEvent($address, true);
        // handle league & hermes events
        $this->addressChangedHandler->handle($event);
        $this->dispatcher->handle();
    }

    public function testIncorrectEventType()
    {
        $user = $this->getUser();
        $event = new UserMetaEvent($user, 'foo', 'bar'); // just random event which doesn't need special entity to mock

        $this->expectExceptionObject(new \Exception(
            'Invalid type of event. Expected: [Crm\UsersModule\Events\AddressChangedEvent]. Received: [Crm\UsersModule\Events\UserMetaEvent].',
        ));

        // handle event
        $this->addressChangedHandler->handle($event);
    }

    /* *******************************************************************
     * Helper functions
     * ***************************************************************** */

    private function getUser(): ActiveRow
    {
        if ($this->user) {
            return $this->user;
        }

        /** @var UserManager $userManager */
        $userManager = $this->inject(UserManager::class);

        $user = $userManager->addNewUser('example@example.com', false, 'unknown', null, false);
        return $this->user = $user;
    }

    private function addUserAddress(string $addressType): ActiveRow
    {
        /** @var CountriesRepository $countriesRepository */
        $countriesRepository = $this->getRepository(CountriesRepository::class);
        $country = $countriesRepository->findByIsoCode('SK');
        if (!$country) {
            $country = $countriesRepository->add('SK', 'Slovensko', null);
        }

        /** @var AddressesRepository $addressesRepository */
        $addressesRepository = $this->inject(AddressesRepository::class);
        return $addressesRepository->add(
            $this->getUser(),
            $addressType,
            'Someone',
            'Somewhat',
            'Very Long Street',
            '42',
            'Neverville',
            '13579',
            $country->id,
            '+99987654321',
        );
    }


    private function getPaymentGateway(): ActiveRow
    {
        if ($this->paymentGateway) {
            return $this->paymentGateway;
        }

        /** @var PaymentGatewaysRepository $paymentGatewaysRepository */
        $paymentGatewaysRepository = $this->getRepository(PaymentGatewaysRepository::class);
        return $this->paymentGateway = $paymentGatewaysRepository->add('test', 'test', 10, true, true);
    }

    private function addPayment(
        ActiveRow $user,
        DateTime $startSubscriptionAt,
        ?DateTime $paidAt = null,
    ): ActiveRow {
        /** @var PaymentsRepository $paymentsRepository */
        $paymentsRepository = $this->getRepository(PaymentsRepository::class);

        $payment = $paymentsRepository->add(
            null,
            $this->getPaymentGateway(),
            $user,
            new PaymentItemContainer(),
            null,
            1,
            $startSubscriptionAt,
        );

        if ($paidAt !== null) {
            $paymentsRepository->updateStatus($payment, PaymentStatusEnum::Paid->value);
            $paymentsRepository->update($payment, ['paid_at' => $paidAt]);
        }

        return $paymentsRepository->find($payment->id);
    }
}
