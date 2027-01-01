<?php
declare(strict_types=1);

/*
 * The generation planner: Parliament Chess nets trained as a chain of Orrery jobs.
 *
 *   php bin/orrery-gen.php DIR plan N | collect | sync [HOST] | chores    (the keeper's planner contract)
 *   php bin/orrery-gen.php DIR styles [--write]                         (the style rates of decided rows)
 *   php bin/orrery-gen.php DIR scalars [--json]                         (which train settings help, from the screens)
 *
 * DIR is an Orrery Queue directory. The planner keeps its own state in DIR/parliament/ when that
 * folder exists (so it can share a queue such as grove with another project's planner), else in DIR:
 * plan.json (what to run), generations.json and lineage.tsv (what was decided), champion.json,
 * and dist/ (the code shipped to the lanes).
 *
 * One generation is a chain, like a crucible segment and its election:
 *   0. pc-prep      once per machine and code version: the repository unpacked into ~/parliament-chess,
 *                   PHP checked and the test suite run (PHP lanes); a venv with PyTorch built (CUDA lanes)
 *   1. pc-label     PHP lanes play games on every core and label positions with a teacher search one ply
 *                   deeper than the player (bin/label.php)                      -> results/ID/shard.jsonl.gz
 *   2. pc-train     one CUDA lane fits the net on every shard the keeper sends it -> results/ID/net2.json
 *   3. pc-gauntlet  PHP lanes play the new net against the champion (bin/selfplay.php)
 *   4. election     each plan pass decides finished gauntlets: the challenger is elected only if its
 *                   score beats 0.5 by more than bar.z standard errors (crucible's ladder rule); it then
 *                   becomes the champion and later generations label with it (expert iteration).
 *
 * Three rules keep a verdict honest (2026-11-26, after g016 and the thirty generations before it):
 *   - AN UNCHANGED NET IS REFUSED BEFORE IT PLAYS. When the trained net's weights are its champion's, or
 *     the trainer exported epoch 0 (the net it began from), it is decided at once, not elected, with no
 *     gauntlet: g016 was g015 to the byte and scored 0.525 over 200 games, which was the gauntlet's noise.
 *   - A CROWN IS CONFIRMED. A challenger over the bar plays a second gauntlet (pc-NAME-confirm-KKK, new
 *     seeds) and is elected only if the 400 games pooled are over the bar AND the second 200 alone are
 *     over bar.confirm.z (1 by default). At parity the bar lets a lucky net through 2.3% of tries, one
 *     in 43; pooling alone makes that 0.8%, pooling with the second's own floor 0.4%, while a gain the
 *     size of g015's (z 3 in 200 games) still passes 82% of the time, against 84% with no confirmation.
 *   - EVERY control.every-TH GENERATION CARRIES A CONTROL. The champion plays itself, 200 games
 *     (pc-NAME-control-KKK), beside the labelling; the row keeps it as control, so the noise of one
 *     gauntlet is measured on the chart and no longer inferred from an accident like g016.
 *
 * Variants and the screen (26 December 2026, after 184 challengers in a row lost to g059: Paul, "a series
 * of gauntlets to rapidly train the generations, with verifications to which scalars to adjust"):
 *   - "variants": {"w12": {"train": {"window": 12}}, "c1": {"train": {"clip": 1}}} trains the generation's
 *     labels once per variant as well as the base (pc-NAME-train-VAR beside pc-NAME-train), each with its
 *     settings laid over the base's train block. A variant the base already is is left out.
 *   - "screen": {"games": 80, "floor": -1, "endgame": ["kqk", "krk", "kpk"], "sample": 100} plays every net
 *     that moved against the champion in the Rust engine (rust/src/bin/pc-match.rs, pc-NAME-screen-VAR),
 *     all on one seed so the variants' games pair opening by opening, then marks each in the endings whose
 *     best play is known (rust/src/bin/pc-endgame.rs). The best screen plays the PHP gauntlet; if even it
 *     is under z screen.floor the generation is decided on the screen, not elected, with no gauntlet.
 *   - An elected variant's settings become the next generation's base (plan.adopt false: they do not),
 *     and the row says which variant won. The verb scalars pools each variant's paired difference from
 *     the base over every generation that carried it, and says whether to adjust the base.
 *   Without "variants" (or with "screen": false) a generation is one net straight to its gauntlet, as before.
 *   label.teacher "champion" (Rust labels): the teacher searches with the champion's net instead of the hand
 *   evaluation alone (pc-label --teacher-net), about 1.5 times a label job's time at depth 3, 7 at depth 4.
 *
 * Jobs are told apart from other projects' by kind (pc-*): give grove's config.json a project
 * "parliament-chess" with these kinds, and the lanes that have PHP the capability "php".
 */

const REPO = __DIR__ . '/..';
const KINDS = ['pc-prep', 'pc-label', 'pc-train', 'pc-gauntlet'];
/** The fields of a queue job a pass reads: jobs() keeps these and no more. */
const JOB_KEEPS = ['id' => 1, 'kind' => 1, 'stage' => 1, 'seconds' => 1, 'ended' => 1, 'host' => 1];

$dir = rtrim($argv[1] ?? '', '/');
$verb = $argv[2] ?? 'plan';
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: orrery-gen.php DIR plan N|collect|sync|chores\n");
    exit(2);
}
$dir = realpath($dir);
$state = is_dir("$dir/parliament") ? "$dir/parliament" : $dir;

/**
 * Our jobs in the queue, by id (every Parliament id starts "pc-"). A shared queue holds tens of
 * thousands of other jobs: only files whose names carry "pc-" are opened. Fleet files are named
 * SEQ-ID.json; the one-machine keeper's ID.json.
 */
function jobs(string $dir): array
{
    $out = [];
    $scan = function (string $pattern, string $state) use (&$out): void {
        foreach (glob($pattern) ?: [] as $f) {
            $id = preg_replace('/^\d+-/', '', basename($f, '.json'));
            if (!str_starts_with($id, 'pc-')) {
                continue;
            }
            // Only what a pass reads of a job is kept (31 December 2026). Each job was held whole, its
            // command with it: 15,956 jobs were 101 MB of PHP's 128, and from 28 December 17:14 every
            // pass died fingerprinting a net (1,642 passes, three days, no generation decided).
            $j = json_decode((string)@file_get_contents($f), true) ?: ['id' => $id];
            $out[$j['id'] ?? $id] = ['state' => $state, 'job' => array_intersect_key($j, JOB_KEEPS)];
        }
    };
    foreach (['queue', 'done', 'failed', 'stopped'] as $sub) {
        $scan("$dir/$sub/*pc-*.json", $sub);
    }
    $scan("$dir/running/*/*pc-*.json", 'running');
    return $out;
}

/** A job's result file. The fleet keeper's fetch keeps the relative path (results/ID/pc-out/ID/...);
 *  the one-machine keeper copies the folder's contents (results/ID/...). Both are read. */
function rp(string $dir, string $id, string $file): string
{
    $fleet = "$dir/results/$id/pc-out/$id/$file";
    return file_exists($fleet) ? $fleet : "$dir/results/$id/$file";
}

function state(array $have, string $id): string
{
    return $have[$id]['state'] ?? '';
}

/**
 * The attempt of a label or gauntlet job that counts: the job itself, or after it failed its retry
 * ID-r1, then ID-r2 (same command and seed, a fresh id, since an id the queue has seen is never
 * planned again). One failed job used to hold its generation's verdict forever (g012's gauntlet-008:
 * two lanes on one machine, one reading the champion's net while the other's send rewrote it).
 */
function attempt(array $have, string $id, int $retries = 2): string
{
    $cur = $id;
    for ($r = 1; $r <= $retries && state($have, $cur) === 'failed'; $r++) {
        $cur = "$id-r$r";
    }
    return $cur;
}

/**
 * Where a job runs: its generation's code version, unpacked by pc-prep into ~/parliament-chess/HASH/
 * (one folder a version, so a late setup job can never roll a lane back), sharing one venv.
 * Without a fleet (the one-machine keeper) it runs in this checkout.
 */
function prelude(string $hash = ''): string
{
    $v = $hash !== '' ? '"$HOME/parliament-chess/' . $hash . '"' : '"$HOME/parliament-chess"';
    return 'D=' . $v . '; [ -d "$D/src" ] || D="$HOME/parliament-chess"; [ -d "$D/src" ] || D=' . escapeshellarg((string)realpath(REPO)) . '; cd "$D" || exit 1; '
        . 'PY="$HOME/parliament-chess/.venv/bin/python"; [ -x "$PY" ] || PY="$D/.venv/bin/python"; [ -x "$PY" ] || PY=python3; ';
}

function job(array $j): array
{
    return $j + ['timeout_s' => 4 * 3600];
}

