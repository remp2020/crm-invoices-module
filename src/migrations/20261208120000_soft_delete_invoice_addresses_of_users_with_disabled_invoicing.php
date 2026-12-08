<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class SoftDeleteInvoiceAddressesOfUsersWithDisabledInvoicing extends AbstractMigration
{
    public function up(): void
    {
        $deletedAt = date('Y-m-d H:i:s');

        $this->execute(<<<SQL
            UPDATE `addresses`
            JOIN `users` ON `users`.`id` = `addresses`.`user_id`
            SET `addresses`.`deleted_at` = '{$deletedAt}', `addresses`.`updated_at` = '{$deletedAt}'
            WHERE `addresses`.`type` = 'invoice'
              AND `addresses`.`deleted_at` IS NULL
              AND (`users`.`invoice` = 0 OR `users`.`disable_auto_invoice` = 1)
            SQL);
    }

    public function down(): void
    {
        // Phinx logs the migration's start and end time (same clock as $deletedAt in up()), the addresses soft-deleted
        // by up() are the invoice addresses of users with disabled invoicing deleted within that time.
        $migrationLog = $this->fetchRow(sprintf(
            'SELECT `start_time`, `end_time` FROM `%s` WHERE `version` = %d',
            $this->getAdapter()->getOption('migration_table') ?? 'phinxlog',
            $this->getVersion(),
        ));

        $this->execute(<<<SQL
            UPDATE `addresses`
            JOIN `users` ON `users`.`id` = `addresses`.`user_id`
            SET `addresses`.`deleted_at` = NULL, `addresses`.`updated_at` = NOW()
            WHERE `addresses`.`type` = 'invoice'
              AND `addresses`.`deleted_at` BETWEEN '{$migrationLog['start_time']}' AND '{$migrationLog['end_time']}'
              AND (`users`.`invoice` = 0 OR `users`.`disable_auto_invoice` = 1)
            SQL);
    }
}
