<?php
namespace App\Enum;

use App\Exception\InvalidEnumException;


enum PublishingStatus : int
{
    case DRAFT              = 0;
    case READY_FOR_REVIEW   = 3;
    case PUBLISHED          = 5;
    case KO                 = 7;

    const array AUTHOR_SETTABLE = [self::DRAFT, self::READY_FOR_REVIEW];
    const array LISTABLE        = [self::DRAFT, self::READY_FOR_REVIEW, self::PUBLISHED];
    const array INDEXABLE       = [self::DRAFT, self::READY_FOR_REVIEW, self::PUBLISHED];
    const array VISIBLE         = [self::READY_FOR_REVIEW, self::PUBLISHED];


    // a value from a request (the editor's status menu): the int parameter coerces it as the setter's always did,
    // and one that is no status gets the exception the setter always threw
    public static function fromInput(int $status) : self
    {
        return self::tryFrom($status) ?? throw new InvalidEnumException("Invalid publishing status");
    }
}
