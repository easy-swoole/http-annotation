<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\HttpAnnotation\Binding\{FieldValue, ValidationMessage};
use EasySwoole\HttpAnnotation\Document\RuleDescription;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\{GreaterThanField, RuleGroup};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class TemplateTest extends TestCase
{
    public function testBuiltInRulesHaveTemplatesWithKnownPlaceholders(): void
    {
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
            self::assertTemplate(RuleDescription::MAP[$name] ?? '', $keys, $name);

            // 跳过条件和分支不会独立报错。
            if (is_subclass_of($class, AbstractValidator::class)) {
                $keys = array_map(static fn(string $key) => $key === 'field' ? 'other' : $key, $keys);
                self::assertTemplate(ValidationMessage::MAP["rule.$name"] ?? '', ['field', ...$keys], "rule.$name");
            }
        }
    }

    private static function assertTemplate(string $template, array $keys, string $name): void
    {
        self::assertNotEmpty(trim($template), "Missing template for $name");
        preg_match_all('/\{(\w+)\}/', $template, $matches);
        self::assertSame([], array_diff($matches[1], $keys), "Unknown placeholders in $name");
    }

    public function testFieldPlaceholderUsesCurrentPathInErrorsAndExternalReferenceInDocs(): void
    {
        $rule = new GreaterThanField('minAmount');
        $state = new FieldValue([], 'items[0].amount', false, 1, 1);
        $message = (new ValidationMessage())->ruleFailure('save', $state, $rule);
        self::assertSame('items[0].amount 必须大于 minAmount', $message->getMessage());

        $fields = [
            'minAmount' => new FieldDefinition('minAmount', 'min_amount', 'int', false, false, sources: [ParamFrom::JSON]),
        ];
        $doc = (new RuleDescription())->describe(RuleGroup::compile([$rule]), $fields);
        self::assertSame('必须大于 min_amount', $doc['rules'][0]['description']);
    }
}
