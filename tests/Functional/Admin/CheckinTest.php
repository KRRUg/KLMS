<?php

namespace App\Tests\Functional\Admin;

use App\DataFixtures\SeatmapFixture;
use App\DataFixtures\SettingsFixture;
use App\DataFixtures\ShopFixture;
use App\DataFixtures\UserFixtures;
use App\Entity\Ticket;
use App\Entity\UserAdmin;
use App\Repository\TicketRepository;
use App\Tests\Functional\DatabaseWebTestCase;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

class CheckinTest extends DatabaseWebTestCase
{
    // ShopFixture: redeemed, not punched, no seat; owner user13 (data confirmed)
    private const TICKET_USER13 = 'CODE1-KRRUG-DDDDD';
    private const USER13 = '00000000-0000-0000-0000-00000000000d';
    // user17 has no ticket and unconfirmed data
    private const USER17 = '00000000-0000-0000-0000-000000000011';

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseTool->loadFixtures([ShopFixture::class, UserFixtures::class, SettingsFixture::class, SeatmapFixture::class]);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function ticket(string $code): Ticket
    {
        /** @var TicketRepository $repo */
        $repo = $this->em()->getRepository(Ticket::class);
        $ticket = $repo->findOneByCode($code);
        $this->assertNotNull($ticket);
        $this->em()->refresh($ticket);

        return $ticket;
    }

    private function createRedeemedTicket(string $code, string $redeemer): Ticket
    {
        $ticket = (new Ticket())
            ->setCode($code)
            ->setCreatedAt(new DateTimeImmutable('-2 days'))
            ->setRedeemer(Uuid::fromString($redeemer))
            ->setRedeemedAt(new DateTimeImmutable('-1 day'));
        $this->em()->persist($ticket);
        $this->em()->flush();

        return $ticket;
    }

    public function testIndexListsAttendeesWithoutSeat(): void
    {
        $this->login('admin@localhost.local');
        $crawler = $this->client->request('GET', '/admin/checkin');
        $this->assertResponseIsSuccessful();
        $this->assertPageTitleContains('Express CheckIn');

        $row = $crawler->filter('#GamerTable tbody tr')->reduce(fn ($tr) => str_contains($tr->text(), 'User 13'));
        $this->assertCount(1, $row, 'Attendee without seat must be listed');
        $this->assertStringContainsString('Kein Sitzplatz', $row->text());
        $this->assertCount(1, $row->filter('a[href$="/admin/checkin/' . $this->ticket(self::TICKET_USER13)->getId() . '"]'));
        // no birthdate stored: sorts empty instead of "now"
        $this->assertSame('', $row->filter('td')->eq(3)->attr('data-order'));

        // seated, punched attendee: no seat badge, no check-in button
        $row = $crawler->filter('#GamerTable tbody tr')->reduce(fn ($tr) => str_contains($tr->text(), 'User 1 '));
        $this->assertCount(1, $row);
        $this->assertStringContainsString('Checked-In', $row->text());
        $this->assertStringNotContainsString('Kein Sitzplatz', $row->text());
        $this->assertCount(0, $row->filter('a.btn'));
    }

