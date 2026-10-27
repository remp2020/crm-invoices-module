<?php
namespace Crm\InvoicesModule\Gateways;

use Crm\PaymentsModule\Models\Gateways\GatewayAbstract;
use Crm\PaymentsModule\Models\Gateways\PaymentInstrumentEnum;
use Crm\PaymentsModule\Models\Gateways\PaymentInstrumentInterface;
use Nette\Database\Table\ActiveRow;

class ProformaInvoice extends GatewayAbstract implements PaymentInstrumentInterface
{
    public const GATEWAY_CODE = 'proforma_invoice';

    public function isSuccessful(): bool
    {
        return true;
    }

    public function process($allowRedirect = true)
    {
    }

    protected function initialize()
    {
    }

    public function begin($payment)
    {
        $url = $this->linkGenerator->link('Invoices:SalesFunnel:proforma', ['variableSymbol' => $payment->variable_symbol]);
        $this->httpResponse->redirect($url);
        exit();
    }

    public function complete($payment): ?bool
    {
        return true;
    }

    public function getPaymentInstrument(ActiveRow $payment): PaymentInstrumentEnum
    {
        return PaymentInstrumentEnum::BankTransfer;
    }
}
