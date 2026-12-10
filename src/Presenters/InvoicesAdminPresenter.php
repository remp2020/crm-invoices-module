<?php

namespace Crm\InvoicesModule\Presenters;

use Contributte\PdfResponse\PdfResponse;
use Crm\AdminModule\Presenters\AdminPresenter;
use Crm\ApplicationModule\Hermes\HermesMessage;
use Crm\ApplicationModule\UI\Form;
use Crm\InvoicesModule\Forms\ChangeInvoiceFormFactory;
use Crm\InvoicesModule\Forms\ChangeInvoiceItemsFormFactory;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerationException;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerator;
use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssueModeEnum;
use Crm\InvoicesModule\Models\Invoice\PaymentInvoiceStatusResolver;
use Crm\InvoicesModule\Models\Sandbox\InvoiceSandbox;
use Crm\InvoicesModule\Repositories\InvoiceNumbersRepository;
use Crm\InvoicesModule\Repositories\InvoicesRepository;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Nette\Application\Attributes\Requires;
use Nette\Application\BadRequestException;
use Nette\Application\Responses\CallbackResponse;
use Nette\Application\Responses\TextResponse;
use Nette\Utils\DateTime;
use Tomaj\Form\Renderer\BootstrapInlineRenderer;
use Tomaj\Hermes\Emitter;
use Tracy\Debugger;

class InvoicesAdminPresenter extends AdminPresenter
{
    public function __construct(
        private readonly InvoiceGenerator $invoiceGenerator,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly InvoiceNumbersRepository $invoiceNumbersRepository,
        private readonly InvoicesRepository $invoiceRepository,
        private readonly InvoiceSandbox $invoiceSandbox,
        private readonly Emitter $hermesEmitter,
        private readonly ChangeInvoiceFormFactory $changeInvoiceFormFactory,
        private readonly ChangeInvoiceItemsFormFactory $changeInvoiceItemsFormFactory,
        private readonly AddressesRepository $addressesRepository,
        private readonly PaymentInvoiceStatusResolver $paymentInvoiceStatusResolver,
        private readonly InvoiceDetailsConfirmation $invoiceDetailsConfirmation,
    ) {
        parent::__construct();
    }

    /**
     * @admin-access-level read
     */
    public function actionDownloadInvoice($id)
    {
        $payment = $this->paymentsRepository->find($id);
        if (!$payment) {
            throw new BadRequestException();
        }

        $status = $this->paymentInvoiceStatusResolver->resolve($payment);
        if ($status->isExternal()) {
            $this->sendResponse($status->billingProvider->generate($payment));
        }

        if ($status->getIssueMode() === InvoiceIssueModeEnum::Electronic) {
            if ($status->isGeneratable()) {
                $this->invoiceGenerator->createInvoice($payment->user, $payment);
            }
            $this->redirect('downloadInvoiceXml', $payment->id);
        }

        $pdf = null;
        if ($status->invoiceExists) {
            $pdf = $this->invoiceGenerator->renderInvoicePDF($payment->user, $payment);
            $pdf->setSaveMode(PdfResponse::INLINE);
        } elseif ($status->isGeneratable()) {
            $pdf = $this->invoiceGenerator->generate($payment->user, $payment);
        }

        if (!$pdf) {
            throw new BadRequestException();
        }

        $this->sendResponse($pdf);
    }

    /**
     * Issues electronic invoice waiting for the confirmation of invoice details (admin confirms them on behalf of the
     * buyer), or replaces an issued PDF invoice with an electronic one when the buyer's invoice details qualify for it.
     * The replaced PDF invoice stays orphaned (unlinked from the payment).
     *
     * @admin-access-level write
     */
    #[Requires(methods: 'POST', sameOrigin: true)]
    public function actionIssueElectronicInvoice($id, int $addressUpdatedAt)
    {
        $payment = $this->paymentsRepository->find($id);
        if (!$payment) {
            throw new BadRequestException();
        }

        // admin confirmed the invoice details shown in the modal, they must not have changed since
        $status = $this->paymentInvoiceStatusResolver->resolve($payment);
        $invoiceAddress = $this->addressesRepository->address($payment->user, 'invoice');
        if (!$status->isElectronicIssuableByAdmin() || $invoiceAddress->updated_at->getTimestamp() !== $addressUpdatedAt) {
            $this->flashMessage($this->translator->translate('invoices.admin.issue_electronic_invoice.changed'), 'error');
            $this->redirect(':Payments:PaymentsAdmin:show', $payment->id);
        }

        $this->invoiceDetailsConfirmation->confirmPayment($payment);

        if ($status->reissuableAsElectronic) {
            $pdfInvoiceId = $payment->invoice_id;
            $pdfInvoiceNumberId = $payment->invoice_number_id;

            $unlinked = $this->paymentsRepository->getTable()
                ->where(['id' => $payment->id, 'invoice_id' => $pdfInvoiceId])
                ->update(['invoice_id' => null]);
            if ($unlinked === 0) {
                $this->flashMessage($this->translator->translate('invoices.admin.issue_electronic_invoice.changed'), 'error');
                $this->redirect(':Payments:PaymentsAdmin:show', $payment->id);
            }

            try {
                $this->invoiceGenerator->createInvoice($payment->user, $payment);
            } catch (\Throwable $e) {
                // manual rollback, it conflicts with invoice number assignmed mutex used in createInvoice()
                $payment = $this->paymentsRepository->find($payment->id);
                if ($payment->invoice_id === null) {
                    $this->paymentsRepository->update($payment, [
                        'invoice_id' => $pdfInvoiceId,
                        'invoice_number_id' => $pdfInvoiceNumberId,
                    ]);
                }
                Debugger::log($e, Debugger::EXCEPTION);
                $this->flashMessage($this->translator->translate('invoices.admin.issue_electronic_invoice.failed'), 'error');
                $this->redirect(':Payments:PaymentsAdmin:show', $payment->id);
            }
        } else {
            $this->invoiceGenerator->createInvoice($payment->user, $payment);
        }

        $this->flashMessage($this->translator->translate('invoices.admin.issue_electronic_invoice.success'));
        $this->redirect(':Payments:PaymentsAdmin:show', $payment->id);
    }

