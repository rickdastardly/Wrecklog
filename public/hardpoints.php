<?php
/* A ship's real turret hardpoints from CCP's hull data, for the 3D view (see src/hardpoints.php). */
require __DIR__ . '/boot.php';
$id = (int)($_GET['id'] ?? 0);
header('Content-Type: application/json');
// hosted boards (other subdomains) ask here too
header('Access-Control-Allow-Origin: *');
if ($id <= 0 || $id > 2147483647) { http_response_code(400); echo '{"none":"No such type."}'; exit; }
// only ships and structures this board has seen: a made-up id never sends Wrecklog to ESI or CCP
$cat = db_val('SELECT g.category_id FROM types t JOIN groups_ g ON g.id = t.group_id WHERE t.id = ?', [$id]);
if (!in_array((int)$cat, [6, 65], true)) { http_response_code(404); echo '{"none":"Not a ship stored here."}'; exit; }
@set_time_limit(240);
$hp = hardpoints($id);
// a found hull keeps for a day in browsers; "none" only briefly, as it may be a fetch that failed for now
header('Cache-Control: public, max-age=' . (isset($hp['none']) ? 600 : 86400));
echo json_encode($hp);
