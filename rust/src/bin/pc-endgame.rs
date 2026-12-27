//! pc-endgame: the endings whose best play is known exactly, solved under Parliament Chess's own rules,
//! and the players measured against them.
//!
//!   pc-endgame solve SET [--writs W] [--elections on|off]
//!       every position of SET (kqk, krk, kpk, kbnk, kbbk), the attacker White with W Writs (default 1)
//!       and Black a lone King; the distance to mate of each, and what the Writ changes against plain
//!       chess. Prints a JSON summary.
//!   pc-endgame probe SET --players P1,P2,... [--writs W] [--sample N] [--seed S] [--plies 120] [--workers N]
//!       each player as the attacker: on N winning positions (White to move) the share of its moves that
//!       are best (keep the win at the shortest distance), that keep the win, and that throw it away; then
//!       N games from those positions against a perfect defender: mates, the plies taken against the
//!       shortest, and the draws (repetition, stalemate, the ply limit). Prints JSON, one row a player.
//!
//! WHY (Paul, 26 December 2026: "Can we have it compare and contrast to different board configurations.
//! Different end game states where we know the best way to checkmate."). The gauntlet measures a net
//! against its champion, which says whether it is stronger but not where; here the answer is known for
//! every position, so a generation's play in each ending can be marked move by move.
//!
//! THE RULES ARE THE ENGINE'S. Moves, Writs and counts come from Position::legal_moves and apply, so the
//! solution is Parliament Chess's, not chess's with a note. A lone King has no Candidate and files no
//! Writ; the attacker's only Candidate is its one piece, and with nobody left to vote the count is a
//! Defeat, so a Writ is a pass: a tempo, once each Term, as long as Writs last. That is the one place
//! these endings can differ from chess (zugzwang), and `solve` says where they do. `--elections off`
//! is plain chess.
//!
//! What is left out: the fifty-move rule (the distances are pure, as tablebases give them) and the
//! threefold rule inside the solve (a repeated position is never shorter to mate). Distances are in
//! plies; "mate in n" is (plies + 1) / 2 moves.

use parliament::game::player;
use parliament::position::{Position, F_WRIT, TERM};
use std::collections::HashMap;

const FULL: i32 = 40;

/// The position as the solve keeps it: the Term counters made relative (a Writ can be filed when TERM
/// turns have passed, however many more), the fifty-move counter cleared.
fn canon(p: &mut Position) {
    for i in 0..2 {
        let since = (p.full - p.last_count[i]).min(TERM);
        p.last_count[i] = FULL - since;
    }
    p.full = FULL;
    p.half = 0;
}

/// A key for the canonical position: pieces with their ledger flags, side, Writs, pending counts, Term.
fn key(p: &Position) -> u64 {
    let mut h: u64 = 0xcbf29ce484222325;
    let mut eat = |x: u64| {
        h ^= x;
        h = h.wrapping_mul(0x100000001b3);
    };
    for sq in 0..64 {
        let v = p.b[sq];
        if v != 0 {
            let id = p.id[sq] as usize;
            eat(sq as u64 | ((v as u8 as u64) << 8) | ((p.lf[id] as u64) << 16) | ((p.born[id] as u64) << 24));
        }
    }
    eat(p.side as u8 as u64);
    eat(p.writs[0] as u64 | ((p.writs[1] as u64) << 8));
    eat((p.pending[0] != 0) as u64 | (((p.pending[1] != 0) as u64) << 1));
    eat((FULL - p.last_count[0]) as u64 | (((FULL - p.last_count[1]) as u64) << 8));
    eat(p.elections as u64);
    eat(p.ep as u64);
    h
}

fn pieces(set: &str) -> Result<Vec<char>, String> {
    Ok(match set {
        "kqk" => vec!['Q'],
        "krk" => vec!['R'],
        "kpk" => vec!['P'],
        "kbnk" => vec!['B', 'N'],
        "kbbk" => vec!['B', 'B'],
        _ => return Err(format!("unknown set {set}: kqk, krk, kpk, kbnk or kbbk")),
    })
}