    public function testPunchConfirmedUser(): void
    {
        $this->login('admin@localhost.local');
        $ticket = $this->ticket(self::TICKET_USER13);

        $crawler = $this->client->request('GET', '/admin/checkin/' . $ticket->getId());
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Ticket einchecken')->form());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-success', 'User 13 erfolgreich eingechecked');
        $this->assertTrue($this->ticket(self::TICKET_USER13)->isPunched());
    }

    public function testPunchUnconfirmedUserIsRejected(): void
    {
        $ticket = $this->createRedeemedTicket('TEST1-KRRUG-UNCNF', self::USER17);
        $this->login('admin@localhost.local');

        $crawler = $this->client->request('GET', '/admin/checkin/' . $ticket->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-warning', 'Daten noch nicht bestätigt');
        $this->client->submit($crawler->selectButton('Ticket einchecken')->form());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-error', 'noch nicht bestätigt');
        $this->assertFalse($this->ticket('TEST1-KRRUG-UNCNF')->isPunched());
    }

    public function testPunchWithInvalidCsrfShowsError(): void
    {
        $this->login('admin@localhost.local');
        $ticket = $this->ticket(self::TICKET_USER13);

        $this->client->request('POST', '/admin/checkin/' . $ticket->getId(), [
            'form' => ['punch' => '', '_token' => 'invalid'],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-error', 'Aktion konnte nicht durchgeführt werden');
        $this->assertFalse($this->ticket(self::TICKET_USER13)->isPunched());
    }

    public function testVerifyUserWithoutTicketIsRejected(): void
    {
        // a check-in-only admin (user 5) must not be able to edit users that are not attendees
        $admin = new UserAdmin(Uuid::fromInteger(5));
        $admin->setPermissions(['ADMIN_CHECKIN']);
        $this->em()->persist($admin);
        $this->em()->flush();
        $this->login('user5@localhost.local');

        $this->client->request('POST', '/admin/checkin/user/verify/' . self::USER17, [
            'user' => ['nickname' => 'Hacked', 'firstname' => 'X', 'surname' => 'Y', 'birthdate' => '1990-01-01', 'gender' => 'm'],
        ]);

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame(0, $this->mock->countRequests('PATCH'));
    }

    public function testVerifyUserIgnoresInvalidDataOfFieldsNotInForm(): void
    {
        // stored before the current constraints existed; not part of the check-in form
        $this->mock->setUserData(self::USER13, ['phone' => '0664-1234567', 'website' => 'www.example']);
        $this->login('admin@localhost.local');
        $ticket = $this->ticket(self::TICKET_USER13);

        $crawler = $this->client->request('GET', '/admin/checkin/' . $ticket->getId());
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/admin/checkin/user/verify/' . self::USER13 . '"]')->form();
        $form['user[nickname]'] = 'User 13 Neu';
        $form['user[birthdate]'] = '1990-01-01';
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-success', 'User erfolgreich bearbeitet');
        $this->assertSame(1, $this->mock->countRequests('PATCH'));
        $request = $this->mock->getLastRequest('PATCH');
        $this->assertSame(self::USER13, $request->id);
        $this->assertSame('User 13 Neu', $request->body['nickname']);
        $this->assertArrayNotHasKey('phone', $request->body);
    }

    public function testVerifyUserRejectsInvalidEditedField(): void
    {
        $this->login('admin@localhost.local');
        $ticket = $this->ticket(self::TICKET_USER13);

        $crawler = $this->client->request('GET', '/admin/checkin/' . $ticket->getId());
        $form = $crawler->filter('form[action$="/admin/checkin/user/verify/' . self::USER13 . '"]')->form();
        $form['user[nickname]'] = str_repeat('x', 65);
        $form['user[birthdate]'] = '1990-01-01';
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('cannot be longer than 64', $this->client->getResponse()->getContent());
        $this->assertSame(0, $this->mock->countRequests('PATCH'));
    }

    public function testVerifyUserAjaxReturnsJson(): void
    {
        $this->login('admin@localhost.local');
        $ticket = $this->ticket(self::TICKET_USER13);

        $crawler = $this->client->request('GET', '/admin/checkin/' . $ticket->getId());
        $form = $crawler->filter('form[action$="/admin/checkin/user/verify/' . self::USER13 . '"]')->form();
        $form['user[birthdate]'] = '1990-01-01';
        $this->client->xmlHttpRequest('POST', $form->getUri(), $form->getPhpValues());

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');
        $json = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertTrue($json['confirmed']);
        $this->assertStringContainsString('User 13', $json['html']);
        $this->assertSame(1, $this->mock->countRequests('PATCH'));
    }

    public function testVerifyUserAjaxWithExpiredSessionIsNotJson(): void
    {
        $this->login('admin@localhost.local');
        $ticket = $this->ticket(self::TICKET_USER13);

        $crawler = $this->client->request('GET', '/admin/checkin/' . $ticket->getId());
        $form = $crawler->filter('form[action$="/admin/checkin/user/verify/' . self::USER13 . '"]')->form();
        $form['user[birthdate]'] = '1990-01-01';

        // session expired: the request is redirected to the login page, which must not look like success to the JS
        $this->client->getCookieJar()->clear();
        $this->client->xmlHttpRequest('POST', $form->getUri(), $form->getPhpValues());

        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('/login', $this->client->getRequest()->getUri());
        $this->assertStringNotContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $this->assertNull(json_decode($this->client->getResponse()->getContent(), true));
        $this->assertSame(0, $this->mock->countRequests('PATCH'));
    }
}
