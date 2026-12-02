<?php

declare(strict_types=1);

namespace App\Services\Annuaire;

/** La réponse 200 de POST /annonce : notre fiche vue par l'annuaire, les pairs, la cadence et les avertissements. */
final readonly class ReponseAnnonce
{
    /**
     * @param  list<PairAnnonce>  $pairs
     * @param  list<string>  $avertissements  ce qui, dans notre GET /identite, ne respecte pas le contrat
     */
    public function __construct(
        public ?PairAnnonce $bibliotheque,
        public array $pairs,
        public int $annonceSuivanteS,
        public array $avertissements,
    ) {}
}