/// Every legal start of SET: White King and pieces, Black King, either side to move.
fn starts(set: &str, writs: i32, elections: bool) -> Result<Vec<Position>, String> {
    let extra = pieces(set)?;
    let mut out = Vec::new();
    let mut place: Vec<usize> = vec![0; extra.len()];
    let n = extra.len();
    for wk in 0..64usize {
        for bk in 0..64usize {
            if wk == bk || cheb(wk, bk) <= 1 {
                continue;
            }
            // Every placement of the extra pieces on distinct free squares (two bishops: one on each colour).
            let total = 64usize.pow(n as u32);
            for code in 0..total {
                let mut c = code;
                for k in 0..n {
                    place[k] = c % 64;
                    c /= 64;
                }
                if place.iter().any(|&s| s == wk || s == bk) || (n == 2 && place[0] == place[1]) {
                    continue;
                }
                if n == 2 && extra[0] == extra[1] && !(colour(place[0]) == 0 && colour(place[1]) == 1) {
                    continue;
                }
                if extra.iter().zip(&place).any(|(&t, &s)| t == 'P' && (s < 8 || s >= 56)) {
                    continue;
                }
                for side in ["w", "b"] {
                    let mut board = ['.'; 64];
                    board[wk] = 'K';
                    board[bk] = 'k';
                    for (k, &s) in place.iter().enumerate() {
                        board[s] = extra[k];
                    }
                    let fen = format!("{} {} - - 0 {}", fen_board(&board), side, FULL);
                    let mut p = Position::from_fen(&fen)?;
                    p.elections = elections;
                    p.writs = [writs, 0];
                    p.last_count = [-100, -100];
                    // The side not to move may not be in check.
                    if p.in_check_of(-p.side) {
                        continue;
                    }
                    canon(&mut p);
                    out.push(p);
                }
            }
        }
    }
    Ok(out)
}

fn colour(sq: usize) -> usize {
    ((sq & 7) + (sq >> 3)) & 1
}

fn cheb(a: usize, b: usize) -> i32 {
    ((a & 7) as i32 - (b & 7) as i32).abs().max(((a >> 3) as i32 - (b >> 3) as i32).abs())
}

fn fen_board(b: &[char; 64]) -> String {
    let mut s = String::new();
    for r in (0..8).rev() {
        let mut empty = 0;
        for f in 0..8 {
            let c = b[r * 8 + f];
            if c == '.' {
                empty += 1;
            } else {
                if empty > 0 {
                    s.push_str(&empty.to_string());
                    empty = 0;
                }
                s.push(c);
            }
        }
        if empty > 0 {
            s.push_str(&empty.to_string());
        }
        if r > 0 {
            s.push('/');
        }
    }
    s
}

/// The solved graph: every position reachable from the starts, its children, and its value for the side
/// to move: Some(n) with n odd, mates in n plies; n even, is mated in n plies (0: mated now); None, a draw.
struct Solved {
    index: HashMap<u64, u32>,
    children: Vec<Vec<(u32, u32)>>,
    val: Vec<Option<i32>>,
}

