<?php

namespace Crm\InvoicesModule\Repositories;

use Crm\ApplicationModule\Models\Database\Repository;
use Crm\ApplicationModule\Repositories\AuditLogRepository;
use DateTime as BaseDateTime;
use Nette\Database\Explorer;
use Nette\Database\Table\Selection;

class InvoiceNumbersRepository extends Repository
{
    protected $tableName = 'invoice_numbers';

    public function __construct(
        Explorer $database,
        AuditLogRepository $auditLogRepository,
    ) {
        parent::__construct($database);
        $this->auditLogRepository = $auditLogRepository;
    }

    final public function getSeries(BaseDateTime $deliveredAt): Selection
    {
        return $this->getTable()
            ->where('delivered_at >= ?', $deliveredAt->format('Y-m-01 00:00:00'))
            ->where('delivered_at <= ?', $deliveredAt->format('Y-m-t 23:59:59'));
    }
}
