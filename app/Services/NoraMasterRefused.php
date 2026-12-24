<?php
namespace App\Services;

/** Migration 040 / R040 refused a precondition: the transaction was rolled back and nothing was written. */
final class NoraMasterRefused extends \RuntimeException
{
    /** @param string[] $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('refused: ' . implode('; ', $problems));
    }
}
