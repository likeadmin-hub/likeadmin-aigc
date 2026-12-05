<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use Exception;
use InvalidArgumentException;
use RuntimeException;

/** A model or SKU rejected this template's free quote. No generation was submitted. */
final class CaseRemixModelQuoteException extends InvalidArgumentException
{
    public static function forCandidate(callable $quote): array
    {
        try {
            return $quote();
        } catch (Exception $e) {
            // The image/video catalogues use plain exceptions for unavailable models and prices.
            // Infrastructure errors must still surface directly instead of probing the whole catalogue.
            if (!$e instanceof InvalidArgumentException && !in_array(get_class($e), [Exception::class, RuntimeException::class], true)) {
                throw $e;
            }
            throw new self($e->getMessage(), 0, $e);
        }
    }
}
