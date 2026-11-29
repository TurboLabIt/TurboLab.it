<?php
namespace App\Enum;

use App\Exception\InvalidEnumException;


enum WatermarkPosition : int
{
    case DISABLED       = 0;
    case TOP_LEFT       = 1;
    case TOP_RIGHT      = 2;
    case BOTTOM_RIGHT   = 3;
    case BOTTOM_LEFT    = 4;


    // a value from a request (the editor's watermark menu): the int parameter coerces it as the setter's always did,
    // and one that is no position gets the exception the setter always threw
    public static function fromInput(int $position) : self
    {
        return self::tryFrom($position) ?? throw new InvalidEnumException("Invalid watermark position");
    }
}
