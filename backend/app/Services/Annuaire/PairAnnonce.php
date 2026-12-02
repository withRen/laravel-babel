<?php

declare(strict_types=1);

namespace App\Services\Annuaire;

/**
 * Une bibliothèque telle que l'annuaire la décrit : l'identifiant stable, l'URL du moment, l'empreinte de sa clé
 * (pour détecter un changement, A9) et `en_ligne` (annoncée depuis moins de 15 minutes, V15).
 */
final readonly class PairAnnonce
{
    public function __construct(
        public string $identifiant,
        public string $url,
        public ?string $nom = null,
        public ?string $empreinteCle = null,
        public ?string $contrat = null,
        public ?bool $enLigne = null,
    ) {}
}
