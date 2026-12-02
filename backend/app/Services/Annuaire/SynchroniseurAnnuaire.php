<?php

declare(strict_types=1);

namespace App\Services\Annuaire;

use App\Enums\EtatBibliotheque;
use App\Models\Bibliotheque;

/**
 * S'annonce à l'annuaire, puis range la liste des pairs dans la table `bibliotheques`.
 *
 * L'identifiant est l'identité (stable), l'URL n'est qu'une adresse du moment : un pair déjà connu
 * garde sa ligne et voit seulement `url_actuelle` changer. Rien n'est supprimé : il n'y a ni liste
 * blanche ni liste noire, un pair absent de la liste reste connu (avec son `vue_annuaire_le` plus ancien).
 *
 * Par pair on garde `en_ligne_annuaire` (annoncé depuis moins de 15 minutes : la recherche réseau n'interroge que
 * ceux-là, V15) et `empreinte_cle` ; si l'empreinte change, `cle_changee_le` est daté (A9).
 */
final class SynchroniseurAnnuaire
{
    /** @var list<string> */
    public array $avertissements = [];

    public function __construct(private readonly Annuaire $annuaire, private readonly CadenceAnnonce $cadence) {}

    /**
     * @return int le nombre de pairs vus dans l'annuaire (la nôtre exclue)
     *
     * @throws ErreurAnnuaire
     */
    public function synchroniser(): int
    {
        $this->avertissements = [];
        $identifiant = $this->identifiantLocal();

        try {
            $reponse = $this->annuaire->annoncer($this->urlPublique());
        } catch (ErreurAnnuaire $e) {
            // 429 : on attend le délai demandé. Autre échec : on réessaie dans une minute, pas à chaque passage.
            $this->cadence->prochaineDans($e->reessayerApresS ?? 60);
            throw $e;
        }

        $this->cadence->prochaineDans($reponse->annonceSuivanteS);
        $this->avertissements = $reponse->avertissements;
        if ($reponse->bibliotheque !== null && $reponse->bibliotheque->identifiant !== $identifiant) {
            $this->avertissements[] = "L'annuaire nous connaît sous « {$reponse->bibliotheque->identifiant} », "
                ."mais BABEL_IDENTIFIANT vaut « {$identifiant} » : GET /identite doit renvoyer l'identifiant de l'annuaire.";
        }

        return $this->ranger($reponse->pairs, $identifiant);
    }

    /**
     * GET /pairs : relit la liste sans nous annoncer.
     *
     * @throws ErreurAnnuaire
     */
    public function relire(): int
    {
        return $this->ranger($this->annuaire->lister(), $this->identifiantLocal());
    }

    /** @param list<PairAnnonce> $pairs */
    private function ranger(array $pairs, string $identifiantLocal): int
    {
        $vus = 0;
        foreach ($pairs as $pair) {
            if ($pair->identifiant === $identifiantLocal || ! $this->valide($pair)) {
                continue; // nous-mêmes, ou une ligne qui ne respecte pas le format du contrat
            }

            $bibliotheque = Bibliotheque::firstOrNew(['identifiant' => $pair->identifiant]);
            $bibliotheque->url_actuelle = rtrim($pair->url, '/');
            $bibliotheque->vue_annuaire_le = now();
            if ($pair->enLigne !== null) {
                $bibliotheque->en_ligne_annuaire = $pair->enLigne;
            }
            if ($this->empreinteValide($pair->empreinteCle)) {
                if ($bibliotheque->empreinte_cle !== null && $bibliotheque->empreinte_cle !== $pair->empreinteCle) {
                    $bibliotheque->cle_changee_le = now();
                }
                $bibliotheque->empreinte_cle = $pair->empreinteCle;
            }
            if (! $bibliotheque->exists) {
                // Le nom définitif viendra de l'identité du pair (B6) au premier contrôle.
                $bibliotheque->nom = $pair->nom ?? $pair->identifiant;
                $bibliotheque->etat = EtatBibliotheque::Inconnu;
                $bibliotheque->echecs_consecutifs = 0;
            }
            $bibliotheque->save();
            $vus++;
        }

        return $vus;
    }

    private function identifiantLocal(): string
    {
        // La ligne locale fait foi ; sinon la configuration (comme GET /identite).
        return Bibliotheque::locale()?->identifiant ?? (string) config('babel.identifiant');
    }

    /** L'URL annoncée : celle de notre serveur, sans « /api/v1 » ni barre finale (le contrat de l'annuaire). */
    public function urlPublique(): string
    {
        $url = (string) (config('babel.url_publique') ?: config('app.url'));

        return preg_replace('#(/api/v1)?/*$#', '', trim($url));
    }

    /** Même motif que `IdentifiantBibliotheque` dans le contrat, et une vraie URL http(s). */
    private function valide(PairAnnonce $pair): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/', $pair->identifiant) === 1
            && filter_var($pair->url, FILTER_VALIDATE_URL) !== false
            && in_array(parse_url($pair->url, PHP_URL_SCHEME), ['http', 'https'], true);
    }

    private function empreinteValide(?string $empreinte): bool
    {
        return $empreinte !== null && preg_match('/^[0-9a-f]{64}$/', $empreinte) === 1;
    }
}
