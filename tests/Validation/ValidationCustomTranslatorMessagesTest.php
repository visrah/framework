<?php

namespace Illuminate\Tests\Validation;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\TestCase;

class ValidationCustomTranslatorMessagesTest extends TestCase
{
    public function testFirstMatchingCustomMessageWinsInDeclarationOrder()
    {
        $translator = $this->translator([
            'custom' => [
                'a.b' => ['required' => 'exact first'],
                'a.*' => ['required' => 'wildcard second'],
                'tags.*' => ['required' => 'wildcard first'],
                'tags.1' => ['required' => 'exact second'],
            ],
        ]);

        $validator = new Validator($translator, ['a' => ['b' => '', 'z' => ''], 'tags' => ['', '']], [
            'a.b' => 'required', 'a.z' => 'required', 'tags.*' => 'required',
        ]);

        $this->assertSame([
            'a.b' => ['exact first'],
            'a.z' => ['wildcard second'],
            'tags.0' => ['wildcard first'],
            'tags.1' => ['wildcard first'],
        ], $validator->errors()->toArray());
    }

    public function testCustomMessagesFollowLocaleChangesOnTheSameValidator()
    {
        $loader = new ArrayLoader;
        $loader->addMessages('en', 'validation', ['custom' => ['items.*.name' => ['required' => 'english']]]);
        $loader->addMessages('fr', 'validation', ['custom' => ['items.*.name' => ['required' => 'french']]]);
        $translator = new Translator($loader, 'en');

        $validator = new Validator($translator, ['items' => [['name' => '']]], ['items.*.name' => 'required']);

        $this->assertSame(['english'], $validator->errors()->get('items.0.name'));

        $translator->setLocale('fr');
        $validator->passes();
        $this->assertSame(['french'], $validator->errors()->get('items.0.name'));

        $translator->setLocale('en');
        $validator->passes();
        $this->assertSame(['english'], $validator->errors()->get('items.0.name'));
    }

    public function testCustomMessagesFollowTranslatorChanges()
    {
        $validator = new Validator($this->translator(['custom' => ['name' => ['required' => 'one']]]), ['name' => ''], ['name' => 'required']);

        $this->assertSame(['one'], $validator->errors()->get('name'));

        $validator->setTranslator($this->translator(['custom' => ['na*' => ['required' => 'two']]]));
        $validator->passes();

        $this->assertSame(['two'], $validator->errors()->get('name'));
    }

    public function testOverriddenWildcardLookupIsStillUsed()
    {
        $validator = new class($this->translator(['custom' => []]), ['name' => ''], ['name' => 'required']) extends Validator
        {
            protected function getWildcardCustomMessages($messages, $search, $default)
            {
                return 'overridden '.$search;
            }
        };

        $this->assertSame(['overridden name.required'], $validator->errors()->get('name'));
    }

    public function testRuleParseCacheKeepsWorkingOnceFull()
    {
        for ($i = 0; $i < 2000; $i++) {
            $this->assertSame(['In', ["a{$i}", "b{$i}"]], ValidationRuleParser::parse("in:a{$i},b{$i}"));
        }

        $cache = (new \ReflectionClass(ValidationRuleParser::class))->getProperty('parsedStringRuleCache')->getValue();

        $this->assertLessThanOrEqual(512, count($cache));
        $this->assertArrayHasKey('in:a1999,b1999', $cache);
        $this->assertSame(['Regex', ['/^(a|b),c$/']], ValidationRuleParser::parse('regex:/^(a|b),c$/'));
    }

    protected function translator(array $lines)
    {
        $loader = new ArrayLoader;
        $loader->addMessages('en', 'validation', $lines);

        return new Translator($loader, 'en');
    }
}
