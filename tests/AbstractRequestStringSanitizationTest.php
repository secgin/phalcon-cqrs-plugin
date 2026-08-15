<?php

namespace YG\Phalcon\Cqrs\Tests;

use PHPUnit\Framework\TestCase;
use YG\Phalcon\Cqrs\AbstractRequest;

final class AbstractRequestStringSanitizationTest extends TestCase
{
    public function testItRemovesScriptAndEventHandlerFromConstructorString(): void
    {
        $request = SanitizationRequest::create([
            'title' => '" onfocus=alert(1) autofocus=" "><script>alert(1)</script>',
        ]);

        self::assertSame('" autofocus=" ">', $request->title);
    }

    public function testItRemovesEventHandlerFromPropertyString(): void
    {
        $request = SanitizationRequest::create([
            'title' => 'Başlık',
            'name' => '<img src=x onerror="alert(1)" alt="logo">',
        ]);

        self::assertSame('<img src=x alt="logo">', $request->name);
    }

    /**
     * @dataProvider javascriptUrlProvider
     */
    public function testItRemovesJavascriptUrlAttributes(string $value): void
    {
        $request = SanitizationRequest::create([
            'title' => $value,
        ]);

        self::assertSame('<a>Bağlantı</a>', $request->title);
    }

    public function javascriptUrlProvider(): array
    {
        return [
            'plain protocol' => ['<a href="javascript:alert(1)">Bağlantı</a>'],
            'encoded whitespace' => ['<a href="java&#x0A;script:alert(1)">Bağlantı</a>'],
        ];
    }

    public function testItPreservesNormalHtmlAndCss(): void
    {
        $html = '<p class="lead" style="color: red">Merhaba</p>';

        $request = SanitizationRequest::create([
            'title' => $html,
        ]);

        self::assertSame($html, $request->title);
    }
}

final class SanitizationRequest extends AbstractRequest
{
    public string $title;
    public string $name;

    public function __construct(string $title)
    {
        $this->title = $title;
    }
}
