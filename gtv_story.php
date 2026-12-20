<?php
// Game to Videotex : moteur de jeu, sans rien de Minitel (testable en ligne de commande).
// Lit un jeu produit par convert.py et le fait avancer d'un choix à l'autre.
//
// État d'une partie (gardé dans le contexte MiniPavi) :
//   p : passage courant ; v : variables à l'entrée du passage ; h : passages déjà vus ; d : liens cliqués ici.
// Comme dans Harlowe, un lien cliqué dévoile son texte sans réafficher le reste du passage,
// et les autres liens du passage disparaissent (ils s'excluent, ex. « appareil photo / porte voix »).

function gtv_load(string $path): array {
    $game = json_decode((string)file_get_contents($path), true);
    if (!is_array($game) || ($game['format'] ?? '') !== 'game-to-videotex/1') {
        throw new RuntimeException("Jeu illisible : $path");
    }
    return $game;
}

function gtv_new_state(array $game): array {
    return ['p' => $game['start'], 'v' => [], 'h' => [], 'd' => []];
}

function gtv_value(array $v, array $vars) {
    return $v[0] === 'var' ? ($vars[$v[1]] ?? null) : $v[1];
}

function gtv_cond(array $c, array $vars, array $state): bool {
    switch ($c[0]) {
        case 'and': foreach (array_slice($c, 1) as $x) if (!gtv_cond($x, $vars, $state)) return false; return true;
        case 'or': foreach (array_slice($c, 1) as $x) if (gtv_cond($x, $vars, $state)) return true; return false;
        case 'not': return !gtv_cond($c[1], $vars, $state);
        case 'visited': return in_array($c[1], $state['h'], true);
        case 'eq': return gtv_value($c[1], $vars) === gtv_value($c[2], $vars);
        case 'ne': return gtv_value($c[1], $vars) !== gtv_value($c[2], $vars);
        case 'truthy': return (bool)gtv_value($c[1], $vars);
    }
    return false;
}

// Rend le passage courant : texte (avec « \x01 » pour un trait de séparation), choix numérotés, variables à jour.
// Choix : ['label' => ..., 'kind' => goto|action|restart, 'to' => passage ou id d'action].
function gtv_render(array $game, array $state): array {
    $r = ['text' => '', 'choices' => [], 'vars' => $state['v']];
    $walk = function (array $nodes, array $ancestors) use (&$walk, &$r, $state) {
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'text': $r['text'] .= $n['v']; break;
                case 'hr': $r['text'] .= "\n\x01\n"; break;
                case 'set': $r['vars'] = array_merge($r['vars'], $n['vars']); break;
                case 'if':
                    $walk(gtv_cond($n['cond'], $r['vars'], $state) ? $n['then'] : $n['else'], $ancestors);
                    break;
                case 'goto':
                case 'restart':
                    if (!empty($n['inline'])) $r['text'] .= $n['label'];
                    $r['choices'][] = ['label' => $n['label'], 'kind' => $n['t'], 'to' => $n['to'] ?? null];
                    break;
                case 'action':
                    if (in_array($n['id'], $state['d'], true)) {
                        $r['text'] .= "\n\x02\n"; // texte dévoilé : de préférence en haut d'une page
                        $walk($n['body'], array_merge($ancestors, [$n['id']]));
                    } elseif (!array_diff($state['d'], $ancestors)) { // aucun autre lien du passage cliqué
                        $r['choices'][] = ['label' => $n['label'], 'kind' => 'action', 'to' => $n['id']];
                    }
                    break;
            }
        }
    };
    $passage = $game['passages'][$state['p']] ?? null;
    if ($passage === null) {
        $r['text'] = "Passage introuvable : {$state['p']}";
    } else {
        $walk($passage['body'], []);
    }
    if (!$r['choices']) $r['choices'][] = ['label' => 'Rejouer', 'kind' => 'restart', 'to' => null];
    // Les lignes vides en série n'en font qu'une ; pas de ligne vide autour d'un trait.
    $t = preg_replace('/[ \t]+\n/', "\n", $r['text']);
    $t = preg_replace('/\n\s*\n+/', "\n\n", $t);
    $t = preg_replace('/\s*\x01\s*/', "\n\x01\n", $t);
    $t = preg_replace('/(\n\x01\n)+/', "\n\x01\n", $t);
    $t = preg_replace('/\s*\x02\s*/', "\n\x02\n", $t);
    $r['text'] = trim($t, " \n");
    return $r;
}

