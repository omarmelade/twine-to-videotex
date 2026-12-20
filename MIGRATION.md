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
