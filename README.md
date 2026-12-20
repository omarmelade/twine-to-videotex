# Game to Videotex

Transforme un jeu Twine 2 (format Harlowe 3) en service Minitel jouable via [MiniPavi](https://www.minipavi.fr).
Premier jeu converti : **#SécuritéGlobale** (`secu_manif/legacy.html`, en ligne sur manif.omarmelade.com).

## Contenu

| Fichier | Rôle |
|---|---|
| `convert.py` | Lit le HTML publié par Twine et écrit le jeu en JSON. Relançable sans risque. |
| `games/manif.json` | Le jeu #SécuritéGlobale converti (13 passages). Retouchable à la main. |
| `gtv_story.php` | Moteur du jeu : conditions, variables, liens, mise en page 40 colonnes. Sans Minitel, testable en ligne de commande. |
| `gtv_minitel.php` | Service MiniPavi : affiche les pages, lit les touches, garde la partie dans le contexte MiniPavi. |
| `test_engine.php` | Auto-test : joue toutes les parties possibles et vérifie des chemins connus. |
| `goofy/manif.php` | Script d'entrée pour la rubrique MANIF de 3615 GOOFY. |

## Utilisation

```bash
# Convertir (ou reconvertir après une modification dans Twine)
python3 convert.py ../secu_manif/legacy.html games/manif.json

# Tester (PHP n'est pas installé sur le serveur : on passe par l'image omarmelade)
docker run --rm -v "$PWD":/app:ro -w /app --entrypoint php omarmelade test_engine.php
```

Pour un autre jeu : publier l'histoire depuis Twine (« Publish to File »), la convertir dans `games/`,
puis écrire un script d'entrée de 3 lignes comme `goofy/manif.php`.

## Sur le Minitel

- Ligne 1 : titre du jeu et numéro de page. Lignes 3 à 22 : texte, puis les choix numérotés en bas de chaque page.
- **numéro + ENVOI** : choisir. **SUITE / RETOUR** : pages suivante et précédente. **REPETITION** : réafficher.
  **SOMMAIRE** : retour au menu 3615 GOOFY.
- Un lien qui dévoile du texte (« Prendre les lunettes », « Suite »...) ajoute ce texte à la suite et fait
  disparaître les autres liens du passage, comme dans le jeu d'origine.

## Ce que le convertisseur comprend

`[[liens]]`, `(set:)` (valeurs simples et `(datamap:)`), `(if:)` / `(else-if:)` / `(else:)`, `(history:) contains`,
`is` / `is not` / `and` / `or` / `not`, `(link:)[...]` avec `(replace:)` / `(append:)` / `(prepend:)`, `(button:)`,
`(link-goto:)`, `(click: ?x)[(reload:)]` pour « Rejouer ».

Ignoré (et signalé à la conversion) : scripts, musique, barre latérale, mise en forme HTML/CSS, autres macros.
