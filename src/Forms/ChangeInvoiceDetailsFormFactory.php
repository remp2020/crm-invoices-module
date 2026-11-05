<?php

namespace Crm\InvoicesModule\Forms;

use Crm\ApplicationModule\Forms\Controls\CountriesSelectItemsBuilder;
use Crm\ApplicationModule\Forms\FormPatterns;
use Crm\ApplicationModule\Hermes\HermesMessage;
use Crm\ApplicationModule\Models\Config\ApplicationConfig;
use Crm\ApplicationModule\Models\DataProvider\DataProviderException;
use Crm\ApplicationModule\Models\DataProvider\DataProviderManager;
use Crm\ApplicationModule\UI\Form;
use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use Crm\PaymentsModule\Repositories\PaymentsRepository;
use Crm\UsersModule\DataProviders\AddressFormDataProviderInterface;
use Crm\UsersModule\Repositories\AddressChangeRequestsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\CantDeleteAddressException;
use Crm\UsersModule\Repositories\CountriesRepository;
use Crm\UsersModule\Repositories\UsersRepository;
use Nette\Application\BadRequestException;
use Nette\Localization\Translator;
use Nette\Security\User;
use Nette\Utils\ArrayHash;
use Nette\Utils\Html;
use Nette\Utils\Json;
use Tomaj\Form\Renderer\BootstrapRenderer;
use Tomaj\Hermes\Emitter;

class ChangeInvoiceDetailsFormFactory
{
    public const ADDRESS_GROUP_ID = 'invoice-address-fields';

    /** @var callable */
    public $onSuccess;

    private User $user;

    public function __construct(
        private readonly UsersRepository $usersRepository,
        private readonly AddressesRepository $addressesRepository,
        private readonly CountriesRepository $countriesRepository,
        private readonly AddressChangeRequestsRepository $addressChangeRequestsRepository,
        private readonly Translator $translator,
        private readonly DataProviderManager $dataProviderManager,
        private readonly ApplicationConfig $applicationConfig,
        private readonly PaymentsRepository $paymentsRepository,
        private readonly Emitter $hermesEmitter,
        private readonly CountriesSelectItemsBuilder $countriesSelectItemsBuilder,
        private readonly InvoiceDetailsConfirmation $invoiceDetailsConfirmation,
    ) {
    }

