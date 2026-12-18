<?php

namespace EasySwoole\HttpAnnotation\Enum;

enum HttpMethod
{
    case GET;
    case POST;
    case PUT;
    case DELETE;
    case HEAD;
    case PATCH;
    case OPTIONS;

    public function allowsRequestBody(): bool
    {
        return $this !== self::GET && $this !== self::HEAD;
    }

    function toString():string
    {
        return $this->name;
    }

}