fn solve(roots: &[Position]) -> Solved {
    let mut index: HashMap<u64, u32> = HashMap::new();
    let mut children: Vec<Vec<(u32, u32)>> = Vec::new();
    let mut terminal: Vec<i8> = Vec::new(); // 0 playing, 1 mated, 2 drawn
    let mut stack: Vec<(u32, Position)> = Vec::new();
    for p in roots {
        let k = key(p);
        if !index.contains_key(&k) {
            let i = children.len() as u32;
            index.insert(k, i);
            children.push(Vec::new());
            terminal.push(0);
            stack.push((i, p.clone()));
        }
    }
    while let Some((i, p)) = stack.pop() {
        let moves = p.legal_moves();
        if moves.is_empty() {
            terminal[i as usize] = if p.in_check() { 1 } else { 2 };
            continue;
        }
        if p.insufficient() {
            terminal[i as usize] = 2;
            continue;
        }
        let mut kids = Vec::with_capacity(moves.len());
        for m in moves {
            let mut c = p.after(m);
            canon(&mut c);
            let k = key(&c);
            let j = match index.get(&k) {
                Some(&j) => j,
                None => {
                    let j = children.len() as u32;
                    index.insert(k, j);
                    children.push(Vec::new());
                    terminal.push(0);
                    stack.push((j, c));
                    j
                }
            };
            kids.push((j, m));
        }
        children[i as usize] = kids;
    }
    // Retrograde by passes: ply n marks the wins whose best child is mated in n-1, and the losses all of
    // whose children win in at most n-1.
    let n = children.len();
    let mut val: Vec<Option<i32>> = (0..n).map(|i| if terminal[i] == 1 { Some(0) } else { None }).collect();
    let mut ply = 1;
    let mut quiet = 0;
    while quiet < 2 {
        let mut marked = Vec::new();
        for i in 0..n {
            if val[i].is_some() || terminal[i] != 0 {
                continue;
            }
            let kids = &children[i];
            if ply % 2 == 1 {
                if kids.iter().any(|&(j, _)| val[j as usize] == Some(ply - 1)) {
                    marked.push(i);
                }
            } else if kids.iter().all(|&(j, _)| matches!(val[j as usize], Some(v) if v % 2 == 1 && v < ply)) {
                marked.push(i);
            }
        }
        quiet = if marked.is_empty() { quiet + 1 } else { 0 };
        for i in marked {
            val[i] = Some(ply);
        }
        ply += 1;
    }
    Solved { index, children, val }
}

fn summary(set: &str, writs: i32, elections: bool, roots: &[Position], s: &Solved) -> String {
    let (mut win, mut draw, mut lost, mut longest, mut longest_fen) = (0, 0, 0, 0, String::new());
    for p in roots.iter().filter(|p| p.side == 1) {
        match s.val[s.index[&key(p)] as usize] {
            Some(v) if v % 2 == 1 => {
                win += 1;
                if v > longest {
                    longest = v;
                    longest_fen = p.to_fen();
                }
            }
            Some(_) => lost += 1,
            None => draw += 1,
        }
    }
    format!(
        "{{\"set\": \"{set}\", \"writs\": {writs}, \"elections\": {elections}, \"positions\": {}, \"white_to_move\": {}, \"win\": {win}, \"draw\": {draw}, \"lost\": {lost}, \"longest_plies\": {longest}, \"longest_mate_in\": {}, \"longest_fen\": \"{longest_fen}\"}}",
        s.val.len(),
        win + draw + lost,
        (longest + 1) / 2
    )
}

/// Where the Writ changes the answer: White-to-move starts whose value differs from plain chess's.
fn compare(roots_p: &[Position], sp: &Solved, roots_c: &[Position], sc: &Solved) -> String {
    let chess: HashMap<String, Option<i32>> =
        roots_c.iter().filter(|p| p.side == 1).map(|p| (board_of(p), sc.val[sc.index[&key(p)] as usize])).collect();
    let (mut won, mut faster, mut slower, mut shown) = (0, 0, 0, Vec::new());
    for p in roots_p.iter().filter(|p| p.side == 1) {
        let a = sp.val[sp.index[&key(p)] as usize];
        let Some(&b) = chess.get(&board_of(p)) else { continue };
        if a == b {
            continue;
        }
        match (a, b) {
            (Some(x), None) if x % 2 == 1 => won += 1,
            (Some(x), Some(y)) if x < y => faster += 1,
            _ => slower += 1,
        }
        if shown.len() < 8 {
            shown.push(format!("{{\"fen\": \"{}\", \"parliament\": {}, \"chess\": {}}}", p.to_fen(), js(a), js(b)));
        }
    }
    format!("{{\"won_only_with_the_writ\": {won}, \"faster\": {faster}, \"other\": {slower}, \"examples\": [{}]}}", shown.join(", "))
}