/** A generation's code: the version it was pinned to when it started (state/pins.json), built once. */
function pinned(string $state, string $gen): array
{
    $pins = json_decode((string)@file_get_contents("$state/pins.json"), true) ?: [];
    if (empty($pins[$gen]) || !is_file("$state/dist/parliament-chess-{$pins[$gen]}.tgz")) {
        $pins[$gen] = dist($state)['hash'];
        file_put_contents("$state/pins.json", json_encode($pins, JSON_PRETTY_PRINT));
    }
    $pip = glob("$state/dist/pip-*.whl")[0] ?? null;
    return ['hash' => $pins[$gen], 'tgz' => "$state/dist/parliament-chess-{$pins[$gen]}.tgz", 'pip' => $pip];
}

/**
 * The code the lanes run: a tarball named by a hash of its contents, built once per version.
 * In a git checkout it is the last commit (HEAD), not the working tree: a generation pinned while
 * someone is half-way through an edit would otherwise carry that half-edit to every lane (g009,
 * 2026-11-20). So only committed code trains; commit to ship. Same files, same hash as before.
 */
function dist(string $state): array
{
    $root = (string)realpath(REPO);
    $head = null;
    if (is_dir("$root/.git")) {
        $head = sys_get_temp_dir() . '/pc-head-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($head, 0700, true);
        exec('git -C ' . escapeshellarg($root) . ' archive --format=tar HEAD -- src bin rust train RULES.md LICENSE | tar -xf - -C '
            . escapeshellarg($head) . ' 2>&1', $o, $rc);
        if ($rc !== 0 || !is_dir("$head/src")) {
            fwrite(STDERR, "could not read the last commit: " . implode("\n", $o) . "\n");
            exit(1);
        }
        $root = $head;
    }
    $files = [];
    foreach (['src', 'bin', 'rust'] as $d) {
        if (!is_dir("$root/$d")) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$d", FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($root) + 1);
            // The Rust engine's sources travel; its build folder does not (each lane builds its own).
            if ($f->isFile() && !str_starts_with($rel, 'rust/target/')) {
                $files[] = $rel;
            }
        }
    }
    foreach (['train/train_torch.py', 'train/requirements.txt', 'train/requirements-pascal.txt', 'RULES.md', 'LICENSE'] as $f) {
        if (is_file("$root/$f")) {
            $files[] = $f;
        }
    }
    sort($files);
    $h = hash_init('sha1');
    foreach ($files as $f) {
        hash_update($h, $f . "\0" . sha1_file("$root/$f") . "\n");
    }
    $hash = substr(hash_final($h), 0, 10);
    $tgz = "$state/dist/parliament-chess-$hash.tgz";
    if (!is_file($tgz)) {
        @mkdir("$state/dist", 0775, true);
        $list = tempnam(sys_get_temp_dir(), 'pc');
        file_put_contents($list, implode("\n", $files) . "\n");
        // No macOS extended attributes in the archive: Linux tar warns about every one of them.
        $noMeta = PHP_OS_FAMILY === 'Darwin' ? 'COPYFILE_DISABLE=1 tar --no-xattrs --no-mac-metadata' : 'tar';
        exec($noMeta . ' -czf ' . escapeshellarg("$tgz.tmp") . ' -C ' . escapeshellarg($root) . ' -T ' . escapeshellarg($list) . ' 2>&1', $o, $rc);
        unlink($list);
        if ($rc !== 0) {
            fwrite(STDERR, "could not pack the code: " . implode("\n", $o) . "\n");
            exit(1);
        }
        rename("$tgz.tmp", $tgz);
    }
    if ($head !== null) {
        exec('rm -rf ' . escapeshellarg($head));
    }
    $pip = glob("$state/dist/pip-*.whl")[0] ?? null;
    return ['hash' => $hash, 'tgz' => $tgz, 'pip' => $pip];
}

/** Lanes that build for themselves (a second lane on a machine uses its first lane's build). */
function lanes(string $dir): array
{
    $cfg = json_decode((string)@file_get_contents("$dir/config.json"), true) ?: [];
    $out = [];
    foreach ($cfg['hosts'] ?? [] as $h) {
        if (($h['target'] ?? '-') === '-' || !empty($h['build_of']) || !empty($h['paused'])) {
            continue;
        }
        $out[$h['name']] = $h['caps'] ?? ['cpu'];
    }
    return $out;
}

/** The setup job for one lane and one code version. */
function prepJob(string $name, array $caps, array $d, array $needs, bool $rust = false): ?array
{
    $isCuda = in_array($needs['train'], $caps, true);
    $isPhp = in_array($needs['label'], $caps, true) || in_array($needs['gauntlet'], $caps, true);
    if (!$isCuda && !$isPhp) {
        return null;
    }
    $id = "pc-prep2-$name-{$d['hash']}"; // prep2: one folder a version
    $tgz = 'pc-dist/' . basename($d['tgz']);
    $send = [['src' => $d['tgz'], 'dst' => $tgz]];
    $out = '"$HOME/pc-out/' . $id . '"';
    $cmd = 'set -e; mkdir -p ~/parliament-chess/' . $d['hash'] . ' ' . $out . '; cd ~/parliament-chess/' . $d['hash'] . '; '
        . 'tar -xzf ~/' . $tgz . '; ';
    if ($isPhp) {
        $cmd .= 'php -r \'exit(version_compare(PHP_VERSION, "8.2", "<") ? 1 : 0);\'; '
            . 'php -v | head -1 > ' . $out . '/php.txt; sh bin/php bin/test.php --quick > ' . $out . '/test.log 2>&1; ';
        if ($rust) {
            // The Rust labeller, built once per code version on each PHP lane (no dependencies, so
            // offline); Ubuntu lanes keep cargo in ~/.cargo, Alpine's comes from its own packages.
            $cmd .= '[ -f ~/.cargo/env ] && . ~/.cargo/env; export PATH="$HOME/.cargo/bin:$PATH"; '
                . '(cd rust && cargo build --release -q) > ' . $out . '/cargo.log 2>&1; test -x rust/target/release/pc-label; ';
        }
    }
    if ($isCuda) {
        if (!$d['pip']) {
            return null; // no pip wheel in dist/ to bootstrap the venv with
        }
        $whl = 'pc-dist/' . basename($d['pip']);
        $send[] = ['src' => $d['pip'], 'dst' => $whl];
        $venv = '~/parliament-chess/.venv';
        $cmd .= 'if ! ' . $venv . '/bin/python -c "import torch, sys; sys.exit(0 if torch.__version__.startswith(\'2.14.1\') else 1)" 2>/dev/null; then '
            . 'rm -rf ' . $venv . '; python3 -m venv --without-pip ' . $venv . '; ' . $venv . '/bin/python ~/' . $whl . '/pip install -q --no-index ~/' . $whl . '; '
            . $venv . '/bin/pip install -q -r train/requirements-pascal.txt; fi; '
            . $venv . '/bin/python -c "import torch; x = torch.ones(1024, device=\'cuda\'); print(torch.__version__, torch.cuda.get_device_name(0), float(x.sum()))" > ' . $out . '/torch.txt 2>&1; ';
    }
    $cmd .= 'echo ok > ' . $out . '/ready';
    return job(['id' => $id, 'kind' => 'pc-prep', 'title' => "Parliament Chess setup on $name ({$d['hash']})",
        'needs' => "host:$name", 'send' => $send, 'cmd' => $cmd, 'fetch' => "pc-out/$id", 'priority' => 'high',
        'timeout_s' => 2 * 3600, 'stage' => 'prep']);
}

/**
 * Planner state per generation: label ids, train id, gauntlet ids, the confirm round's and the
 * control's, and what is done.
 *
 * bar.confirm is {"jobs": N, "z": Z}: N jobs of the gauntlet's size (its own N by default), and the
 * floor the second round must clear alone. false turns the round off and the first gauntlet decides
 * alone, as it did to g031. control.every is how often a generation carries a control (0: never); the
 * generation's number picks it, g010, g020 ..., so a replanned generation keeps its control or lack of one.
 */
