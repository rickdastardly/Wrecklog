<?php
/* The last step of logging in on a hosted board: the main site sent a one-time ticket; trade it for a login here.
   The session cookie belongs to this address only, so the main site and every other board stay separate. */
require __DIR__ . '/boot.php';
session_boot();
header('Cache-Control: no-store');
$s = site_current();
$next = preg_match('~^#/[\w/\-]*$~', (string)($_GET['next'] ?? '')) ? $_GET['next'] : '#/';
if (!$s || isset($s['missing'])) { http_response_code(404); exit('There is no board at this address.'); }
$cid = handoff_take((string)($_GET['t'] ?? ''), (int)$s['id']);
if (!$cid) {
    http_response_code(400);
    exit('<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><body style="background:#05070a;color:#c8d0d7;font:16px system-ui;padding:40px"><p>That login link has expired or was already used. Try logging in again.</p><p><a style="color:#a6dcf0" href="./">Back to the board</a></p>');
}
session_regenerate_id(true);
$_SESSION['bcid'] = $cid;   // the exact character that logged in
$_SESSION['bsite'] = (int)$s['id'];
$_SESSION['blogin_at'] = time();
header('Location: ./' . $next);