fn board_of(p: &Position) -> String {
    p.to_fen().split_whitespace().take(2).collect::<Vec<_>>().join(" ")
}

fn js(v: Option<i32>) -> String {
    v.map(|x| x.to_string()).unwrap_or("null".into())
}

/// The defender's best reply: a draw if it has one, else the longest loss.
fn defend(s: &Solved, i: u32) -> Option<u32> {
    let kids = &s.children[i as usize];
    if let Some(&(j, m)) = kids.iter().find(|&&(j, _)| s.val[j as usize].is_none()) {
        let _ = j;
        return Some(m);
    }
    kids.iter().max_by_key(|&&(j, _)| s.val[j as usize].unwrap_or(0)).map(|&(_, m)| m)
}

/// One player's marks on some positions: best, keeps, throws, mates, extra plies, not mated, Writs filed.
#[derive(Default, Clone, Copy)]
struct Marks {
    best: usize,
    keep: usize,
    lose: usize,
    mates: usize,
    over: i64,
    draws: usize,
    writs: usize,
}

fn mark(s: &Solved, spec: &str, seed: u64, picks: &[&Position], max_plies: i32) -> Result<Marks, String> {
    let mut pl = player(spec, seed)?;
    let mut k = Marks::default();
    for p in picks {
        let i = s.index[&key(p)];
        let v = s.val[i as usize].unwrap();
        let ch = pl.choose_from(p, &HashMap::new());
        let j = s.children[i as usize].iter().find(|&&(_, m)| m == ch.mv).map(|&(j, _)| j);
        match j.and_then(|j| s.val[j as usize]) {
            Some(w) if w % 2 == 0 && w == v - 1 => k.best += 1,
            Some(w) if w % 2 == 0 => k.keep += 1,
            _ => k.lose += 1,
        }
    }
    // Games against a perfect defender.
    for p in picks {
        let start = s.val[s.index[&key(p)] as usize].unwrap();
        let mut pos = (*p).clone();
        let mut seen: HashMap<i64, i32> = HashMap::new();
        let mut plies = 0;
        let mut done = false;
        while plies < max_plies {
            let i = s.index[&key(&pos)];
            if s.val[i as usize] == Some(0) {
                k.mates += 1;
                k.over += (plies - start) as i64;
                done = true;
                break;
            }
            if s.children[i as usize].is_empty() {
                break;
            }
            let m = if pos.side == 1 {
                let m = pl.choose_from(&pos, &seen).mv;
                if m >> 16 & F_WRIT != 0 {
                    k.writs += 1;
                }
                m
            } else {
                match defend(s, i) {
                    Some(m) => m,
                    None => break,
                }
            };
            pos = pos.after(m);
            canon(&mut pos);
            plies += 1;
            let n = seen.entry(pos.hash()).or_insert(0);
            *n += 1;
            if *n >= 3 {
                break;
            }
        }
        if !done {
            k.draws += 1;
        }
    }
    Ok(k)
}

