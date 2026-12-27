//! pc-match: two players, many games, the score: the gauntlet of bin/selfplay.php in the Rust engine.
//!
//!   pc-match --a SPEC --b SPEC [--games 200] [--workers N] [--seed 1] [--opening-random 2] [--max-plies 300]
//!
//! Games are played in pairs: one opening (the first --opening-random plies drawn at random from the
//! pair's seed), A with White, then A with Black. A pair cancels the opening's luck, so two nets matched
//! against one champion on the same seeds can be compared game by game. A game reaching --max-plies is a
//! draw, as in selfplay.php. Prints JSON: A's score, its standard error, z against an even match, the
//! results, the terminations and, per pair, A's points (0, 0.5, 1, 1.5 or 2) for paired comparisons.
//!
//! WHY (Paul, 26 December 2026: "a series of gauntlets to rapidly train the generations"). A fleet
//! gauntlet is 25 jobs of PHP; this is the same games in the engine the labeller uses (rust/, checked
//! against PHP move by move by pc-parity), fast enough to screen several nets on one machine.

use parliament::game::{player, Game, Status};
use parliament::rng::Rng;
use std::collections::BTreeMap;
use std::time::Instant;

struct Opts {
    a: String,
    b: String,
    games: usize,
    workers: usize,
    seed: u64,
    random_plies: usize,
    max_plies: usize,
}

fn opts() -> Result<Opts, String> {
    let mut o = Opts { a: String::new(), b: String::new(), games: 200, workers: 0, seed: 1, random_plies: 2, max_plies: 300 };
    let a: Vec<String> = std::env::args().skip(1).collect();
    let mut i = 0;
    while i < a.len() {
        let v = a.get(i + 1).cloned().ok_or(format!("{} needs a value", a[i]))?;
        let n = || v.parse::<u64>().map_err(|_| format!("{}: not a number: {v}", a[i]));
        match a[i].as_str() {
            "--a" => o.a = v.clone(),
            "--b" => o.b = v.clone(),
            "--games" => o.games = n()? as usize,
            "--workers" => o.workers = n()? as usize,
            "--seed" => o.seed = n()?,
            "--opening-random" => o.random_plies = n()? as usize,
            "--max-plies" => o.max_plies = n()? as usize,
            x => return Err(format!("unknown option {x}")),
        }
        i += 2;
    }
    if o.a.is_empty() || o.b.is_empty() {
        return Err("usage: pc-match --a SPEC --b SPEC [--games N] [--workers N] [--seed S]".into());
    }
    if o.workers == 0 {
        o.workers = std::thread::available_parallelism().map(|n| n.get()).unwrap_or(1);
    }
    o.games += o.games % 2; // whole pairs
    Ok(o)
}

/// One game from one opening: A's points and how it ended.
fn game(o: &Opts, pair: u64, a_white: bool) -> Result<(f64, &'static str, usize), String> {
    let gs = o.seed * 100_000 + pair;
    let mut rng = Rng::new(gs);
    let (ws, bs) = if a_white { (&o.a, &o.b) } else { (&o.b, &o.a) };
    let mut white = player(ws, gs)?;
    let mut black = player(bs, gs + 1)?;
    let mut g = Game::new();
    for _ in 0..o.random_plies {
        if g.status != Status::Playing {
            break;
        }
        let legal = g.pos.legal_moves();
        g.play(legal[rng.int(0, legal.len() - 1)]);
    }
    while g.status == Status::Playing && g.plies < o.max_plies {
        let mover = if g.pos.side == 1 { &mut white } else { &mut black };
        let c = mover.choose(&g);
        if c.mv == 0 {
            break;
        }
        g.play(c.mv);
    }
    let a_side: i8 = if a_white { 1 } else { -1 };
    let (pts, why) = match (g.status, g.winner) {
        (Status::Playing, _) => (0.5, "ply limit"),
        (_, None) => (0.5, g.termination),
        (_, Some(w)) => (if w == a_side { 1.0 } else { 0.0 }, g.termination),
    };
    Ok((pts, why, g.plies))
}

fn main() {
    let o = match opts() {
        Ok(o) => o,
        Err(e) => {
            eprintln!("pc-match: {e}");
            std::process::exit(2);
        }
    };
    let t0 = Instant::now();
    let pairs = (o.games / 2) as u64;
    let next = std::sync::atomic::AtomicU64::new(0);
    let done: Vec<Result<Vec<(u64, f64, f64, &'static str, &'static str, usize)>, String>> = std::thread::scope(|s| {
        let hs: Vec<_> = (0..o.workers)
            .map(|_| {
                s.spawn(|| {
                    let mut out = Vec::new();
                    loop {
                        let k = next.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
                        if k >= pairs {
                            break;
                        }
                        let (w, wy, wp) = game(&o, k, true)?;
                        let (b, by, bp) = game(&o, k, false)?;
                        out.push((k, w, b, wy, by, wp + bp));
                    }
                    Ok(out)
                })
            })
            .collect();
        hs.into_iter().map(|h| h.join().unwrap_or_else(|_| Err("worker panicked".into()))).collect()
    });
    let mut rows = Vec::new();
    for d in done {
        match d {
            Ok(v) => rows.extend(v),
            Err(e) => {
                eprintln!("pc-match: {e}");
                std::process::exit(1);
            }
        }
    }
    rows.sort_by_key(|r| r.0);
    let scores: Vec<f64> = rows.iter().flat_map(|r| [r.1, r.2]).collect();
    let n = scores.len() as f64;
    let mean = scores.iter().sum::<f64>() / n.max(1.0);
    let sd = if n > 1.0 { (scores.iter().map(|x| (x - mean).powi(2)).sum::<f64>() / (n - 1.0)).sqrt() } else { 0.5 };
    let se = sd / n.max(1.0).sqrt();
    let z = if se > 0.0 { (mean - 0.5) / se } else { 0.0 };
    let (mut w, mut d, mut l) = (0, 0, 0);
    let mut ends: BTreeMap<&str, usize> = BTreeMap::new();
    for r in &rows {
        for (p, why) in [(r.1, r.3), (r.2, r.4)] {
            if p == 1.0 {
                w += 1
            } else if p == 0.0 {
                l += 1
            } else {
                d += 1
            }
            *ends.entry(why).or_insert(0) += 1;
        }
    }
    let plies: usize = rows.iter().map(|r| r.5).sum();
    let ends_js: Vec<String> = ends.iter().map(|(k, v)| format!("\"{k}\": {v}")).collect();
    let pairs_js: Vec<String> = rows.iter().map(|r| format!("{}", r.1 + r.2)).collect();
    println!(
        "{{\"a\": \"{}\", \"b\": \"{}\", \"seed\": {}, \"games\": {}, \"score\": {:.4}, \"se\": {:.4}, \"z\": {:.2}, \"wins\": {w}, \"draws\": {d}, \"losses\": {l}, \"plies\": {:.1}, \"ends\": {{{}}}, \"seconds\": {:.1}, \"pairs\": [{}]}}",
        o.a,
        o.b,
        o.seed,
        scores.len(),
        mean,
        se,
        z,
        plies as f64 / n.max(1.0),
        ends_js.join(", "),
        t0.elapsed().as_secs_f64(),
        pairs_js.join(",")
    );
}
