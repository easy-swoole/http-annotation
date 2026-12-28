<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\HttpAnnotation\Document\RuleDescription;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Language\{ChineseMap, EnglishMap};
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\{GreaterThanField, RuleGroup};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class TemplateTest extends TestCase
{
    private static function placeholders(array $templates): array
    {
        $tokens = [];
        foreach ($templates as $name => $template) {
            self::assertNotEmpty(trim($template), "Empty template for $name");
            preg_match_all('/\{(\w+)\}/', $template, $matches);
            sort($matches[1]);
            $tokens[$name] = $matches[1];
        }
        ksort($tokens);
        return $tokens;
    }

    public function testBuiltInRulesHaveTemplatesWithKnownPlaceholders(): void
    {
        $messages = self::placeholders(EnglishMap::MESSAGES);
        $rules = self::placeholders(EnglishMap::RULES);
        self::assertSame($messages, self::placeholders(ChineseMap::MESSAGES));
        self::assertSame($rules, self::placeholders(ChineseMap::RULES));
        self::assertSame(['path'], $messages['default']);
        foreach (['@default', '@default.skip', '@unlimited', '@loose', '@separator'] as $key) {
            self::assertSame([], $rules[$key], $key);
        }

        foreach (glob(__DIR__ . '/../../src/Validator/*.php') as $file) {
            $class = 'EasySwoole\\HttpAnnotation\\Validator\\' . basename($file, '.php');
            if (!method_exists($class, 'ruleName')) {
                continue;
            }
            $name = $class::ruleName();
            $properties = (new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC);
            $keys = [];
            foreach ($properties as $property) {
                if ($property->isReadOnly() && !in_array($property->name, ['errorMsg', 'func', 'then', 'else'], true)) {
                    $keys[] = $property->name;
                }
            }
            self::assertArrayHasKey($name, $rules);
            self::assertSame([], array_diff($rules[$name], $keys), $name);

            // 跳过条件和分支不会独立报错。
            if (is_subclass_of($class, AbstractValidator::class)) {
                self::assertArrayHasKey("rule.$name", $messages);
                self::assertContains('path', $messages["rule.$name"], $name);
                self::assertSame([], array_diff($messages["rule.$name"], ['path', ...$keys]), $name);
            }
        }
    }

    public function testMessagesAndDescriptionsExplainEmptyObjectsAndPhonePrefixes(): void
    {
        foreach ([EnglishMap::class => 'empty object', ChineseMap::class => '空对象'] as $map => $empty) {
            self::assertStringContainsString($empty, $map::MESSAGES['rule.NotEmpty']);
            self::assertStringContainsString($empty, $map::RULES['NotEmpty']);
            self::assertStringContainsString($empty, $map::RULES['SkipIfEmpty']);
            foreach ([$map::MESSAGES['rule.IsPhoneNumber'], $map::RULES['IsPhoneNumber']] as $text) {
                self::assertStringContainsString('13', $text);
                self::assertStringContainsString('19', $text);
            }
        }
    }

    public function testErrorsUsePathAndPhpNameWhileDocsUseExternalReference(): void
    {
        $rule = new GreaterThanField('minAmount');
        $error = new ParamValidateFail('save', [ParamFrom::JSON], 'items[0].amount', $rule);
        self::assertSame('items[0].amount must be greater than minAmount', $error->formatMessage(EnglishMap::MESSAGES));
        self::assertSame('items[0].amount 必须大于 minAmount', $error->formatMessage(ChineseMap::MESSAGES));

        $fields = [
            'minAmount' => new FieldDefinition('minAmount', 'min_amount', 'int', false, false, sources: [ParamFrom::JSON]),
        ];
        $group = RuleGroup::compile([$rule]);
        $doc = (new RuleDescription())->describe($group, $fields);
        self::assertSame('Must be greater than min_amount', $doc['rules'][0]['description']);
        $doc = (new RuleDescription(ChineseMap::RULES))->describe($group, $fields);
        self::assertSame('必须大于 min_amount', $doc['rules'][0]['description']);
    }
}
