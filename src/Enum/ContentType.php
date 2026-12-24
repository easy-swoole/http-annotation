<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Enum;

enum ContentType: string
{
    case JSON = 'application/json';
    case XML = 'application/xml';
    case TEXT = 'text/plain';
    case HTML = 'text/html';
    case FORM_URLENCODED = 'application/x-www-form-urlencoded';
    case FORM_DATA = 'multipart/form-data';
    case OCTET_STREAM = 'application/octet-stream';
    case PDF = 'application/pdf';
    case CSV = 'text/csv';
    case PNG = 'image/png';
    case JPEG = 'image/jpeg';
    case GIF = 'image/gif';
    case WEBP = 'image/webp';
}
