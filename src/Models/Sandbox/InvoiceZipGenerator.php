<?php

namespace Crm\InvoicesModule\Models\Sandbox;

use Crm\InvoicesModule\Models\Generator\InvoiceGenerator;
use Crm\InvoicesModule\Models\Invoice\InvoiceIssueModeEnum;
use ZipArchive;

class InvoiceZipGenerator
{
    private InvoiceGenerator $invoiceGenerator;

    public function __construct(InvoiceGenerator $invoiceGenerator)
    {
        $this->invoiceGenerator = $invoiceGenerator;
    }

    public function generate($payments): string|false
    {
        $zip = new ZipArchive();
        $zipFile = tempnam(sys_get_temp_dir(), 'invoicesZip_');
        // file cannot exist and be empty when opening with ZipArchive::CREATE
        unlink($zipFile);

        foreach ($payments as $payment) {
            if ($payment->invoice->issue_mode === InvoiceIssueModeEnum::Electronic->value) {
                $invoiceContent = $this->invoiceGenerator->generateInvoiceXmlAsString($payment);
                $fileName = $payment->invoice->invoice_number->number . '.xml';
            } else {
                $invoiceContent = $this->invoiceGenerator->generateInvoiceAsString($payment);
                $fileName = $payment->invoice->invoice_number->number . '.pdf';
            }

            $tmpFile = tmpfile();
            fwrite($tmpFile, $invoiceContent);

            $zip->open($zipFile, ZipArchive::CREATE);
            $zip->addFile(stream_get_meta_data($tmpFile)['uri'], 'invoices/' . $fileName);
            $zip->close();

            fclose($tmpFile);
        }

        return $zipFile;
    }
}
