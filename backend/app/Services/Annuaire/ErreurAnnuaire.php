<?php

declare(strict_types=1);

namespace App\Services\Annuaire;

use RuntimeException;
use Throwable;

/**
 * L'annuaire n'a pas pu être joint ou a répondu autre chose que ce qu'on attend.
 *
 * Quand l'annuaire a répondu avec une erreur du contrat, on garde son statut HTTP, son code
 * (ERR_INVALID_ANNOUNCE_SECRET, ERR_TOO_MANY_REQUESTS…) et, pour un 429, le délai du `Retry-After`.
 */
final class ErreurAnnuaire extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $statut = null,
        public readonly ?string $codeAnnuaire = null,
        public readonly ?int $reessayerApresS = null,
        ?Throwable $precedent = null,
    ) {
        parent::__construct($message, 0, $precedent);
    }
}
