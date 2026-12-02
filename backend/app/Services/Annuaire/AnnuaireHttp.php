<?php

declare(strict_types=1);

namespace App\Services\Annuaire;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Parle à l'annuaire en HTTP, selon sa documentation :
 *
 *   POST {BABEL_ANNUAIRE}/api/v1/annonce   corps {"url": "https://…"}   (sans /api/v1 ni barre finale)
 *   GET  {BABEL_ANNUAIRE}/api/v1/pairs
 *
 * Les deux portent « Authorization: Bearer <BABEL_SECRET_ANNONCE> » et répondent {"pairs": [...]}
 * (l'annonce ajoute « bibliotheque », « annonce_suivante_s » et « avertissements »).
 * Les erreurs ont la forme du contrat : {"erreurs":[{"code","champ","message"}]}.
 */
final class AnnuaireHttp implements Annuaire
{
    public const CHEMIN_ANNONCE = '/api/v1/annonce';

    public const CHEMIN_PAIRS = '/api/v1/pairs';

    /** Cadence par défaut quand l'annuaire ne donne pas `annonce_suivante_s` : toutes les 5 minutes. */
    public const CADENCE_PAR_DEFAUT_S = 300;

    private const MESSAGES = [
        'ERR_INVALID_ANNOUNCE_SECRET' => "le secret d'annonce est absent ou faux (vérifier BABEL_SECRET_ANNONCE)",
        'ERR_INVALID_PARAMETER' => "l'URL annoncée est absente, mal écrite ou pointe vers une adresse privée (vérifier BABEL_PUBLIC_URL ou APP_URL)",
        'ERR_ALREADY_EXISTS' => "cette URL est déjà celle d'une autre bibliothèque",
        'ERR_PEER_UNREACHABLE' => "l'annuaire n'a pas pu lire {url}/api/v1/identite (le serveur est-il joignable depuis internet ?)",
        'ERR_IDENTITY_MISMATCH' => "l'identifiant renvoyé par GET /identite n'est pas celui de notre bibliothèque (vérifier BABEL_IDENTIFIANT)",
        'ERR_TOO_MANY_REQUESTS' => 'trop d\'annonces en une minute',
    ];

    public function annoncer(string $url): ReponseAnnonce
    {
        $reponse = $this->envoyer(fn (PendingRequest $r) => $r->post($this->adresse(self::CHEMIN_ANNONCE), ['url' => $url]));
        $json = $this->corps($reponse);

        $notre = is_array($json['bibliotheque'] ?? null) ? $this->pair($json['bibliotheque']) : null;
        $cadence = $json['annonce_suivante_s'] ?? null;
        $avertissements = [];
        foreach (is_array($json['avertissements'] ?? null) ? $json['avertissements'] : [] as $a) {
            $avertissements[] = is_string($a) ? $a : (string) json_encode($a, JSON_UNESCAPED_UNICODE);
        }

        return new ReponseAnnonce(
            $notre,
            $this->pairs($json),
            is_int($cadence) && $cadence > 0 ? $cadence : self::CADENCE_PAR_DEFAUT_S,
            $avertissements,
        );
    }

    public function lister(): array
    {
        $reponse = $this->envoyer(fn (PendingRequest $r) => $r->get($this->adresse(self::CHEMIN_PAIRS)));

        return $this->pairs($this->corps($reponse));
    }

    /** @param array<string, mixed> $json */
    private function pairs(array $json): array
    {
        if (! is_array($json['pairs'] ?? null)) {
            throw new ErreurAnnuaire("La réponse de l'annuaire n'a pas la forme attendue (« pairs » manquant).");
        }

        $pairs = [];
        foreach ($json['pairs'] as $element) {
            // Une ligne mal formée est ignorée : elle ne doit pas faire tomber toute la liste.
            $pair = is_array($element) ? $this->pair($element) : null;
            if ($pair !== null) {
                $pairs[] = $pair;
            }
        }

        return $pairs;
    }

    /** @param array<string, mixed> $e */
    private function pair(array $e): ?PairAnnonce
    {
        if (! is_string($e['identifiant'] ?? null) || ! is_string($e['url'] ?? null)) {
            return null;
        }

        return new PairAnnonce(
            $e['identifiant'],
            $e['url'],
            is_string($e['nom'] ?? null) ? $e['nom'] : null,
            is_string($e['empreinte_cle'] ?? null) ? $e['empreinte_cle'] : null,
            is_string($e['contrat'] ?? null) ? $e['contrat'] : null,
            is_bool($e['en_ligne'] ?? null) ? $e['en_ligne'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ErreurAnnuaire
     */
    private function corps(Response $reponse): array
    {
        if ($reponse->successful()) {
            $json = $reponse->json();
            if (! is_array($json) || array_is_list($json)) {
                throw new ErreurAnnuaire("L'annuaire n'a pas répondu avec un objet JSON.", $reponse->status());
            }

            return $json;
        }

        $code = $reponse->json('erreurs.0.code');
        $code = is_string($code) ? $code : null;
        $detail = self::MESSAGES[$code] ?? ($reponse->json('erreurs.0.message') ?: 'réponse inattendue');
        $retry = $reponse->status() === 429 ? $reponse->header('Retry-After') : '';

        throw new ErreurAnnuaire(
            "L'annuaire a refusé la demande (HTTP {$reponse->status()}".($code ? ", {$code}" : '').") : {$detail}.",
            $reponse->status(),
            $code,
            ctype_digit($retry) && $retry !== '' ? (int) $retry : null,
        );
    }

    /** @param callable(PendingRequest): Response $appel */
    private function envoyer(callable $appel): Response
    {
        try {
            return $appel($this->requete());
        } catch (ConnectionException $e) {
            throw new ErreurAnnuaire("L'annuaire est injoignable : {$e->getMessage()}", precedent: $e);
        }
    }

    private function requete(): PendingRequest
    {
        $secret = config('babel.announce_secret');
        if (! is_string($secret) || $secret === '') {
            throw new ErreurAnnuaire("BABEL_SECRET_ANNONCE est vide : le secret d'annonce remis par la plateforme manque.");
        }

        return Http::withToken($secret)
            ->acceptJson()
            ->timeout((int) config('babel.annuaire_delai', 10))
            ->withoutRedirecting();
    }

    private function adresse(string $chemin): string
    {
        $base = config('babel.annuaire_url');
        if (! is_string($base) || trim($base) === '') {
            throw new ErreurAnnuaire("BABEL_ANNUAIRE est vide : l'adresse de l'annuaire n'est pas configurée.");
        }

        // On accepte l'adresse avec ou sans « /api/v1 » : le chemin complet est ajouté une seule fois.
        return preg_replace('#(/api/v1)?/*$#', '', trim($base)).$chemin;
    }
}
