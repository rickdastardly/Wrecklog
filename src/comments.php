<?php
/* Public comments on kills, from logged-in pilots. */

function comments_for(int $kill): array {
    $rows = db_all('SELECT * FROM comments WHERE kill_id = ? ORDER BY id LIMIT 300', [$kill]);
    $nm = names_map(array_column($rows, 'author'));
    return array_map(fn($r) => ['id' => (int)$r['id'], 'by' => ['id' => (int)$r['author'], 'name' => $nm[(int)$r['author']] ?? ''], 'body' => $r['body'], 't' => (int)$r['created']], $rows);
}
function comment_add(array $u, int $kill, string $body): array {
    $body = trim(preg_replace("/\r\n?/", "\n", $body));
    $body = preg_replace("/\n{3,}/", "\n\n", $body);
    if ($body === '') throw new RuntimeException('Write something first.');
    if (mb_strlen($body) > 1000) throw new RuntimeException('Keep it under 1,000 characters.');
    $k = db_one('SELECT * FROM killmails WHERE id = ?', [$kill]);
    if (!$k || !kill_visible($k, $u)) throw new RuntimeException('That kill is not here.');
    if ((int)db_val('SELECT COUNT(*) FROM comments WHERE author = ? AND created > ?', [$u['character_id'], time() - 600]) >= 10) throw new RuntimeException('Slow down: 10 comments per 10 minutes.');
    if (db_val('SELECT 1 FROM comments WHERE author = ? AND kill_id = ? AND body = ?', [$u['character_id'], $kill, $body])) throw new RuntimeException('You already said that.');
    db_insert_ignore('comments', ['kill_id' => $kill, 'author' => $u['character_id'], 'body' => $body, 'created' => time()]);
    return comments_for($kill);
}
function comment_delete(array $u, int $id): int {
    $c = db_one('SELECT * FROM comments WHERE id = ?', [$id]);
    if (!$c) throw new RuntimeException('Already gone.');
    if ((int)$c['author'] !== (int)$u['character_id'] && empty($u['is_admin'])) throw new RuntimeException('Only the author or a site admin can remove a comment.');
    db_q('DELETE FROM comments WHERE id = ?', [$id]);
    return (int)$c['kill_id'];
}
/** Newest comments on public kills, for the front page. */
function comments_recent(int $n = 6): array {
    $rows = db_all('SELECT c.*, k.ship_type_id FROM comments c JOIN killmails k ON k.id = c.kill_id WHERE k.public = 1 ORDER BY c.id DESC LIMIT ' . (int)$n);
    $nm = names_map(array_column($rows, 'author')); $tm = types_map(array_column($rows, 'ship_type_id'));
    return array_map(fn($r) => ['id' => (int)$r['id'], 'kill' => (int)$r['kill_id'], 'ship' => ['id' => (int)$r['ship_type_id'], 'name' => $tm[(int)$r['ship_type_id']]['n'] ?? ''],
        'by' => ['id' => (int)$r['author'], 'name' => $nm[(int)$r['author']] ?? ''], 'body' => mb_substr($r['body'], 0, 140), 't' => (int)$r['created']], $rows);
}
