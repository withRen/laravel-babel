<?php

declare(strict_types=1);

namespace App\Services\Annuaire;

/**
 * L'annuaire de la plateforme du réseau : s'annoncer, puis relire la liste des autres bibliothèques.
 * Il ne voit passer ni pages ni recherches : c'est un carnet d'adresses.
 */
interface Annuaire
{
    /**
     * POST /annonce : annonce l'URL publique de notre serveur. L'annuaire sait qui nous sommes grâce au secret
     * d'annonce (il en déduit l'identifiant), puis vérifie en appelant {url}/api/v1/identite.
     *
     * @throws ErreurAnnuaire l'annuaire n'est pas configuré, injoignable ou refuse l'annonce
     */
    public function annoncer(string $url): ReponseAnnonce;

    /**
     * GET /pairs : relit la liste, sans rien vérifier ni mettre à jour côté annuaire.
     *
     * @return list<PairAnnonce>
     *
     * @throws ErreurAnnuaire
     */
    public function lister(): array;
}
