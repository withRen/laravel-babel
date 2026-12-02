# Backend : API Laravel de Babel

Laravel 13 · Sanctum (jetons Bearer) · Filament 5 (`/admin`) · Reverb · Pest · SQLite.

```bash
composer setup            # dépendances, .env, clé d'app, base SQLite, migrations
php artisan serve         # API sur http://localhost:8000
php artisan reverb:start  # WebSocket sur le port 8080
./vendor/bin/pest         # tests
```

Les secrets (`BABEL_KEY`, `BABEL_JETON_RESEAU`, `BABEL_SECRET_ANNONCE`) se remplissent dans `.env`
et se lisent uniquement via `config('babel.*')` (la clé du moteur : `config('babel.cle')`).

## Rejoindre le réseau (annuaire et testeur)

Dans `.env` (jamais dans git) :

```
APP_URL=https://xxxx.ngrok-free.app     # l'adresse publique, c'est elle qu'on annonce (sans /api/v1)
BABEL_ANNUAIRE=https://web-mmi2.iutbeziers.fr/~damien.marill/babel
BABEL_SECRET_ANNONCE=babel_…            # affiché une seule fois à la création de la bibliothèque
BABEL_JETON_RESEAU=…                    # commun aux 10 bibliothèques
BABEL_IDENTIFIANT=…                     # celui que l'annuaire t'a attribué (il doit sortir de GET /identite)
```

- `php artisan babel:annoncer` : s'annonce (POST /annonce) et enregistre les pairs ; `--lire` ne fait que relire la liste (GET /pairs).
- `php artisan schedule:work` : annonce dès le premier passage, puis toutes les `annonce_suivante_s` secondes (5 min) ; en cas de 429 il attend le `Retry-After`. Avec ngrok gratuit l'URL change à chaque redémarrage : relancer `babel:annoncer` met l'annuaire à jour.
- `php artisan queue:work` : traite les contrôles de pairs et la recherche réseau.
- Le testeur crée un compte puis le supprime (`DELETE /app/moi`) et lit `GET /collections/{id}` : il faut au moins une collection publique (`php artisan db:seed` hors production).

## Back-office (`/admin`)

Réservé aux administrateurs actifs (Gate `administrer`). Le premier administrateur se crée hors interface
(`User::factory()->admin()` en local, ou `php artisan tinker` pour changer le `role` d'un compte) ; les suivants se promeuvent depuis la liste des comptes.

| Écran | Stories |
| --- | --- |
| Comptes | A1, A2, A3 |
| Signalements | A4 |
| Textes bannis | A5, A7 |
| État du réseau | A9 |
| Réglages (nom, description, inscriptions, quotas) | A8, A10 |
| Tableau de bord (statistiques) | A11 |

Les quotas de l'API (`quota_api_publique`, `quota_lecture`, `quota_publication`) sont dans la table `reglages` ; `Reglage::quota('…')` les lit (cache 30 s).
La modération des textes bannis relit les pages en tâche de fond : `php artisan babel:verifier-bannis` (planifiée toutes les heures) et un worker de queue.
