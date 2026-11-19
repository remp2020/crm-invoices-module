<?php

namespace Crm\InvoicesModule\Models\Invoice;

enum InvoiceIssueModeEnum: string
{
    case Pdf = 'pdf';
    case Electronic = 'electronic';
}
