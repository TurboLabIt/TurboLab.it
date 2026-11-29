<?php
namespace App\Enum;


enum CommentsTopicNeedsUpdate : int
{
    case NO     = 0;
    case YES    = 1;
    case NEVER  = 2;
}
