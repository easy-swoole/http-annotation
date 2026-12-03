<?php

namespace EasySwoole\HttpAnnotation\Validator\AbstractInterface;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\MsgMap\DefaultMap;

abstract class AbstractValidator
{
    /** 保持既有跳过规则的判定顺序，避免行为漂移。 */
    private const SKIP_RULE_ORDER = [
        'Optional',
        'IgnoreValidatorWhenEmpty',
        'IgnoreValidatorWhenValueInArray',
        'OptionalIfParamMiss',
        'OptionalIfParamSet',
        'OptionalIfParamValInArray',
        'OptionalIfParamValNoInArray',
    ];
    /**
     * @var string|null
     */
    private string|null $errorMsgTpl = null;

    private array|null $args = null;


    function execute(ValidateRequest $request):bool
    {
        if($this->isIgnoreCheck($request)){
            return true;
        }
        return $this->validate($request);
    }


    abstract protected function validate(ValidateRequest $validateRequest):bool;


    abstract static function ruleName():string;


    /**
     * 规则参数请用protected
     */
    function getRuleArgs():array
    {
        if($this->args === null){
            $list = [];
            foreach ($this as $key => $val){
                $list[$key] = $val;
            }
            unset($list['errorMsgTpl']);
            unset($list['args']);
            $this->args = $list;
        }
        return $this->args;
    }

    function errorMsgTpl(string|null $msg = null):string|null
    {
        if(!empty($msg)){
            $this->errorMsgTpl = $msg;
        }
        return $this->errorMsgTpl;
    }

