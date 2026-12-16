<?php

namespace Illuminate\Tests\Mail;

use Illuminate\Contracts\View\Factory;
use Illuminate\Mail\Markdown;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use PHPUnit\Framework\TestCase;

class MailMarkdownConverterCacheTest extends TestCase
{
    protected function tearDown(): void
    {
        Markdown::flushState();

        parent::tearDown();
    }

    public function testConvertersAreReusedForTheSameConfiguration()
    {
        $this->assertSame(Markdown::converter(), Markdown::converter());
        $this->assertSame(Markdown::converter(['html_input' => 'escape']), Markdown::converter(['html_input' => 'escape']));
        $this->assertNotSame(Markdown::converter(), Markdown::converter(['html_input' => 'escape']));
    }

    public function testReusedConvertersProduceIdenticalOutput()
    {
        $markdown = "## Dup\n\n## Dup\n\n[ref]: https://example.com\n\n[ref] <b>x</b>";

        $first = (string) Markdown::parse($markdown);

        $this->assertSame($first, (string) Markdown::parse($markdown));
        $this->assertSame(
            "<p>&lt;b&gt;x&lt;/b&gt;</p>\n",
            Markdown::converter(['html_input' => 'escape'])->convert('<b>x</b>')->getContent()
        );
    }

    public function testExtensionChangesAreRespected()
    {
        $this->assertSame("<p>~~gone~~</p>\n", (string) Markdown::parse('~~gone~~'));

        new Markdown(new MailMarkdownConverterCacheViewFactory, ['extensions' => [StrikethroughExtension::class]]);

        $this->assertSame("<p><del>gone</del></p>\n", (string) Markdown::parse('~~gone~~'));

        Markdown::flushState();

        $this->assertSame("<p>~~gone~~</p>\n", (string) Markdown::parse('~~gone~~'));
    }

    public function testNonScalarConfigurationIsNotCached()
    {

        $this->assertNotSame(Markdown::converter(['html_input' => 'allow', 'x' => [new \stdClass]]), Markdown::converter(['html_input' => 'allow', 'x' => [new \stdClass]]));
    }
}

class MailMarkdownConverterCacheViewFactory implements Factory
{
    public function exists($view)
    {
        return false;
    }

    public function file($path, $data = [], $mergeData = [])
    {
    }

    public function make($view, $data = [], $mergeData = [])
    {
    }

    public function share($key, $value = null)
    {
    }

    public function composer($views, $callback)
    {
    }

    public function creator($views, $callback)
    {
    }

    public function addNamespace($namespace, $hints)
    {
    }

    public function replaceNamespace($namespace, $hints)
    {
    }
}
