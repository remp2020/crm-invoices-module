<?php

namespace Crm\InvoicesModule\Models\Invoice;

use Crm\ApplicationModule\Models\Config\ApplicationConfig;
use Crm\ApplicationModule\Models\Redis\RedisClientFactory;
use Crm\ApplicationModule\Models\Redis\RedisClientTrait;
use Crm\ApplicationModule\Models\Redis\RedisClientTraitException;
use Crm\InvoicesModule\Models\Generator\InvoicePendingConfirmationException;
use Crm\InvoicesModule\Models\Generator\PaymentNotInvoiceableException;
use Crm\InvoicesModule\Models\InvoiceNumber\InvoiceNumberInterface;
use Crm\InvoicesModule\Repositories\InvoicesRepository;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Malkusch\Lock\Mutex\RedisMutex;
use Nette\Database\Table\ActiveRow;

final class InvoiceIssuer
{
    use RedisClientTrait;

    public function __construct(
        RedisClientFactory $redisClientFactory,
        private readonly InvoicesRepository $invoicesRepository,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly ApplicationConfig $applicationConfig,
        private readonly InvoiceNumberInterface $invoiceNumber,
        private readonly AddressesRepository $addressesRepository,
        private readonly ElectronicInvoicingPolicyInterface $electronicInvoicingPolicy,
        private readonly InvoiceDetailsConfirmation $invoiceDetailsConfirmation,
        private readonly PaymentInvoiceStatusResolver $paymentInvoiceStatusResolver,
    ) {
        $this->redisClientFactory = $redisClientFactory;
    }

    /**
     * Issues invoice for the payment (without rendering it) if it doesn't exist yet.
     *
     * @return ActiveRow Invoice of the payment.
     * @throws PaymentNotInvoiceableException
     * @throws InvoicePendingConfirmationException
     * @throws RedisClientTraitException
     */
    public function issue(ActiveRow $payment): ActiveRow
    {
        $user = $payment->user;

        // load before mutex in case config is not in cache (do not want to slow down mutex)
        $generateInvoiceNumberForPaidPayment = filter_var($this->applicationConfig->get('generate_invoice_number_for_paid_payment'), FILTER_VALIDATE_BOOLEAN);

        $mutex = new RedisMutex(
            client: $this->redis(),
            name: 'invoice_generator_' . $payment->id,
            acquireTimeout: 3,
            expireTimeout: 30,
        );

        $invoice = $mutex->synchronized(function () use ($user, $payment, $generateInvoiceNumberForPaidPayment) {
            // refresh to have current data
            $payment = $this->paymentsRepository->find($payment->id);

            // invoice exists
            if ($payment->invoice_id !== null) {
                return $payment->invoice;
            }

            $paymentInvoiceable = $this->invoicesRepository->isPaymentInvoiceable($payment, checkUserAddress: true);

            $issueMode = InvoiceIssueModeEnum::Pdf;
            if ($paymentInvoiceable) {
                $invoiceAddress = $this->addressesRepository->address($user, 'invoice');
                if ($this->electronicInvoicingPolicy->appliesToAddress($invoiceAddress, $payment->paid_at)) {
                    $issueMode = InvoiceIssueModeEnum::Electronic;
                }
            }

            if ($issueMode === InvoiceIssueModeEnum::Electronic
                && $this->invoiceDetailsConfirmation->pendingUntil($payment, $invoiceAddress) !== null
            ) {
                // If the buyer removes the tax ID by the time the invoice is generated (after "pending until" date),
                // we will need to generate PDF invoice instead and backdate its delivery date. Its number
                // has to be allocated now to keep numbers ascending with issue dates.
                //
                // The allocated number will not be used if we proceed with e-invoice after the confirmation period.
                if ($payment->invoice_number === null && $generateInvoiceNumberForPaidPayment) {
                    $invoiceNumber = $this->invoiceNumber->getNextInvoiceNumber($payment);
                    $this->paymentsRepository->update($payment, [
                        'invoice_number_id' => $invoiceNumber->id,
                    ]);
                }
                throw new InvoicePendingConfirmationException($payment->id);
            }

            // Electronic invoice must have "issued_at=now", because the date we deliver it electronically needs to
            // match with the issue date. A pre-registered invoice number would break the order of numbers and dates,
            // therefore we throw it away and claim new invoice number.
            if ($payment->invoice_number === null || $issueMode === InvoiceIssueModeEnum::Electronic) {
                $generateInvoiceNumber = false;

                $invoiceNumberGeneratable = $this->invoicesRepository->isInvoiceNumberGeneratable($payment);

                // generate invoice number if payment is invoiceable
                if ($paymentInvoiceable) {
                    $generateInvoiceNumber = true;
                // or if invoice number generation is enabled for every paid payment
                } elseif ($generateInvoiceNumberForPaidPayment && $invoiceNumberGeneratable) {
                    $generateInvoiceNumber = true;
                }

                if ($generateInvoiceNumber) {
                    $invoiceNumber = $this->invoiceNumber->getNextInvoiceNumber($payment);
                    $this->paymentsRepository->update($payment, [
                        'invoice_number_id' => $invoiceNumber->id,
                    ]);
                }
            }

            // payment is invoiceable => generate invoice
            if ($paymentInvoiceable && $payment->invoice_number) {
                $invoice = $this->invoicesRepository->add($user, $payment, $issueMode);
            } else {
                throw new PaymentNotInvoiceableException($payment->id);
            }

            return $invoice;
        });

        return $invoice;
    }

    /**
     * Replaces the issued PDF invoice of the payment with an electronic one. The PDF invoice stays orphaned (unlinked
     * from the payment). If issuing fails, the PDF invoice is linked back.
     *
     * @return ActiveRow Issued electronic invoice.
     * @throws \LogicException Payment's invoice isn't reissuable as electronic (see PaymentInvoiceStatus::$reissuableAsElectronic).
     * @throws InvoiceChangedException Payment isn't linked to the PDF invoice anymore.
     * @throws PaymentNotInvoiceableException
     * @throws RedisClientTraitException
     */
    public function reissueAsElectronic(ActiveRow $payment): ActiveRow
    {
        if (!$this->paymentInvoiceStatusResolver->resolve($payment)->reissuableAsElectronic) {
            throw new \LogicException("Invoice of payment [{$payment->id}] isn't reissuable as electronic invoice.");
        }

        $pdfInvoiceId = $payment->invoice_id;
        $pdfInvoiceNumberId = $payment->invoice_number_id;

        $unlinked = $this->paymentsRepository->getTable()
            ->where(['id' => $payment->id, 'invoice_id' => $pdfInvoiceId])
            ->update(['invoice_id' => null]);
        if ($unlinked === 0) {
            throw new InvoiceChangedException("Invoice of payment [{$payment->id}] changed, it's not linked to invoice [{$pdfInvoiceId}] anymore.");
        }

        try {
            return $this->issue($payment);
        } catch (\Throwable $e) {
            // manual rollback, a DB transaction would outlive the invoice number mutex used in issue()
            $payment = $this->paymentsRepository->find($payment->id);
            if ($payment->invoice_id === null) {
                $this->paymentsRepository->update($payment, [
                    'invoice_id' => $pdfInvoiceId,
                    'invoice_number_id' => $pdfInvoiceNumberId,
                ]);
            }
            throw $e;
        }
    }
}
