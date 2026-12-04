<?php

namespace Crm\InvoicesModule\Commands;

use Crm\ApplicationModule\Commands\DecoratedCommandTrait;
use Crm\InvoicesModule\Models\Generator\InvoiceGenerator;
use Crm\InvoicesModule\Models\Generator\InvoicePendingConfirmationException;
use Crm\InvoicesModule\Models\Generator\PaymentNotInvoiceableException;
use Crm\InvoicesModule\Models\Invoice\ElectronicInvoicingPolicy;
use Crm\PaymentsModule\Models\Payment\PaymentStatusEnum;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Nette\Utils\DateTime;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Tracy\Debugger;
use Tracy\ILogger;

final class IssuePendingElectronicInvoicesCommand extends Command
{
    use DecoratedCommandTrait;

    public function __construct(
        private readonly ElectronicInvoicingPolicy $electronicInvoicingPolicy,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly AddressesRepository $addressesRepository,
        private readonly InvoiceGenerator $invoiceGenerator,
    ) {
        parent::__construct();
    }

    protected function configure()
    {
        $this->setName('invoices:issue-pending-electronic')
            ->setDescription('Issues electronic invoices which waited for the confirmation of invoice details.')
            ->addOption(
                'from',
                null,
                InputOption::VALUE_REQUIRED,
                'Issue invoices of payments paid since this time',
                '-1 month',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $enabledFrom = $this->electronicInvoicingPolicy->getEnabledFrom();
        if ($enabledFrom === null || $enabledFrom > new DateTime()) {
            $this->line('Electronic invoices are not enabled yet.');
            return Command::SUCCESS;
        }

        $companyUsers = $this->addressesRepository->getTable()
            ->select('user_id')
            ->where('type', 'invoice')
            ->where('deleted_at IS NULL')
            ->where('company_id IS NOT NULL')
            ->where('company_id != ?', '');

        $payments = $this->paymentsRepository->getTable()
            ->where('status', PaymentStatusEnum::Paid->value)
            ->where('invoice_id', null)
            ->where('paid_at >= ?', max($enabledFrom, new DateTime($input->getOption('from'))))
            ->where('user_id', $companyUsers);

        $issued = 0;
        $pending = 0;
        $notInvoiceable = 0;
        $failed = 0;
        foreach ($payments as $payment) {
            $invoiceAddress = $this->addressesRepository->address($payment->user, 'invoice');
            if (!$this->electronicInvoicingPolicy->appliesToAddress($invoiceAddress, $payment->paid_at)) {
                continue;
            }

            try {
                $this->invoiceGenerator->createInvoice($payment->user, $payment);
                $issued++;
            } catch (InvoicePendingConfirmationException) {
                $pending++;
            } catch (PaymentNotInvoiceableException) {
                $notInvoiceable++;
            } catch (\Exception $e) {
                // one failing payment must not hold back the others, they have a legal deadline
                Debugger::log("Unable to issue electronic invoice of payment [{$payment->id}]: {$e->getMessage()}", ILogger::ERROR);
                $failed++;
            }
        }

        $this->line("Issued: <info>{$issued}</info>, pending: <info>{$pending}</info>, not invoiceable: <info>{$notInvoiceable}</info>, failed: <info>{$failed}</info>");

        return Command::SUCCESS;
    }
}
