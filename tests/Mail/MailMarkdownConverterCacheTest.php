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

    public function testParseReusesConvertersForTheSameConfiguration()
    {
        $converters = new \ReflectionProperty(Markdown::class, 'parseConverters');

        Markdown::parse('a');
        Markdown::parse('b');
        Markdown::parse('c', encoded: true);

        $this->assertCount(1, $converters->getValue());
    }

    public function testConverterAlwaysReturnsAFreshInstance()
    {
        $this->assertNotSame(Markdown::converter(), Markdown::converter());
    }

    public function testCustomisingAConverterDoesNotAffectParse()
    {
        $this->assertSame("<p>~~a~~</p>\n", (string) Markdown::parse('~~a~~'));

        $converter = Markdown::converter();
        $converter->getEnvironment()->addExtension(new StrikethroughExtension);

        $this->assertSame("<p><del>b</del></p>\n", $converter->convert('~~b~~')->getContent());
        $this->assertSame("<p>~~c~~</p>\n", (string) Markdown::parse('~~c~~'));

        Markdown::flushState();

        $converter = Markdown::converter();
        $converter->getEnvironment()->addExtension(new StrikethroughExtension);

        $this->assertSame("<p>~~d~~</p>\n", (string) Markdown::parse('~~d~~'));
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

    public function testSubclassesOverridingTheConverterAreNotCached()
    {
        $this->assertSame("<p>sub</p>\n", (string) MailMarkdownConverterCacheSubclass::parse('x'));
        $this->assertSame("<p>sub</p>\n", (string) MailMarkdownConverterCacheSubclass::parse('y'));
        $this->assertSame("<p>x</p>\n", (string) Markdown::parse('x'));
    }
}

class MailMarkdownConverterCacheSubclass extends Markdown
{
    public static function converter(array $config = [])
    {
        return new class(parent::converter($config))
        {
            public function __construct(private $converter)
            {
            }

            public function convert($text)
            {
                return $this->converter->convert('sub');
            }
        };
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
