"""Bounded ordered streaming batch experiment; Linux cgroup v2 required."""
import hashlib
import json
import os
from pathlib import Path
import queue
import statistics
import subprocess
import sys
import tempfile
import threading
import time

ROOT = Path(__file__).resolve().parents[2]
WORKER = ROOT / "tools/experiments/specialized-worker.php"
MIB = 1024 * 1024


def cgroup(expected_mib):
    entry = next((s[3:] for s in Path("/proc/self/cgroup").read_text().splitlines()
                  if s.startswith("0::")), None)
    if entry is None:
        raise RuntimeError("cgroup v2 required; no soft-limit substitution")
    root = Path("/sys/fs/cgroup") / entry.lstrip("/")
    if (root / "memory.max").read_text().strip() != str(expected_mib * MIB):
        raise RuntimeError("Incorrect kernel memory.max")
    if (root / "memory.swap.max").read_text().strip() != "0":
        raise RuntimeError("Swap must be disabled for experiment")
    return root


def events(root):
    return {k: int(v) for k, v in (line.split() for line in
            (root / "memory.events").read_text().splitlines())}


def choose(jobs, budget):
    if budget < 128:
        raise ValueError("Budget below admission floor")
    return max(1, min(4, len(os.sched_getaffinity(0)),
                      (budget - 32) // 96, len(jobs)))


def run(jobs, workers, root, deadline_s=60, cancel=None, window=None):
    if workers < 1 or not jobs:
        raise ValueError("Empty batch or invalid worker count")
    window = window or 2 * workers
    if window < workers:
        raise ValueError("Window smaller than worker count")
    stop = threading.Event()
    tasks = queue.Queue(maxsize=window)
    results = queue.Queue(maxsize=workers)
    children, threads, errors = [], [], []
    peak = [0]
    started = time.monotonic()
    deadline = started + deadline_s
    before = events(root)
    pending = {}
    next_submit = next_emit = max_window = max_reorder = 0
    hashed = hashlib.sha256(b"[")
    accepted = nodes = symbols = diagnostic_records = output_bytes = 0

    def emit(item):
        while not stop.is_set():
            try:
                results.put(item, timeout=.05)
                return
            except queue.Full:
                pass

    def task(proc):
        try:
            while not stop.is_set():
                try:
                    job = tasks.get(timeout=.05)
                except queue.Empty:
                    continue
                if job is None:
                    return
                proc.stdin.write(json.dumps(job, separators=(",", ":")) + "\n")
                proc.stdin.flush()
                line = proc.stdout.readline(1048577)
                if not line or len(line) > 1048576:
                    raise RuntimeError("Missing or oversized worker response")
                result = json.loads(line)
                if result["id"] != job["id"]:
                    raise RuntimeError("Worker response identity mismatch")
                emit(("ok", result))
        except Exception as exc:
            emit(("error", repr(exc)))

    def sample():
        while not stop.is_set():
            peak[0] = max(peak[0], int((root / "memory.current").read_text()))
            stop.wait(.005)

    monitor = None
    try:
        for _ in range(workers):
            err = tempfile.TemporaryFile()
            errors.append(err)
            proc = subprocess.Popen(
                ["php", "-d", "memory_limit=128M", str(WORKER)],
                stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                stderr=err, text=True, bufsize=1)
            children.append(proc)
            t = threading.Thread(target=task, args=(proc,))
            threads.append(t)
            t.start()
        monitor = threading.Thread(target=sample)
        monitor.start()

        while next_emit < len(jobs):
            if cancel is not None and cancel.is_set():
                raise RuntimeError("Batch cancelled")
            if time.monotonic() >= deadline:
                raise TimeoutError("Batch deadline")
            while next_submit < len(jobs) and next_submit - next_emit < window:
                tasks.put_nowait(jobs[next_submit])
                next_submit += 1
            max_window = max(max_window, next_submit - next_emit)
            try:
                status, result = results.get(timeout=.025)
            except queue.Empty:
                if any(p.poll() is not None for p in children):
                    raise RuntimeError("Worker exited before batch completion")
                continue
            if status != "ok":
                raise RuntimeError(result)
            key = result["id"]
            if key < next_emit or key >= next_submit or key in pending:
                raise RuntimeError("Duplicate or unexpected ordinal")
            pending[key] = result
            max_reorder = max(max_reorder, len(pending))
            while next_emit in pending:
                value = pending.pop(next_emit)
                if next_emit:
                    hashed.update(b",")
                hashed.update(json.dumps(value, separators=(",", ":")).encode())
                accepted += value["accepted"]
                consumers = value["consumers"]
                nodes += consumers["metrics"]["nodes"]
                symbols += len(consumers["symbols"])
                diagnostic_records += sum(len(v) for v in consumers["diagnostics"].values())
                output_bytes += len(json.dumps(consumers, separators=(",", ":")).encode())
                next_emit += 1

        # Stop idle worker threads, close stdin, and demand clean worker exit.
        stop.set()
        for t in threads:
            t.join(timeout=2)
            if t.is_alive():
                raise RuntimeError("Worker thread not drained")
        for proc in children:
            proc.stdin.close()
            if proc.wait(timeout=2) != 0:
                raise RuntimeError("Worker exited unsuccessfully")
        after = events(root)
        if any(after.get(k, 0) != before.get(k, 0) for k in ("oom", "oom_kill")):
            raise RuntimeError("Kernel memory exhaustion during accepted batch")
        hashed.update(b"]")
        return {
            "digest": hashed.hexdigest(), "files": next_emit, "nodes": nodes,
            "accepted": accepted, "workers": workers, "window": window,
            "symbols": symbols, "diagnostic_records": diagnostic_records, "output_bytes": output_bytes,
            "max_outstanding": max_window, "max_reorder": max_reorder,
            "elapsed_ms": (time.monotonic() - started) * 1000,
            "sampled_cgroup_peak_bytes": peak[0],
        }
    finally:
        stop.set()
        for proc in children:
            if proc.poll() is None:
                proc.kill()
        for t in threads:
            t.join(timeout=3)
            if t.is_alive():
                raise RuntimeError("Worker cleanup failed")
        for proc in children:
            proc.wait(timeout=3)
            if not proc.stdin.closed:
                proc.stdin.close()
            proc.stdout.close()
        if monitor:
            monitor.join(timeout=2)
        for err in errors:
            err.close()


def inputs(tmp):
    paths = []
    for directory in [ROOT / "src", ROOT / "vendor/nikic/php-parser/lib"]:
        paths.extend(sorted(p for p in directory.rglob("*.php")
                     if p.stat().st_size < 61440 and not
                     {"test", "tests", "fixture", "fixtures"}.intersection(
                         s.lower() for s in p.relative_to(directory).parts[:-1])))
    if len(paths) < 100:
        raise RuntimeError("Incomplete corpus")
    for i, source in enumerate([
        b"<?php function f( { return ;", b"<?php /* unclosed",
        b"html\r\n<?= 1 ?>\r\n", b"<?php class C { #[\\Override] const X = 1; }",
        b"<?php f(?, ...);", b"<?php $x = 1; $y = 2; $z = 3;",
    ]):
        p = Path(tmp) / f"fixture-{i}.php"
        p.write_bytes(source)
        paths.append(p)
    records = [(str(p), hashlib.sha256(p.read_bytes()).hexdigest(), p.stat().st_size) for p in paths]
    records.sort(key=lambda v: (-v[2], v[0]))
    return records


def failure_tests(jobs, root):
    checks = {}
    for fault in ["crash", "stall", "memory", "protocol", "wrong-id", "hash", "cancel"]:
        subset = [dict(j, id=i) for i, j in enumerate(jobs[:12])]
        if fault == "hash":
            subset[0]["source_hash"] = "0" * 64
        elif fault != "cancel":
            subset[0]["fault"] = fault
        else:
            subset[0]["fault"] = "stall"
        cancelled = threading.Event()
        timer = None
        if fault == "cancel":
            timer = threading.Timer(.15, cancelled.set)
            timer.start()
        start = time.monotonic()
        try:
            run(subset, 2, root, deadline_s=.5 if fault == "stall" else 5,
                cancel=cancelled if fault == "cancel" else None)
        except (RuntimeError, TimeoutError) as exc:
            if fault == "cancel" and str(exc) != "Batch cancelled":
                raise
            if fault == "stall" and not isinstance(exc, TimeoutError):
                raise
            if time.monotonic() - start > 6:
                raise RuntimeError("Fault cleanup exceeded bound")
            checks[fault] = {"rejected": True, "reason": str(exc), "ms": (time.monotonic()-start)*1000}
        else:
            raise RuntimeError("Fault accepted: " + fault)
        finally:
            if timer:
                timer.cancel()
                timer.join()
    return checks


def main():
    budget = int(sys.argv[1])
    root = cgroup(budget)
    initial_events = events(root)
    report = {"budget_mib": budget, "kernel_limit": int((root / "memory.max").read_text()),
              "swap_limit": int((root / "memory.swap.max").read_text()), "modes": {}}
    with tempfile.TemporaryDirectory() as tmp:
        records = inputs(tmp)
        for mode in ["syntax", "semantic"]:
            jobs = [{"id": i, "path": p, "source_hash": h, "mode": mode,
                     "limited": p.endswith("fixture-5.php"), "consumer": "fused"}
                    for i, (p, h, _) in enumerate(records)]
            workers = choose(jobs, budget)
            samples = {"reference": [], "fused1": [], "bounded": []}
            for round_id in range(4):
                order = list(samples) if round_id % 2 == 0 else list(reversed(samples))
                for name in order:
                    n = workers if name == "bounded" else 1
                    selected = [dict(j, consumer="reference" if name == "reference" else "fused") for j in jobs]
                    result = run(selected, n, root)
                    if result["max_outstanding"] > 2*n or result["max_reorder"] > 2*n:
                        raise RuntimeError("Backpressure invariant violated")
                    samples[name].append(result)
            digests = {s["digest"] for values in samples.values() for s in values}
            if len(digests) != 1:
                raise RuntimeError("Specialized output differs from reference")
            report["modes"][mode] = {
                "digest": next(iter(digests)),
                "files": len(jobs), "nodes": samples["reference"][0]["nodes"],
                "symbols": samples["reference"][0]["symbols"],
                "diagnostic_records": samples["reference"][0]["diagnostic_records"],
                "output_bytes": samples["reference"][0]["output_bytes"],
                "workers": workers,
                "reference_ms": statistics.median(s["elapsed_ms"] for s in samples["reference"]),
                "fused1_ms": statistics.median(s["elapsed_ms"] for s in samples["fused1"]),
                "bounded_ms": statistics.median(s["elapsed_ms"] for s in samples["bounded"]),
                "paired_speedup": statistics.median(a["elapsed_ms"]/b["elapsed_ms"]
                    for a,b in zip(samples["reference"], samples["bounded"])),
                "fused_paired_speedup": statistics.median(a["elapsed_ms"]/b["elapsed_ms"]
                    for a,b in zip(samples["reference"], samples["fused1"])),
                "sampled_peak_bytes": max(s["sampled_cgroup_peak_bytes"] for s in samples["bounded"]),
                "max_outstanding": max(s["max_outstanding"] for s in samples["bounded"]),
                "max_reorder": max(s["max_reorder"] for s in samples["bounded"]),
            }
        if budget == 256:
            report["faults"] = failure_tests(jobs, root)
            # New batch must be identical after the seven rejected batches.
            recovered = run(jobs, choose(jobs, budget), root)
            if recovered["digest"] != report["modes"]["semantic"]["digest"]:
                raise RuntimeError("Recovery mismatch")
            report["recovery"] = True
    report["kernel_peak_bytes"] = int((root / "memory.peak").read_text())
    report["events_delta"] = {k: v-initial_events.get(k, 0) for k,v in events(root).items()}
    if report["kernel_peak_bytes"] > budget*MIB or any(
            report["events_delta"].get(k, 0) for k in ["oom", "oom_kill"]):
        raise RuntimeError("Unexpected kernel memory exhaustion")
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
