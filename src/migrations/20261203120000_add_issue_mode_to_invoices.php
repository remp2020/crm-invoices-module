<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddIssueModeToInvoices extends AbstractMigration
{
    public function up(): void
    {
        $this->table('invoices')
            ->addColumn('issue_mode', 'string', ['after' => 'invoice_number_id', 'null' => true])
            ->update();

        $this->query("UPDATE `invoices` SET `issue_mode` = 'pdf'");

        $this->table('invoices')
            ->changeColumn('issue_mode', 'string', ['null' => false])
            ->update();
    }

    public function down(): void
    {
        $this->table('invoices')
            ->removeColumn('issue_mode')
            ->update();
    }
}
