<?php
declare(strict_types=1);

/*
 * The election rules of the generation planner, proved on queues made up for the purpose.
 *
 *   php bin/orrery-gen-check.php [PLANNER] [--replay QUEUE]
 *
 * Each case builds a queue folder in the temporary directory as the fleet keeper would leave it (job
 * files in done/ and queue/, results fetched under results/ID/pc-out/ID/), runs the planner's plan or
 * collect verb on it as the keeper does, and reads what it planned and what it decided. PLANNER is
 * bin/orrery-gen.php by default; give it the file from before a change (git show REV:bin/orrery-gen.php)
 * to see which claims that code fails.
 *
 * --replay QUEUE decides the real record again: the queue's results and done jobs are linked, read
 * only, and its parliament/ state is copied with git publishing and the control turned off, so nothing
 * is committed and the live state is not touched. Every generation the new rules do not reach must get
 * the verdict it got on the day.
 */

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--replay'));
$replayAt = array_search('--replay', $argv, true);
$replay = $replayAt !== false ? ($argv[$replayAt + 1] ?? '') : null;
if ($replay !== null) {
    $args = array_values(array_diff($args, [$replay]));
}
$planner = realpath($args[0] ?? __DIR__ . '/orrery-gen.php');
$php = PHP_BINARY;
$fails = 0;
$passes = 0;

function check(bool $ok, string $what): void
{
    global $fails, $passes;
    $ok ? $passes++ : $fails++;
    echo ($ok ? '  ok   ' : '  FAIL ') . "$what\n";
}

