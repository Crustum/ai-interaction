<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Card;

/**
 * Button style.
 */
enum ButtonStyle: string
{
    case Default = 'default';
    case Primary = 'primary';
    case Danger = 'danger';
}
