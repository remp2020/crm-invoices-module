<?php

namespace Crm\InvoicesModule\Components\InvoiceLabel;

use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;

/**
 * Simple invoice badge component.
 * Used in admin user listing to highlight users with invoice address.
 *
 * @package Crm\InvoicesModule\Components
 */
class InvoiceLabel extends BaseLazyWidget
{
    private $templateName = 'invoice_label.latte';

    public function identifier()
    {
        return 'invoicelabel';
    }

    public function render($user)
    {
        $invoiceAddresses = $user->related('addresses')
            ->where('type', 'invoice')
            ->where('deleted_at IS NULL');
        if ($invoiceAddresses->count('*') === 0) {
            return;
        }

        $this->template->setFile(__DIR__ . '/' . $this->templateName);
        $this->template->render();
    }
}
