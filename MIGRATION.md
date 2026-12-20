# Journal — Game to Videotex

## 2026-12-20 — Création du dépôt

- Dépôt à part (choix de l'utilisateur, pour réutiliser le moteur avec d'autres jeux).
- Source : `~/web/secu_manif/legacy.html` (Twine 2.3.15, Harlowe 3.2.3, 13 passages), lu sans modification.
  Le site manif.omarmelade.com n'est pas touché.
- Conversion : `python3 convert.py ../secu_manif/legacy.html games/manif.json`.
  Seul avertissement : `$isSelected to $lunettes` (ouest) ignoré, la variable n'est lue nulle part.
- Test : `test_engine.php` explore 238 états de partie, 5 passages de fin, et vérifie la bonne fin (porte voix + CRS),
  l'exclusion appareil photo / porte voix, le retour au magasin, la branche du bar et « Rejouer ».
- Test MiniPavi dans un conteneur jetable (image omarmelade, port 127.0.0.1:18080, supprimé après) :
  écrans décodés et relus à 40 x 24.

## À faire : brancher la rubrique MANIF sur 3615 GOOFY (avec l'accord de l'utilisateur)

1. Copier `gtv_story.php`, `gtv_minitel.php` et `games/` dans `~/minitel-omarmelade/gtv/`, et `goofy/manif.php`
   dans `~/minitel-omarmelade/`.
2. Ajouter `['MANIF', "Jeu #SecuriteGlobale", 'manif.php']` à `RUBRIQUES` dans `index.php`.
3. Dockerfile : `COPY manif.php` et `COPY gtv/ /var/www/html/gtv/`, plus `php /opt/test_engine.php` au build.
4. `docker tag omarmelade omarmelade:prev-manif`, puis build et relance habituels.

### Attention avant le déploiement (2026-12-20)

- Un autre chantier ajoute aussi une rubrique DICO (tag `prev-dico`). Relire `index.php` et le Dockerfile tels
  qu'ils sont au moment du déploiement, ajouter MANIF par-dessus, ne rien écraser.
- Le menu de 3615 GOOFY place les rubriques en lignes 20, 21, 22... (`ligne_blanche(20 + $i, ...)`), puis le
  message en ligne 23 et la saisie en ligne 24. Il n'a donc de place que pour 3 rubriques : à 4 ou 5, il faut
  remonter la liste (dessin plus court, ou deux colonnes) avant d'ajouter MANIF.

## 2026-12-20 — Rubrique MANIF en ligne sur 3615 GOOFY

- Fait après le déploiement de DICO (menu à 4 rubriques par page : MANIF est en page 2, rubrique 5).
- `~/minitel-omarmelade` : ligne MANIF dans `RUBRIQUES` (index.php), `manif.php`, dossier `gtv/` (moteur + jeu).
- Dockerfile : `COPY manif.php`, `COPY gtv/`, `test_engine.php` lancé au build puis retiré du site.
- Image précédente : `omarmelade:prev-manif`. Testé dans un conteneur jetable, puis en ligne :
  `index.php` + ENVOI 5 mène à `manif.php`, qui affiche l'écran titre.
- Mettre à jour le jeu : reconvertir, copier `gtv_*.php` et `games/` dans `~/minitel-omarmelade/gtv/`, rebuild.
- Retour arrière : `docker rm -f omarmelade` puis relancer avec l'image `omarmelade:prev-manif`.
