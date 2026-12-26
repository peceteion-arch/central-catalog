<?php
$p = new PDO('sqlite:var/data/app.sqlite');
echo "== ULTIMELE SYNC-URI (UTC) ==\n";
foreach ($p->query("SELECT s.source_key, r.received_at, r.channel_count FROM scan_runs r JOIN sources s ON s.id = r.source_id ORDER BY r.id DESC LIMIT 3") as $r) {
    echo "{$r['received_at']} | {$r['source_key']} | canale={$r['channel_count']}\n";
}
echo "\n== ULTIMELE 8 CANALE MODIFICATE ==\n";
$sql = "SELECT c.name, c.public_id, s.source_key, ss.status, ss.valid_until, ss.referer, ss.updated_at
          FROM channels c
          JOIN source_channels sc ON sc.channel_id = c.id
          JOIN sources s ON s.id = sc.source_id
     LEFT JOIN source_streams ss ON ss.source_channel_id = sc.id
      ORDER BY COALESCE(ss.updated_at, sc.updated_at) DESC LIMIT 8";
foreach ($p->query($sql) as $r) {
    echo "{$r['name']} ({$r['source_key']}) | {$r['status']} | valid_until={$r['valid_until']}\n";
    echo "    link:    http://127.0.0.1:8080/iptv/{$r['public_id']}.m3u8\n";
    echo "    referer: {$r['referer']}\n";
}