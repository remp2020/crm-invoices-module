<?php
declare(strict_types=1);

namespace Crm\InvoicesModule\Components\InvoiceDetailsWidget;

use Crm\ApplicationModule\Models\Config\ApplicationConfig;
use Crm\ApplicationModule\Models\Widget\BaseLazyWidget;
use Crm\ApplicationModule\Models\Widget\LazyWidgetManager;
use Crm\ApplicationModule\Models\Widget\PublicWidget;
use Crm\ApplicationModule\UI\Form;
use Crm\InvoicesModule\Forms\ChangeInvoiceDetailsFormFactory;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\CantDeleteAddressException;
use Crm\UsersModule\Repositories\UsersRepository;
use Nette\Application\BadRequestException;
use Nette\Database\Table\ActiveRow;
use Nette\Http\IResponse;
use Nette\Localization\Translator;

#[PublicWidget]
class InvoiceDetailsWidget extends BaseLazyWidget
{
    private $templateName = 'invoice_details_widget.latte';

    public function __construct(
        LazyWidgetManager $lazyWidgetManager,
        private readonly Translator $translator,
        private readonly ChangeInvoiceDetailsFormFactory $changeInvoiceDetailsFormFactory,
        private readonly ApplicationConfig $applicationConfig,
        private readonly UsersRepository $usersRepository,
        private readonly AddressesRepository $addressesRepository,
    ) {
        parent::__construct($lazyWidgetManager);
    }

    public function identifier()
    {
        return 'invoicedetailswidget';
    }

    public function render()
    {
        $this->template->hasInvoiceAddress = $this->findInvoiceAddress() !== null;
        $this->template->setFile(__DIR__ . '/' . $this->templateName);
        $this->template->render();
    }

    public function createComponentChangeInvoiceDetailsForm()
    {
        if (!$this->getPresenter()->getUser()->isLoggedIn()) {
            throw new BadRequestException('User is not logged in.', httpCode: IResponse::S403_Forbidden);
        }

        $form = $this->changeInvoiceDetailsFormFactory->create($this->getPresenter()->user);

        if ($this->findInvoiceAddress() !== null) {
            $form->addButton('remove', 'invoices.frontend.change_invoice_details.remove.submit')
                ->setHtmlAttribute('type', 'submit')
                ->setHtmlAttribute('form', $this['removeInvoiceDetailsForm']->getElementPrototype()->id)
                ->setHtmlAttribute('class', 'btn btn-link');
        }

        $this->changeInvoiceDetailsFormFactory->onSuccess = function () {
            $message = $this->translator->translate(
                'invoices.frontend.change_invoice_details.warning',
                ['contactEmail' => $this->applicationConfig->get('contact_email')],
            );

            $this->getPresenter()->flashMessage($this->translator->translate('invoices.frontend.change_invoice_details.success'));
            $this->getPresenter()->flashMessage($message, 'warning');
            $this->getPresenter()->redirect('this');
        };
        return $form;
    }

    public function createComponentRemoveInvoiceDetailsForm(): Form
    {
        if (!$this->getPresenter()->getUser()->isLoggedIn()) {
            throw new BadRequestException('User is not logged in.', httpCode: IResponse::S403_Forbidden);
        }

        $form = new Form();
        $form->setTranslator($this->translator);
        $form->addProtection();
        $form->addSubmit('remove', 'invoices.frontend.change_invoice_details.remove.submit');

        $form->onSuccess[] = function () {
            $invoiceAddress = $this->findInvoiceAddress();
            try {
                if ($invoiceAddress !== null) {
                    $this->addressesRepository->softDelete($invoiceAddress);
                }
                $this->getPresenter()->flashMessage($this->translator->translate('invoices.frontend.change_invoice_details.remove.success'));
            } catch (CantDeleteAddressException $e) {
                $this->getPresenter()->flashMessage($this->translator->translate('invoices.frontend.change_invoice_details.remove.error'), 'error');
            }
            $this->getPresenter()->redirect('this');
        };
        return $form;
    }

    private function findInvoiceAddress(): ?ActiveRow
    {
        $user = $this->usersRepository->find($this->getPresenter()->getUser()->getId());
        return $this->addressesRepository->address($user, 'invoice');
    }
}
