<?php
foreach (DB::table('failed_jobs')->selectRaw('queue, count(*) c, min(failed_at) f, max(failed_at) l')->groupBy('queue')->get() as $r) {
    echo "QUEUE {$r->queue}: {$r->c} ({$r->f} .. {$r->l})\n";
}
$rows = DB::table('failed_jobs')->selectRaw("substr(exception,1,220) e, count(*) c, max(failed_at) l")->groupBy('e')->orderByDesc('c')->limit(8)->get();
foreach ($rows as $r) {
    echo $r->c . ' | ' . $r->l . ' | ' . str_replace("\n", ' ', $r->e) . "\n\n";
}
$p = DB::table('failed_jobs')->orderByDesc('id')->first();
echo json_decode($p->payload)->displayName ?? '?', "\n";
