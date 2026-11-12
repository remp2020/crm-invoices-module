<?php

namespace Crm\InvoicesModule\Events;

use Crm\UsersModule\Events\IAddressEvent;
use Crm\UsersModule\Repositories\AddressesRepository;
use Crm\UsersModule\Repositories\UsersRepository;
use League\Event\AbstractListener;
use League\Event\EventInterface;

class AddressRemovedHandler extends AbstractListener
{
    public function __construct(
        private readonly UsersRepository $usersRepository,
        private readonly AddressesRepository $addressesRepository,
    ) {
    }

    public function handle(EventInterface $event)
    {
        if (!($event instanceof IAddressEvent)) {
            throw new \Exception("invalid type of event received: " . get_class($event));
        }

        $address = $event->getAddress();
        if ($address->type !== 'invoice') {
            return;
        }

        if (!$this->addressesRepository->address($address->user, 'invoice')) {
            $this->usersRepository->update($address->user, [
                'invoice' => false,
            ]);
        }
    }
}