function put(string $file, $data): void
{
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, is_string($data) ? $data : json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// JSON writes 0.0 as 0, so a z read back is compared as a float.

/** A fresh queue: no lanes (so no setup jobs), the given plan, and the rows decided before. */
function queue(array $gens, array $rows = [], array $planExtra = []): string
{
    $dir = sys_get_temp_dir() . '/pc-gen-check-' . getmypid() . '-' . bin2hex(random_bytes(3));
    put("$dir/config.json", ['hosts' => []]);
    put("$dir/parliament/plan.json", ['generations' => $gens] + $planExtra);
    put("$dir/parliament/generations.json", $rows);
    return $dir;
}

/** A generation's plan entry, small: two label jobs and four gauntlet jobs. */
function spec(string $name, array $extra = []): array
{
    return array_replace_recursive(['name' => $name, 'label' => ['jobs' => 2, 'player' => 'champion'],
        'train' => ['needs' => 'gpu'], 'gauntlet' => ['jobs' => 4, 'games' => 1, 'workers' => 10, 'champion' => 'champion'],
        'bar' => ['z' => 2, 'elections' => 1]], $extra);
}

/** A row decided earlier: an elected champion. */
function champion(string $name, int $gi): array
{
    return ['name' => $name, 'gi' => $gi, 'games' => 200, 'score' => 0.6, 'se' => 0.03, 'z' => 3.3, 'bar' => 2, 'elected' => true,
        'politics' => ['elections' => 90], 'why' => 'stronger, and it holds elections', 'labels' => 1000,
        'laneSeconds' => ['label' => 1, 'train' => 1, 'gauntlet' => 1], 'wallSeconds' => 3, 'decided' => '2026-11-20T00:00:00+00:00'];
}

function done(string $dir, string $id, string $stage, array $extra = []): void
{
    put("$dir/done/$id.json", ['id' => $id, 'kind' => 'pc-' . ($stage === 'control' || $stage === 'confirm' ? 'gauntlet' : $stage), 'stage' => $stage === 'confirm' ? 'gauntlet' : $stage,
        'host' => 'lane', 'seconds' => 60, 'ended' => '2026-11-26T12:00:00'] + $extra);
}

function failed(string $dir, string $id): void
{
    put("$dir/failed/$id.json", ['id' => $id, 'kind' => 'pc-gauntlet', 'stage' => 'control', 'rc' => 1]);
}

/** A net: the weights a given seed makes, and a meta that says how it was trained. */
function net(string $dir, string $train, int $seed, array $meta = []): void
{
    mt_srand($seed);
    $w = [];
    for ($i = 0; $i < 64; $i++) {
        $w[] = mt_rand(-1000, 1000) / 1000;
    }
    put("$dir/results/$train/pc-out/$train/net2.json", ['version' => 2, 'h1' => 8, 'h2' => 4, 'w2' => $w,
        'meta' => $meta + ['trained' => date('c', 1795000000 + $seed), 'device' => 'test card', 'history' => [['epoch' => 0, 'valValueMSE' => 0.2, 'valPolicyTop1' => 0.1]]]]);
}

/**
 * A finished round of games: JOBS jobs, each WINS / LOSSES / the rest drawn of PER games from the
 * challenger's side, colours alternating, each game holding one election the challenger called.
 */
function games(string $dir, string $name, string $round, int $jobs, int $per, int $wins, int $losses, string $stage): void
{
    for ($k = 1; $k <= $jobs; $k++) {
        $id = sprintf('pc-%s-%s-%03d', $name, $round, $k);
        $files = [];
        for ($i = 0; $i < $per; $i++) {
            $col = $i % 2 === 0 ? 1 : -1;
            $result = $i < $wins ? $col : ($i < $wins + $losses ? -$col : null);
            $f = sprintf('%s-g%02d.json', $id, $i + 1);
            put("$dir/results/$id/pc-out/$id/$f", ['white' => $col === 1 ? 'medium+net2' : "medium+net2:\$HOME/pc-data/$name/champion.json",
                'winner' => $result, 'log' => [['by' => $col, 'uci' => 'e2e4', 'san' => 'e4', 'writ' => true, 'count' => null],
                    ['by' => -$col, 'uci' => 'e7e5', 'san' => 'e5', 'count' => ['color' => $col, 'outcome' => 'coronation']],
                    ['by' => $col, 'uci' => 'e1g1', 'san' => 'O-O', 'count' => null]]]);
            $files[] = $f;
        }
        put("$dir/results/$id/pc-out/$id/summary.json", ['job' => $id, 'files' => $files]);
        done($dir, $id, $stage);
    }
}

/** The labels and the training of a generation, done. */
function trained(string $dir, string $name, int $seed, array $meta = []): void
{
    for ($k = 1; $k <= 2; $k++) {
        $id = sprintf('pc-%s-label-%03d', $name, $k);
        put("$dir/results/$id/pc-out/$id/summary.json", ['labels' => 500]);
        done($dir, $id, 'label');
    }
    net($dir, "pc-$name-train", $seed, $meta);
    done($dir, "pc-$name-train", 'train');
}

function run(string $dir, string $verb): array
{
    global $php, $planner;
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($planner) . ' ' . escapeshellarg($dir) . ' ' . $verb . ' 2>&1';
    $out = (string)shell_exec('PC_PUBLISH_REPO=/nonexistent ' . $cmd);
    return $verb === 'collect' ? ['text' => $out] : ['jobs' => json_decode($out, true), 'text' => $out];
}

function rows(string $dir): array
{
    $out = [];
    foreach (json_decode((string)@file_get_contents("$dir/parliament/generations.json"), true) ?: [] as $r) {
        $out[$r['name']] = $r;
    }
    return $out;
}

function ids(array $jobs, string $like): array
{
    return array_values(array_filter(array_column($jobs ?? [], 'id'), fn($i) => str_contains($i, $like)));
}

function seeds(array $jobs, string $like): array
{
    $out = [];
    foreach ($jobs ?? [] as $j) {
        if (str_contains($j['id'], $like) && preg_match('/--seed (\d+)/', $j['cmd'], $m)) {
            $out[] = (int)$m[1];
        }
    }
    return $out;
}

if ($replay !== null) {
    $q = realpath($replay);
    if (!$q || !is_file("$q/parliament/generations.json")) {
        fwrite(STDERR, "--replay QUEUE: no parliament/generations.json in '$replay'\n");
        exit(2);
    }
    $was = json_decode((string)file_get_contents("$q/parliament/generations.json"), true);
    $dir = sys_get_temp_dir() . '/pc-gen-replay-' . getmypid();
    @mkdir("$dir/parliament", 0775, true);
    foreach (['results', 'done', 'failed', 'queue', 'stopped', 'running'] as $sub) {
        if (is_dir("$q/$sub")) {
            symlink("$q/$sub", "$dir/$sub");
        }
    }
    put("$dir/config.json", ['hosts' => []]);
    $plan = json_decode((string)file_get_contents("$q/parliament/plan.json"), true);
    $plan['git'] = ['commit' => false];
    foreach ($plan['generations'] as &$gen) {
        $gen['control'] = ['every' => 0];
    }
    unset($gen);
    put("$dir/parliament/plan.json", $plan);
    put("$dir/parliament/generations.json", []);
    $t = microtime(true);
    $text = run($dir, 'collect')['text'];
    $secs = microtime(true) - $t;
    $now = rows($dir);
    echo "Replay of " . count($was) . " generations in " . round($secs, 1) . " s ($q, read only)\n";
    $same = $moved = 0;
    foreach ($was as $r) {
        $n = $now[$r['name']] ?? null;
        $tag = $n === null ? 'undecided' : ($n['z'] === null ? 'refused: ' . $n['why'] : sprintf('z %.2f %s', $n['z'], $n['elected'] ? 'elected' : 'not elected'));
        if ($n && $n['z'] !== null && $n['z'] === $r['z'] && $n['elected'] === $r['elected'] && $n['games'] === $r['games']) {
            $same++;
            continue;
        }
        $moved++;
        printf("  %s  on the day z %.2f %s, now %s\n", $r['name'], $r['z'], $r['elected'] ? 'ELECTED' : 'not elected', $tag);
    }
    echo "  $same verdicts the same, $moved changed or waiting\n";
    echo preg_replace('/^/m', '    | ', trim(implode("\n", array_filter(explode("\n", $text), fn($l) => str_contains($l, 'under way') || str_contains($l, 'not played'))))) . "\n";
    exec('rm -rf ' . escapeshellarg($dir));

    // A net that has played is judged by its games, so the replay cannot show g016 refused. Here is the
    // queue as it stood when g016's net came back, before its gauntlet: g015 the champion, g016's
    // labels and training done, their real results linked.
    $byName = array_column($plan['generations'], null, 'name');
    $g015 = array_column($was, null, 'name')['g015'] ?? null;
    if ($g015 && isset($byName['g015'], $byName['g016'])) {
        echo "\ng016 as it came back from the trainer, on its real files\n";
        $dir = sys_get_temp_dir() . '/pc-gen-g016-' . getmypid();
        put("$dir/config.json", ['hosts' => []]);
        put("$dir/parliament/plan.json", ['generations' => [$byName['g015'], $byName['g016']], 'git' => ['commit' => false]]);
        put("$dir/parliament/generations.json", [['gi' => 0] + $g015]);
        @mkdir("$dir/results", 0775, true);
        foreach (array_merge(glob("$q/done/*pc-g016-label-*.json") ?: [], glob("$q/done/*pc-g016-train.json") ?: [], glob("$q/done/*pc-g015-train.json") ?: []) as $f) {
            put("$dir/done/" . basename($f), (string)file_get_contents($f));
            $id = preg_replace('/^\d+-/', '', basename($f, '.json'));
            if (is_dir("$q/results/$id")) {
                symlink("$q/results/$id", "$dir/results/$id");
            }
        }
        $p = run($dir, 'plan 64');
        $r = rows($dir)['g016'] ?? null;
        check(ids($p['jobs'], 'g016-gauntlet') === [], 'g016 gets no gauntlet');
        check($r !== null && !empty($r['unchanged']) && str_contains($r['why'], 'champion g015'), 'g016 is refused as champion g015\'s weights: ' . ($r['why'] ?? '-'));
        exec('rm -rf ' . escapeshellarg($dir));
    }
    exit($fails ? 1 : 0);
}

echo "Planner: $planner\n\n";

echo "An unchanged net is refused before it plays\n";
$dir = queue([spec('g005'), spec('g006'), spec('g007')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 5, ['bestEpoch' => 0]); // g005's weights, a new meta: g016's case
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check(ids($p['jobs'], 'g006-gauntlet') === [], 'no gauntlet is planned for a net whose weights are its champion\'s');
check($r !== null && $r['elected'] === false && !empty($r['unchanged']), 'it is decided at once, not elected, and marked unchanged');
check($r !== null && $r['games'] === 0 && $r['score'] === null && $r['z'] === null, 'its row has no score: 0 games, score and z null, not an invented 0.5');
check($r !== null && str_contains($r['why'], 'champion g005'), 'the reason names the champion it copies: ' . ($r['why'] ?? '-'));
check(count(ids($p['jobs'], 'g007-label')) === 2, 'the next generation starts in the same pass');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g005'), spec('g006')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6, ['bestEpoch' => 0]); // other weights, but the trainer says it kept its start
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check($r !== null && $r['z'] === null && str_contains($r['why'], 'epoch 0'), 'a net the trainer exported at epoch 0 is refused too, by the trainer\'s word');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g005'), spec('g006')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6, ['bestEpoch' => 4]);
$p = run($dir, 'plan 64');
check(count(ids($p['jobs'], 'g006-gauntlet')) === 4 && !isset(rows($dir)['g006']), 'a net that moved gets its four gauntlet jobs and no verdict yet');
games($dir, 'g006', 'gauntlet', 4, 10, 5, 5, 'gauntlet');
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check($r !== null && $r['games'] === 40 && $r['z'] !== null && (float)$r['z'] === 0.0 && $r['elected'] === false && empty($r['unchanged']), 'and an even gauntlet decides it as before: 40 games, z 0, not elected');
check($r !== null && isset($r['styles']) && $r['styles']['games'] === 40 && count($r['styles']) === 8, 'its row carries the challenger\'s seven style rates over its 40 games');
check($r !== null && (float)($r['styles']['castle'] ?? 0) === 1.0 && (float)($r['styles']['trades'] ?? 1) === 0.0, 'a challenger that castled in every game is castled 100%, and traded in none');
exec('rm -rf ' . escapeshellarg($dir));

echo "\nA crown is confirmed by a second gauntlet\n";
$dir = queue([spec('g005'), spec('g006'), spec('g007')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6, ['bestEpoch' => 4]);
games($dir, 'g006', 'gauntlet', 4, 10, 7, 1, 'gauntlet'); // 0.80 over 40 games: far over the bar
$p = run($dir, 'plan 64');
check(!isset(rows($dir)['g006']), 'a first gauntlet over the bar elects nobody yet');
check(!is_file("$dir/parliament/champion.json"), 'and no champion file is written');
check(count(ids($p['jobs'], 'g006-confirm')) === 4, 'its second gauntlet is planned, as many jobs as the first');
check(ids($p['jobs'], 'g007') === [], 'the next generation waits for the verdict');
$s1 = seeds($p['jobs'], 'g006-confirm');
check($s1 && !array_intersect($s1, range(2000 + 501, 2000 + 504)), 'on seeds of its own (' . implode(',', $s1) . '), not the first gauntlet\'s 2501-2504');
$c = run($dir, 'collect')['text'];
check(str_contains($c, 'g006  over the bar at z') && str_contains($c, 'second is under way'), 'collect says the second is under way');
foreach (ids($p['jobs'], 'g006-confirm') as $id) {
    put("$dir/queue/$id.json", ['id' => $id, 'kind' => 'pc-gauntlet']); // as the keeper holds them
}
$p = run($dir, 'plan 64');
check(ids($p['jobs'], 'g006-confirm') === [], 'the second is planned once: the next pass finds its jobs queued');
array_map('unlink', glob("$dir/queue/*.json"));

$ok = $dir;
games($ok, 'g006', 'confirm', 4, 10, 6, 2, 'confirm'); // 0.70: holds
$p = run($ok, 'plan 64');
$r = rows($ok)['g006'] ?? null;
check($r !== null && $r['elected'] === true && str_contains($r['why'], 'confirmed'), 'a second gauntlet that holds elects it: ' . ($r['why'] ?? '-'));
check($r !== null && $r['games'] === 80 && isset($r['first'], $r['confirm']) && $r['first']['games'] === 40 && $r['confirm']['games'] === 40, 'the row pools 80 games and keeps each round\'s verdict');
check($r !== null && $r['politics']['elections'] === 80, 'the elections of both rounds are counted');
check(is_file("$ok/parliament/champion.json"), 'the champion file is written');
check(count(ids($p['jobs'], 'g007-label')) === 2, 'and the next generation starts, labelled by the new champion');
exec('rm -rf ' . escapeshellarg($ok));

$dir = queue([spec('g005'), spec('g006')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6, ['bestEpoch' => 4]);
games($dir, 'g006', 'gauntlet', 4, 10, 4, 1, 'gauntlet'); // 0.65 over 40, z about 2.3: a lucky-looking first
games($dir, 'g006', 'confirm', 4, 10, 2, 2, 'confirm');  // 0.50: the second says even
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check($r !== null && $r['elected'] === false && str_contains($r['why'], 'not confirmed'), 'a second gauntlet at even refuses the crown: ' . ($r['why'] ?? '-'));
check(!is_file("$dir/parliament/champion.json"), 'and the champion stays');
check($r !== null && isset($r['first'], $r['confirm']) && $r['first']['z'] > 2 && (float)$r['confirm']['z'] === 0.0, 'the row shows a first round over the bar and a second at z 0');
check($r !== null && $r['z'] > 2, 'the 80 games pooled are over the bar (z ' . ($r['z'] ?? '-') . '): it is the second round\'s own floor that refuses it');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g005'), spec('g006', ['bar' => ['confirm' => false]])], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6, ['bestEpoch' => 4]);
games($dir, 'g006', 'gauntlet', 4, 10, 7, 1, 'gauntlet');
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check($r !== null && $r['elected'] === true && !isset($r['confirm']), 'bar.confirm false: the first gauntlet decides alone, as before');
exec('rm -rf ' . escapeshellarg($dir));

echo "\nEvery tenth generation carries a control\n";
$dir = queue([spec('g009'), spec('g010')], [champion('g009', 0)]);
net($dir, 'pc-g009-train', 9);
$p = run($dir, 'plan 64');
$ctl = array_values(array_filter($p['jobs'] ?? [], fn($j) => str_contains($j['id'], 'g010-control')));
check(count($ctl) === 4 && count(ids($p['jobs'], 'g010-label')) === 2, 'g010\'s four control jobs are planned beside its labels');
check($ctl && str_contains($ctl[0]['cmd'], 'PC_NET2="$HOME/pc-data/g010/champion.json"') && str_contains($ctl[0]['cmd'], '--black "medium+net2:$HOME/pc-data/g010/champion.json"'),
    'a control plays the champion\'s net on both sides');
check($ctl && in_array('pc-data/g010/champion.json', array_column($ctl[0]['send'], 'dst'), true) && !in_array('pc-data/g010/net2.json', array_column($ctl[0]['send'], 'dst'), true),
    'it is sent the champion and no new net (there is none yet)');
check($ctl && $ctl[0]['stage'] === 'control' && $ctl[0]['kind'] === 'pc-gauntlet', 'its stage is control and its kind a gauntlet\'s, so the same lanes take it');
$sc = seeds($p['jobs'], 'g010-control');
check($sc && !array_intersect($sc, array_merge(range(2501, 2504), range(2601, 2604))), 'on seeds of its own (' . implode(',', $sc) . ')');
trained($dir, 'g010', 10, ['bestEpoch' => 4]);
games($dir, 'g010', 'gauntlet', 4, 10, 5, 5, 'gauntlet');
games($dir, 'g010', 'control', 3, 10, 6, 4, 'control');
failed($dir, 'pc-g010-control-004');
failed($dir, 'pc-g010-control-004-r1');
$p = run($dir, 'plan 64');
check(!isset(rows($dir)['g010']), 'a verdict waits while a control job is still to be retried');
check(ids($p['jobs'], 'control-004-r2') !== [], 'and the retry is planned');
failed($dir, 'pc-g010-control-004-r2');
$p = run($dir, 'plan 64');
$r = rows($dir)['g010'] ?? null;
check($r !== null && isset($r['control']) && $r['control']['games'] === 30 && $r['control']['of'] === 'g009', 'a control that lost a job for good is kept short (30 games) and the verdict comes: ' . json_encode($r['control'] ?? null));
check($r !== null && $r['games'] === 40 && (float)$r['z'] === 0.0, 'the control does not enter the generation\'s own score');
check($r !== null && ($r['laneSeconds']['control'] ?? 0) > 0, 'its lane time is counted apart');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g010')]);
$p = run($dir, 'plan 64');
check(ids($p['jobs'], 'control') === [], 'no control before there is a champion to play itself');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g009'), spec('g011')], [champion('g009', 0)]);
net($dir, 'pc-g009-train', 9);
$p = run($dir, 'plan 64');
check(ids($p['jobs'], 'control') === [], 'and none on a generation whose number is not a tenth');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g009'), spec('g010', ['control' => ['every' => 0]])], [champion('g009', 0)]);
net($dir, 'pc-g009-train', 9);
$p = run($dir, 'plan 64');
check(ids($p['jobs'], 'control') === [], 'control.every 0 turns it off');
exec('rm -rf ' . escapeshellarg($dir));

echo "\nVariants: several nets from one generation's labels, screened, the best to the gauntlet\n";

/** A variant's net, trained: VAR "base" is the generation's own train job. */
function variant(string $dir, string $name, string $var, int $seed, array $meta = ['bestEpoch' => 3]): void
{
    $id = $var === 'base' ? "pc-$name-train" : "pc-$name-train-$var";
    net($dir, $id, $seed, $meta);
    done($dir, $id, 'train');
}

/** A variant's screen, done: its match (PAIRS points per opening, 0..2) and its endings. */
function screen(string $dir, string $name, string $var, array $pairs, float $kqk = 0.7): void
{
    $id = "pc-$name-screen-$var";
    $scores = [];
    foreach ($pairs as $p) {
        $scores[] = min(1, $p);
        $scores[] = max(0, $p - 1);
    }
    $n = count($scores);
    $mean = array_sum($scores) / $n;
    $sd = sqrt(array_sum(array_map(fn($x) => ($x - $mean) ** 2, $scores)) / ($n - 1));
    $se = $sd / sqrt($n);
    put("$dir/results/$id/pc-out/$id/match.json", ['games' => $n, 'score' => $mean, 'se' => $se, 'z' => $se > 0 ? ($mean - 0.5) / $se : 0, 'pairs' => $pairs]);
    foreach (['kqk', 'krk', 'kpk'] as $set) {
        put("$dir/results/$id/pc-out/$id/endgame-$set.json", ['set' => $set, 'rows' => [['player' => 'net', 'mates' => $kqk, 'best' => 0.3, 'throws_win' => 0]]]);
    }
    done($dir, $id, 'screen');
}

$vspec = fn(string $name, array $extra = []) => spec($name, array_replace_recursive(['train' => ['window' => 3],
    'variants' => ['w12' => ['train' => ['window' => 12]], 'c1' => ['train' => ['clip' => 1]], 'same' => ['train' => ['window' => 3]]],
    'screen' => ['games' => 8, 'workers' => 4, 'sample' => 50]], $extra));
$dir = queue([spec('g005'), $vspec('g006'), $vspec('g007')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6); // labels done, the base's net trained
$labels = array_map(fn($k) => sprintf('pc-g006-label-%03d', $k), [1, 2]);
array_map('unlink', glob("$dir/done/pc-g006-train.json"));
$p = run($dir, 'plan 64');
$tr = array_column(array_filter($p['jobs'] ?? [], fn($j) => $j['kind'] === 'pc-train'), null, 'id');
check(array_keys($tr) === ['pc-g006-train', 'pc-g006-train-w12', 'pc-g006-train-c1'], 'one train job a variant, the base\'s id unchanged, a variant equal to the base left out: ' . implode(' ', array_keys($tr)));
check(isset($tr['pc-g006-train-c1']) && str_contains($tr['pc-g006-train-c1']['cmd'], '--clip 1') && !str_contains($tr['pc-g006-train']['cmd'], '--clip'),
    'a variant\'s setting reaches its trainer (--clip 1), and only its');
check(isset($tr['pc-g006-train-w12']) && str_contains($tr['pc-g006-train-w12']['cmd'], 'pc-data/g006/labels-w12/*.jsonl.gz')
    && str_contains($tr['pc-g006-train']['cmd'], 'pc-data/g006/labels/*.jsonl.gz'), 'each variant trains from its own label folder');
check(ids($p['jobs'], 'g006-screen') === [] && ids($p['jobs'], 'g006-gauntlet') === [], 'no screen and no gauntlet before the nets are back');

variant($dir, 'g006', 'base', 6);
variant($dir, 'g006', 'w12', 7);
$p = run($dir, 'plan 64');
$sc = array_column(array_filter($p['jobs'] ?? [], fn($j) => ($j['stage'] ?? '') === 'screen'), null, 'id');
check(array_keys($sc) === ['pc-g006-screen-base', 'pc-g006-screen-w12'], 'each net that came back is screened at once, before the last train is in: ' . implode(' ', array_keys($sc)));
check(count(array_unique(seeds($p['jobs'], 'g006-screen'))) === 1, 'all screens on one seed, so their games pair opening by opening');
check(isset($sc['pc-g006-screen-w12']) && str_contains($sc['pc-g006-screen-w12']['cmd'], 'pc-match --a "medium+net2:$HOME/pc-data/g006/net2-w12.json" --b "medium+net2:$HOME/pc-data/g006/champion.json" --games 8')
    && in_array('pc-data/g006/net2-w12.json', array_column($sc['pc-g006-screen-w12']['send'], 'dst'), true), 'a screen plays the variant\'s own net against the champion');
check(isset($sc['pc-g006-screen-base']) && str_contains($sc['pc-g006-screen-base']['cmd'], 'pc-endgame probe $s --players "medium+net2:$HOME/pc-data/g006/net2-base.json,medium+net2:$HOME/pc-data/g006/champion.json"')
    && !str_contains($sc['pc-g006-screen-w12']['cmd'], ',medium+net2'), 'the endings are probed, the champion\'s in the base\'s screen only');
check(ids($p['jobs'], 'g006-gauntlet') === [], 'no gauntlet while a train is out');

variant($dir, 'g006', 'c1', 5); // champion g005's weights: no new net
screen($dir, 'g006', 'base', [1, 1, 0, 1], 0.7);   // 0.375
screen($dir, 'g006', 'w12', [2, 1, 1, 2], 0.9);    // 0.75
$p = run($dir, 'plan 64');
check(ids($p['jobs'], 'g006-screen-c1') === [], 'a variant whose net is the champion\'s gets no screen');
$g = array_values(array_filter($p['jobs'] ?? [], fn($j) => str_contains($j['id'], 'g006-gauntlet')));
check(count($g) === 4, 'the screens settled, the best goes to the gauntlet: four jobs');
check($g && in_array('pc-data/g006/net2.json', array_column($g[0]['send'], 'dst'), true)
    && preg_grep('#/results/pc-g006-train-w12/pc-out/pc-g006-train-w12/net2\.json$#', array_column($g[0]['send'], 'src')), 'and the net it plays is the winner\'s, w12');
check(!isset(rows($dir)['g006']), 'no verdict yet');
games($dir, 'g006', 'gauntlet', 4, 10, 7, 1, 'gauntlet');
games($dir, 'g006', 'confirm', 4, 10, 6, 2, 'confirm');
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check($r !== null && $r['elected'] === true && ($r['variant'] ?? '') === 'w12' && ($r['train'] ?? '') === 'pc-g006-train-w12', 'elected as variant w12, its train job on the row: ' . ($r['why'] ?? '-'));
check($r !== null && isset($r['variants']['base']['screen'], $r['variants']['w12']['pairs']) && !empty($r['variants']['c1']['unchanged']) && $r['variants']['w12']['endgame']['kqk']['net']['mates'] == 0.9,
    'the row keeps every variant: screens, pairs, endings, and the one that was its champion');
check(is_file("$dir/parliament/champion.json") && file_get_contents("$dir/parliament/champion.json") === file_get_contents("$dir/results/pc-g006-train-w12/pc-out/pc-g006-train-w12/net2.json"), 'the champion file is w12\'s net');
check(isset($r['laneSeconds']['screen']) && $r['laneSeconds']['train'] == 180, 'lane time counts every train and screen: ' . json_encode($r['laneSeconds'] ?? null));
$plan = json_decode((string)file_get_contents("$dir/parliament/plan.json"), true);
$l7 = array_values(array_filter($p['jobs'] ?? [], fn($j) => str_contains($j['id'], 'g007-label')));
check($l7 && preg_grep('#/results/pc-g006-train-w12/pc-out/pc-g006-train-w12/net2\.json$#', array_column($l7[0]['send'], 'src')), 'the next generation labels with w12\'s net');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g005'), $vspec('g006')], [champion('g005', 0)], ['continue' => ['max' => 3]]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6);
variant($dir, 'g006', 'w12', 7);
variant($dir, 'g006', 'c1', 8);
screen($dir, 'g006', 'base', [1, 1, 1, 1]);
screen($dir, 'g006', 'w12', [2, 2, 1, 2]);
screen($dir, 'g006', 'c1', [1, 1, 1, 1]);
games($dir, 'g006', 'gauntlet', 4, 10, 7, 1, 'gauntlet');
games($dir, 'g006', 'confirm', 4, 10, 6, 2, 'confirm');
run($dir, 'plan 64');
$plan = json_decode((string)file_get_contents("$dir/parliament/plan.json"), true);
$g7 = $plan['generations'][2] ?? [];
check(($g7['name'] ?? '') === 'g007' && ($g7['train']['window'] ?? 0) === 12 && ($g7['adopted']['variant'] ?? '') === 'w12', 'an elected variant\'s settings become the next base: g007 trains with window 12, and says so');
for ($k = 1; $k <= 2; $k++) {
    $id = sprintf('pc-g007-label-%03d', $k);
    put("$dir/results/$id/pc-out/$id/shard.jsonl.gz", '');
    done($dir, $id, 'label');
}
$p = run($dir, 'plan 64');
$t7 = ids(array_filter($p['jobs'] ?? [], fn($j) => $j['kind'] === 'pc-train'), 'g007');
check($t7 === ['pc-g007-train', 'pc-g007-train-c1', 'pc-g007-train-same'], 'w12, now the base itself, drops out; "same" (window 3) now differs from the base and trains, the old setting kept as a check: ' . implode(' ', $t7));
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g005'), $vspec('g006'), $vspec('g007')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6);
variant($dir, 'g006', 'w12', 7);
variant($dir, 'g006', 'c1', 8);
screen($dir, 'g006', 'base', [0, 1, 0, 0]);
screen($dir, 'g006', 'w12', [0, 0, 1, 0]);
screen($dir, 'g006', 'c1', [0, 0, 0, 0]);
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check(ids($p['jobs'], 'g006-gauntlet') === [] && $r !== null && $r['elected'] === false && !empty($r['screenedOut']), 'a best screen under the floor decides the generation with no gauntlet: ' . ($r['why'] ?? '-'));
check($r !== null && $r['games'] === 8 && $r['z'] < -1, 'its row carries the screen\'s games and score, marked screened out');
check(count(ids($p['jobs'], 'g007-label')) === 2, 'and the next generation starts in the same pass');
$sc = run($dir, 'scalars')['text'];
check(str_contains($sc, 'w12') && str_contains($sc, 'c1') && str_contains($sc, '"window":12'), 'scalars lists each variant against the base');
$js = json_decode(run($dir, 'scalars --json')['text'], true);
$w = array_column($js ?? [], null, 'variant')['w12'] ?? null;
check($w !== null && $w['openings'] === 4 && abs($w['diff'] - 0.0) < 1e-9 && $w['generations'] === 1, 'paired opening by opening: w12 against the base, 4 openings, no difference');
$c = array_column($js ?? [], null, 'variant')['c1'] ?? null;
check($c !== null && abs($c['diff'] + 0.125) < 1e-9, 'c1 a quarter point behind on one opening of four: -0.125 a game');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g005'), $vspec('g006', ['screen' => false])], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 6, ['bestEpoch' => 4]);
$p = run($dir, 'plan 64');
check(count(ids($p['jobs'], 'g006-gauntlet')) === 4 && ids($p['jobs'], 'screen') === [] && ids($p['jobs'], 'train-') === [], 'screen false: one net, straight to its gauntlet, as before');
exec('rm -rf ' . escapeshellarg($dir));

$dir = queue([spec('g005'), $vspec('g006')], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
trained($dir, 'g006', 5, ['bestEpoch' => 0]);
variant($dir, 'g006', 'w12', 5, ['bestEpoch' => 0]);
variant($dir, 'g006', 'c1', 5);
$p = run($dir, 'plan 64');
$r = rows($dir)['g006'] ?? null;
check($r !== null && !empty($r['unchanged']) && $r['z'] === null && ids($p['jobs'], 'screen') === [], 'when no variant moved, the generation is refused unplayed, as one net was');
exec('rm -rf ' . escapeshellarg($dir));

echo "\nThe teacher with the champion's net\n";
$dir = queue([spec('g005'), spec('g006', ['label' => ['engine' => 'rust', 'teacher' => 'champion']]), spec('g007', ['label' => ['engine' => 'rust']])], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
$p = run($dir, 'plan 64');
$l = array_values(array_filter($p['jobs'] ?? [], fn($j) => str_contains($j['id'], 'g006-label')));
check($l && str_contains($l[0]['cmd'], 'pc-label') && str_contains($l[0]['cmd'], '--teacher-net "$HOME/pc-data/g006/champion.json"'), 'label.teacher champion: the Rust labeler is given the champion\'s net for its teacher');
exec('rm -rf ' . escapeshellarg($dir));
$dir = queue([spec('g005'), spec('g006', ['label' => ['engine' => 'rust']])], [champion('g005', 0)]);
net($dir, 'pc-g005-train', 5);
$p = run($dir, 'plan 64');
$l = array_values(array_filter($p['jobs'] ?? [], fn($j) => str_contains($j['id'], 'g006-label')));
check($l && !str_contains($l[0]['cmd'], '--teacher-net'), 'without it the teacher is the hand evaluation, as before');
exec('rm -rf ' . escapeshellarg($dir));

echo "\n$passes passed, $fails failed\n";
exit($fails ? 1 : 0);