    function errorMsg(string $validateParamName,string|null $validateMsgMapClass = null):string
    {
        if(empty($this->errorMsgTpl)){
            if($validateMsgMapClass === null){
                $validateMsgMapClass = DefaultMap::class;
            }else if(!is_subclass_of($validateMsgMapClass,ValidateMsgMapInterface::class)){
                throw new \TypeError("class {$validateMsgMapClass} must implement ValidateMsgMapInterface");
            }
            $tpl = $validateMsgMapClass::getMsgTpl(static::ruleName());
            if(empty($tpl)){
                $tpl = $validateMsgMapClass::getDefaultMsgTpl(static::ruleName());
            }
        }else{
            $tpl = $this->errorMsgTpl;
        }
        $tpl = str_replace('{#validateParam}',$validateParamName,$tpl);
        foreach ($this->getRuleArgs() as $key => $val){
            if(is_callable($val)){
                $val = "Custom Func";
            }elseif (is_array($val)){
                $val = json_encode($val,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            }elseif(is_object($val)){
                if(method_exists($val,"__toString")){
                    $val = $val->__toString();
                }else{
                    $val = json_encode($val,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
                }
            }elseif(is_bool($val)){
                $val = $val ? 'true' : 'false';
            }elseif($val === null){
                $val = 'null';
            }else{
                $val = (string)$val;
            }
            $tpl = str_replace("{#$key}",$val,$tpl);
        }
        return $tpl;
    }

    /**
     * 请求语义空值：仅 null、空字符串、空数组为空；0、0.0、'0'、false 等均为有效非空值。
     */
    public static function isEmptyValue(mixed $value): bool
    {
        return in_array($value, [null, '', []], true);
    }

    protected function requireTargetParam(ValidateRequest $validateRequest, string $paramName): Param
    {
        if (!isset($validateRequest->allDefineParams[$paramName])) {
            $rule = static::ruleName();
            $current = $validateRequest->validateParam->name;
            $location = $validateRequest->callClass !== null || $validateRequest->callMethod !== null
                ? " in {$validateRequest->callClass}::{$validateRequest->callMethod}"
                : '';
            throw new Annotation("{$rule} on parameter {$current} references undefined parameter {$paramName}, not defined in controller annotation{$location}");
        }
        return $validateRequest->allDefineParams[$paramName];
    }

    /** @internal 按规则名索引，每组独立检查可选与必填规则的冲突。 */
    public static function normalizeRules(array $rules, string $context): array
    {
        $indexed = [];
        foreach ($rules as $index => $rule) {
            if (!$rule instanceof self) {
                $type = get_debug_type($rule);
                throw new Annotation("{$context}[{$index}] must be an AbstractValidator instance, {$type} given");
            }
            $indexed[$rule::ruleName()] = $rule;
        }
        $optional = [];
        $required = [];
        foreach (array_keys($indexed) as $name) {
            if (str_starts_with($name, 'Optional') || in_array($name, ['IgnoreValidatorWhenEmpty', 'IgnoreValidatorWhenValueInArray'], true)) {
                $optional[] = $name;
            }
            if (str_starts_with($name, 'Required') || $name === 'NotEmpty') {
                $required[] = $name;
            }
        }
        if ($optional && $required) {
            throw new Annotation("{$context}: optional rules [" . implode(', ', $optional)
                . '] and required rules [' . implode(', ', $required) . '] are mutually exclusive');
        }
        return $indexed;
    }

    /** @return bool 执行了校验返回 true，被跳过条件豁免返回 false。 */
    public static function validateParam(ValidateRequest $validateRequest, string $validateMsgMapClass = DefaultMap::class): bool
    {
        $validateRequest->validateMsgMapClass = $validateMsgMapClass;
        if (!self::validateRules($validateRequest, $validateRequest->validateParam->validate, $validateMsgMapClass)) {
            return false;
        }
        $validateRequest->validateParam->validateStructure($validateRequest, $validateMsgMapClass);
        return true;
    }

    /** @return bool 当前规则组执行返回 true，跳过返回 false。 */
    protected static function validateRules(ValidateRequest $validateRequest, array $rules, string $validateMsgMapClass): bool
    {
        $previousSkipCache = $validateRequest->skipValidationCache;
        $validateRequest->skipValidationCache = null;
        try {
            $shouldSkip = self::shouldSkipRules($validateRequest, $rules);
            $validateRequest->skipValidationCache = $shouldSkip;
            if ($shouldSkip) {
                return false;
            }
            /** @var AbstractValidator $rule */
            foreach ($rules as $rule) {
                if (!$rule->execute($validateRequest)) {
                    self::fail($rule, $validateRequest, $validateMsgMapClass);
                }
            }
            return true;
        } finally {
            $validateRequest->skipValidationCache = $previousSkipCache;
        }
    }

    public static function fail(AbstractValidator $rule, ValidateRequest $validateRequest, string $validateMsgMapClass, ?string $path = null): never
    {
        $resolvedPath = $path ?? ($validateRequest->parameterPath ?? $validateRequest->validateParam->name);
        $errorPath = $resolvedPath !== '' ? $resolvedPath : 'body';
        $msg = $rule->errorMsg($errorPath, $validateMsgMapClass);
        $ex = new ParamValidateFail("{$msg} in {$validateRequest->callClass} method {$validateRequest->callMethod}");
        $ex->setFailRule($rule);
        $ex->setParamName($errorPath);
        throw $ex;
    }

    public static function shouldSkipValidation(ValidateRequest $validateRequest): bool
    {
        return self::shouldSkipRules($validateRequest, $validateRequest->validateParam->validate);
    }

    protected static function shouldSkipRules(ValidateRequest $validateRequest, array $rules): bool
    {
        $evaluated = [];

        foreach (self::SKIP_RULE_ORDER as $ruleName) {
            if (!isset($rules[$ruleName]) || !$rules[$ruleName] instanceof SkipConditionInterface) {
                continue;
            }
            $evaluated[$ruleName] = true;
            $decision = $rules[$ruleName]->shouldSkip($validateRequest);
            if ($decision !== null) {
                return $decision;
            }
        }

        // 支持自定义 SkipConditionInterface 规则。
        foreach ($rules as $ruleName => $rule) {
            if (isset($evaluated[$ruleName]) || !$rule instanceof SkipConditionInterface) {
                continue;
            }
            $decision = $rule->shouldSkip($validateRequest);
            if ($decision !== null) {
                return $decision;
            }
        }

        return false;
    }

    protected function isIgnoreCheck(ValidateRequest $validateRequest): bool
    {
        return $validateRequest->skipValidationCache ?? self::shouldSkipValidation($validateRequest);
    }
}
