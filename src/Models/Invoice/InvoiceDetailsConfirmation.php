<?php

namespace Crm\InvoicesModule\Models\Invoice;

use Crm\ApplicationModule\Hermes\HermesMessage;
use Crm\ApplicationModule\Models\DataProvider\DataProviderManager;
use Crm\InvoicesModule\DataProviders\InvoiceDetailsConfirmedDataProviderInterface;
use Crm\PaymentsModule\Models\Payment\PaymentStatusEnum;
use Crm\PaymentsModule\Repositories\PaymentMetaRepository;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use DateTime;
use Nette\Database\Table\ActiveRow;
use Tomaj\Hermes\Emitter as HermesEmitter;

/**
 * Electronic invoice can't be changed once issued. Its issuance waits until the buyer confirms the invoice details,
 * at most until scheduledIssueAt().
 */
final class InvoiceDetailsConfirmation
{
    public const PAYMENT_META_KEY = 'invoice_details_confirmed';

    private ?string $issueDelay = null;

    public function __construct(
        private readonly ElectronicInvoicingPolicyInterface $electronicInvoicingPolicy,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly PaymentMetaRepository $paymentMetaRepository,
        private readonly DataProviderManager $dataProviderManager,
        private readonly AddressesRepository $addressesRepository,
        private readonly HermesEmitter $hermesEmitter,
    ) {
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

    public function pendingUntil(ActiveRow $payment, ActiveRow $invoiceAddress): ?DateTime
    {
        $issueAt = $this->scheduledIssueAt($payment);
        if ($issueAt <= new DateTime()) {
            return null;
        }
        if ($this->isConfirmed($payment, $invoiceAddress)) {
            return null;
        }
        return $issueAt;
    }

    /**
     * Call after the user's invoice address is saved, the requested invoices are issued with it.
     */
    public function confirm(ActiveRow $user): void
    {
        foreach ($this->pendingPayments($user) as $payment) {
            $this->confirmPayment($payment);
            $this->hermesEmitter->emit(new HermesMessage('generate_invoice', [
                'payment_id' => $payment->id,
            ]), HermesMessage::PRIORITY_LOW);
        }
    }

    /**
     * @return ActiveRow[] user's payments with electronic invoice waiting for confirmation of invoice details
     */
    public function pendingPayments(ActiveRow $user): array
    {
        $enabledFrom = $this->electronicInvoicingPolicy->getEnabledFrom();
        if ($enabledFrom === null) {
            return [];
        }

        $invoiceAddress = $this->addressesRepository->address($user, 'invoice');
        if ($invoiceAddress === null) {
            return [];
        }

        $payments = $this->paymentsRepository->userPayments($user->id)
            ->where('status', PaymentStatusEnum::Paid->value)
            ->where('invoice_id', null)
            ->where('paid_at >= ?', $enabledFrom);

        $pendingPayments = [];
        foreach ($payments as $payment) {
            if (!$this->electronicInvoicingPolicy->appliesToAddress($invoiceAddress, $payment->paid_at)) {
                continue;
            }
            if ($this->pendingUntil($payment, $invoiceAddress) === null) {
                continue;
            }
            $pendingPayments[] = $payment;
        }
        return $pendingPayments;
    }

    public function confirmPayment(ActiveRow $payment): void
    {
        $this->paymentMetaRepository->add($payment, self::PAYMENT_META_KEY, 1);
    }

    private function isConfirmed(ActiveRow $payment, ActiveRow $invoiceAddress): bool
    {
        if ($this->paymentMetaRepository->exists($payment, self::PAYMENT_META_KEY)) {
            return true;
        }

        /** @var InvoiceDetailsConfirmedDataProviderInterface[] $providers */
        $providers = $this->dataProviderManager->getProviders(
            InvoiceDetailsConfirmedDataProviderInterface::PATH,
            InvoiceDetailsConfirmedDataProviderInterface::class,
        );
        foreach ($providers as $provider) {
            if ($provider->isConfirmed($payment, $invoiceAddress)) {
                return true;
            }
        }

        return false;
    }
}