function generation(array $gen, int $gi, array $have): array
{
    $name = $gen['name'];
    $L = ($gen['label'] ?? []) + ['jobs' => 40, 'games' => 3, 'workers' => 0, 'depth' => 3, 'player' => 'medium/populist', 'every' => 3, 'needs' => 'php'];
    $T = ($gen['train'] ?? []) + ['needs' => 'cuda', 'epochs' => 12, 'h1' => 128, 'h2' => 32, 'batch' => 1024, 'warm' => true, 'mode' => 'residual', 'lam' => 0.1];
    $G = ($gen['gauntlet'] ?? []) + ['jobs' => 25, 'games' => 1, 'workers' => 0, 'challenger' => 'medium+net2', 'champion' => 'medium', 'needs' => 'php'];
    $B = ($gen['bar'] ?? []) + ['z' => 2.0, 'elections' => 1, 'confirm' => []];
    $C = $B['confirm'] === false ? ['jobs' => 0, 'z' => 0.0] : (array)$B['confirm'] + ['jobs' => $G['jobs'], 'z' => 1.0];
    $every = (int)($gen['control']['every'] ?? 10);
    $ids = function (string $round, int $n) use ($have, $name): array {
        $out = [];
        for ($k = 1; $k <= $n; $k++) {
            $out[] = attempt($have, sprintf('pc-%s-%s-%03d', $name, $round, $k));
        }
        return $out;
    };
    // Variants (26 December 2026): one generation's labels trained several ways, each a setting or two
    // changed from the base's train block; a short paired screen against the champion picks the one
    // that plays the full gauntlet. Without "variants" and "screen" a generation is one net, as before.
    $S = null;
    $variants = ['base' => ['T' => $T, 'set' => [], 'train' => "pc-$name-train", 'screen' => attempt($have, "pc-$name-screen-base")]];
    if (!empty($gen['variants']) && ($gen['screen'] ?? false) !== false) {
        $S = (array)($gen['screen'] ?? []) + ['games' => 80, 'workers' => $G['workers'], 'endgame' => ['kqk', 'krk', 'kpk'],
            'sample' => 100, 'floor' => -1.0, 'needs' => $G['needs']];
        foreach ($gen['variants'] as $vn => $vs) {
            $set = (array)($vs['train'] ?? []);
            $TT = array_replace($T, $set);
            // A variant the base already is (after an adoption, say) has nothing to show: left out.
            if ($vn === 'base' || !preg_match('/^[a-z0-9]{1,12}$/', (string)$vn) || $TT == $T) {
                continue;
            }
            $variants[$vn] = ['T' => $TT, 'set' => $set, 'train' => "pc-$name-train-$vn", 'screen' => attempt($have, "pc-$name-screen-$vn")];
        }
    }
    $labels = $ids('label', (int)$L['jobs']);
    $gaunts = $ids('gauntlet', (int)$G['jobs']);
    $confirms = $ids('confirm', (int)$C['jobs']);
    $controls = $every > 0 && (int)substr($name, 1) % $every === 0 ? $ids('control', (int)$G['jobs']) : [];
    $done = fn(array $ids) => count(array_filter($ids, fn($i) => state($have, $i) === 'done')) === count($ids);
    // A control is a measurement, not a gate: a job that failed its last retry, or that a person
    // stopped, leaves the control short rather than holding the generation's verdict forever.
    $settled = fn(array $ids) => count(array_filter($ids, fn($i) => in_array(state($have, $i), ['done', 'failed', 'stopped'], true))) === count($ids);
    return ['name' => $name, 'gi' => $gi, 'L' => $L, 'T' => $T, 'G' => $G, 'B' => $B, 'C' => $C, 'S' => $S, 'variants' => $variants, 'labels' => $labels,
        'bookless' => ($gen['label']['book'] ?? true) === false, // label.book false: --no-book (code from 2026-11-20 on)
        'train' => "pc-$name-train", 'gaunts' => $gaunts, 'labelsDone' => $done($labels),
        'trainDone' => state($have, "pc-$name-train") === 'done', 'gauntDone' => $done($gaunts),
        // By the first attempt's id: a retry's id is not in the queue until it is planned.
        'gauntStarted' => count(array_filter(range(1, max(1, (int)$G['jobs'])), fn($k) => isset($have[sprintf('pc-%s-gauntlet-%03d', $name, $k)]))) > 0,
        'confirms' => $confirms, 'confirmDone' => $done($confirms), 'controls' => $controls, 'controlSettled' => $settled($controls)];
}

/** The champion before generation $gi (null: the hand-written evaluation). */
function championBefore(string $state, int $gi): ?array
{
    return championIn(json_decode((string)@file_get_contents("$state/generations.json"), true) ?: [], $gi);
}

/** The same, from rows in hand: decide() reads it before the rows it has just decided are written. */
function championIn(array $rows, int $gi): ?array
{
    $champ = null;
    foreach ($rows as $row) {
        if ($row['gi'] < $gi && $row['elected']) {
            $champ = $row;
        }
    }
    return $champ;
}

/**
 * The games of some gauntlet jobs, each scored from the challenger's side (1, 0.5, 0), and what the
 * challenger did with the election layer: Writs filed, elections held (counts), crowns moved, Kings
 * crowned, promotions. The election gate reads these. Colours alternate game by game in a job, so the
 * challenger is found by its spec on each game.
 */
/**
 * The seven opening styles of the Known Tree report (orrery tools/report/known_tree.py, STYLES, one sentence
 * a rule), applied to one side of one game: its own plies among the first forty. The gauntlet draws each
 * side's first move at random, so the rules about what the net chose (knights, queen, king walk) begin at
 * its second move, as there.
 */
const STYLES = ['trades', 'centre', 'castle', 'knights', 'queen', 'flank', 'kingwalk'];

function styleOf(array $log, int $col): array
{
    $own = [];
    foreach (array_slice($log, 0, 40) as $e) {
        if (($e['by'] ?? 0) === $col) {
            $own[] = [(string)($e['uci'] ?? ''), (string)($e['san'] ?? '')];
        }
    }
    $net = array_slice($own, 1);
    $n = fn(array $xs, int $first, callable $f) => count(array_filter(array_slice($xs, 0, $first), $f));
    $piece = fn(array $x) => $x[1] === '' ? '' : $x[1][0];
    return [
        'trades' => $n($own, 10, fn($x) => str_contains($x[1], 'x')) >= 3,                         // three captures in the first ten moves
        'centre' => $n($own, 10, fn($x) => in_array($x[0], ['e2e4', 'd2d4', 'e7e5', 'd7d5'], true)) >= 2, // both centre pawns two squares
        'castle' => $n($own, 15, fn($x) => str_starts_with($x[1], 'O-O')) > 0,                    // castled by the fifteenth move
        'knights' => $n($net, 4, fn($x) => $piece($x) === 'N') >= 2,                                // two knight moves in moves 2 to 5
        'queen' => $n($net, 5, fn($x) => $piece($x) === 'Q') > 0,                                   // the Queen out in moves 2 to 6
        'flank' => $n($own, 10, fn($x) => in_array($piece($x), ['a', 'b', 'g', 'h'], true) && !str_contains(substr($x[1], 0, 2), 'x')) >= 3,
        'kingwalk' => $n($net, 11, fn($x) => $piece($x) === 'K') > 0,                              // the King steps, uncastled, in moves 2 to 12
    ];
}

/** Style counts over games as the share of them, rounded for the row. */
function styleRates(array $counts): array
{
    $g = max(1, $counts['games'] ?? 0);
    $out = ['games' => $counts['games'] ?? 0];
    foreach (STYLES as $k) {
        $out[$k] = round(($counts[$k] ?? 0) / $g, 3);
    }
    return $out;
}

function tally(string $dir, array $ids, string $challenger): array
{
    $scores = [];
    $politics = ['writs' => 0, 'elections' => 0, 'crownMoves' => 0, 'coronations' => 0, 'promotions' => 0];
    $styles = ['games' => 0] + array_fill_keys(STYLES, 0);
    foreach ($ids as $id) {
        $sum = json_decode((string)@file_get_contents(rp($dir, $id, 'summary.json')), true);
        foreach ($sum['files'] ?? [] as $f) {
            $r = json_decode((string)@file_get_contents(rp($dir, $id, $f)), true);
            if (!$r) {
                continue;
            }
            $col = $r['white'] === $challenger ? 1 : -1;
            $scores[] = $r['winner'] === null ? 0.5 : ($r['winner'] === $col ? 1.0 : 0.0);
            $styles['games']++;
            foreach (styleOf($r['log'] ?? [], $col) as $k => $hit) {
                $styles[$k] += (int)$hit;
            }
            foreach ($r['log'] ?? [] as $e) {
                if ($e['by'] === $col && !empty($e['writ'])) {
                    $politics['writs']++;
                }
                if ($e['by'] === $col && str_contains((string)$e['san'], '=')) {
                    $politics['promotions']++;
                }
                $c = $e['count'] ?? null;
                if ($c && ($c['color'] ?? 0) === $col) {
                    $politics['elections']++;
                    $out = $c['outcome'] ?? '';
                    $politics['crownMoves'] += in_array($out, ['coronation', 'contested', 'swap'], true) ? 1 : 0;
                    $politics['coronations'] += in_array($out, ['coronation', 'contested'], true) ? 1 : 0;
                }
            }
        }
    }
    return [$scores, $politics, $styles];
}

/** Score, standard error and z against an even match. Unrounded: the bar reads these, the rows round. */
function verdict(array $scores): array
{
    $n = count($scores);
    $mean = $n ? array_sum($scores) / $n : 0.5;
    $sd = $n > 1 ? sqrt(array_sum(array_map(fn($x) => ($x - $mean) ** 2, $scores)) / ($n - 1)) : 0.5;
    $se = $sd / sqrt(max(1, $n));
    return ['games' => $n, 'score' => $mean, 'se' => $se, 'z' => $se > 0 ? ($mean - 0.5) / $se : 0.0];
}

