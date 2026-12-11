<?php

namespace Crm\InvoicesModule\Models\Invoice;

use Crm\ApplicationModule\Models\Redis\RedisClientTraitException;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerationException;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerator;
use Crm\InvoicesModule\Models\Generator\PaymentNotInvoiceableException;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Malkusch\Lock\Exception\MutexException;
use Mpdf\MpdfException;
use Nette\Database\Table\ActiveRow;
use Tracy\Debugger;

/**
 * Invoice attachments of emails related to a payment. A non-electronic invoice is attached as PDF. Electronic invoice
 * is delivered electronically (e.g. via Peppol), so its XML and PDF preview are attached only if enabled.
 */
final class InvoiceMailAttachments
{
    private bool $allowElectronicInvoiceXml = false;

    private bool $allowElectronicInvoicePdfPreview = false;

    public function __construct(
        private readonly InvoiceGenerator $invoiceGenerator,
        private readonly InvoiceIssuer $invoiceIssuer,
        private readonly PaymentsRepository $paymentsRepository,
    ) {
    }

    public function allowElectronicInvoiceXml(bool $allow): void
    {
        $this->allowElectronicInvoiceXml = $allow;
    }

    public function allowElectronicInvoicePdfPreview(bool $allow): void
    {
        $this->allowElectronicInvoicePdfPreview = $allow;
    }

    /**
     * Issues the invoice for the payment if it doesn't exist yet.
     *
     * @return array<array{file: string, content: string, mime_type: string}>
     * @throws PaymentNotInvoiceableException
     * @throws InvoiceGenerationException|RedisClientTraitException|MpdfException
     */
    public function get(ActiveRow $payment): array
    {
        $invoice = $payment->invoice;
        if (!$invoice) {
            $invoice = $this->invoiceIssuer->issue($payment);
            $payment = $this->paymentsRepository->find($payment->id);
        }

        if ($invoice->issue_mode !== InvoiceIssueModeEnum::Electronic->value) {
            return [$this->invoiceGenerator->renderInvoicePDFAttachment($payment)];
        }

        $attachments = [];
        if ($this->allowElectronicInvoicePdfPreview) {
            $attachments[] = $this->invoiceGenerator->renderInvoicePDFAttachment($payment);
        }
        if ($this->allowElectronicInvoiceXml) {
            try {
                $attachments[] = [
                    'file' => $payment->variable_symbol . '.xml',
                    'content' => $this->invoiceGenerator->generateInvoiceXmlAsString($payment),
                    'mime_type' => 'application/xml',
                ];
            } catch (ElectronicInvoiceXmlStorageException | MutexException | RedisClientTraitException $e) {
                // the email goes out without the XML, it's only a copy of the electronically delivered invoice
                Debugger::log($e, Debugger::EXCEPTION);
            }
        }

        return $attachments;
    }
}
