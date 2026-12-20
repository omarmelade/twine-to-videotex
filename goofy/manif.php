<?php
// Rubrique MANIF de 3615 GOOFY : le jeu #SécuritéGlobale (manif.omarmelade.com) sur Minitel.
// Copié dans /var/www/html/ de l'image omarmelade, avec le dossier gtv/ (moteur + jeu).
require __DIR__ . '/MiniPaviCli.php';
require __DIR__ . '/gtv/gtv_minitel.php';
gtv_service(__DIR__ . '/gtv/games/manif.json', 'manif.php', 'index.php');
