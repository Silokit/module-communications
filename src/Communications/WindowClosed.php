<?php

declare(strict_types=1);

namespace SiloKit\Communications;

/**
 * The 24-hour window closed while a WhatsApp message waited (rule communications.whatsapp-window): the worker
 * gives it up (`sending → given_up`, trigger window_closed). Never leaves the module.
 *
 * @internal
 */
final class WindowClosed extends \RuntimeException
{
}
