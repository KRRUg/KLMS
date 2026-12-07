<?php

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Entity\Ticket;
use App\Entity\User;
use App\Idm\Exception\PersistException;
use App\Idm\IdmManager;
use App\Exception\TicketLivecycleException;
use App\Form\UserSelectType;
use App\Form\UserType;
use App\Service\SeatmapService;
use App\Service\ShopService;
use App\Service\TicketService;
use App\Service\UserService;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\IsGranted;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[IsGranted('ROLE_ADMIN_CHECKIN')]
#[Route(path: '/checkin', name: 'checkin')]
class CheckinController extends BaseController
{
    private readonly TicketService $ticketService;
    private readonly UserService $userService;
    private readonly ShopService $shopService;
    private readonly SeatmapService $seatmapService;
    private readonly ValidatorInterface $validator;
    private IdmManager $manager;

    public function __construct(IdmManager $manager,
                                TicketService $ticketService,
                                UserService $userService,
                                ShopService $shopService,
                                SeatmapService $seatmapService,
                                ValidatorInterface $validator,
                                SerializerInterface $serializer
    ){
        parent::__construct($serializer);
        $this->manager = $manager;
        $this->validator = $validator;
        $this->ticketService = $ticketService;
        $this->userService = $userService;
        $this->shopService = $shopService;
        $this->seatmapService = $seatmapService;
    }

    private function createUserSelectForm(): FormInterface
    {
        $form = $this->createFormBuilder();
        $form->add('user', UserSelectType::class);

        return $form->getForm();
    }

    private function createTicketCheckinForm(Ticket $ticket): FormInterface
    {
        $form = $this->createFormBuilder()
            ->setAction($this->generateUrl('admin_checkin_update', ['id' => $ticket->getId()]));
        $form->add('punch', SubmitType::class);

        return $form->getForm();
    }

    /**
     * Fields of UserType edited by the check-in verification form. All other fields are removed,
     * otherwise submitting the form would clear them (they are not part of the request).
     */
    private const USER_VERIFY_FIELDS = ['email', 'nickname', 'firstname', 'surname', 'birthdate', 'gender', 'infoMails', 'personalDataConfirmed'];

    private function createUserVerifyForm(User $user): FormInterface
    {
        $form = $this->createForm(UserType::class, $user, [
            'disable_on_lock' => false,
            'with_image' => false,
            'action' => $this->generateUrl('admin_checkin_user_verify', ['uuid' => $user->getUuid()]),
            // The User is not validated as a whole: a stored value of a field that is not part of this
            // form (e.g. an old phone number) would block saving without a way to fix it here.
            // The edited fields are validated by validateUserVerifyFields() instead.
            'validation_groups' => false,
        ]);
        foreach ($form->all() as $name => $child) {
            if (!in_array($name, self::USER_VERIFY_FIELDS, true)) {
                $form->remove($name);
            }
        }

        return $form;
    }

    /**
     * Validates the properties of the User that the verify form edits, adding errors to the fields.
     */
    private function validateUserVerifyFields(FormInterface $form, User $user): void
    {
        foreach (self::USER_VERIFY_FIELDS as $field) {
            if (!$form->has($field) || $form->get($field)->isDisabled()) {
                continue;
            }
            foreach ($this->validator->validateProperty($user, $field) as $violation) {
                $form->get($field)->addError(new FormError(
                    $violation->getMessage(),
                    $violation->getMessageTemplate(),
                    $violation->getParameters(),
                    $violation->getPlural(),
                    $violation,
                ));
            }
        }
    }

    /**
     * Collects the addons ordered by the user, split into paid and unpaid (open) quantities.
     *
     * @return array<int, array{name: string, paid: int, unpaid: int}>
     */
    private function getUserAddons(User $user): array
    {
        $paid = $this->shopService->countOrderedAddons($user, paidOnly: true);
        $notDead = $this->shopService->countOrderedAddons($user, paidOnly: false);

        $result = [];
        foreach ($this->shopService->getAddons(all: true) as $addon) {
            $id = $addon->getId();
            $paidCnt = (int) ($paid[$id] ?? 0);
            $unpaidCnt = (int) ($notDead[$id] ?? 0) - $paidCnt;
            if ($paidCnt > 0 || $unpaidCnt > 0) {
                $result[] = ['name' => $addon->getName(), 'paid' => $paidCnt, 'unpaid' => $unpaidCnt];
            }
        }

        return $result;
    }

    /**
     * Parameters for admin/checkin/_top_cards.html.twig.
     */
    private function getTopCardsParams(User $user, ?Ticket $ticket): array
    {
        return [
            'user' => $user,
            'ticketBuyer' => $ticket?->getShopOrderPosition()?->getOrder()?->getOrderer(),
            'addons' => $this->getUserAddons($user),
            'hasOpenOrders' => $this->shopService->hasOpenOrders($user),
        ];
    }

    #[Route(path: '', name: '', methods: ['GET'])]
    public function index(): Response
    {
        $tickets = $this->ticketService->queryTickets();
        $uuids = array_map(fn (Ticket $t) => $t->getRedeemer(), $tickets);
        $uuids = array_filter($uuids, fn (?UuidInterface $uuid) => !empty($uuid));
        $users = $this->userService->getUsers($uuids, assoc: true);
        // uuid string => true, for an in-memory "has a seat" lookup in the template
        $seated = array_fill_keys(array_map(fn (UuidInterface $uuid) => $uuid->toString(), $this->seatmapService->getSeatOwners()), true);

        return $this->render('admin/checkin/index.html.twig', [
            'tickets' => $tickets,
            'users' => $users,
            'seated' => $seated,
        ]);
    }
    private static function clickedIfExists(FormInterface $form, string $field): bool
    {
        return $form->has($field) ? $form->get($field)->isClicked() : false;
    }

