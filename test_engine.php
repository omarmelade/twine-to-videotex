<?php
// Auto-test de Game to Videotex : php test_engine.php [jeu.json ...]
// Explore toutes les parties possibles et vérifie que chaque écran s'affiche, a au moins un choix
// et tient en 39 colonnes. Pour manif.json, vérifie aussi quelques chemins connus du jeu d'origine.
require __DIR__ . '/gtv_story.php';

$fail = 0;
function check(bool $ok, string $what): void {
    global $fail;
    if (!$ok) { $fail++; echo "ÉCHEC : $what\n"; }
}

// Joue une suite de choix (libellés) et renvoie l'état final.
function play(array $game, array $labels): array {
    $s = gtv_new_state($game);
    foreach ($labels as $label) {
        $choices = array_column(gtv_render($game, $s)['choices'], 'label');
        $n = array_search($label, $choices, true);
        if ($n === false) throw new RuntimeException("« $label » absent dans {$s['p']} : " . implode(' | ', $choices));
        $s = gtv_choose($game, $s, $n + 1);
    }
    return $s;
}

$games = array_slice($argv, 1) ?: [__DIR__ . '/games/manif.json'];
foreach ($games as $path) {
    $game = gtv_load($path);
    // Exploration en largeur de tous les états atteignables
    $seen = [];
    $queue = [gtv_new_state($game)];
    $ends = [];
    while ($queue && count($seen) < 5000) {
        $s = array_shift($queue);
        $key = json_encode($s);
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $r = gtv_render($game, $s);
        check(isset($game['passages'][$s['p']]), "passage absent {$s['p']}");
        check(count($r['choices']) > 0, "aucun choix dans {$s['p']}");
        foreach (gtv_layout($r, 39, 20) as $page) foreach ($page as $l) {
            $t = $l[0] === 'c' ? $l[1] . ' ' . $l[2] : ($l[1] ?? '');
            check(mb_strlen($t) <= 39, "ligne trop longue dans {$s['p']} : $t");
        }
        foreach ($r['choices'] as $i => $c) {
            if ($c['kind'] === 'restart') { $ends[$s['p']] = true; continue; }
            $queue[] = gtv_choose($game, $s, $i + 1);
        }
        check(gtv_choose($game, $s, count($r['choices']) + 1) === null, "choix hors liste accepté dans {$s['p']}");
    }
    printf("%s : %d états joués, %d passages avec une fin\n", basename($path), count($seen), count($ends));

    if (basename($path) === 'manif.json') {
        // Sans lunettes, la manifestation finit mal
        $s = play($game, ['Jouer', 'Dans la manifestation']);
        check($s['p'] === 'nordbis', 'sans lunettes -> nordbis');
        // Lunettes, porte voix, CRS : la bonne fin, révélée par 4 « Suite »
        $s = play($game, ['Jouer', 'Vers les Gardiens de la paix', 'Prendre les lunettes', 'Arrière du cortège',
            'Dans la manifestation', 'Entrez dans le magasin', 'Porte voix', 'Sortir du magasin',
            'S\'approcher des CRS', 'Suite', 'Suite', 'Suite', 'Suite']);
        $r = gtv_render($game, $s);
        check(str_contains($r['text'], 'Votre mission est finie'), 'bonne fin atteinte');
        check(array_column($r['choices'], 'kind') === ['restart'], 'seul choix à la fin : rejouer');
        // Prendre l'appareil photo fait disparaître le porte voix
        $s = play($game, ['Jouer', 'Vers les Gardiens de la paix', 'Prendre les lunettes', 'Arrière du cortège',
            'Dans la manifestation', 'Entrez dans le magasin', 'Appareil photo']);
        check(array_column(gtv_render($game, $s)['choices'], 'label') === ['Sortir du magasin'], 'photo exclut porte voix');
        check(str_contains(gtv_render($game, $s)['text'], "Vous prenez l'appareil photo"), 'texte révélé par le lien');
        // Retour au magasin : l'épicier s'énerve
        $s = play($game, ['Jouer', 'Vers les Gardiens de la paix', 'Prendre les lunettes', 'Arrière du cortège',
            'Dans la manifestation', 'Entrez dans le magasin', 'Appareil photo', 'Sortir du magasin',
            'Entrez dans le magasin']);
        check(str_contains(gtv_render($game, $s)['text'], "L'épicier s'énerve"), 'retour au magasin');
        // Sérum puis aider l'homme : la branche du bar
        $s = play($game, ['Jouer', 'Dans la pharmacie', 'Prendre le serum', 'Arrière du cortège',
            'Vers les Gardiens de la paix', "Aider l'homme", 'boire une bière', 'révolter']);
        check($s['p'] === 'Voiture', 'branche du bar jusqu\'à la voiture');
        // Rejouer remet tout à zéro
        $r = gtv_render($game, $s);
        $s = gtv_choose($game, $s, 1);
        check($s === gtv_new_state($game), 'rejouer remet à zéro');
    }
}
echo $fail ? "$fail échec(s)\n" : "OK\n";
exit($fail ? 1 : 0);
