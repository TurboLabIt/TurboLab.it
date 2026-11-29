<?php
namespace App\Enum;

use App\Exception\InvalidEnumException;


enum ArticleFormat : int
{
    case ARTICLE    = 1;
    case NEWS       = 2;


    // a value from a request (the new-article form, the editor's format menu): the int parameter coerces it as the
    // setter's always did, and one that is no format gets the exception the setter always threw
    public static function fromInput(int $format) : self
    {
        return self::tryFrom($format) ?? throw new InvalidEnumException("Invalid format for the article");
    }
}
