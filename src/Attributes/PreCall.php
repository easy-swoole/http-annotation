<?php

namespace EasySwoole\HttpAnnotation\Attributes;


#[\Attribute]
class PreCall
{
    public $call;
    function __construct(callable $func)
    {
        $this->call = $func;
    }
}