function rounded(array $v): array
{
    return ['games' => $v['games'], 'score' => round($v['score'], 4), 'se' => round($v['se'], 4), 'z' => round($v['z'], 2)];
}

/** The train job whose net a decided row played: its chosen variant's (since 26 December 2026), else
 *  the generation's one train job. */
function netOf(array $row): string
{
    return $row['train'] ?? 'pc-' . $row['name'] . '-train';
}

/** A net's weights as a digest, its meta left out (when and how it was trained, which always differs). */
function weights(string $file): ?string
{
    $net = json_decode((string)@file_get_contents($file), true);
    if (!is_array($net)) {
        return null;
    }
    unset($net['meta']);
    return sha1(serialize($net));
}

/**
 * Why a trained net is no new net, or null when it moved. Its weights are compared with its champion's
 * whole, not taken from the trainer's word, so a net from before the trainer wrote bestEpoch (g014 and
 * earlier) is judged the same way. A cold start that kept epoch 0 is refused too: it is the untrained net.
 * A net not yet fetched is not judged here; its gauntlet judges it.
 */
function unchanged(string $dir, string $train, ?array $champ): ?string
{
    $file = rp($dir, $train, 'net2.json');
    $mine = weights($file);
    if ($mine === null) {
        return null;
    }
    if ($champ && $mine === weights(rp($dir, netOf($champ), 'net2.json'))) {
        return "unchanged: its weights are champion {$champ['name']}'s, so it was not played";
    }
    $meta = json_decode((string)file_get_contents($file), true)['meta'] ?? [];
    if (($meta['bestEpoch'] ?? null) === 0) {
        return 'unchanged: the trainer exported epoch 0, the net it began from, so it was not played';
    }
    return null;
}

/**
 * The control a generation carries: none until there is a champion to play itself, and none when the
 * gauntlet is not against the champion (a net against plain Medium is no control of anything).
 */
function controlsOf(array $g, ?array $champ): array
{
    return $champ && $g['G']['champion'] === 'champion' ? $g['controls'] : [];
}

const SETTLED = ['done', 'failed', 'stopped'];

/** One variant's screen as the lane wrote it: pc-match's verdict and each ending's probe (null: not there). */
function screenResult(string $dir, string $id, array $sets): ?array
{
    $m = json_decode((string)@file_get_contents(rp($dir, $id, 'match.json')), true);
    if (!is_array($m) || !isset($m['score'], $m['games'])) {
        return null;
    }
    $out = ['games' => (int)$m['games'], 'score' => (float)$m['score'], 'se' => (float)$m['se'], 'z' => (float)$m['z'],
        'pairs' => array_map(fn($x) => (int)round(2 * (float)$x), $m['pairs'] ?? []), 'endgame' => []];
    foreach ($sets as $set) {
        $e = json_decode((string)@file_get_contents(rp($dir, $id, "endgame-$set.json")), true);
        foreach ($e['rows'] ?? [] as $i => $r) {
            $who = $i === 0 ? 'net' : 'champion';
            $out['endgame'][$set][$who] = ['mates' => $r['mates'] ?? null, 'best' => $r['best'] ?? null, 'throws' => $r['throws_win'] ?? null];
        }
    }
    return $out;
}

/**
 * Where a generation's variants stand: which trains are settled, which nets moved (and so get a screen),
 * which came back as their champion, every screen's result, and, once every screen is settled, the one
 * chosen: the best screen score, the base on a tie (then the order the plan lists them). A failed train or
 * screen leaves its variant out; if every screen failed, the base (or the first net that moved) is chosen
 * unscreened. The choice is read from files that never change, so every pass makes the same one.
 */
function screens(string $dir, array $g, ?array $champ, array $have): array
{
    $out = ['trainsSettled' => true, 'settled' => true, 'moved' => [], 'same' => [], 'results' => [], 'chosen' => null];
    foreach ($g['variants'] as $vn => $v) {
        $st = state($have, $v['train']);
        if (!in_array($st, SETTLED, true)) {
            $out['trainsSettled'] = false;
            continue;
        }
        if ($st !== 'done') {
            $out['same'][$vn] = "its training $st";
            continue;
        }
        if (($why = unchanged($dir, $v['train'], $champ)) !== null) {
            $out['same'][$vn] = $why;
            continue;
        }
        $out['moved'][$vn] = true;
        $sst = state($have, $v['screen']);
        if (!in_array($sst, SETTLED, true)) {
            $out['settled'] = false;
        } elseif ($sst === 'done' && ($r = screenResult($dir, $v['screen'], (array)$g['S']['endgame'])) !== null) {
            $out['results'][$vn] = $r;
        }
    }
    if ($out['trainsSettled'] && $out['settled'] && $out['moved']) {
        $best = null;
        foreach ($out['results'] as $vn => $r) {
            if ($best === null || $r['score'] > $out['results'][$best]['score']) {
                $best = $vn;
            }
        }
        $out['chosen'] = $best ?? (isset($out['moved']['base']) ? 'base' : array_key_first($out['moved']));
    }
    return $out;
}

/** A variant's line in the row: what it changed, how its net trained, and its screen. */
function variantRow(string $dir, array $v, ?array $result, ?string $same): array
{
    $meta = json_decode((string)@file_get_contents(rp($dir, $v['train'], 'net2.json')), true)['meta'] ?? [];
    $best = null;
    foreach ($meta['history'] ?? [] as $h) {
        if (($h['epoch'] ?? null) === ($meta['bestEpoch'] ?? -1)) {
            $best = $h;
        }
    }
    return ['set' => (object)$v['set'], 'train' => $v['train'], 'positions' => $meta['positions'] ?? null, 'bestEpoch' => $meta['bestEpoch'] ?? null,
        'valValueMSE' => $best['valValueMSE'] ?? null, 'valPolicyTop1' => $best['valPolicyTop1'] ?? null]
        + ($result ? ['screen' => rounded($result), 'pairs' => $result['pairs'], 'endgame' => $result['endgame']] : [])
        + ($same !== null ? ['unchanged' => $same] : []);
}

/**
 * Elections: decide every generation whose gauntlet is complete, or whose net came back unchanged.
 * Runs at the start of each pass. $pending tells the pass what is undecided and why: confirm, the
 * generations whose first gauntlet cleared the bar and whose second has not finished (with the first's
 * verdict); refused, the unchanged nets whose verdict waits only for their control; moved, the nets
 * just trained and compared with their champion and found changed, which may now have a gauntlet.
 */
