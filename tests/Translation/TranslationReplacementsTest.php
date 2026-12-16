<?php

namespace Illuminate\Tests\Translation;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use PHPUnit\Framework\TestCase;

class TranslationReplacementsTest extends TestCase
{
    public function testCaseVariantsAreReplacedOnlyWhenPresent()
    {
        $translator = $this->translator(['welcome' => 'Hi :name, :Name, :NAME', 'plain' => 'Nothing here', 'colon' => 'At 10:30 :user / :username']);

        $this->assertSame('Hi taylor, Taylor, TAYLOR', $translator->get('messages.welcome', ['name' => 'taylor']));
        $this->assertSame('Nothing here', $translator->get('messages.plain', ['name' => 'taylor']));
        $this->assertSame('At 10:30 u / un', $translator->get('messages.colon', ['user' => 'u', 'username' => 'un']));
        $this->assertSame('Hi taylor, x, X', $translator->get('messages.welcome', ['name' => 'taylor', 'Name' => 'x']));
        $this->assertSame('Hi quiet, Quiet, QUIET', $translator->get('messages.welcome', ['NAME' => 'loud', 'name' => 'quiet']));
        $this->assertSame('Hi , , ', $translator->get('messages.welcome', ['name' => null]));
    }

    public function testPlaceholdersIntroducedByClosuresAreStillReplaced()
    {
        $translator = $this->translator(['tag' => 'Click <link>here</link>']);

        $this->assertSame(
            'Click <a>here Taylor</a>',
            $translator->get('messages.tag', ['link' => fn ($text) => "<a>{$text} :Name</a>", 'name' => 'taylor'])
        );
    }

    public function testFastPathWithReplacementsMatchesFallbackPath()
    {
        $translator = $this->translator(['welcome' => 'Hi :name']);
        $translator->setFallback('en');

        $this->assertSame('Hi Taylor', $translator->get('messages.welcome', ['name' => 'Taylor'], 'en', false));
        $this->assertSame('Hi Taylor', $translator->get('messages.welcome', ['name' => 'Taylor'], 'en'));
        $this->assertSame('Hi Taylor', $translator->get('messages.welcome', ['name' => 'Taylor'], 'fr'));
        $this->assertSame('3 apples', $translator->choice('messages.apples', 3));
    }

    public function testParsedKeyCacheIsBoundedAndFlushable()
    {
        $translator = $this->translator([]);

        for ($i = 0; $i < 3000; $i++) {
            $translator->get("validation.custom.items.{$i}.name.required");
        }

        $parsed = (new \ReflectionProperty($translator, 'parsed'));

        $this->assertLessThanOrEqual(Translator::MAX_PARSED_KEYS, count($parsed->getValue($translator)));
        $this->assertSame(['*', 'validation', 'custom.items.1.name'], $translator->parseKey('validation.custom.items.1.name'));
        $this->assertSame(['pkg', 'group', 'item'], $translator->parseKey('pkg::group.item'));

        $translator->flushParsedKeys();

        $this->assertSame([], $parsed->getValue($translator));
    }

    protected function translator(array $lines)
    {
        $loader = new ArrayLoader;
        $loader->addMessages('en', 'messages', $lines + ['apples' => '{1} One apple|[2,*] :count apples']);

        return new Translator($loader, 'en');
    }
}