    /**
     * @param User $user
     * @return Form
     * @throws DataProviderException
     */
    public function create(User $user): Form
    {
        $form = new Form;
        $this->user = $user;

        $row = $this->loadUserRow();

        $invoiceAddress = $this->addressesRepository->address($row, 'invoice');
        $defaults = [];

        if ($invoiceAddress) {
            $defaults = [
                'invoice' => $row->invoice,
                'company_name' => $invoiceAddress->company_name ? $invoiceAddress->company_name : '',
                'street' => $invoiceAddress->street ? $invoiceAddress->street : '',
                'number' => $invoiceAddress->number,
                'city' => $invoiceAddress->city,
                'zip' => $invoiceAddress->zip,
                'company_id' => $invoiceAddress->company_id,
                'company_tax_id' => $invoiceAddress->company_tax_id,
                'company_vat_id' => $invoiceAddress->company_vat_id,
                'country' => $invoiceAddress->country->iso_code,
            ];
        } else {
            $defaults['country'] = $this->countriesRepository->defaultCountry()->iso_code;
        }

        $form->setRenderer(new BootstrapRenderer());
        $form->setTranslator($this->translator);
        $form->addProtection();

        // groups are rendered in the order of creation, are rendered after them
        // (so we need group for this single checkbox that decides if rest of form is disabled)
        $form->addGroup();

        $invoiceCheckbox = $form->addCheckbox('invoice', $this->translator->translate('invoices.frontend.change_invoice_details.invoice'));
        $invoiceCheckbox->addCondition($form::Equal, true)
            ->toggle(self::ADDRESS_GROUP_ID);
        // inject javascript disabling (instead of hiding) address fields into rendered form
        $form->onRender[] = function () {
            echo $this->netteToggleDisableInsteadHideScript(self::ADDRESS_GROUP_ID);
        };

        // address fields of this group (including fields added by data providers) are enabled only when user wants invoices
        $form->addGroup()
            ->setOption('id', self::ADDRESS_GROUP_ID);

        $form->addTextArea(
            'company_name',
            $this->translator->translate('invoices.frontend.change_invoice_details.company_name.label'),
            null,
            1,
        )
            ->setMaxLength(150)
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.company_name.placeholder')
            ->setHtmlAttribute('autocomplete', 'organization')
            ->setNullable()
            ->addConditionOn($invoiceCheckbox, $form::Equal, true)
            ->setRequired('invoices.frontend.change_invoice_details.company_name.required');
        $form->addText('street', 'invoices.frontend.change_invoice_details.street.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.street.placeholder')
            ->setNullable()
            ->addConditionOn($invoiceCheckbox, $form::Equal, true)
            ->addRule($form::Pattern, 'invoices.frontend.change_invoice_details.street.pattern', FormPatterns::STREET_NAME)
            ->setRequired('invoices.frontend.change_invoice_details.street.required');
        $form->addText('number', 'invoices.frontend.change_invoice_details.number.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.number.placeholder')
            ->setNullable()
            ->addConditionOn($invoiceCheckbox, $form::Equal, true)
            ->addRule($form::Pattern, 'invoices.frontend.change_invoice_details.number.pattern', FormPatterns::STREET_NUMBER)
            ->setRequired('invoices.frontend.change_invoice_details.number.required');
        $form->addText('city', 'invoices.frontend.change_invoice_details.city.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.city.placeholder')
            ->setNullable()
            ->addConditionOn($invoiceCheckbox, $form::Equal, true)
            ->setRequired('invoices.frontend.change_invoice_details.city.required');
        $form->addText('zip', $this->translator->translate('invoices.frontend.change_invoice_details.zip.label'))
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.zip.placeholder')
            ->setHtmlAttribute('autocomplete', 'postal-code')
            ->setNullable()
            ->addConditionOn($invoiceCheckbox, $form::Equal, true)
            ->addRule($form::Pattern, 'invoices.frontend.change_invoice_details.zip.pattern', FormPatterns::ZIP_CODE)
            ->setRequired($this->translator->translate('invoices.frontend.change_invoice_details.zip.required'));
        $form->addText('company_id', 'invoices.frontend.change_invoice_details.company_id.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.company_id.placeholder')
            ->setNullable();
        $form->addText('company_tax_id', 'invoices.frontend.change_invoice_details.company_tax_id.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.company_tax_id.placeholder')
            ->setNullable();
        $form->addText('company_vat_id', 'invoices.frontend.change_invoice_details.company_vat_id.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.company_vat_id.placeholder')
            ->setNullable();

        $contactEmail = $this->applicationConfig->get('contact_email');
        $form->addSelect('country', 'invoices.frontend.change_invoice_details.country_id.label', $this->countriesSelectItemsBuilder->getAllIsoPairs())
            // disabled selectbox still requires some option selected; adding prompt allows disable
            ->setPrompt('--')
            ->setOption('id', 'invoice-country')
            ->setOption(
                'description',
                $this->translator->translate('invoices.frontend.change_invoice_details.country_id.foreign_country', ['contactEmail' => $contactEmail]),
            )
            ->addConditionOn($invoiceCheckbox, $form::Equal, true)
                ->setRequired('invoices.frontend.change_invoice_details.country_id.required');

        $form->onSuccess[] = [$this, 'formSucceeded'];

        /** @var AddressFormDataProviderInterface[] $providers */
        $providers = $this->dataProviderManager->getProviders('invoices.dataprovider.invoice_address_form', AddressFormDataProviderInterface::class);
        foreach ($providers as $sorting => $provider) {
            $form = $provider->provide(['form' => $form, 'addressType' => 'invoice', 'user' => $row]);
        }

        $form->setCurrentGroup();
        $form->addSubmit('send', $this->translator->translate('invoices.frontend.change_invoice_details.submit'));

        $form->setDefaults($defaults);

        $form->onSuccess[] = [$this, 'formSucceededAfterProviders'];

        return $form;
    }

