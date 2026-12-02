<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Exception;

use Magento\Framework\Exception\LocalizedException;

/**
 * Raised when an App Builder endpoint is unreachable or answers with something unusable.
 */
class ApiException extends LocalizedException
{
}
