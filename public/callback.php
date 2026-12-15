<?php
/* EVE SSO sends the pilot back here with ?code=&state= */
require __DIR__ . '/boot.php';
session_boot();
function bail(int $code, string $msg): never {
    http_response_code($code);
    exit('<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><body style="background:#05070a;color:#c8d0d7;font:16px system-ui;padding:40px"><p>' . $msg . '</p><p><a style="color:#a6dcf0" href="./">Back to the killboard</a></p>');
}
$state = (string)($_GET['state'] ?? '');
if (!$state || !hash_equals((string)($_SESSION['sso_state'] ?? ''), $state)) bail(400, 'That login expired or came from somewhere else. Try again.');
unset($_SESSION['sso_state']);
if (($_GET['error'] ?? '') !== '') {
    // EVE said no: the pilot cancelled, or the site's EVE application doesn't list a permission it asked for
    if ($_GET['error'] === 'invalid_scope') bail(400, 'EVE refused a permission this site asked for. The site admin needs to add it to the EVE application at developers.eveonline.com (for saving fits: <b>' . SCOPE_FITS . '</b>; for reading donations: <b>' . SCOPE_WALLET . '</b>).');
    bail(400, 'The EVE login was cancelled, so nothing changed.');
}
$user = !empty($_GET['code']) ? sso_login((string)$_GET['code']) : null;
if (!$user) bail(502, 'EVE SSO did not confirm the login.');

$wallet = (int)($_SESSION['wallet_link'] ?? 0);
unset($_SESSION['wallet_link']);
if ($wallet && $wallet === (int)($_SESSION['cid'] ?? 0)) {
    // Site admin › Supporters: the character that just logged in is the one players give ISK to. The session stays the admin's.
    unset($_SESSION['after_login'], $_SESSION['link_alt'], $_SESSION['board_login']);
    if (!user_has_scope($user, SCOPE_WALLET)) bail(400, 'EVE did not grant the wallet permission, so donations can\'t be read. Try again and allow it.');
    kv_set('donate_char', (int)$user['character_id']);
    kv_set('donate_at', 0); kv_set('donate_err', '');
    header('Location: ./#/admin/supporters');
    exit;
}

$next = $_SESSION['after_login'] ?? '#/';
$linking = (int)($_SESSION['link_alt'] ?? 0);
unset($_SESSION['after_login'], $_SESSION['link_alt']);

$board = (int)($_SESSION['board_login'] ?? 0);
unset($_SESSION['board_login']);
if ($board && ($bs = db_one("SELECT * FROM sites WHERE id = ? AND status = 'active'", [$board]))) {
    // a hosted board's login: hand the exact character that logged in back to the board (never its main or alts);
    // the main site's own login rules don't apply there
    $cid = (int)$user['character_id'];
    header('Location: ' . site_url($bs) . '/handoff.php?t=' . handoff_issue($cid, (int)$bs['id']) . '&next=' . rawurlencode($next));
    exit;
}
if ($linking && ($main = db_one('SELECT * FROM users WHERE character_id = ?', [$linking]))) {
    // adding an alt: keep the session on the main, fold the new character in
    if ((int)$user['character_id'] !== $linking) link_alt($main, (int)$user['character_id']);
    header('Location: ./#/me/characters');
    exit;
}
if (!access_allowed($user)) bail(403, 'This killboard is only open to certain corporations and alliances. Ask the site admin if you think you should be let in.');
session_regenerate_id(true);
$_SESSION['cid'] = (int)($user['main_id'] ?: $user['character_id']);
$_SESSION['login_char'] = (int)$user['character_id'];   // the character that actually logged in (see site_admin_ok)
$_SESSION['login_at'] = time();   // any character on the login lands on the main
if ($next === '#/' && !board_get('char', (int)$_SESSION['cid'])) $next = '#/me';
header('Location: ./' . $next);
