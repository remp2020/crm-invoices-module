<?php

namespace Crm\InvoicesModule\Models\InvoiceNumber;

use Crm\ApplicationModule\Models\Redis\RedisClientFactory;
use Crm\ApplicationModule\Models\Redis\RedisClientTrait;
use Crm\InvoicesModule\Repositories\InvoiceNumbersRepository;
use Malkusch\Lock\Mutex\RedisMutex;
use Nette\Database\Table\ActiveRow;

class InvoiceNumber implements InvoiceNumberInterface
{
    use RedisClientTrait;

    public function __construct(
        private InvoiceNumbersRepository $invoiceNumbersRepository,
        RedisClientFactory $redisClientFactory,
    ) {
        $this->redisClientFactory = $redisClientFactory;
    }

    final public function getNextInvoiceNumber(ActiveRow $payment): ActiveRow
    {
        $deliveredAt = $this->getDeliveryDate($payment);

        $mutex = new RedisMutex(
            client: $this->redis(),
            name: 'invoice_number',
            acquireTimeout: 3,
            expireTimeout: 30,
        );

        return $mutex->synchronized(function () use ($deliveredAt) {
            /** @var ActiveRow $number */
            $number = $this->invoiceNumbersRepository->insert(['delivered_at' => $deliveredAt]);

            $count = $this->invoiceNumbersRepository->getSeries($deliveredAt)
                ->where('id < ?', $number->id)
                ->count('*');

            $invoiceNumber = $deliveredAt->format('y\mm') . str_pad($count + 1, 5, '0', STR_PAD_LEFT);

            $this->invoiceNumbersRepository->update($number, ['number' => $invoiceNumber]);
            return $number;
        });
    }

    final public function getDeliveryDate(ActiveRow $payment)
    {
        if ($payment->subscription) {
            return $payment->subscription->start_time > $payment->paid_at ? $payment->paid_at : $payment->subscription->start_time;
        }
        return $payment->paid_at;
    }
}
