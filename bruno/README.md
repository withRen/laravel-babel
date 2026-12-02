# Collection Bruno

La collection se génère à partir du contrat : `docs/openapi.yaml` fait foi.

## Régénérer la collection (à chaque nouvelle version du contrat)

```bash
python3 bruno/generer.py
```

Le script (PyYAML requis) lit `docs/openapi.yaml` et réécrit les 55 requêtes : un dossier par groupe du contrat
(« Réseau - … » pour `/api/v1`, « Application - … » pour `/api/v1/app`), un fichier `.bru` par opération, avec son
corps d'exemple et sa description. `bruno.json` et `environments/` ne sont pas touchés. Ouvrir ensuite le dossier
`bruno/` dans Bruno (**Open Collection**), choisir l'environnement **local** : `baseUrl` vaut `http://localhost:8000`.

L'import manuel (**Import collection → OpenAPI**) reste possible, mais il faut alors le refaire à la main.

## S'authentifier

Le contrat utilise des jetons Sanctum, pas des cookies : il n'y a plus de requête « CSRF cookie ».
Appeler `POST /app/auth/connexion`, copier le jeton de la réponse dans la variable `jetonMembre` de l'environnement
**local** : les requêtes de membre l'envoient en Bearer. `jetonReseau` sert à `GET /textes-bannis` (jeton remis par la plateforme).
