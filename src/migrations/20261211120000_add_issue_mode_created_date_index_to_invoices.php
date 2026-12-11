<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddIssueModeCreatedDateIndexToInvoices extends AbstractMigration
{
    public function change(): void
    {
        $this->table('invoices')
            ->addIndex(['issue_mode', 'created_date'])
            ->update();
    }
}