    /**
     * Nette toggles only show / hide elements. This overrides Nette.toggle for the group with provided ID,
     * so it's disabled instead of hidden. Other toggles (on page where this form is used) keep default Nette behavior.
     *
     * @param string $groupId HTML ID of toggled group (fieldset)
     */
    private function netteToggleDisableInsteadHideScript(string $groupId): Html
    {
        $groupSelector = Json::encode('#' . $groupId);

        $script = <<<JS
            (function () {
                if (typeof Nette === 'undefined') {
                    return;
                }
                const groupSelector = {$groupSelector};
                const netteToggle = Nette.toggle.bind(Nette);
                Nette.toggle = function (selector, visible, srcElement, event) {
                    if (selector !== groupSelector && '#' + selector !== groupSelector) {
                        return netteToggle(selector, visible, srcElement, event);
                    }
                    document.querySelectorAll(groupSelector).forEach(function (element) {
                        element.disabled = !visible;
                    });
                };
            })();
            JS;

        return Html::el('script')->setHtml($script);
    }

    private function loadUserRow()
    {
        $row = $this->usersRepository->find($this->user->id);
        if (!$row) {
            throw new BadRequestException();
        }
        return $row;
    }

    public function formSucceeded(Form $form, ArrayHash $values): void
    {
        $userRow = $this->loadUserRow();

        $changedInvoicing = false;
        if ($userRow['invoice'] !== $values['invoice']) {
            $this->usersRepository->update($userRow, ['invoice' => $values['invoice']]);
            $changedInvoicing = true; // saving for later because $userRow is updated
        }

        $invoiceAddress = $this->addressesRepository->address($userRow, 'invoice');

        // user doesn't want invoices; ignore submitted values and remove existing invoice address
        if (!$values['invoice']) {
            if ($invoiceAddress) {
                try {
                    $this->addressesRepository->softDelete($invoiceAddress);
                } catch (CantDeleteAddressException $e) {
                    $form->addError('invoices.frontend.change_invoice_details.invoice_address_not_removed');
                }
            }
            return;
        }

        $country = $this->countriesRepository->findByIsoCode($values->country);

        $changeRequest = $this->addressChangeRequestsRepository->add(
            $userRow,
            $invoiceAddress,
            null,
            null,
            $values->company_name,
            $values->street,
            $values->number,
            $values->city,
            $values->zip,
            $country->id,
            $values->company_id,
            $values->company_tax_id,
            $values->company_vat_id,
            null,
            'invoice',
        );
        if ($changeRequest) {
            $this->addressChangeRequestsRepository->acceptRequest($changeRequest);
        } elseif ($changedInvoicing) {
            // generate invoice for all invoiceable payments
            // if address didn't change but invoicing setting did
            // (if address changed, auto invoicing is handled by event handler AddressChangedHandler)

            if ($userRow->invoice && !$userRow->disable_auto_invoice) {
                $payments = $this->paymentsRepository->userPayments($userRow->id)
                    ->where('invoice_id', null)
                    ->fetchAll();

                foreach ($payments as $payment) {
                    $this->hermesEmitter->emit(new HermesMessage('generate_invoice', [
                        'payment_id' => $payment->id,
                    ]), HermesMessage::PRIORITY_LOW);
                }
            }
        }

        $this->invoiceDetailsConfirmation->confirm($userRow);
    }

    public function formSucceededAfterProviders(Form $form, $values): void
    {
        ($this->onSuccess)($form, $this->loadUserRow());
    }
}