    /**
     * Renders PDF of an existing invoice for embedding in admin pages, including electronic invoices which can't be
     * downloaded as PDF.
     *
     * @admin-access-level read
     */
    public function actionPreviewInvoicePdf($id)
    {
        $payment = $this->paymentsRepository->find($id);
        if (!$payment?->invoice) {
            throw new BadRequestException();
        }

        $pdf = $this->invoiceGenerator->renderInvoicePDF($payment->user, $payment);
        $pdf->setSaveMode(PdfResponse::INLINE);
        $this->sendResponse($pdf);
    }

    /**
     * @admin-access-level read
     */
    public function actionDownloadInvoiceXml($id)
    {
        $payment = $this->paymentsRepository->find($id);
        if (!$payment) {
            throw new BadRequestException();
        }

        try {
            $xml = $this->invoiceGenerator->generateInvoiceXmlAsString($payment);
        } catch (InvoiceGenerationException $e) {
            throw new BadRequestException($e->getMessage(), previous: $e);
        }

        $httpResponse = $this->getHttpResponse();
        $httpResponse->setContentType('application/xml', 'utf-8');
        $httpResponse->setHeader('Content-Disposition', 'attachment; filename="' . $payment->invoice->invoice_number->number . '.xml"');
        $this->sendResponse(new TextResponse($xml));
    }

    /**
     * @admin-access-level read
     */
    public function actionDownloadNumber($id)
    {
        $payment = $this->findPaymentFromInvoiceNumber($id);

        $pdf = $this->invoiceGenerator->renderInvoicePDF($payment->user, $payment);
        if (!$pdf) {
            throw new BadRequestException();
        }

        $this->sendResponse($pdf);
    }

    private function findPaymentFromInvoiceNumber($invoiceNumber)
    {
        $invoiceNumber = $this->invoiceNumbersRepository->findBy('number', $invoiceNumber);
        if (!$invoiceNumber) {
            $this->sendResponse(new TextResponse('Invoice number not found'));
        }
        $invoice = $this->invoiceRepository->findBy('invoice_number_id', $invoiceNumber->id);
        if (!$invoice) {
            $this->sendResponse(new TextResponse('Invoice not found'));
        }
        $payment = $this->paymentsRepository->findBy('invoice_id', $invoice->id);
        if (!$payment) {
            $this->sendResponse(new TextResponse('Payment not found'));
        }
        return $payment;
    }

    /**
     * @admin-access-level read
     */
    public function renderDefault()
    {
        $this->template->sandboxFiles = $this->invoiceSandbox->getFileList();
    }

    protected function createComponentExportForm()
    {
        $form = new Form();
        $form->setRenderer(new BootstrapInlineRenderer());
        $form->setTranslator($this->translator);

        $form->addText('from_time', 'invoices.admin.export_form.from_time')
            ->setHtmlAttribute('class', 'flatpickr');
        $form->addText('to_time', 'invoices.admin.export_form.to_time')
            ->setHtmlAttribute('class', 'flatpickr');
        $form->addCheckbox('b2b_only', 'invoices.admin.export_form.b2b_only')
            ->setHtmlAttribute('style', 'margin: 0 5px');
        $form->addText('invoices', 'invoices.admin.export_form.invoices');
        $form->addSubmit('submit', 'invoices.admin.export_form.generate');
        $form->setDefaults([
            'from_time' => DateTime::from('-1 month')->format(DATE_RFC3339),
            'to_time' => DateTime::from('now')->format(DATE_RFC3339),
            'b2b_only' => true,
        ]);
        $form->onSuccess[] = function (Form $form, $values) {
            if ($values->invoices) {
                $this->hermesEmitter->emit(new HermesMessage('invoice_zip', [
                    'invoices' => $values['invoices'],
                ]), HermesMessage::PRIORITY_LOW);

                $this->flashMessage($this->translator->translate('invoices.admin.export_form.scheduled'));
                return;
            }

            if ($values->from_time && $values->to_time) {
                $this->hermesEmitter->emit(new HermesMessage('invoice_zip', [
                    'from_time' => $values['from_time'],
                    'to_time' => $values['to_time'],
                    'b2b_only' => $values['b2b_only'],
                ]), HermesMessage::PRIORITY_LOW);

                $this->flashMessage($this->translator->translate('invoices.admin.export_form.scheduled'));
                return;
            }

            $this->redirect('default');
        };
        return $form;
    }