fn probe(set: &str, writs: i32, players: &[String], sample: usize, seed: u64, max_plies: i32, workers: usize) -> Result<(), String> {
    let roots = starts(set, writs, true)?;
    let s = solve(&roots);
    // The sample: winning White-to-move starts, spread by a fixed stride from the seed.
    let wins: Vec<&Position> = roots.iter().filter(|p| p.side == 1 && matches!(s.val[s.index[&key(p)] as usize], Some(v) if v % 2 == 1)).collect();
    let step = (wins.len() / sample.max(1)).max(1);
    let picks: Vec<&Position> = (0..sample.min(wins.len())).map(|k| wins[(seed as usize + k * step) % wins.len()]).collect();
    // Workers take fixed slices of the sample, each with its own player, so a run is the same for the
    // same --workers whatever the machine.
    let w = workers.max(1).min(picks.len().max(1));
    let size = ((picks.len() + w - 1) / w).max(1);
    let mut rows = Vec::new();
    for spec in players {
        let parts: Vec<Result<Marks, String>> = std::thread::scope(|sc| {
            let hs: Vec<_> = picks.chunks(size).map(|c| sc.spawn(|| mark(&s, spec, seed, c, max_plies))).collect();
            hs.into_iter().map(|h| h.join().unwrap_or_else(|_| Err("worker panicked".into()))).collect()
        });
        let mut t = Marks::default();
        for p in parts {
            let p = p?;
            t.best += p.best;
            t.keep += p.keep;
            t.lose += p.lose;
            t.mates += p.mates;
            t.over += p.over;
            t.draws += p.draws;
            t.writs += p.writs;
        }
        let n = picks.len().max(1) as f64;
        rows.push(format!(
            "{{\"player\": \"{spec}\", \"positions\": {}, \"best\": {:.3}, \"keeps_win\": {:.3}, \"throws_win\": {:.3}, \"mates\": {:.3}, \"extra_plies\": {:.2}, \"not_mated\": {:.3}, \"writs_filed\": {}}}",
            picks.len(),
            t.best as f64 / n,
            t.keep as f64 / n,
            t.lose as f64 / n,
            t.mates as f64 / n,
            if t.mates > 0 { t.over as f64 / t.mates as f64 } else { 0.0 },
            t.draws as f64 / n,
            t.writs
        ));
    }
    println!("{{\"set\": \"{set}\", \"writs\": {writs}, \"sample\": {}, \"rows\": [\n  {}\n]}}", picks.len(), rows.join(",\n  "));
    Ok(())
}

fn arg<'a>(a: &'a [String], k: &str) -> Option<&'a str> {
    a.iter().position(|x| x == k).and_then(|i| a.get(i + 1)).map(|s| s.as_str())
}

fn main() {
    let a: Vec<String> = std::env::args().skip(1).collect();
    let verb = a.first().map(|s| s.as_str()).unwrap_or("");
    let set = a.get(1).cloned().unwrap_or_default();
    let writs: i32 = arg(&a, "--writs").and_then(|x| x.parse().ok()).unwrap_or(1);
    let r = match verb {
        "solve" => (|| {
            let elections = arg(&a, "--elections") != Some("off");
            let roots = starts(&set, writs, elections)?;
            let s = solve(&roots);
            let mut out = summary(&set, writs, elections, &roots, &s);
            if elections {
                let rc = starts(&set, writs, false)?;
                let sc = solve(&rc);
                out = format!(
                    "{{\"parliament\": {}, \"chess\": {}, \"differences\": {}}}",
                    out,
                    summary(&set, writs, false, &rc, &sc),
                    compare(&roots, &s, &rc, &sc)
                );
            }
            println!("{out}");
            Ok(())
        })(),
        "probe" => {
            let players: Vec<String> = arg(&a, "--players").unwrap_or("medium").split(',').map(|s| s.to_string()).collect();
            let sample = arg(&a, "--sample").and_then(|x| x.parse().ok()).unwrap_or(200);
            let seed = arg(&a, "--seed").and_then(|x| x.parse().ok()).unwrap_or(1);
            let plies = arg(&a, "--plies").and_then(|x| x.parse().ok()).unwrap_or(120);
            let workers = match arg(&a, "--workers").and_then(|x| x.parse().ok()).unwrap_or(1) {
                0 => std::thread::available_parallelism().map(|n| n.get()).unwrap_or(1),
                n => n,
            };
            probe(&set, writs, &players, sample, seed, plies, workers)
        }
        _ => Err("usage: pc-endgame solve SET [--writs W] [--elections on|off] | probe SET --players P,... [--sample N]".into()),
    };
    if let Err(e) = r {
        eprintln!("pc-endgame: {e}");
        std::process::exit(2);
    }
}