function decide(string $dir, string $state, ?array &$pending = null): array
{
    $pending = ['confirm' => [], 'refused' => [], 'moved' => [], 'screen' => [], 'chosen' => []];
    $plan = json_decode((string)file_get_contents("$state/plan.json"), true);
    $have = jobs($dir);
    $rows = json_decode((string)@file_get_contents("$state/generations.json"), true) ?: [];
    $decided = array_column($rows, 'name');
    foreach ($plan['generations'] as $gi => $spec) {
        $g = generation($spec, $gi, $have);
        if (in_array($g['name'], $decided, true)) {
            continue;
        }
        $champ = championIn($rows, $gi);
        $bar = (float)$g['B']['z'];
        // The election gate: no generation is elected unless it held at least bar.elections elections.
        $minElections = (int)$g['B']['elections'];
        $politics = ['writs' => 0, 'elections' => 0, 'crownMoves' => 0, 'coronations' => 0, 'promotions' => 0];
        $rounds = [];
        $styles = null;
        $scr = null;
        $chosen = null;
        $screenedOut = null;
        if ($g['S']) {
            // Variants: every net that moved is screened; the best screen goes on to the gauntlet, unless
            // even it is under screen.floor, when the generation is decided on its screen alone.
            $scr = screens($dir, $g, $champ, $have);
            foreach ($scr['moved'] as $vn => $_) {
                $pending['screen'][$g['name']][$vn] = true;
            }
            if (!$scr['trainsSettled'] || !$scr['settled']) {
                continue;
            }
            $same = $scr['moved'] ? null : ($scr['same']['base'] ?? 'no variant was trained');
            if ($scr['moved']) {
                $chosen = $scr['chosen'];
                $g['train'] = $g['variants'][$chosen]['train'];
                $top = $scr['results'][$chosen] ?? null;
                if ($top !== null && $top['z'] < (float)$g['S']['floor']) {
                    $screenedOut = $top;
                } else {
                    $pending['chosen'][$g['name']] = $chosen;
                }
            }
        } else {
            $same = $g['trainDone'] && !$g['gauntStarted'] ? unchanged($dir, $g['train'], $champ) : null;
            if ($g['trainDone'] && !$g['gauntStarted'] && $same === null) {
                $pending['moved'][$g['name']] = true; // looked at: the pass may give it a gauntlet
            }
        }
        if ($same !== null) {
            $v = null;
            $elected = false;
            $why = $same;
        } elseif ($screenedOut !== null) {
            // The best of several screens is a lucky draw as often as not, so a best under the floor
            // says every variant is weaker than the champion: the gauntlet would only measure how much.
            $v = $screenedOut;
            $elected = false;
            $why = sprintf('screened out: its best variant, %s, scored %.3f (z %+.2f) in %d games against the champion, under the floor of z %+.1f, so it played no gauntlet',
                $chosen, $top['score'], $top['z'], $top['games'], (float)$g['S']['floor']);
        } elseif (!$g['gauntDone']) {
            continue;
        } else {
            [$scores, $politics, $styles] = tally($dir, $g['gaunts'], $g['G']['challenger']);
            $v = verdict($scores);
            $strong = $v['z'] > $bar;
            $political = $politics['elections'] >= $minElections;
            $elected = $strong && $political;
            $why = $elected ? 'stronger, and it holds elections' : (!$strong ? 'not stronger by the bar' : 'stronger, but it held fewer than ' . $minElections . ' election(s)');
            $why .= $chosen !== null ? " (variant $chosen)" : '';
            if ($elected && $g['confirms']) {
                if (!$g['confirmDone']) {
                    $pending['confirm'][$g['name']] = rounded($v);
                    continue;
                }
                // The second round is new games, so it is evidence of its own: pooled, the 400 games must
                // clear the bar, and the second 200 alone must clear bar.confirm.z, or one lucky round
                // carries an even net through on the strength of the first. With rounds of one size the
                // floor all but implies the pooled bar ((2 + 1) / sqrt 2 = 2.1), so it is the floor that
                // decides; the pooled bar binds when bar.confirm.jobs is smaller than the gauntlet.
                [$scores2, $politics2, $styles2] = tally($dir, $g['confirms'], $g['G']['challenger']);
                $v2 = verdict($scores2);
                $all = verdict(array_merge($scores, $scores2));
                $rounds = ['first' => rounded($v), 'confirm' => rounded($v2)];
                foreach ($politics2 as $k => $x) {
                    $politics[$k] += $x;
                }
                foreach ($styles2 as $k => $x) {
                    $styles[$k] += $x;
                }
                $floor = (float)$g['C']['z'];
                $elected = $all['z'] > $bar && $v2['z'] > $floor;
                $why = $elected ? 'stronger, confirmed by a second gauntlet, and it holds elections' . ($chosen !== null ? " (variant $chosen)" : '')
                    : sprintf('not confirmed: z %+.2f in its first gauntlet, %+.2f in the second (floor %.1f), %+.2f over the %d games pooled (bar %.1f)',
                        $v['z'], $v2['z'], $floor, $all['z'], $all['games'], $bar);
                $v = $all;
            }
        }
        $controls = controlsOf($g, $champ);
        if ($controls && !$g['controlSettled']) {
            // The control is part of this generation's record: it is planned beside the labels and is
            // nearly always done long before. A refused net must not be given a gauntlet meanwhile.
            if ($same !== null) {
                $pending['refused'][$g['name']] = $same;
            }
            continue;
        }
        // Generation timing: lane-seconds per stage, wall clock from the first start to the last end.
        $stage = ['label' => 0.0, 'train' => 0.0, 'gauntlet' => 0.0] + ($scr ? ['screen' => 0.0] : []) + ($controls ? ['control' => 0.0] : []);
        $first = PHP_INT_MAX;
        $last = 0;
        $hosts = [];
        $trains = $scr ? array_merge(array_column($g['variants'], 'train'), array_column($g['variants'], 'screen')) : [$g['train']];
        foreach (array_merge($g['labels'], $trains, $g['gaunts'], $g['confirms'], $controls) as $id) {
            $j = $have[$id]['job'] ?? null;
            if (!$j) {
                continue;
            }
            $secs = (float)($j['seconds'] ?? 0);
            $stage[$j['stage'] ?? 'label'] += $secs;
            $end = strtotime((string)($j['ended'] ?? 'now'));
            $first = min($first, (int)($end - $secs));
            $last = max($last, $end);
            if (!empty($j['host'])) {
                $hosts[$j['host']] = true;
            }
        }
        $labels = 0;
        foreach ($g['labels'] as $id) {
            $labels += (int)(json_decode((string)@file_get_contents(rp($dir, $id, 'summary.json')), true)['labels'] ?? 0);
        }
        $train = json_decode((string)@file_get_contents(rp($dir, $g['train'], 'net2.json')), true)['meta'] ?? [];
        $hist = $train['history'] ?? [];
        $lastEpoch = $hist ? $hist[count($hist) - 1] : [];
        // With early stopping the exported net is the best epoch's, not the last one's: report that.
        foreach (isset($train['bestEpoch']) ? $hist : [] as $row) {
            if (($row['epoch'] ?? null) === $train['bestEpoch']) {
                $lastEpoch = $row;
            }
        }
        // An unchanged net has no score: null, not 0.5, since no game was played to give it one.
        $control = [];
        if ($controls) {
            [$cs] = tally($dir, $controls, $g['G']['challenger']);
            $control = ['control' => rounded(verdict($cs)) + ['of' => $champ['name'], 'jobs' => count($controls),
                'what' => 'champion ' . $champ['name'] . ' against itself: the noise of one gauntlet']];
        }
        $row = ['name' => $g['name'], 'gi' => $gi] + ($v ? rounded($v) : ['games' => 0, 'score' => null, 'se' => null, 'z' => null])
            + ['bar' => $bar, 'elected' => $elected, 'minElections' => $minElections, 'politics' => $politics, 'why' => $why]
            + ($same !== null ? ['unchanged' => true] : []) + $rounds + $control
            // The challenger's opening character over all its games, the Known Tree's seven rules: a
            // verdict says how strong a generation is, these say how it plays.
            + ($styles ? ['styles' => styleRates($styles)] : [])
            // The variants: what each changed, its training, its screen (paired points per opening, so
            // the scalars verb can compare it with the base game for game), its endings.
            + ($scr ? ['variant' => $chosen, 'train' => $g['train'], 'screenedOut' => $screenedOut !== null,
                'variants' => array_map(fn($vn) => variantRow($dir, $g['variants'][$vn], $scr['results'][$vn] ?? null, $scr['same'][$vn] ?? null),
                    array_combine(array_keys($g['variants']), array_keys($g['variants'])))] : [])
            + ['labels' => $labels, 'device' => $train['device'] ?? null,
            'valValueMSE' => $lastEpoch['valValueMSE'] ?? null, 'valPolicyTop1' => $lastEpoch['valPolicyTop1'] ?? null,
            'laneSeconds' => array_map(fn($x) => round($x, 1), $stage), 'wallSeconds' => $last > 0 ? $last - $first : null,
            'hosts' => array_keys($hosts), 'decided' => date('c')];
        $rows[] = $row;
        file_put_contents("$state/lineage.tsv", implode("\t", [$row['name'], $row['games'], $row['score'] ?? '-', $row['se'] ?? '-', $row['z'] ?? '-',
            $row['elected'] ? 'elected' : 'not elected: ' . $row['why'], $row['politics']['elections'], $row['labels'], $row['laneSeconds']['label'], $row['laneSeconds']['train'],
            $row['laneSeconds']['gauntlet'], $row['wallSeconds'], $row['decided']]) . "\n", FILE_APPEND);
        if ($row['elected']) {
            copy(rp($dir, $g['train'], 'net2.json'), "$state/champion.json");
        }
    }
    file_put_contents("$state/generations.json", json_encode($rows, JSON_PRETTY_PRINT));
    return $rows;
}

/**
 * plan.continue = {"max": N}: when the last listed generation has been decided, the next one is
 * written into plan.json as a copy of it (g006 -> g007), until N generations are listed. So the
 * chain runs on by itself, a generation after each verdict, with nobody watching.
 */
