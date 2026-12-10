<?php

namespace Crm\InvoicesModule\Models\Generator;

use Contributte\PdfResponse\PdfResponse;
use Contributte\Translation\Translator;
use Crm\ApplicationModule\Helpers\PriceHelper;
use Crm\ApplicationModule\Models\Config\ApplicationConfig;
use Crm\ApplicationModule\Models\Redis\RedisClientFactory;
use Crm\ApplicationModule\Models\Redis\RedisClientTrait;
use Crm\ApplicationModule\Models\Redis\RedisClientTraitException;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoiceXmlStorageException;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoiceXmlStorageInterface;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoicingPolicy;
use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssueModeEnum;
use Crm\InvoicesModule\Models\InvoiceNumber\InvoiceNumberInterface;
use Crm\InvoicesModule\Repositories\InvoicesRepository;
use Crm\PaymentsModule\Models\VatRate\VatProcessor;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Latte\Engine;
use Latte\Essential\TranslatorExtension;
use Locale;
use Malkusch\Lock\Mutex\RedisMutex;
use Mpdf\MpdfException;
use Nette\Database\Table\ActiveRow;
use Tracy\Debugger;

class InvoiceGenerator
{
    use RedisClientTrait;

    private ?string $templateFile = null;

    private array $templateParams = [];

    private ?string $tempDir = null;

    private ?ElectronicInvoiceXmlStorageInterface $electronicInvoiceXmlStorage = null;

    public function __construct(
        private readonly InvoicesRepository $invoicesRepository,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly ApplicationConfig $applicationConfig,
        private readonly PriceHelper $priceHelper,
        private readonly Translator $translator,
        private readonly InvoiceNumberInterface $invoiceNumber,
        RedisClientFactory $redisClientFactory,
        private readonly AddressesRepository $addressesRepository,
        private readonly VatProcessor $vatProcessor,
        private readonly PeppolInvoiceGenerator $peppolInvoiceGenerator,
        private readonly ElectronicInvoicingPolicy $electronicInvoicingPolicy,
        private readonly InvoiceDetailsConfirmation $invoiceDetailsConfirmation,
    ) {
        $this->redisClientFactory = $redisClientFactory;
    }

    public function setTempDir(string $tempDir): void
    {
        if (!is_dir($tempDir)) {
            Debugger::log("Provided temp dir {$tempDir} is not directory. System temp directory will be used.", Debugger::ERROR);
            return;
        }
        $this->tempDir = $tempDir;
    }

    public function getTempDir(): string
    {
        // if no temp dir was provided, use system temp dir
        if ($this->tempDir === null) {
            $this->tempDir = sys_get_temp_dir();
        }
        return $this->tempDir;
    }

    public function setTemplateFile(string $templateFile): void
    {
        if (!file_exists($templateFile)) {
            Debugger::log("Unable to find provided invoice template file {$templateFile}. Default template will be used.", Debugger::ERROR);
            return;
        }
        $this->templateFile = $templateFile;
    }

    public function getTemplateFile(): string
    {
        // if no invoice file was provided, load default
        if ($this->templateFile === null) {
            $this->templateFile = __DIR__ . "/templates/invoice/default.latte";
        }
        return $this->templateFile;
    }

    public function setTemplateParams(array $params): void
    {
        $this->templateParams = $params;
    }

    public function setElectronicInvoiceXmlStorage(ElectronicInvoiceXmlStorageInterface $storage): void
    {
        $this->electronicInvoiceXmlStorage = $storage;
    }

    /**
     * @throws PaymentNotInvoiceableException
     * @throws InvoiceGenerationException
     * @throws RedisClientTraitException
     */
    public function generate(ActiveRow $user, ActiveRow $payment): ?PdfResponse
    {
        $this->createInvoice($user, $payment);
        $payment = $this->paymentsRepository->find($payment->id);
        if ($payment->invoice_id === null) {
            return null;
        }

        return $this->renderInvoicePDF($user, $payment);
    }