    #[Route(path: '/{id}', name: '_update', methods: ['POST'])]
    public function update(Request $request, Ticket $ticket): Response
    {
        $user = $this->ticketService->userByTicket($ticket);
        if (is_null($user)) {
            $this->addFlash('error', 'Ticket ist keinem User zugeordnet.');
            return $this->redirectToRoute('admin_checkin');
        }

        $form = $this->createTicketCheckinForm($ticket);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', 'Aktion konnte nicht durchgeführt werden, bitte erneut versuchen.');
            return $this->redirectToRoute('admin_checkin_show', ['id' => $ticket->getId()]);
        }
        if (!$user->getPersonalDataConfirmed()) {
            $this->addFlash('error', "Die Daten von User {$user->getNickname()} sind noch nicht bestätigt. Bitte zuerst die Userdaten bestätigen.");
            return $this->redirectToRoute('admin_checkin_show', ['id' => $ticket->getId()]);
        }

        try {
            switch (true) {
                case self::clickedIfExists($form, 'punch'):
                    if (!$this->ticketService->punchTicket($ticket)) {
                        $this->addFlash('warning', "User {$user->getNickname()} ist bereits eingechecked.");
                        return $this->redirectToRoute('admin_checkin');
                    }
                    break;
                default:
                    $this->addFlash('error', "Aktion konnte nicht durchgeführt werden");
                    return $this->redirectToRoute('admin_checkin');
            }
        } catch (TicketLivecycleException $exception) {
            $this->addFlash('error', "Aktion konnte nicht durchgeführt werden ({$exception->getMessage()}).");
            return $this->redirectToRoute('admin_checkin');
        }
        $this->addFlash('success', "User " . $user->getNickname() . " erfolgreich eingechecked!");

        return $this->redirectToRoute('admin_checkin');
    }

    #[Route(path: '/{id}', name: '_show', methods: ['GET'])]
    public function show(Ticket $ticket): Response
    {
        $user = $this->ticketService->userByTicket($ticket);
        if (is_null($user)) {
            $this->addFlash('error', 'Ticket ist keinem User zugeordnet.');
            return $this->redirectToRoute('admin_checkin');
        }

        $ticketCheckinForm = $this->createTicketCheckinForm($ticket);
        $userVerifyForm = $this->createUserVerifyForm($user);

        return $this->render('admin/checkin/show.html.twig', $this->getTopCardsParams($user, $ticket) + [
            'ticket' => $ticket,
            'ticketCheckinForm' => $ticketCheckinForm->createView(),
            'userVerifyForm' => $userVerifyForm->createView(),
        ]);
    }

    #[Route(path: '/user/verify/{uuid}', name: '_user_verify', methods: ['POST'])]
    public function verifyUser(Request $request, string $uuid): Response
    {
        if (!Uuid::isValid($uuid)) {
            throw new BadRequestHttpException('Not a valid UUID');
        }
        $user = $this->userService->getUsers([Uuid::fromString($uuid)])[0] ?? null;

        if (empty($user)) {
            throw $this->createNotFoundException('User not found');
        }
        // Check-in admins may only edit attendees, i.e. users who redeemed a ticket.
        $ticket = $this->ticketService->getTicketUser($user);
        if (is_null($ticket)) {
            throw $this->createNotFoundException('User has no ticket');
        }

        $form = $this->createUserVerifyForm($user);
        // Saving this form always confirms the data. Submit the flag with the form (instead of setting it
        // afterwards), so UserType::onPostSubmit checks that all confirmable fields are filled.
        $data = $request->request->all($form->getName());
        $data['personalDataConfirmed'] = '1';
        $form->submit($data);
        $this->validateUserVerifyFields($form, $user);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $user = $form->getData();
                $this->manager->persist($user);
                $this->manager->flush();

                if ($request->isXmlHttpRequest()) {
                    // Explicit JSON success response: the page refreshes the top cards without reload. Any other
                    // response (e.g. the login page after a redirect, if the session expired) is treated as failure.
                    return $this->json([
                        'confirmed' => (bool) $user->getPersonalDataConfirmed(),
                        'html' => $this->renderView('admin/checkin/_top_cards.html.twig', $this->getTopCardsParams($user, $ticket)),
                    ]);
                }

                $this->addFlash('success', 'User erfolgreich bearbeitet!');
                return $this->redirectToRoute('admin_checkin');
            } catch (PersistException $e) {
                match ($e->getCode()) {
                    PersistException::REASON_NON_UNIQUE => $form->get('nickname')->addError(new FormError('Nickname und/oder Email ist schon in Verwendung')),
                    default => $form->get('nickname')->addError(new FormError('Es ist ein unerwarteter Fehler beim User bearbeiten aufgetreten')),
                };
            }

        }

        return $this->render('admin/checkin/_form.user_verify.html.twig', [
            'form' => $form->createView(),
        ], new Response(
            null,
            $form->isSubmitted() && !$form->isValid() ? 422 : 200,
        ));
    }


}
