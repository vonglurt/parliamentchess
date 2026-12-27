#!/usr/bin/env python3
"""Where a net helps and where it hurts: its corrections marked against the teacher, board type by board type.

    python train/boards.py --data 'LABELS/*.jsonl.gz' --nets g005=models/g005.json,g059=PATH [--json OUT]

Every labelled position carries the hand evaluation (h), the teacher's score (s, a search four plies
deeper) and the teacher's score for every legal move (p). A residual net adds a correction to h; here
each net's correction is computed for every position and marked four ways, against the hand evaluation
alone ("hand", a correction of zero):

    value error   mean of (correction - target)^2, target = clip((s - h) / 400, +-2), the trainer's own
    right side    share of positions where h + 400 x correction lands on the teacher's side of zero
    best move     share where the policy head's top move is the teacher's best (hand: no policy, blank)
    size          mean |400 x correction|, centipawns

The positions are sorted into board types by what the Sensors v2 inputs say (piece-squares 0..767, the
election block 1181..1192) and by ply: the opening (ply < 20), the middlegame, the late middlegame, the
endgame, pawn endings, mating endings (one side a bare King, the other with a Queen or Rook), and the
election positions (a Writ can be filed now, and filing could crown). Use labels no net was trained on:
a generation's newest shards, labelled after the nets were made.

WHY (Paul, 26 December 2026: "Can we have it compare and contrast to different board configurations.").
"""
import argparse
import glob
import gzip
import json
import math
import sys

import torch

VAL = [0, 100, 320, 330, 500, 900, 0]  # by piece type 1..6: P N B R Q K
EL_FILE, POLL_CORONATION, POLL_CONTESTED = 1181, 1187, 1188


def kinds(r):
    """The board types a position belongs to (one or more)."""
    count = [[0] * 7 for _ in range(2)]  # [us, them][piece type]
    for f in r["f"]:
        if f < 768:
            count[f // 384][(f % 384) // 64 + 1] += 1
    npm = sum(VAL[t] * (count[0][t] + count[1][t]) for t in (2, 3, 4, 5))
    phase = min(1.0, npm / 6200)
    fs = set(r["f"])
    out = []
    if r.get("ply", 99) < 20:
        out.append("opening")
    elif phase >= 0.5:
        out.append("middlegame")
    elif phase >= 0.2:
        out.append("late middlegame")
    else:
        out.append("endgame")
    pieces = [sum(count[c][t] for t in (2, 3, 4, 5)) for c in (0, 1)]
    if pieces == [0, 0]:
        out.append("pawn ending")
    for a, b in ((0, 1), (1, 0)):
        bare = sum(count[b][t] for t in (1, 2, 3, 4, 5)) == 0
        if bare and (count[a][5] or count[a][4]):
            out.append("mating ending")
    if EL_FILE in fs and (POLL_CORONATION in fs or POLL_CONTESTED in fs):
        out.append("election: a Writ could crown")
    out.append("all")
    return out


def load_net(path):
    a = json.load(open(path))
    t = lambda k: torch.tensor(a[k], dtype=torch.float32)
    net = {"emb": t("emb"), "b1": t("b1"), "w2": t("w2"), "b2": t("b2"), "wv": t("wv"), "bv": float(a["bv"]),
           "from": t("from"), "to": t("to"), "writ": t("writ"), "mbias": t("mbias"), "clip": float(a.get("clip", 2.0))}
    idx = torch.arange(4096)
    net["moves"] = torch.cat([net["from"][idx // 64] + net["to"][idx % 64], net["writ"]], 0)  # 4160 x h2
    return net


def run(net, recs, batch=4096):
    """Each position's correction (clipped as the players clip it) and the policy's top move index."""
    corr, top = [], []
    bag = torch.nn.EmbeddingBag.from_pretrained(net["emb"], mode="sum")
    for i in range(0, len(recs), batch):
        chunk = recs[i:i + batch]
        flat = torch.tensor([f for r in chunk for f in r["f"]], dtype=torch.long)
        offs = torch.tensor([0] + [len(r["f"]) for r in chunk[:-1]], dtype=torch.long).cumsum(0)
        with torch.no_grad():
            h1 = torch.clamp(bag(flat, offs) + net["b1"], 0, 1)
            h2 = torch.clamp(h1 @ net["w2"] + net["b2"], 0, 1)
            v = (h2 @ net["wv"] + net["bv"]).clamp(-net["clip"], net["clip"])
            logits = h2 @ net["moves"].t() + net["mbias"]
        corr += v.tolist()
        for k, r in enumerate(chunk):
            legal = torch.tensor([m[0] for m in r["p"]], dtype=torch.long)
            top.append(int(legal[int(logits[k, legal].argmax())]))
    return corr, top


def marks(recs, corr, top):
    out = {}
    for r, c, t in zip(recs, corr, top):
        target = max(-2.0, min(2.0, (r["s"] - r["h"]) / 400))
        best = max(r["p"], key=lambda m: m[1])[0]
        for k in r["kinds"]:
            m = out.setdefault(k, {"n": 0, "err": 0.0, "side": 0, "sided": 0, "best": 0, "size": 0.0})
            m["n"] += 1
            m["err"] += (c - target) ** 2
            if r["s"] != 0:
                m["sided"] += 1
                m["side"] += (r["h"] + 400 * c > 0) == (r["s"] > 0)
            m["best"] += t == best if t is not None else 0
            m["size"] += abs(400 * c)
    return {k: {"positions": m["n"], "valueError": round(m["err"] / m["n"], 4),
                "rightSide": round(m["side"] / max(1, m["sided"]), 4),
                "bestMove": round(m["best"] / m["n"], 4) if top[0] is not None else None,
                "sizeCp": round(m["size"] / m["n"], 1)} for k, m in out.items()}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--data", required=True)
    ap.add_argument("--nets", required=True, help="NAME=PATH,NAME=PATH,...")
    ap.add_argument("--json", default=None)
    args = ap.parse_args()
    recs = []
    for path in sorted(glob.glob(args.data)):
        with gzip.open(path, "rt") as fh:
            for line in fh:
                r = json.loads(line)
                if "h" in r and r.get("p"):
                    recs.append(r)
    if not recs:
        sys.exit("no records match " + args.data)
    for r in recs:
        r["kinds"] = kinds(r)
    result = {"positions": len(recs), "nets": {}}
    result["nets"]["hand"] = marks(recs, [0.0] * len(recs), [None] * len(recs))
    for spec in args.nets.split(","):
        name, path = spec.split("=", 1)
        corr, top = run(load_net(path), recs)
        result["nets"][name] = marks(recs, corr, top)
    order = ["all", "opening", "middlegame", "late middlegame", "endgame", "pawn ending", "mating ending", "election: a Writ could crown"]
    names = list(result["nets"])
    print(f"{len(recs)} positions\n")
    for metric, fmt in (("valueError", "{:.4f}"), ("rightSide", "{:.1%}"), ("bestMove", "{:.1%}"), ("sizeCp", "{:.0f}")):
        print(f"{metric:30s}" + "".join(f"{n:>10s}" for n in names))
        for k in order:
            row = [result["nets"][n].get(k) for n in names]
            if row[0] is None:
                continue
            cells = ["" if (c is None or c[metric] is None) else fmt.format(c[metric]) for c in row]
            print(f"  {k + ' (' + str(row[0]['positions']) + ')':28s}" + "".join(f"{c:>10s}" for c in cells))
        print()
    if args.json:
        json.dump(result, open(args.json, "w"), indent=1)


if __name__ == "__main__":
    main()
