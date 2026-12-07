<?php

namespace App\Tests\Unit\Form;

use App\Form\HtmlHandlingSubscriber;
use App\Form\HtmlTextareaType;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

class HtmlTextareaTypeTest extends TypeTestCase
{
    protected function getExtensions(): array
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('getContext')->willReturn(new RequestContext('', 'GET', 'klms.example', 'https'));

        $type = new HtmlTextareaType(new HtmlHandlingSubscriber($router));

        return [new PreloadedExtension([$type], [])];
    }

    private function submit(string $html, array $options = []): string
    {
        $form = $this->factory->create(HtmlTextareaType::class, null, $options);
        $form->submit($html);
        $this->assertTrue($form->isSynchronized());

        return $form->getData();
    }

    public function testNonAsciiCharactersSurvive()
    {
        $html = '<p>Grüße aus Österreich – €5 „Zitat“ ß 🎮 漢字</p>';
        $this->assertSame($html, $this->submit($html));
    }

    public function testEntitiesAreDecodedButMarkupEscapesStay()
    {
        $this->assertSame(
            '<p>&amp; &lt;b&gt; ü ä €</p>',
            $this->submit('<p>&amp; &lt;b&gt; &uuml; &#228; &euro;</p>')
        );
    }

    public function testScriptsAndEmptyHeadlinesAreRemoved()
    {
        $this->assertSame(
            '<h2>Überschrift</h2><p>Text</p>',
            $this->submit("<h2>Überschrift</h2><script>alert(1)</script><h3>&nbsp;</h3><p>Text</p>")
        );
    }

    public function testAbsoluteUrlsOfOwnHostBecomeRelative()
    {
        $this->assertSame(
            '<p><a href="/content/info">Info ä</a></p>',
            $this->submit('<p><a href="https://klms.example/content/info">Info ä</a></p>', [HtmlTextareaType::FIX_URLS => 'relative'])
        );
    }
}
