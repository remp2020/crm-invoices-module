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
use Crm\InvoicesModule\Models\Invoice\InvoiceIssueModeEnum;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssuer;
use Crm\PaymentsModule\Models\VatRate\VatProcessor;
use Latte\Engine;
use Latte\Essential\TranslatorExtension;
use Locale;
use Malkusch\Lock\Exception\MutexException;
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
        private readonly ApplicationConfig $applicationConfig,
        private readonly PriceHelper $priceHelper,
        private readonly Translator $translator,
        RedisClientFactory $redisClientFactory,
        private readonly VatProcessor $vatProcessor,
        private readonly ElectronicInvoiceXmlGeneratorInterface $electronicInvoiceXmlGenerator,
        private readonly InvoiceIssuer $invoiceIssuer,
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
        $invoice = $this->invoiceIssuer->issue($payment);
        if ($payment->user->id !== $user->id) {
            return null;
        }

        return $this->renderInvoice($invoice);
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
            return $this->renderInvoice($payment->invoice);
        }
        return null;
    }

    /**
     * @throws InvoiceGenerationException|MpdfException
     */
    public function renderInvoicePDFToFile($filePath, $user, $payment): ?PdfResponse
    {
        if ($payment->user->id === $user->id) {
            $pdf = $this->renderInvoice($payment->invoice);
            file_put_contents($filePath, $pdf->toString());
            return $pdf;
        }
        return null;
    }


    /**
     * @throws InvoiceGenerationException
     */
    private function renderInvoice(ActiveRow $invoice): PdfResponse
    {
        $locale = Locale::getPrimaryLanguage($this->translator->getLocale());
        $payment = $invoice->related('payments')->fetch();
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
            throw new InvoiceGenerationException("Error in rendering invoice template of invoice #{$invoice->id}", 100);
        }

        $pdf = new PdfResponse($template);

        $pdf->setPageMargins('10,10,10,10,2,6');
        $pdf->setPageFormat('A4');
        $pdf->setPageOrientation(PdfResponse::ORIENTATION_PORTRAIT);
        $pdf->setDocumentTitle($invoice->variable_symbol);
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
     * @deprecated Use InvoiceMailAttachments::get() for mail attachments,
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
        $invoice = $payment->invoice ?? $this->invoiceIssuer->issue($payment);

        return [
            'file' => $payment->variable_symbol . '.pdf',
            'content' => $this->renderInvoice($invoice)->toString(),
            'mime_type' => 'application/pdf',
        ];
    }

    /**
     * Returns XML of the electronic invoice. It's generated and stored on the first call, every following call
     * returns the stored XML. Invoice must be already generated and linked to payment.
     *
     * @throws InvoiceGenerationException
     * @throws ElectronicInvoiceXmlStorageException
     * @throws MutexException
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

            $xml = $this->electronicInvoiceXmlGenerator->generate($invoice);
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

        return $this->renderInvoice($payment->invoice)->toString();
    }
}
