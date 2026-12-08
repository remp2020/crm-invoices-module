<?php

namespace Crm\InvoicesModule\Forms;

use Crm\ApplicationModule\Forms\Controls\CountriesSelectItemsBuilder;
use Crm\ApplicationModule\Forms\FormPatterns;
use Crm\ApplicationModule\Models\Config\ApplicationConfig;
use Crm\ApplicationModule\Models\DataProvider\DataProviderException;
use Crm\ApplicationModule\Models\DataProvider\DataProviderManager;
use Crm\ApplicationModule\UI\Form;
use Crm\InvoicesModule\Models\Invoice\InvoiceDetailsConfirmation;
use Crm\UsersModule\DataProviders\AddressFormDataProviderInterface;
use Crm\UsersModule\Repositories\AddressChangeRequestsRepository;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\CountriesRepository;
use Crm\UsersModule\Repositories\UsersRepository;
use Nette\Application\BadRequestException;
use Nette\Localization\Translator;
use Nette\Security\User;
use Nette\Utils\ArrayHash;
use Tomaj\Form\Renderer\BootstrapRenderer;

class ChangeInvoiceDetailsFormFactory
{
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
            ->setRequired('invoices.frontend.change_invoice_details.company_name.required');
        $form->addText('street', 'invoices.frontend.change_invoice_details.street.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.street.placeholder')
            ->setNullable()
            ->addRule($form::Pattern, 'invoices.frontend.change_invoice_details.street.pattern', FormPatterns::STREET_NAME)
            ->setRequired('invoices.frontend.change_invoice_details.street.required');
        $form->addText('number', 'invoices.frontend.change_invoice_details.number.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.number.placeholder')
            ->setNullable()
            ->addRule($form::Pattern, 'invoices.frontend.change_invoice_details.number.pattern', FormPatterns::STREET_NUMBER)
            ->setRequired('invoices.frontend.change_invoice_details.number.required');
        $form->addText('city', 'invoices.frontend.change_invoice_details.city.label')
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.city.placeholder')
            ->setNullable()
            ->setRequired('invoices.frontend.change_invoice_details.city.required');
        $form->addText('zip', $this->translator->translate('invoices.frontend.change_invoice_details.zip.label'))
            ->setHtmlAttribute('placeholder', 'invoices.frontend.change_invoice_details.zip.placeholder')
            ->setHtmlAttribute('autocomplete', 'postal-code')
            ->setNullable()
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
            ->setOption('id', 'invoice-country')
            ->setOption(
                'description',
                $this->translator->translate('invoices.frontend.change_invoice_details.country_id.foreign_country', ['contactEmail' => $contactEmail]),
            )
            ->setRequired('invoices.frontend.change_invoice_details.country_id.required');

        $form->onSuccess[] = [$this, 'formSucceeded'];

        /** @var AddressFormDataProviderInterface[] $providers */
        $providers = $this->dataProviderManager->getProviders('invoices.dataprovider.invoice_address_form', AddressFormDataProviderInterface::class);
        foreach ($providers as $sorting => $provider) {
            $form = $provider->provide(['form' => $form, 'addressType' => 'invoice', 'user' => $row]);
        }

        $form->addSubmit('send', $this->translator->translate('invoices.frontend.change_invoice_details.submit'));

        $form->setDefaults($defaults);

        $form->onSuccess[] = [$this, 'formSucceededAfterProviders'];

        return $form;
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

        $invoiceAddress = $this->addressesRepository->address($userRow, 'invoice');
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
        }

        $this->invoiceDetailsConfirmation->confirm($userRow);
    }

    public function formSucceededAfterProviders(Form $form, $values): void
    {
        ($this->onSuccess)($form, $this->loadUserRow());
    }
}