    /**
     * @admin-access-level read
     */
    public function handleDownloadExport($fileName)
    {
        if (!$this->invoiceSandbox->fileExists($fileName)) {
            throw new BadRequestException("File '$fileName' not found");
        }

        $this->getHttpResponse()->addHeader('Content-Type', 'application/octet-stream');
        $this->getHttpResponse()->addHeader('Content-Disposition', "attachment; filename=" . $fileName);

        $response = new CallbackResponse(function () use ($fileName) {
            $stream = $this->invoiceSandbox->readFileStream($fileName);
            if ($stream) {
                fpassthru($stream);
                fclose($stream);
            }
        });
        $this->sendResponse($response);
    }

    /**
     * @admin-access-level write
     */
    public function handleDelete($filePath)
    {
        $result = $this->invoiceSandbox->removeFile($filePath);
        if ($result) {
            $this->flashMessage('File was deleted');
        } else {
            $this->flashMessage('Cannot delete file', 'error');
        }
        $this->redirect('default');
    }

    /**
     * @admin-access-level write
     */
    public function actionEdit($id)
    {
        $invoice = $this->invoiceRepository->find($id);
        if (!$invoice) {
            throw new BadRequestException('Invalid invoice ID provided: ' . $this->getParameter('id'));
        }

        $payment = $invoice->related('payments')->fetch();
        if (!$payment) {
            throw new BadRequestException("Invoice {$this->getParameter('id')} is not related to any payment");
        }

        if ($this->paymentInvoiceStatusResolver->resolve($payment)->isIssuedElectronically()) {
            $this->flashMessage($this->translator->translate('invoices.admin.edit.electronic_invoice_not_editable'), 'error');
            $this->redirect(':Payments:PaymentsAdmin:show', $payment->id);
        }

        $pdf = $this->invoiceGenerator->renderInvoicePDF($payment->user, $payment);

        $this->template->pdf = $pdf;
        $this->template->paymentId = $payment->id;
        $this->template->userRow = $payment->user;
        $this->template->invoice = $invoice;
    }

    public function createComponentChangeInvoiceForm()
    {
        $id = $this->getParameter('id');
        $form = $this->changeInvoiceFormFactory->create($id);

        $invoice = $this->invoiceRepository->find($id);
        if ($invoice) {
            $defaults = [
                'buyer_name' => $invoice->buyer_name,
                'buyer_address' => $invoice->buyer_address,
                'buyer_city' => $invoice->buyer_city,
                'buyer_zip' => $invoice->buyer_zip,
                'country_id' => $invoice->buyer_country_id,
                'company_id' => $invoice->buyer_id,
                'company_tax_id' => $invoice->buyer_tax_id,
                'company_vat_id' => $invoice->buyer_vat_id,
            ];
            $form->setDefaults($defaults);
        }

        $this->changeInvoiceFormFactory->onSuccess = function () {
            $this->flashMessage($this->translator->translate('invoices.admin.edit.success'));
        };

        $form->onError[] = function ($form) {
            $this->flashMessage(implode('', $form->getErrors()), 'error');
        };
        return $form;
    }

    public function createComponentCurrentInvoiceDetailsForm()
    {
        $id = $this->getParameter('id');
        $form = $this->changeInvoiceFormFactory->create($id);

        $invoice = $this->invoiceRepository->find($id);
        if ($invoice) {
            $payment = $invoice->related('payments')->fetch();
            if ($payment) {
                $address = $this->addressesRepository->address($payment->user, 'invoice');
                if ($address) {
                    $defaults = [
                        'buyer_name' => $address->company_name,
                        'buyer_address' => $address->street . ' ' . $address->number,
                        'buyer_city' => $address->city,
                        'buyer_zip' => $address->zip,
                        'country' => $address->country->iso_code,
                        'company_id' => $address->company_id,
                        'company_tax_id' => $address->company_tax_id,
                        'company_vat_id' => $address->company_vat_id,
                    ];
                    $form->setDefaults($defaults);
                }
            }
        }

        $this->changeInvoiceFormFactory->onSuccess = function () {
            $this->flashMessage($this->translator->translate('invoices.admin.edit.success'));
        };
        $form->onError[] = function ($form) {
            $this->flashMessage(implode('', $form->getErrors()), 'error');
        };
        return $form;
    }

    public function createComponentInvoiceItemsForm()
    {
        $id = $this->getParameter('id');
        $form = $this->changeInvoiceItemsFormFactory->create($id);

        $this->changeInvoiceItemsFormFactory->onSuccess = function () {
            $this->flashMessage($this->translator->translate('invoices.admin.edit.success'));
        };
        $form->onError[] = function ($form) {
            $this->flashMessage(implode('', $form->getErrors()), 'error');
        };
        return $form;
    }
}
