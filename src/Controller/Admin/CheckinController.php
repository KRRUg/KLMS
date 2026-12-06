<?php

namespace App\Controller\Admin;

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
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Annotation\Route;

#[IsGranted('ROLE_ADMIN_CHECKIN')]
#[Route(path: '/checkin', name: 'checkin')]
class CheckinController extends AbstractController
{
    private readonly TicketService $ticketService;
    private readonly UserService $userService;
    private readonly ShopService $shopService;
    private readonly SeatmapService $seatmapService;
    private IdmManager $manager;

    public function __construct(IdmManager $manager,
                                TicketService $ticketService,
                                UserService $userService,
                                ShopService $shopService,
                                SeatmapService $seatmapService
    ){
        $this->manager = $manager;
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
        ]);
        foreach ($form->all() as $name => $child) {
            if (!in_array($name, self::USER_VERIFY_FIELDS, true)) {
                $form->remove($name);
            }
        }

        return $form;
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
        $error = "";
        if ($form->isSubmitted() && $form->isValid()) {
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
            if (!empty($error)) {
                $this->addFlash('error', $error);
            } else {
                $this->addFlash('success', "User " . $user->getNickname() . " erfolgreich eingechecked!");
            }
        }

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

        $form = $this->createUserVerifyForm($user);
        // Saving this form always confirms the data. Submit the flag with the form (instead of setting it
        // afterwards), so UserType::onPostSubmit checks that all confirmable fields are filled.
        $data = $request->request->all($form->getName());
        $data['personalDataConfirmed'] = '1';
        $form->submit($data);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $user = $form->getData();
                $this->manager->persist($user);
                $this->manager->flush();

                if ($request->isXmlHttpRequest()) {
                    // return the updated top cards, so the page can refresh them without reload
                    $ticket = $this->ticketService->getTicketUser($user);
                    return $this->render('admin/checkin/_top_cards.html.twig', $this->getTopCardsParams($user, $ticket));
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
