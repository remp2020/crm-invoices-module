<?php

namespace Crm\InvoicesModule\Presenters;

use Contributte\PdfResponse\PdfResponse;
use Crm\ApplicationModule\Presenters\FrontendPresenter;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerationException;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerator;
use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssueModeEnum;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssuer;
use Crm\InvoicesModule\Models\Invoice\PaymentInvoiceStatusResolver;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Nette\Application\Attributes\Requires;
use Nette\Application\BadRequestException;
use Nette\Application\Responses\TextResponse;

class InvoicesPresenter extends FrontendPresenter
{
    public function __construct(
        private readonly InvoiceGenerator $invoiceGenerator,
        private readonly InvoiceIssuer $invoiceIssuer,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly PaymentInvoiceStatusResolver $paymentInvoiceStatusResolver,
        private readonly InvoiceDetailsConfirmation $invoiceDetailsConfirmation,
        private readonly AddressesRepository $addressesRepository,
    ) {
        parent::__construct();
    }

    public function actionDownloadInvoice($id)
    {
        list($user, $payment) = $this->getUserPayment($id);

        $status = $this->paymentInvoiceStatusResolver->resolve($payment);
        if ($status->isExternal()) {
            $this->sendResponse($status->billingProvider->generate($payment));
        }

        if ($status->getIssueMode() === InvoiceIssueModeEnum::Electronic) {
            if ($status->isGeneratable()) {
                $this->invoiceIssuer->issue($payment);
            }
            $this->redirect('downloadInvoiceXml', $payment->id);
        }

        $pdf = null;
        if ($status->invoiceExists) {
            $pdf = $this->invoiceGenerator->renderInvoicePDF($user, $payment);
            $pdf->setSaveMode(PdfResponse::INLINE);
        } elseif ($status->isGeneratable()) {
            $pdf = $this->invoiceGenerator->generate($user, $payment);
        }

        if (!$pdf) {
            throw new BadRequestException();
        }

        $this->sendResponse($pdf);
    }

    public function actionDownloadInvoiceXml($id)
    {
        [, $payment] = $this->getUserPayment($id);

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

    public function actionPreviewInvoicePdf($id)
    {
        [$user, $payment] = $this->getUserPayment($id);
        if (!$payment->invoice) {
            throw new BadRequestException();
        }

        $pdf = $this->invoiceGenerator->renderInvoicePDF($user, $payment);
        $pdf->setSaveMode(PdfResponse::INLINE);
        $this->sendResponse($pdf);
    }

    #[Requires(methods: 'POST', sameOrigin: true)]
    public function actionConfirmInvoiceDetails($id, int $addressUpdatedAt)
    {
        [$user, $payment] = $this->getUserPayment($id);

        $status = $this->paymentInvoiceStatusResolver->resolve($payment);
        if ($status->pendingConfirmationUntil === null) {
            $this->redirect(':Payments:Payments:my');
        }

        $invoiceAddress = $this->addressesRepository->address($user, 'invoice');
        if ($invoiceAddress->updated_at->getTimestamp() !== $addressUpdatedAt) {
            $this->flashMessage($this->translator->translate('invoices.frontend.pending_invoice_confirmation.changed'), 'warning');
            $this->redirect(':Payments:Payments:my');
        }

        $this->invoiceDetailsConfirmation->confirm($user);

        $this->flashMessage($this->translator->translate('invoices.frontend.pending_invoice_confirmation.success'));
        $this->redirect(':Payments:Payments:my');
    }

    private function getUserPayment($id)
    {
        $this->onlyLoggedIn();

        $user = $this->getUser();
        $payment = $this->paymentsRepository->find($id);

        if (!$payment) {
            throw new BadRequestException();
        }

        if ($user->id != $payment->user->id) {
            throw new BadRequestException();
        }

        $user = $this->usersRepository->find($user->id);

        if (!$user) {
            throw new BadRequestException();
        }

        return [$user, $payment];
    }

    public function actionInvoiceDetails()
    {
        $this->onlyLoggedIn();
    }
}
