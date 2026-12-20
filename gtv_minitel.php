<?php
// Game to Videotex : service MiniPavi qui fait jouer un jeu converti sur Minitel.
// Le script d'entrée charge MiniPaviCli.php, puis appelle gtv_service(), par exemple :
//   require __DIR__ . '/MiniPaviCli.php';
//   require __DIR__ . '/gtv/gtv_minitel.php';
//   gtv_service(__DIR__ . '/gtv/games/manif.json', 'manif.php', 'index.php');
//
// Écran : ligne 1 titre, lignes 3 à 22 texte et choix, ligne 24 saisie.
// Touches : numéro + ENVOI pour choisir, SUITE / RETOUR pour les pages, REPETITION pour réafficher,
// SOMMAIRE pour revenir au menu (ou recommencer si le jeu n'est pas dans un menu).
require_once __DIR__ . '/gtv_story.php';
use MiniPavi\MiniPaviCli;

const GTV_WIDTH = 39;   // la colonne 40 fait passer le curseur à la ligne : on s'arrête à 39
const GTV_TOP = 3;
const GTV_HEIGHT = 20;  // lignes 3 à 22

function gtv_url(string $script): string {
    $https = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') == 'https');
    return ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/' . $script;
}

function gtv_line(int $line, string $txt, int $width = GTV_WIDTH): string {
    $t = mb_substr($txt, 0, $width);
    return MiniPaviCli::setPos(1, $line) . MiniPaviCli::toG2($t . str_repeat(' ', $width - mb_strlen($t)));
}

// Écran complet d'une page du passage.
function gtv_screen(array $game, array $pages, int $pg): string {
    $vdt = MiniPaviCli::clearScreen();
    $title = ' ' . mb_substr($game['title'], 0, 30) . ' ';
    $page = count($pages) > 1 ? ($pg + 1) . '/' . count($pages) . ' ' : '';
    $vdt .= MiniPaviCli::setPos(1, 1) . "\x1B]" . MiniPaviCli::toG2($title)
          . str_repeat(' ', GTV_WIDTH - mb_strlen($title) - strlen($page)) . $page . "\x1B\\";
    foreach ($pages[$pg] as $i => $l) {
        $y = GTV_TOP + $i;
        if ($l[0] === 'hr') {
            $vdt .= MiniPaviCli::setPos(1, $y) . "\x0E" . str_repeat("\x70", GTV_WIDTH) . "\x0F";
        } elseif ($l[0] === 'c') {
            // numéro en vidéo inverse, puis le libellé
            $vdt .= MiniPaviCli::setPos(1, $y) . "\x1B]" . $l[1] . "\x1B\\" . ' ' . MiniPaviCli::toG2($l[2]);
        } elseif ($l[1] !== '') {
            $vdt .= gtv_line($y, $l[1]);
        }
    }
    $help = $pg < count($pages) - 1 ? 'SUITE' : ($pg > 0 ? 'RETOUR' : '');
    $vdt .= MiniPaviCli::setPos(1, 24) . MiniPaviCli::toG2('Choix :') . MiniPaviCli::setPos(12, 24)
          . "\x1B]ENVOI\x1B\\";
    if ($help !== '') $vdt .= MiniPaviCli::setPos(39 - strlen($help), 24) . "\x1B]$help\x1B\\";
    return $vdt;
}

function gtv_service(string $gamePath, string $self, ?string $sommaire = null): void {
    MiniPaviCli::start(); // hors MiniPavi (navigateur), redirige vers l'émulateur
    $fctn = MiniPaviCli::$fctn;
    if ($fctn == 'FIN') exit;
    if ($fctn == 'SOMMAIRE' && $sommaire !== null) {
        MiniPaviCli::send('', gtv_url($sommaire), '', true, null, 'yes-cnx');
        exit;
    }
    $game = gtv_load($gamePath);
    $ctx = json_decode((string)MiniPaviCli::$context, true);
    $fresh = in_array($fctn, ['CNX', 'DIRECTCNX', 'SOMMAIRE'], true) || !is_array($ctx) || !isset($ctx['s']);
    $state = $fresh ? gtv_new_state($game) : $ctx['s'];
    $pg = $fresh ? 0 : (int)$ctx['pg'];
    $pages = gtv_layout(gtv_render($game, $state), GTV_WIDTH, GTV_HEIGHT);
    $vdt = null;     // null = tout l'écran est redessiné
    $msg = '';

    if ($fctn == 'SUITE' && $pg < count($pages) - 1) $pg++;
    elseif ($fctn == 'RETOUR' && $pg > 0) $pg--;
    elseif ($fctn == 'ENVOI') {
        $txt = trim((string)(MiniPaviCli::$content[0] ?? ''), ' .');
        $next = ctype_digit($txt) ? gtv_choose($game, $state, (int)$txt) : null;
        if ($next === null) {
            $msg = $txt === '' ? 'Tapez un numéro puis ENVOI' : 'Choix invalide';
            $vdt = MiniPaviCli::writeLine0($msg);
        } else {
            // Un lien qui dévoile du texte : on montre la page où ce texte commence (page 1 sinon).
            $state = $next;
            $pages = gtv_layout(gtv_render($game, $state), GTV_WIDTH, GTV_HEIGHT, $reveal);
            $pg = $reveal;
        }
    } elseif (!in_array($fctn, ['CNX', 'DIRECTCNX', 'SOMMAIRE', 'REPETITION', 'SUITE', 'RETOUR'], true)) {
        $vdt = ''; // autre touche : rien ne change
    }
    $pg = max(0, min($pg, count($pages) - 1));
    if ($vdt === null) $vdt = gtv_screen($game, $pages, $pg);
    $input = MiniPaviCli::createInputTxtCmd(9, 24, 2,
        MSK_ENVOI | MSK_SUITE | MSK_RETOUR | MSK_REPETITION | MSK_SOMMAIRE, true, '.');
    MiniPaviCli::send($vdt, gtv_url($self), json_encode(['s' => $state, 'pg' => $pg]), true, $input);
}