function extendPlan(string $state, array $rows): void
{
    $decided = array_column($rows, 'name');
    $plan = json_decode((string)file_get_contents("$state/plan.json"), true);
    $max = (int)($plan['continue']['max'] ?? 0);
    $gens = $plan['generations'] ?? [];
    $last = $gens ? $gens[count($gens) - 1] : null;
    if ($max <= 0 || !$last || !in_array($last['name'], $decided, true) || count($gens) >= $max) {
        return;
    }
    $next = $last;
    $next['name'] = sprintf('g%03d', (int)substr($last['name'], 1) + 1);
    unset($next['adopted']);
    // A variant that was elected is the recipe that won: the next generation's base trains its way, and
    // the variant, now the base itself, drops out (generation() leaves out a variant equal to the base).
    // plan.adopt false keeps the base as it was.
    $row = array_column($rows, null, 'name')[$last['name']] ?? [];
    $won = $row['variant'] ?? 'base';
    if (!empty($row['elected']) && $won !== 'base' && ($plan['adopt'] ?? true) !== false && isset($row['variants'][$won]['set'])) {
        $set = (array)$row['variants'][$won]['set'];
        $next['train'] = array_replace($next['train'] ?? [], $set);
        $next['adopted'] = ['from' => $last['name'], 'variant' => $won, 'train' => $set];
    }
    $plan['generations'][] = $next;
    $tmp = "$state/plan.json.tmp";
    file_put_contents($tmp, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    rename($tmp, "$state/plan.json");
}

/**
 * plan.git = {"commit": true, "push": false, "branch": "main"}: every verdict is committed to the
 * Parliament Chess repository, docs/data/generations.json and lineage.tsv, and every elected
 * generation's net as models/gNNN.json. Only those paths are committed (git commit --only), so
 * whatever else is changed or staged in the checkout is left alone. It runs at every plan pass
 * and does nothing when nothing changed, so a commit that failed (a lock, a rebase under way) is
 * made at the next pass. Failures go to STATE/publish.log and never stop the planner.
 */
function publish(string $dir, string $state): void
{
    $plan = json_decode((string)file_get_contents("$state/plan.json"), true);
    $git = $plan['git'] ?? [];
    if (empty($git['commit'])) {
        return;
    }
    $repo = (string)realpath(getenv('PC_PUBLISH_REPO') ?: REPO);
    $rows = json_decode((string)@file_get_contents("$state/generations.json"), true) ?: [];
    if (!$rows || !is_dir("$repo/.git")) {
        return;
    }
    $want = ['docs/data/generations.json' => (string)file_get_contents("$state/generations.json"),
        'docs/data/lineage.tsv' => (string)@file_get_contents("$state/lineage.tsv")];
    foreach ($rows as $r) {
        if (!empty($r['elected']) && is_file($net = rp($dir, netOf($r), 'net2.json'))) {
            $want["models/{$r['name']}.json"] = (string)file_get_contents($net);
        }
    }
    $changed = [];
    foreach ($want as $rel => $body) {
        if (@file_get_contents("$repo/$rel") !== $body) {
            @mkdir(dirname("$repo/$rel"), 0775, true);
            file_put_contents("$repo/$rel", $body);
            $changed[] = $rel;
        }
    }
    $tracked = trim((string)shell_exec('git -C ' . escapeshellarg($repo) . ' status --porcelain -- '
        . implode(' ', array_map('escapeshellarg', array_keys($want))) . ' 2>/dev/null'));
    if (!$changed && $tracked === '') {
        return;
    }
    $last = $rows[count($rows) - 1];
    $msg = $last['z'] === null
        ? sprintf("Orrery: generation %s not elected (%s)", $last['name'], $last['why'])
        : sprintf("Orrery: generation %s %s (score %.3f, z %.2f, %d games%s, %d elections)",
            $last['name'], $last['elected'] ? 'ELECTED' : 'not elected', $last['score'], $last['z'], $last['games'],
            isset($last['confirm']) ? sprintf(', confirmed z %.2f then %.2f', $last['first']['z'], $last['confirm']['z']) : '',
            $last['politics']['elections'] ?? 0);
    $paths = implode(' ', array_map('escapeshellarg', array_keys($want)));
    $g = 'git -C ' . escapeshellarg($repo);
    $log = [];
    exec("$g add -- $paths 2>&1", $log, $rc);
    if ($rc === 0) {
        exec("$g commit -q --only -m " . escapeshellarg($msg) . " -- $paths 2>&1", $log, $rc);
    }
    if ($rc === 0 && !empty($git['push'])) {
        $branch = trim((string)shell_exec("$g rev-parse --abbrev-ref HEAD 2>/dev/null"));
        if ($branch === ($git['branch'] ?? 'main')) {
            // gh by its full path: the keeper's PATH is whatever it was started with.
            $gh = trim((string)shell_exec('command -v gh 2>/dev/null'));
            foreach (['/opt/homebrew/bin/gh', '/usr/local/bin/gh'] as $p) {
                $gh = $gh !== '' ? $gh : (is_executable($p) ? $p : '');
            }
            exec("$g -c credential.helper= -c " . escapeshellarg("credential.helper=!" . ($gh ?: 'gh') . " auth git-credential")
                . " push -q origin " . escapeshellarg($branch) . " 2>&1", $log, $rc);
        } else {
            $log[] = "not pushed: the checkout is on $branch";
        }
    }
    file_put_contents("$state/publish.log", date('c') . ($rc === 0 ? " committed: $msg" : " FAILED ($rc)") . "\n"
        . ($log ? '    ' . implode("\n    ", $log) . "\n" : ''), FILE_APPEND);
}

if ($verb === 'plan') {
    $n = (int)($argv[3] ?? 8);
    if (!is_file("$state/plan.json")) {
        echo "[]\n";
        exit(0);
    }
    $rowsNow = decide($dir, $state, $pending);
    extendPlan($state, $rowsNow);
    publish($dir, $state);
    $plan = json_decode((string)file_get_contents("$state/plan.json"), true);
    $have = jobs($dir);
    $decided = array_column(json_decode((string)@file_get_contents("$state/generations.json"), true) ?: [], 'name');
    $out = [];
    $lanes = lanes($dir);
    // Sharing a queue: keep at most throttle.queued of our lane jobs waiting at once, so the keeper's
    // low water (which counts every queued job a CPU lane could take) barely moves for the other project.
    $maxQueued = (int)($plan['throttle']['queued'] ?? PHP_INT_MAX);
    $queued = count(array_filter($have, fn($h) => $h['state'] === 'queue' && in_array($h['job']['kind'] ?? '', ['pc-label', 'pc-gauntlet'], true)));
    $room = max(0, $maxQueued - $queued);
    foreach ($plan['generations'] as $gi => $spec) {
        $g = generation($spec, $gi, $have);
        $name = $g['name'];
        if (in_array($name, $decided, true)) {
            continue;
        }
        if ($gi > 0 && !in_array($plan['generations'][$gi - 1]['name'], $decided, true)) {
            break; // a generation starts only when the one before it has been decided
        }
        $d = pinned($state, $name);
        $needs = ['label' => $g['L']['needs'], 'train' => $g['T']['needs'], 'gauntlet' => $g['G']['needs']];
        // Setup first, on every lane that can take this project's work, once per code version.
        foreach ($lanes as $lane => $caps) {
            $p = prepJob($lane, $caps, $d, $needs, ($g['L']['engine'] ?? 'php') === 'rust');
            if ($p && !empty($plan['priority'])) {
                $p['priority'] = $plan['priority']; // a lane's setup must not wait behind the work it unlocks
            }
            if ($p && !isset($have[$p['id']]) && count($out) < $n) {
                $out[] = $p;
            }
        }
        $afterHost = $lanes ? 'pc-prep2-{host}-' . $d['hash'] : null;
        $champ = championBefore($state, $gi);
        $champSend = $champ ? [['src' => rp($dir, netOf($champ), 'net2.json'), 'dst' => "pc-data/$name/champion.json"]] : [];
        $spec2 = fn(string $s) => $s === 'champion' ? ($champ ? 'medium+net2:$HOME/pc-data/' . $name . '/champion.json' : 'medium') : $s;
        // plan.priority "high" puts label and gauntlet jobs ahead of the standing work (training is always high).
        $common = fn(array $j) => job($j + array_filter(['after_host' => $afterHost, 'gen' => $name, 'replan' => true,
            'priority' => $plan['priority'] ?? null]));
        foreach ($g['labels'] as $k => $id) {
            if (isset($have[$id]) || count($out) >= $n || $room <= 0) {
                continue;
            }
            $room--;
            $L = $g['L'];
            // label.teacher "champion" (Rust labels only): the teacher searches with the champion's net, as
            // its player does (pc-label --teacher-net), where it otherwise searches with the hand evaluation.
            $netTeacher = ($L['teacher'] ?? 'hand') === 'champion' && $champ && ($L['engine'] ?? 'php') === 'rust';
            $out[] = $common(['id' => $id, 'kind' => 'pc-label', 'title' => "Parliament $name: label at depth {$L['depth']} ($id)",
                'needs' => $L['needs'], 'send' => $L['player'] === 'champion' || $netTeacher ? $champSend : [], 'stage' => 'label',
                // label.engine "rust": the Rust labeller (rust/, the same labels as label.php, checked
                // position by position by its pc-parity), built by this generation's setup job.
                'cmd' => prelude($lanes ? $d['hash'] : '') . (($L['engine'] ?? 'php') === 'rust' ? 'rust/target/release/pc-label' : 'sh bin/php bin/label.php') . ' --job ' . $id . ' --games ' . (int)$L['games'] . ' --workers ' . (int)$L['workers']
                    . ' --depth ' . (int)$L['depth'] . ' --every ' . (int)$L['every'] . ' --seed ' . (($gi + 1) * 1000 + $k + 1)
                    . ' --player "' . $spec2($L['player']) . '"' . (!empty($g['bookless']) ? ' --no-book' : '')
                    . ($netTeacher ? ' --teacher-net "$HOME/pc-data/' . $name . '/champion.json"' : '') . ' --out "$HOME/pc-out/' . $id . '"',
                'fetch' => "pc-out/$id"]);
        }
        // One train job a variant (the base's alone without variants), each from the same labels.
        foreach ($g['variants'] as $vn => $var) {
            if (!$g['labelsDone'] || isset($have[$var['train']]) || count($out) >= $n) {
                continue;
            }
            $T = $var['T'];
            // Each variant its own label folder: a lane that trains two of them must not hand the base
            // the older shards a wider window sent.
            $lab = $vn === 'base' ? "pc-data/$name/labels" : "pc-data/$name/labels-$vn";
            $send = [];
            foreach ($g['labels'] as $id) {
                $send[] = ['src' => rp($dir, $id, 'shard.jsonl.gz'), 'dst' => "$lab/$id.jsonl.gz"];
            }
            // A replay window: train.window = N also trains on the labels of the N-1 generations before,
            // so a generation can label fewer new positions (labelling is most of a generation's time).
            for ($back = 1; $back < (int)($T['window'] ?? 1) && $gi - $back >= 0; $back++) {
                $old = generation($plan['generations'][$gi - $back], $gi - $back, $have);
                foreach ($old['labels'] as $id) {
                    if (is_file(rp($dir, $id, 'shard.jsonl.gz'))) {
                        $send[] = ['src' => rp($dir, $id, 'shard.jsonl.gz'), 'dst' => "$lab/$id.jsonl.gz"];
                    }
                }
            }
            $init = '';
            if ($T['warm'] && $champ) {
                $send = array_merge($send, $champSend);
                $init = ' --init "$HOME/pc-data/' . $name . '/champion.json"';
            }
            // Cookies for non-standard moves, shrinking each generation (cookies.decay), so the bonus
            // opens the door early and the result alone decides later generations.
            $ck = $T['cookies'] ?? [];
            $scale = isset($ck['decay']) ? ((float)$ck['decay']) ** $gi : 1.0;
            $flags = '';
            if (!empty($T['reinforce'])) {
                $flags .= ' --reinforce ' . (float)$T['reinforce'];
            }
            foreach (['writ' => '--cookie-writ', 'promo' => '--cookie-promo', 'weight' => '--weight-special'] as $k => $flag) {
                if (isset($ck[$k])) {
                    $v = $k === 'weight' ? 1 + ((float)$ck[$k] - 1) * $scale : (float)$ck[$k] * $scale;
                    $flags .= ' ' . $flag . ' ' . round($v, 3);
                }
            }
            // The trainer's other settings, given only when a plan sets them (a variant, mostly).
            foreach (['clip' => '--clip', 'lr' => '--lr', 'wd' => '--wd', 'temp' => '--temp', 'beta' => '--beta'] as $k => $flag) {
                if (isset($T[$k])) {
                    $flags .= ' ' . $flag . ' ' . (float)$T[$k];
                }
            }
            foreach (['patience' => '--patience', 'seed' => '--seed'] as $k => $flag) {
                if (isset($T[$k])) {
                    $flags .= ' ' . $flag . ' ' . (int)$T[$k];
                }
            }
            $o = '"$HOME/pc-out/' . $var['train'] . '"';
            $out[] = $common(['id' => $var['train'], 'kind' => 'pc-train', 'title' => "Parliament $name: train the net" . ($vn === 'base' ? '' : " (variant $vn)"), 'needs' => $T['needs'],
                'after' => $g['labels'], 'send' => $send, 'stage' => 'train', 'priority' => 'high',
                'cmd' => prelude($lanes ? $d['hash'] : '') . 'mkdir -p ' . $o . '; "$PY" train/train_torch.py --data "$HOME/' . $lab . '/*.jsonl.gz"'
                    . ' --epochs ' . (int)$T['epochs'] . ' --h1 ' . (int)$T['h1'] . ' --h2 ' . (int)$T['h2'] . ' --batch ' . (int)$T['batch'] . $init
                    . ' --mode ' . escapeshellarg((string)$T['mode']) . ' --lam ' . (float)$T['lam'] . $flags
                    . ' --out ' . $o . '/net2.json > ' . $o . '/train.log 2>&1',
                'fetch' => "pc-out/{$var['train']}"]);
        }
        // The screens: every variant's net that moved plays pc-match against the champion, all on one
        // seed, so their games pair opening by opening, and then the known endings (pc-endgame probe;
        // the base's screen probes the champion too). The Rust engine plays the gauntlet's games about
        // seven times faster than PHP; the verdict that elects is still the PHP gauntlet's.
        foreach (array_keys($pending['screen'][$name] ?? []) as $vn) {
            $var = $g['variants'][$vn];
            $id = $var['screen'];
            if (isset($have[$id]) || count($out) >= $n || $room <= 0) {
                continue;
            }
            $room--;
            $S = $g['S'];
            $net = 'medium+net2:$HOME/pc-data/' . $name . '/net2-' . $vn . '.json';
            $vs = $spec2($g['G']['champion']);
            $sets = array_values(array_filter((array)$S['endgame'], fn($x) => is_string($x) && preg_match('/^[a-z]{3,5}$/', $x)));
            $who = $net . ($vn === 'base' && $champ ? ',' . $vs : '');
            $o = '"$HOME/pc-out/' . $id . '"';
            $out[] = $common(['id' => $id, 'kind' => 'pc-gauntlet', 'title' => "Parliament $name: screen variant $vn ($id)", 'needs' => $S['needs'], 'stage' => 'screen',
                'send' => array_merge([['src' => rp($dir, $var['train'], 'net2.json'), 'dst' => "pc-data/$name/net2-$vn.json"]], $champ ? $champSend : []),
                'cmd' => prelude($lanes ? $d['hash'] : '') . 'mkdir -p ' . $o . '; rust/target/release/pc-match --a "' . $net . '" --b "' . $vs . '" --games ' . (int)$S['games']
                    . ' --workers ' . (int)$S['workers'] . ' --seed ' . (($gi + 1) * 1000 + 801) . ' --opening-random 2 --max-plies 300 > ' . $o . '/match.json.tmp || exit 1; '
                    . 'mv ' . $o . '/match.json.tmp ' . $o . '/match.json'
                    . ($sets ? '; for s in ' . implode(' ', $sets) . '; do rust/target/release/pc-endgame probe $s --players "' . $who . '" --sample ' . (int)$S['sample']
                        . ' --workers ' . (int)$S['workers'] . ' --seed 7 > ' . $o . '/endgame-$s.json || exit 1; done' : ''),
                'fetch' => "pc-out/$id"]);
        }
        if ($g['S'] && isset($pending['chosen'][$name])) {
            $g['train'] = $g['variants'][$pending['chosen'][$name]]['train']; // the net the gauntlet plays
        }
        // One round of games against the champion: the gauntlet, its confirmation, or the control.
        // NET is the net under test as the lane will hold it; each round has its own seeds.
        $round = function (string $id, int $k, string $stage, string $net, int $seedAt, string $title) use ($g, $gi, $name, $champ, $champSend, $spec2, $common, $lanes, $d, $dir): array {
            $G = $g['G'];
            $send = $net === 'net2.json' ? [['src' => rp($dir, $g['train'], 'net2.json'), 'dst' => "pc-data/$name/net2.json"]] : [];
            return $common(['id' => $id, 'kind' => 'pc-gauntlet', 'title' => "Parliament $name: $title ($id)",
                'needs' => $G['needs'], 'stage' => $stage,
                'send' => array_merge($send, $champ && ($G['champion'] === 'champion' || $net === 'champion.json') ? $champSend : []),
                'cmd' => prelude($lanes ? $d['hash'] : '') . 'PC_NET2="$HOME/pc-data/' . $name . '/' . $net . '" sh bin/php bin/selfplay.php --job ' . $id
                    . ' --white "' . $G['challenger'] . '" --black "' . $spec2($G['champion']) . '" --games ' . (int)$G['games'] . ' --workers ' . (int)$G['workers']
                    . ' --seed ' . (($gi + 1) * 1000 + $k + $seedAt) . ' --opening-random 2 --max-plies 300 --quiet --no-book'
                    . ' --out "$HOME/pc-out/' . $id . '"',
                'fetch' => "pc-out/$id"]);
        };
        // The control rides beside the labels: it needs no new net, only the champion.
        foreach (controlsOf($g, $champ) as $k => $id) {
            if (isset($have[$id]) || count($out) >= $n || $room <= 0) {
                continue;
            }
            $room--;
            $out[] = $round($id, $k, 'control', 'champion.json', 701, "control, champion {$champ['name']} against itself");
        }
        // A gauntlet only for a net decide() has looked at and found moved; a refused net waits for its
        // control and is decided without one.
        if ($g['S'] ? isset($pending['chosen'][$name]) : ($g['trainDone'] && ($g['gauntStarted'] || isset($pending['moved'][$name])))) {
            foreach ($g['gaunts'] as $k => $id) {
                if (isset($have[$id]) || count($out) >= $n || $room <= 0) {
                    continue;
                }
                $room--;
                $out[] = $round($id, $k, 'gauntlet', 'net2.json', 501, 'challenger vs champion');
            }
        }
        if (isset($pending['confirm'][$name])) {
            $first = $pending['confirm'][$name];
            foreach ($g['confirms'] as $k => $id) {
                if (isset($have[$id]) || count($out) >= $n || $room <= 0) {
                    continue;
                }
                $room--;
                $out[] = $round($id, $k, 'gauntlet', 'net2.json', 601, sprintf('second gauntlet, to confirm z %+.2f', $first['z']));
            }
        }
        break; // one generation at a time
    }
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if ($verb === 'collect') {
    if (!is_file("$state/plan.json")) {
        exit(0);
    }
    foreach (decide($dir, $state, $pending) as $r) {
        $played = $r['z'] === null ? 'not played' : sprintf('score %.3f +- %.3f over %d games, z %.2f', $r['score'], $r['se'], $r['games'], $r['z']);
        if (isset($r['confirm'])) {
            $played .= sprintf(' (first %+.2f, second %+.2f)', $r['first']['z'], $r['confirm']['z']);
        }
        if (isset($r['control'])) {
            $played .= sprintf(' | control %.3f, z %+.2f', $r['control']['score'], $r['control']['z']);
        }
        printf("%s  %s (bar %.1f), %d election(s): %s | labels %d | lane-s label %.0f, train %.0f, gauntlet %.0f | wall %ss\n",
            $r['name'], $played, $r['bar'], $r['politics']['elections'] ?? 0,
            $r['elected'] ? 'ELECTED' : 'not elected (' . ($r['why'] ?? '') . ')', $r['labels'],
            $r['laneSeconds']['label'], $r['laneSeconds']['train'], $r['laneSeconds']['gauntlet'], $r['wallSeconds'] ?? '-');
        foreach ($r['variants'] ?? [] as $vn => $v) {
            printf("      %s%-10s %-26s %s\n", ($r['variant'] ?? '') === $vn ? '* ' : '  ', $vn, json_encode((object)($v['set'] ?? [])),
                isset($v['screen']) ? sprintf('screen %.3f (z %+.2f, %d games)%s', $v['screen']['score'], $v['screen']['z'], $v['screen']['games'],
                    implode('', array_map(fn($k, $e) => sprintf(', %s mates %.0f%%', $k, 100 * ($e['net']['mates'] ?? 0)), array_keys($v['endgame'] ?? []), $v['endgame'] ?? [])))
                : ($v['unchanged'] ?? 'no screen'));
        }
    }
    foreach ($pending['confirm'] as $name => $v) {
        printf("%s  over the bar at z %.2f in its first gauntlet: its second is under way\n", $name, $v['z']);
    }
    exit(0);
}

/*
 * styles [--write]: the challenger's style rates for every decided generation, from its gauntlet's own
 * recordings, as a table. --write adds them to the rows that have none (decided before 26 November); no
 * other field of a row is touched, and a row whose games no longer add up to its count is left as it is.
 */
if ($verb === 'styles') {
    $write = in_array('--write', $argv, true);
    $plan = json_decode((string)file_get_contents("$state/plan.json"), true);
    $have = jobs($dir);
    $rows = json_decode((string)file_get_contents("$state/generations.json"), true) ?: [];
    $specs = $plan['generations'] ?? [];
    $added = 0;
    printf("%-5s %5s  %s\n", 'gen', 'games', implode(' ', array_map(fn($k) => sprintf('%8s', $k), STYLES)));
    foreach ($rows as $i => $r) {
        if (!isset($specs[$r['gi']]) || $specs[$r['gi']]['name'] !== $r['name'] || !$r['games']) {
            continue;
        }
        $g = generation($specs[$r['gi']], $r['gi'], $have);
        [, , $c] = tally($dir, array_merge($g['gaunts'], isset($r['confirm']) ? $g['confirms'] : []), $g['G']['challenger']);
        $rates = styleRates($c);
        printf("%-5s %5d  %s%s\n", $r['name'], $rates['games'], implode(' ', array_map(fn($k) => sprintf('%7.1f%%', 100 * $rates[$k]), STYLES)),
            $rates['games'] === $r['games'] ? '' : "   (the row says {$r['games']} games: left alone)");
        if ($write && !isset($r['styles']) && $rates['games'] === $r['games']) {
            $rows[$i]['styles'] = $rates;
            $added++;
        }
    }
    if ($write && $added) {
        file_put_contents("$state/generations.json.tmp", json_encode($rows, JSON_PRETTY_PRINT));
        rename("$state/generations.json.tmp", "$state/generations.json");
    }
    echo $write ? "styles added to $added row(s)\n" : "(read only: --write adds them to the rows that have none)\n";
    exit(0);
}

/*
 * scalars [--json]: which settings help. Every generation with variants screened each of them on the
 * base's seeds, so a variant and the base played the same openings against the same champion: the
 * difference, opening by opening, is the setting's effect with the openings' luck taken out. Pooled over
 * every generation that carried the variant, it says to adjust the base (z over 2), to leave it (z under
 * -2), or how many more openings would settle it. The endings say where: each one's mating rate against
 * the base's.
 */
if ($verb === 'scalars') {
    $rows = json_decode((string)@file_get_contents("$state/generations.json"), true) ?: [];
    $by = [];
    foreach ($rows as $r) {
        $base = $r['variants']['base'] ?? null;
        if (!$base || empty($base['pairs'])) {
            continue;
        }
        foreach ($r['variants'] as $vn => $v) {
            if ($vn === 'base' || empty($v['pairs']) || count($v['pairs']) !== count($base['pairs'])) {
                continue;
            }
            $key = $vn . ' ' . json_encode((object)($v['set'] ?? []));
            $by[$key] ??= ['variant' => $vn, 'set' => (object)($v['set'] ?? []), 'generations' => [], 'diffs' => [], 'chosen' => 0, 'elected' => 0, 'endgame' => []];
            $by[$key]['generations'][] = $r['name'];
            foreach ($v['pairs'] as $i => $p) {
                $by[$key]['diffs'][] = ($p - $base['pairs'][$i]) / 4; // per game: a pair's points are 0..2, kept doubled
            }
            $by[$key]['chosen'] += (int)(($r['variant'] ?? '') === $vn);
            $by[$key]['elected'] += (int)(($r['variant'] ?? '') === $vn && !empty($r['elected']));
            foreach ($v['endgame'] ?? [] as $set => $e) {
                if (isset($e['net']['mates'], $base['endgame'][$set]['net']['mates'])) {
                    $by[$key]['endgame'][$set][] = $e['net']['mates'] - $base['endgame'][$set]['net']['mates'];
                }
            }
        }
    }
    $out = [];
    foreach ($by as $b) {
        $n = count($b['diffs']);
        $mean = $n ? array_sum($b['diffs']) / $n : 0.0;
        $sd = $n > 1 ? sqrt(array_sum(array_map(fn($x) => ($x - $mean) ** 2, $b['diffs'])) / ($n - 1)) : 0.0;
        $se = $n ? $sd / sqrt($n) : 0.0;
        $z = $se > 0 ? $mean / $se : 0.0;
        // Openings still needed for |mean| to stand two standard errors clear, at this spread.
        $need = $mean != 0.0 && $sd > 0 ? max(0, (int)ceil((2 * $sd / abs($mean)) ** 2) - $n) : null;
        $say = $z > 2 ? 'helps: adjust the base to it' : ($z < -2 ? 'hurts: leave the base as it is'
            : ($need === null ? 'no difference seen' : "not settled: about $need more openings"));
        $out[] = ['variant' => $b['variant'], 'set' => $b['set'], 'generations' => count($b['generations']), 'openings' => $n,
            'diff' => round($mean, 4), 'se' => round($se, 4), 'z' => round($z, 2), 'chosen' => $b['chosen'], 'elected' => $b['elected'],
            'endgame' => array_map(fn($xs) => round(array_sum($xs) / count($xs), 3), $b['endgame']), 'verdict' => $say];
    }
    if (in_array('--json', $argv, true)) {
        echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
    if (!$out) {
        echo "no generation has screened variants yet\n";
        exit(0);
    }
    printf("%-10s %-28s %5s %8s %8s %6s %7s  %-26s %s\n", 'variant', 'changes', 'gens', 'openings', 'v base', 'z', 'chosen', 'endings (mates v base)', 'verdict');
    foreach ($out as $o) {
        $eg = implode(' ', array_map(fn($k, $x) => sprintf('%s %+.0f%%', $k, 100 * $x), array_keys($o['endgame']), $o['endgame']));
        printf("%-10s %-28s %5d %8d %+8.3f %+6.2f %3d/%-3d  %-26s %s\n", $o['variant'], json_encode($o['set']), $o['generations'], $o['openings'],
            $o['diff'], $o['z'], $o['chosen'], $o['generations'], $eg, $o['verdict']);
    }
    exit(0);
}

if ($verb === 'sync' || $verb === 'chores') {
    exit(0);
}
fwrite(STDERR, "orrery-gen: '$verb' is not a verb of this planner\n");
exit(2);
