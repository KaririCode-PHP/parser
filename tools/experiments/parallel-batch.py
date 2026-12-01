"""Research-only parallel file-local parsing; digest transport, not AST IPC."""
import concurrent.futures as cf
import hashlib
import json
import os
from pathlib import Path
import queue
import statistics
import subprocess
import tempfile
import threading
import time

ROOT = Path(__file__).resolve().parents[2]
WORKER = ROOT / "tools/experiments/parallel-parse-worker.php"

def digest(data):
    return hashlib.sha256(data).hexdigest()

def manifest(directory):
    return sorted(p for p in directory.rglob("*.php")
                  if p.stat().st_size < 61440
                  and not {"test", "tests", "fixture", "fixtures"}.intersection(
                      part.lower() for part in p.relative_to(directory).parts[:-1]))

def rss(pid):
    try:
        for line in Path(f"/proc/{pid}/status").read_text().splitlines():
            if line.startswith("VmRSS:"):
                return int(line.split()[1])
    except (OSError, ProcessLookupError):
        pass
    return 0

def run(jobs, workers, strategy):
    started = time.perf_counter()
    pending = queue.Queue()
    if strategy == "dynamic":
        for job in jobs:
            pending.put(job)
    stop = threading.Event()
    children = []
    peak = [0]
    worker_peaks = [0] * workers
    output = {}
    lock = threading.Lock()
    errors = [tempfile.TemporaryFile() for _ in range(workers)]
    def sample():
        while not stop.is_set():
            values = [rss(p.pid) for p in children]
            peak[0] = max(peak[0], rss(os.getpid()) + sum(values))
            for i, value in enumerate(values):
                worker_peaks[i] = max(worker_peaks[i], value)
            stop.wait(.005)
    def task(i):
        proc = children[i]
        completed = 0
        def work():
            if strategy == "static":
                yield from jobs[len(jobs)*i//workers:len(jobs)*(i+1)//workers]
            else:
                while True:
                    try:
                        yield pending.get_nowait()
                    except queue.Empty:
                        break
        for job in work():
            proc.stdin.write(json.dumps(job, separators=(",", ":")) + "\n")
            proc.stdin.flush()
            line = proc.stdout.readline()
            if not line:
                raise RuntimeError(f"Worker {i} ended before result {job['id']}")
            result = json.loads(line)
            if result["id"] != job["id"]:
                raise RuntimeError("Worker response identity mismatch")
            with lock:
                if result["id"] in output:
                    raise RuntimeError("Duplicate result")
                output[result["id"]] = result
            completed += 1
        proc.stdin.close()
        if proc.wait(timeout=10) != 0:
            raise RuntimeError(f"Worker {i} failed")
        return completed
    monitor = None
    executor = cf.ThreadPoolExecutor(max_workers=workers)
    try:
        for i in range(workers):
            children.append(subprocess.Popen(
                ["php", "-d", "memory_limit=256M", str(WORKER)],
                stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                stderr=errors[i], text=True, bufsize=1))
        monitor = threading.Thread(target=sample)
        monitor.start()
        futures = [executor.submit(task, i) for i in range(workers)]
        done, unfinished = cf.wait(futures, timeout=60, return_when=cf.FIRST_EXCEPTION)
        for future in done:
            future.result()
        if unfinished:
            raise TimeoutError("Batch worker deadline")
        counts = [f.result() for f in futures]
        if sorted(output) != list(range(len(jobs))):
            raise RuntimeError("Missing or unexpected results")
        ordered = [output[i] for i in range(len(jobs))]
        return {"elapsed_ms": (time.perf_counter()-started)*1000,
                "digest": digest(json.dumps(ordered, separators=(",", ":")).encode()),
                "accepted": sum(r["accepted"] for r in ordered),
                "truncated": sum(r["truncated"] for r in ordered),
                "payload_bytes": sum(r["payload_bytes"] for r in ordered),
                "sampled_aggregate_rss_kib": peak[0],
                "sampled_worker_peaks_sum_kib": sum(worker_peaks),
                "worker_counts": counts}
    finally:
        for proc in children:
            if proc.poll() is None:
                proc.kill()
        executor.shutdown(wait=True, cancel_futures=True)
        for proc in children:
            proc.wait()
            if proc.stdout:
                proc.stdout.close()
            if proc.stdin and not proc.stdin.closed:
                proc.stdin.close()
        stop.set()
        if monitor:
            monitor.join()
        for stream in errors:
            stream.close()

def main():
    paths = manifest(ROOT / "src") + manifest(ROOT / "vendor/nikic/php-parser/lib")
    if len(paths) < 100:
        raise RuntimeError("Incomplete corpus")
    with tempfile.TemporaryDirectory() as temp:
        fixtures = [
            b"<?php function f( { return ;",
            b"<?php /* unclosed",
            b"html\r\n<?= 1 ?>\r\n",
            b"<?php class C { #[\\Override] const X = 1; }",
            b"<?php f(?, ...);",
            b"<?php $x = 1; $y = 2; $z = 3;",
        ]
        for i, source in enumerate(fixtures):
            p = Path(temp) / f"fixture-{i}.php"
            p.write_bytes(source)
            paths.append(p)
        records = [(str(p), digest(p.read_bytes()), p.stat().st_size) for p in paths]
        # Same shuffled-by-size ordering for all arms, with deterministic tie-break.
        records.sort(key=lambda x: (-x[2], x[0]))
        report = {"files": len(records), "bytes": sum(x[2] for x in records),
                  "cpu_affinity": len(os.sched_getaffinity(0)),
                  "cpu_max": Path("/sys/fs/cgroup/cpu.max").read_text().strip() if Path("/sys/fs/cgroup/cpu.max").exists() else None,
                  "modes": {}}
        variants = [("serial", 1, "static"), ("static2", 2, "static"),
                    ("dynamic2", 2, "dynamic"), ("static4", 4, "static"),
                    ("dynamic4", 4, "dynamic")]
        for mode in ["syntax", "semantic"]:
            jobs = [{"id": i, "path": p, "source_hash": h, "mode": mode,
                     "limited": p.endswith("fixture-5.php")}
                    for i, (p, h, size) in enumerate(records)]
            samples = {name: [] for name, _, _ in variants}
            expected = None
            for round_id in range(4):
                order = variants if round_id % 2 == 0 else list(reversed(variants))
                for name, workers, strategy in order:
                    result = run(jobs, workers, strategy)
                    if expected is None:
                        expected = result["digest"]
                    if result["digest"] != expected:
                        raise RuntimeError(f"Output mismatch {mode}/{name}")
                    samples[name].append(result)
            baseline = [s["elapsed_ms"] for s in samples["serial"]]
            report["modes"][mode] = {}
            for name, _, _ in variants:
                values = samples[name]
                elapsed = [v["elapsed_ms"] for v in values]
                report["modes"][mode][name] = {
                    "digest": expected,
                    "accepted": values[0]["accepted"],
                    "truncated": values[0]["truncated"],
                    "payload_bytes": values[0]["payload_bytes"],
                    "median_ms": statistics.median(elapsed),
                    "median_paired_speedup": statistics.median(a/b for a,b in zip(baseline, elapsed)),
                    "median_aggregate_rss_kib": statistics.median(v["sampled_aggregate_rss_kib"] for v in values),
                    "max_aggregate_rss_kib": max(v["sampled_aggregate_rss_kib"] for v in values),
                    "files_per_second": len(jobs)*1000/statistics.median(elapsed),
                    "samples": values}
        # Failure path: a changed snapshot must never produce a complete batch.
        bad = dict(jobs[0], id=0, source_hash="0"*64)
        try:
            run([bad], 2, "dynamic")
        except RuntimeError:
            report["failure_closed"] = True
        else:
            raise RuntimeError("Failed job incorrectly accepted")
        print(json.dumps(report, indent=2))

if __name__ == "__main__":
    main()