// Applique le choix n° $n (1, 2...) ; renvoie le nouvel état, ou null si le numéro n'existe pas.
function gtv_choose(array $game, array $state, int $n): ?array {
    $r = gtv_render($game, $state);
    $c = $r['choices'][$n - 1] ?? null;
    if ($c === null) return null;
    if ($c['kind'] === 'restart') return gtv_new_state($game);
    if ($c['kind'] === 'action') {
        $state['d'][] = $c['to'];
        return $state;
    }
    // goto : on garde les variables telles qu'elles sont après les liens cliqués du passage.
    $after = gtv_render($game, $state)['vars'];
    // h ne sert qu'à (history:) contains : on garde chaque passage une fois, sans l'ordre.
    $h = array_values(array_unique(array_merge($state['h'], [$state['p']])));
    sort($h);
    return ['p' => $c['to'], 'v' => $after, 'h' => $h, 'd' => []];
}

// Découpe un texte en lignes de $width caractères (coupe aux espaces, garde les retours à la ligne).
function gtv_wrap(string $txt, int $width): array {
    $out = [];
    foreach (explode("\n", $txt) as $para) {
        $cur = '';
        foreach (preg_split('/\s+/u', trim($para), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            while (mb_strlen($w) > $width) {
                if ($cur !== '') { $out[] = $cur; $cur = ''; }
                $out[] = mb_substr($w, 0, $width - 1) . '-';
                $w = mb_substr($w, $width - 1);
            }
            if ($cur === '') $cur = $w;
            elseif (mb_strlen($cur) + 1 + mb_strlen($w) <= $width) $cur .= " $w";
            else { $out[] = $cur; $cur = $w; }
        }
        $out[] = $cur;
    }
    return $out;
}

// Mise en page : liste de pages, chacune faite de lignes ['t', texte] | ['hr'] | ['c', numéro, texte].
// Le texte se lit page par page ; les choix restent en bas de chaque page.
// $reveal reçoit la page où commence le dernier texte dévoilé par un lien (0 s'il n'y en a pas).
function gtv_layout(array $r, int $width, int $height, ?int &$reveal = null): array {
    $choices = [];
    foreach ($r['choices'] as $i => $c) {
        $num = $i + 1;
        $pad = strlen((string)$num) + 1;
        $label = mb_strtoupper(mb_substr($c['label'], 0, 1)) . mb_substr($c['label'], 1); // « est » -> « Est »
        foreach (gtv_wrap($label, $width - $pad - 1) as $k => $l) {
            $choices[] = $k === 0 ? ['c', $num, $l] : ['t', str_repeat(' ', $pad + 1) . $l];
        }
    }
    // Blocs de texte séparés par \x02 : un bloc qui ne tient pas dans la fin de page commence une page.
    $blocks = [[]];
    foreach (gtv_wrap($r['text'], $width) as $l) {
        if ($l === "\x02") { $blocks[] = []; continue; }
        $blocks[count($blocks) - 1][] = $l === "\x01" ? ['hr'] : ['t', $l];
    }
    $room = max(4, $height - count($choices) - 1); // une ligne vide avant les choix
    $chunks = [[]];
    $reveal = 0;
    foreach ($blocks as $k => $b) {
        $cur = count($chunks) - 1;
        if ($chunks[$cur] && count($chunks[$cur]) + count($b) > $room) $chunks[] = [];
        if ($k > 0) $reveal = count($chunks) - 1 + (count($chunks[count($chunks) - 1]) >= $room ? 1 : 0);
        foreach ($b as $line) {
            if (count($chunks[count($chunks) - 1]) >= $room) $chunks[] = [];
            $chunks[count($chunks) - 1][] = $line;
        }
    }
    $pages = [];
    foreach ($chunks as $chunk) {
        $chunk = array_pad($chunk, $room, ['t', '']);
        $pages[] = array_merge($chunk, [['t', '']], $choices);
    }
    return $pages;
}
