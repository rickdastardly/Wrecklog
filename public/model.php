<?php
/* Serves a ship's 3D model (glTF). Fetched once from the EVE Model Gallery and cached in data/models. */
require __DIR__ . '/boot.php';
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0 || $id > 2147483647) { http_response_code(400); exit; }
$dir = WL_ROOT . '/data/models';
@mkdir($dir, 0775, true);
$file = "$dir/$id.glb";
$miss = "$dir/$id.none";
if (!is_file($file)) {
    // only types this site has seen (ships, structures, anything on a killmail): a script walking made-up ids would
    // otherwise send three requests to GitHub for each and leave a file behind for each in data/models
    if (!db_val('SELECT 1 FROM types WHERE id = ?', [$id])) { http_response_code(404); exit; }
    if (is_file($miss) && filemtime($miss) > time() - 7 * 86400) { http_response_code(404); exit; }
    $src = rtrim((string)cfg('model_source'), '/') . '/';
    $got = null;
    foreach (["models/{$id}_lite.glb", "extra_models/{$id}_lite.glb", "models/$id.glb"] as $p) {
        $r = http_req('GET', $src . $p, [], null, 60);
        if ($r['status'] === 200 && substr($r['body'], 0, 4) === 'glTF') { $got = $r['body']; break; }
    }
    if (!$got) { touch($miss); http_response_code(404); exit; }
    file_put_contents("$file.tmp", $got);
    rename("$file.tmp", $file);
}
header('Content-Type: model/gltf-binary');
header('Cache-Control: public, max-age=2592000, immutable');
// hosted boards (other subdomains) load models from here, so one cached copy serves them all
header('Access-Control-Allow-Origin: *');
header('Content-Length: ' . filesize($file));
readfile($file);
