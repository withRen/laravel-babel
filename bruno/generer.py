#!/usr/bin/env python3
"""Régénère la collection Bruno à partir de docs/openapi.yaml (le contrat fait foi).

    python3 bruno/generer.py

Efface puis recrée un dossier par groupe (tag) du contrat, une requête .bru par opération.
Les fichiers bruno.json et environments/ ne sont pas touchés.
"""
import json
import re
import shutil
import unicodedata
from pathlib import Path

import yaml

RACINE = Path(__file__).resolve().parent
CONTRAT = yaml.safe_load((RACINE.parent / 'docs' / 'openapi.yaml').read_text(encoding='utf-8'))
METHODES = ('get', 'post', 'put', 'patch', 'delete')


def resoudre(noeud):
    """Suit les $ref locaux (#/components/...)."""
    while isinstance(noeud, dict) and '$ref' in noeud:
        cible = CONTRAT
        for cle in noeud['$ref'].lstrip('#/').split('/'):
            cible = cible[cle]
        noeud = cible
    return noeud


def exemple(schema, profondeur=0):
    """Une valeur d'exemple tirée d'un schéma (example, enum, ou valeur neutre du bon type)."""
    schema = resoudre(schema) or {}
    if 'example' in schema:
        return schema['example']
    if 'enum' in schema:
        return schema['enum'][0]
    if 'allOf' in schema:
        fusion = {}
        for part in schema['allOf']:
            valeur = exemple(part, profondeur + 1)
            if isinstance(valeur, dict):
                fusion.update(valeur)
        return fusion
    for cle in ('oneOf', 'anyOf'):
        if cle in schema:
            return exemple(schema[cle][0], profondeur + 1)
    type_ = schema.get('type')
    if type_ == 'object' or 'properties' in schema:
        if profondeur > 4:
            return {}
        exigees = schema.get('required', [])
        return {k: exemple(v, profondeur + 1) for k, v in schema.get('properties', {}).items() if k in exigees}
    if type_ == 'array':
        return [exemple(schema.get('items', {}), profondeur + 1)] if profondeur <= 4 else []
    if type_ == 'integer':
        return schema.get('minimum', 1)
    if type_ == 'number':
        return 1
    if type_ == 'boolean':
        return True
    return 'texte'


def nom_fichier(texte):
    texte = unicodedata.normalize('NFKD', texte).encode('ascii', 'ignore').decode()
    return re.sub(r'[^A-Za-z0-9]+', '-', texte).strip('-').lower() or 'requete'


def bloc(nom, lignes):
    corps = '\n'.join('  ' + ligne for ligne in lignes)
    return f'{nom} {{\n{corps}\n}}\n'


def requete(chemin, methode, op, seq, parametres_chemin):
    securite = op.get('security', CONTRAT.get('security', []))
    schemas = {nom for exigence in securite for nom in exigence}
    jeton = '{{jetonReseau}}' if 'jetonReseau' in schemas else '{{jetonMembre}}' if 'jetonMembre' in schemas else None

    parametres = [resoudre(p) for p in parametres_chemin + op.get('parametres', op.get('parameters', []))]
    url = chemin
    for p in parametres:
        if p['in'] == 'path':
            valeur = p.get('example', exemple(p.get('schema', {})))
            url = url.replace('{' + p['name'] + '}', str(valeur))

    corps = None
    if 'requestBody' in op:
        contenu = resoudre(op['requestBody'])['content']
        type_ = next(iter(contenu))
        media = contenu[type_]
        if type_ == 'application/json':
            exemples = media.get('examples') or {}
            if exemples:
                valeur = resoudre(next(iter(exemples.values())))['value']
            else:
                valeur = media.get('example', exemple(media.get('schema', {})))
            corps = ('json', json.dumps(valeur, ensure_ascii=False, indent=2))
        else:
            corps = ('multipartForm', None)

    sortie = bloc('meta', [f"name: {op.get('summary') or op.get('operationId') or methode.upper() + ' ' + chemin}", 'type: http', f'seq: {seq}'])
    sortie += '\n' + bloc(methode, [
        f'url: {{{{baseUrl}}}}/api/v1{url}',
        f'body: {corps[0] if corps else "none"}',
        f'auth: {"bearer" if jeton else "none"}',
    ])
    requetes = [p for p in parametres if p['in'] == 'query']
    if requetes:
        lignes = []
        for p in requetes:
            valeur = p.get('example', exemple(p.get('schema', {})))
            lignes.append(f"{'' if p.get('required') else '~'}{p['name']}: {valeur}")
        sortie += '\n' + bloc('params:query', lignes)
    if jeton:
        sortie += '\n' + bloc('auth:bearer', [f'token: {jeton}'])
    if corps and corps[0] == 'json':
        sortie += '\nbody:json {\n' + '\n'.join('  ' + l for l in corps[1].splitlines()) + '\n}\n'
    description = (op.get('description') or '').strip()
    if description:
        sortie += '\ndocs {\n' + '\n'.join('  ' + l for l in description.splitlines()) + '\n}\n'
    return sortie


def main():
    for ancien in RACINE.iterdir():
        if ancien.is_dir() and ancien.name != 'environments':
            shutil.rmtree(ancien)
    total = 0
    sequences = {}
    for chemin, item in CONTRAT['paths'].items():
        for methode in METHODES:
            if methode not in item:
                continue
            op = item[methode]
            porte = 'Application' if chemin.startswith('/app') else 'Réseau'
            groupe = f"{porte} - {(op.get('tags') or ['Divers'])[0]}"
            dossier = RACINE / nom_fichier(groupe)
            dossier.mkdir(exist_ok=True)
            (dossier / 'folder.bru').write_text(bloc('meta', [f'name: {groupe}']), encoding='utf-8')
            sequences[dossier] = sequences.get(dossier, 0) + 1
            nom = f"{methode}-{nom_fichier(chemin)}"
            (dossier / f'{nom}.bru').write_text(requete(chemin, methode, op, sequences[dossier], item.get('parameters', [])), encoding='utf-8')
            total += 1
    print(f'{total} requêtes écrites')


if __name__ == '__main__':
    main()
