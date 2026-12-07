<?php

namespace App\Form;

use App\Entity\Traits\HistoryAwareEntity;
use App\Security\LoginUser;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\Event\PostSubmitEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Bundle\SecurityBundle\Security;

class AuthorInsertSubscriber implements EventSubscriberInterface
{
    private readonly Security $security;

    public function __construct(Security $security)
    {
        $this->security = $security;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FormEvents::POST_SUBMIT => 'onPostSubmit',
        ];
    }

    public function onPostSubmit(PostSubmitEvent $event): void
    {
        $data = $event->getData();
        $user = $this->security->getUser();

        if (!($data instanceof HistoryAwareEntity) || !($user instanceof LoginUser)) {
            return;
        }

        $user = $user->getUser();
        $uuid = $user->getUuid();
        if (empty($data->getAuthorId())) {
            $data->setAuthorId($uuid);
        }
        // $data is modified in place; PostSubmitEvent::setData() is not allowed anymore
        $data->setModifierId($uuid);
    }
}
