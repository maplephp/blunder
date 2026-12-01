<?php

namespace MaplePHP\Blunder\Enums;

/** Controls whether a handler callback passes an error to the next handler. */
enum HandlerDecision
{
    case Continue;
    case Stop;
}
