<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\HttpAnnotation\Binding\{FieldValue, ValidationMessage};
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\InArray;
use PHPUnit\Framework\TestCase;

final class ValidationMessageTest extends TestCase
{
    public function testCustomParseMessageHasNoAutomaticPrefix(): void
    {
        $messages = new ValidationMessage(static fn() => ['parse.json' => '请检查报文格式']);
        $error = $messages->failure('save', [ParamFrom::JSON], null, 'parse.json');
        self::assertSame('请检查报文格式', $error->getMessage());
    }

    public function testRuleArgumentsPreserveNumericTypes(): void
    {
        $state = new FieldValue([], 'status', false, 7, 7);
        $error = (new ValidationMessage())->ruleFailure('validate', $state, new InArray([0, 0.0, '0']));
        self::assertSame('status 允许值为 [0,0.0,"0"]', $error->getMessage());
    }

    public function testUnencodableOptionsKeepFailureLocationAndRule(): void
    {
        $state = new FieldValue([ParamFrom::JSON], 'items[1].status', false, 7, 7);
        $custom = new ValidationMessage(static fn() => ['rule.InArray' => '请选择 {values}']);
        foreach ([new ValidationMessage(), $custom] as $messages) {
            foreach ([[INF], ["\xff"]] as $values) {
                $error = $messages->ruleFailure('save', $state, new InArray($values));
                self::assertSame('[save] JSON.items[1].status 校验失败', $error->getMessage());
                self::assertSame('items[1].status', $error->getFieldPath());
                self::assertSame(ParamFrom::JSON, $error->getSource());
                self::assertSame('InArray', $error->getRuleName());
                self::assertSame('rule.InArray', $error->getMessageKey());
                self::assertInstanceOf(\JsonException::class, $error->getPrevious());
            }
        }
        $explicit = $custom->ruleFailure('save', $state, new InArray([INF], errorMsg: '状态无效'));
        self::assertSame('状态无效', $explicit->getMessage());
        $plain = new ValidationMessage(static fn() => ['rule.InArray' => '{field} 无效']);
        self::assertSame('items[1].status 无效', $plain->ruleFailure('save', $state, new InArray([INF]))->getMessage());
    }
}
