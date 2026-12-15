<?php
/* Sends the pilot to EVE SSO. ?as=director asks for the corporation killmail scopes too. */
require __DIR__ . '/boot.php';
session_boot();
if (!cfg('eve_client_id')) { http_response_code(500); exit('Set eve_client_id and eve_client_secret in src/config.php first.'); }
$scopes = match ($_GET['as'] ?? '') { 'director' => SCOPES_DIRECTOR, 'basic' => [], default => SCOPES_PILOT };
// saving fits into EVE: everything the pilot already allowed, plus saved fittings
if (($_GET['as'] ?? '') === 'fits') {
    $had = !empty($_SESSION['cid']) ? array_filter(explode(' ', (string)db_val('SELECT scopes FROM users WHERE character_id = ?', [(int)$_SESSION['cid']]))) : [];
    $scopes = array_values(array_unique(array_merge(SCOPES_PILOT, $had, [SCOPE_FITS])));
}
// Site admin › Supporters: connect the character players give ISK to, so its wallet journal can be read
unset($_SESSION['wallet_link']);
if (($_GET['as'] ?? '') === 'wallet') {
    $me = current_user();
    if (!$me || empty($me['is_admin'])) { http_response_code(403); exit('Only the site admin can connect the donation wallet.'); }
    $_SESSION['wallet_link'] = (int)$me['character_id'];
    $scopes = [...SCOPES_PILOT, SCOPE_WALLET];
}
if (!empty($_GET['alt']) && !empty($_SESSION['cid'])) $_SESSION['link_alt'] = (int)$_SESSION['cid'];
else unset($_SESSION['link_alt']);
$_SESSION['after_login'] = preg_match('~^#/[\w/\-]*$~', (string)($_GET['next'] ?? '')) ? $_GET['next'] : '#/';
// logging in on a hosted board: come back to the board with a one-time ticket (see handoff.php)
unset($_SESSION['board_login']);
if (!empty($_GET['board'])) {
    $bs = db_one("SELECT * FROM sites WHERE slug = ? AND status = 'active'", [strtolower((string)$_GET['board'])]);
    if (!$bs) { http_response_code(404); exit('That board is not live.'); }
    // logged in here within the last 12 hours: hand that same character to the board without asking EVE again.
    // ?fresh=1 always goes through EVE, so a pilot can pick a different character.
    if (!empty($_SESSION['login_char']) && (int)($_SESSION['login_at'] ?? 0) > time() - ADMIN_FRESH && empty($_GET['fresh'])) {
        header('Location: ' . site_url($bs) . '/handoff.php?t=' . handoff_issue((int)$_SESSION['login_char'], (int)$bs['id']) . '&next=' . rawurlencode($_SESSION['after_login']));
        exit;
    }
    $_SESSION['board_login'] = (int)$bs['id'];
    $scopes = [];
}
header('Location: ' . sso_redirect_url($scopes));