    /**
     * Creates invoice of the payment (without rendering it) if it doesn't exist yet.
     *
     * @return ActiveRow Invoice of the payment.
     * @throws PaymentNotInvoiceableException
     * @throws RedisClientTraitException
     */
    public function createInvoice(ActiveRow $user, ActiveRow $payment): ActiveRow
    {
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
     * @param $user
     * @param $payment
     * @return PdfResponse|null
     * @throws InvoiceGenerationException
     */
    public function renderInvoicePDF($user, $payment): ?PdfResponse
    {
        if ($payment->user->id === $user->id) {
            return $this->renderInvoice($payment);
        }
        return null;
    }

    /**
     * @throws InvoiceGenerationException|MpdfException
     */
    public function renderInvoicePDFToFile($filePath, $user, $payment): ?PdfResponse
    {
        if ($payment->user->id === $user->id) {
            $pdf = $this->renderInvoice($payment);
            file_put_contents($filePath, $pdf->toString());
            return $pdf;
        }
        return null;
    }


    /**
     * @throws InvoiceGenerationException
     */
    private function renderInvoice(ActiveRow $payment): PdfResponse
    {
        $locale = Locale::getPrimaryLanguage($this->translator->getLocale());
        $invoice = $this->invoicesRepository->find($payment->invoice_id);
        $isPreview = $invoice->issue_mode === InvoiceIssueModeEnum::Electronic->value;
        $engine = new Engine();
        $engine->setLocale($locale);
        $engine->addFilter('price', [$this->priceHelper, 'process']);
        $engine->addExtension(new TranslatorExtension($this->translator));

        $template = $engine->renderToString(
            $this->getTemplateFile(),
            [
                'invoice' => $invoice,
                'config' => $this->applicationConfig,
                'params' => $this->templateParams,
                'reverseCharge' => $this->vatProcessor->isReverseChargePayment($payment),
                'isPreview' => $isPreview,
            ],
        );

        if (!$template) {
            throw new InvoiceGenerationException("Error in rendering invoice template for payment #{$payment->id}", 100);
        }

        $pdf = new PdfResponse($template);

        $pdf->setPageMargins('10,10,10,10,2,6');
        $pdf->setPageFormat('A4');
        $pdf->setPageOrientation(PdfResponse::ORIENTATION_PORTRAIT);
        $pdf->setDocumentTitle($payment->variable_symbol);
        if ($supplier = $this->applicationConfig->get('supplier_name')) {
            $pdf->setDocumentAuthor($supplier);
        }
        $pdf->mpdfConfig['tempDir'] = $this->getTempDir();

        if ($isPreview) {
            $mpdf = $pdf->getMPDF();
            $mpdf->SetWatermarkText($this->translator->translate('invoices.invoice_template.preview.watermark'), 0.1);
            $mpdf->showWatermarkText = true;
        }

        return $pdf;
    }

    /**
     * @deprecated Use renderInvoiceMailAttachments() for mail attachments (includes electronic invoice if applicable),
     *     or renderInvoicePDFAttachment() if you need only the PDF file.
     *
     * @throws PaymentNotInvoiceableException
     * @throws InvoiceGenerationException|RedisClientTraitException|MpdfException
     */
    public function renderInvoiceMailAttachment(ActiveRow $payment): array
    {
        return $this->renderInvoicePDFAttachment($payment);
    }

    /**
     * Generates invoice PDF file as attachment.
     *
     * If invoice isn't generated for payment and user allowed invoicing, invoice will be generated and linked to payment.
     *
     * @return array{file: string, content: string, mime_type: string}
     * @throws PaymentNotInvoiceableException
     * @throws InvoiceGenerationException|RedisClientTraitException|MpdfException
     */
    public function renderInvoicePDFAttachment(ActiveRow $payment): array
    {
        if (!$payment->invoice_id) {
            $this->createInvoice($payment->user, $payment);
            $payment = $this->paymentsRepository->find($payment->id);
        }

        return [
            'file' => $payment->variable_symbol . '.pdf',
            'content' => $this->generateInvoiceAsString($payment),
            'mime_type' => 'application/pdf',
        ];
    }

    /**
     * @return array<array{file: string, content: string, mime_type: string}>
     * @throws PaymentNotInvoiceableException
     * @throws InvoiceGenerationException|RedisClientTraitException|MpdfException
     */
    public function renderInvoiceMailAttachments(ActiveRow $payment): array
    {
        $invoice = $payment->invoice;
        if (!$invoice) {
            $invoice = $this->createInvoice($payment->user, $payment);
            $payment = $this->paymentsRepository->find($payment->id);
        }

        if ($invoice->issue_mode !== InvoiceIssueModeEnum::Electronic->value) {
            return [$this->renderInvoicePDFAttachment($payment)];
        }

        return [
            [
                'file' => $payment->variable_symbol . '.pdf',
                'content' => $this->renderInvoice($payment)->toString(),
                'mime_type' => 'application/pdf',
            ],
            [
                'file' => $payment->variable_symbol . '.xml',
                'content' => $this->generateInvoiceXmlAsString($payment),
                'mime_type' => 'application/xml',
            ],
        ];
    }

    /**
     * Returns XML of the electronic invoice. It's generated and stored on the first call, every following call
     * returns the stored XML. Invoice must be already generated and linked to payment.
     *
     * @throws InvoiceGenerationException
     * @throws ElectronicInvoiceXmlStorageException
     * @throws RedisClientTraitException
     */
    public function generateInvoiceXmlAsString(ActiveRow $payment): string
    {
        $invoice = $payment->invoice;
        if ($invoice === null || $invoice->issue_mode !== InvoiceIssueModeEnum::Electronic->value) {
            throw new InvoiceGenerationException("Electronic invoice cannot be generated for payment VS {$payment->variable_symbol}.");
        }

        if ($this->electronicInvoiceXmlStorage === null) {
            throw new \LogicException(
                "Electronic invoice [{$invoice->id}] requires XML storage, none is set. "
                . "Call InvoiceGenerator::setElectronicInvoiceXmlStorage() in your config.",
            );
        }

        $mutex = new RedisMutex(
            client: $this->redis(),
            name: 'invoice_xml_' . $invoice->id,
            acquireTimeout: 3,
            expireTimeout: 30,
        );

        return $mutex->synchronized(function () use ($invoice) {
            $xml = $this->electronicInvoiceXmlStorage->load($invoice);
            if ($xml !== null) {
                return $xml;
            }

            $xml = $this->peppolInvoiceGenerator->generate($invoice);
            $this->electronicInvoiceXmlStorage->store($invoice, $xml);
            return $xml;
        });
    }

    /**
     * Generates invoice PDF file and returns contents as string. Invoice must be already generated and linked to payment.
     *
     * @throws InvoiceGenerationException
     * @throws MpdfException
     */
    public function generateInvoiceAsString(ActiveRow $payment): string
    {
        if ($payment->invoice_id === null) {
            throw new InvoiceGenerationException("No linked invoice for payment VS {$payment->variable_symbol}. Cannot generate PDF attachment.");
        }

        return $this->renderInvoice($payment)->toString();
    }
}
