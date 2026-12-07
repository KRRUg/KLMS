<?php

namespace App\Tests\Functional\Site;

use App\Tests\Functional\DatabaseWebTestCase;

class LoginTest extends DatabaseWebTestCase
{
    public function testLoginAndLogout()
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->followRedirects();

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");

        $form = $crawler->selectButton('Login')->form();
        $form['username']->setValue('user2@localhost.local');
        $form['password']->setValue('user2');
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "User 2");
        $this->assertSelectorNotExists('.alert-error');

        $this->client->request('GET', '/logout');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");
    }

    public function testLoginPageRememberMe()
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->followRedirects(false);

        $crawler = $this->client->request('GET', '/login');
        $this->assertResponseStatusCodeSame(200);

        $form = $crawler->filter('#_remember_me')->closest('form')->form();
        $form['username']->setValue('user2@localhost.local');
        $form['password']->setValue('user2');
        $form['_remember_me']->tick();
        $this->client->submit($form);

        $this->assertResponseRedirects();
        $this->assertResponseHasCookie('REMEMBERME');
    }

    public function testLoginPageWithoutRememberMe()
    {
        $this->databaseTool->loadFixtures([]);
        $this->client->followRedirects(false);

        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('#_remember_me')->closest('form')->form();
        $form['username']->setValue('user2@localhost.local');
        $form['password']->setValue('user2');
        $this->client->submit($form);

        $this->assertResponseRedirects();
        // without the checkbox Symfony only clears an old remember-me cookie (Max-Age=0), it never sets a new one
        $cookies = array_filter(
            $this->client->getResponse()->headers->getCookies(),
            fn ($cookie) => $cookie->getName() === 'REMEMBERME' && !$cookie->isCleared(),
        );
        $this->assertEmpty($cookies);
    }

    public function testLoginUserNotFound()
    {
        $this->databaseTool->loadFixtures([]);

        $this->client->followRedirects(false);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");

        $form = $crawler->selectButton('Login')->form();
        $form['username']->setValue('unkown@localhost.local');
        $form['password']->setValue('pa$$word');
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");
        $this->assertSelectorExists('.alert-error');
    }

    public function testLoginNotConfirmedUser()
    {
        $this->databaseTool->loadFixtures([]);

        $this->client->followRedirects(false);
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseStatusCodeSame(200);

        $form = $crawler->selectButton('Login')->form();
        $form['username']->setValue('user16@localhost.local');
        $form['password']->setValue('pa$$word');
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(302);
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('#dropdownMenuUser', "Anmelden");
        $this->assertSelectorExists('.alert-error');
    }
}