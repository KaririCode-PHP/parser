"""Research-only scheduling and equivalent full-tree streaming consumer contracts."""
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
WORKER = ROOT / "tools/experiments/scheduled-worker.php"
CONSUMER = ROOT / "tools/experiments/scheduled-consumer.php"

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

def balanced_partitions(jobs, workers):
    """Largest processing time first, using source bytes as a cost proxy."""
    buckets = [[] for _ in range(workers)]
    weights = [0] * workers
    for job in sorted(jobs, key=lambda j: (-j["bytes"], j["id"])):
        i = min(range(workers), key=lambda n: (weights[n], n))
        buckets[i].append(job)
        weights[i] += job["bytes"] + 256
    return buckets

def choose_workers(jobs, budget_mib, cpu):
    # Policy estimate, not an enforced process-tree memory limit.
    # Reserve 32 MiB for the coordinator and 96 MiB per worker.
    if budget_mib < 128:
        raise ValueError("Insufficient estimated budget for one worker")
    total = sum(j["bytes"] for j in jobs)
    limit = min(cpu, 4, (budget_mib - 32) // 96, len(jobs))
    if len(jobs) < 32 or total < 65536:
        return 1
    if len(jobs) < 128 or total < 524288:
        return max(1, min(2, limit))
    return max(1, limit)

def run(jobs, workers, strategy, transport='local'):
    started = time.perf_counter()
    pending = queue.Queue()
    if strategy == "dynamic":
        for job in jobs:
            pending.put(job)
    partitions = balanced_partitions(jobs, workers) if strategy == "balanced" else None
    stop = threading.Event()
    children = []
    consumer = None
    consumer_error = tempfile.TemporaryFile()
    spool = tempfile.TemporaryDirectory()
    wire_total = [0]
    consume_lock = threading.Lock()
    peak = [0]
    worker_peaks = [0] * workers
    output = {}
    lock = threading.Lock()
    errors = [tempfile.TemporaryFile() for _ in range(workers)]
    def sample():
        while not stop.is_set():
            values = [rss(p.pid) for p in children]
            peak[0] = max(peak[0], rss(os.getpid()) + sum(values) + (rss(consumer.pid) if consumer else 0))
            for i, value in enumerate(values):
                worker_peaks[i] = max(worker_peaks[i], value)
            stop.wait(.005)
    def task(i):
        proc = children[i]
        completed = 0
        def work():
            if strategy == "static":
                yield from jobs[len(jobs)*i//workers:len(jobs)*(i+1)//workers]
            elif strategy == "balanced":
                yield from partitions[i]
            else:
                while True:
                    try:
                        yield pending.get_nowait()
                    except queue.Empty:
                        break
        for job in work():
            proc.stdin.write(json.dumps(dict(job, transport=transport, spool=spool.name), separators=(",", ":")) + "\n")
            proc.stdin.flush()
            line = proc.stdout.readline()
            if not line:
                raise RuntimeError(f"Worker {i} ended before result {job['id']}")
            result = json.loads(line)
            if result["id"] != job["id"]:
                raise RuntimeError("Worker response identity mismatch")
            if transport != "local":
                with consume_lock:
                    consumer.stdin.write(json.dumps(result, separators=(",", ":")) + "\n")
                    consumer.stdin.flush()
                    reply = consumer.stdout.readline()
                    if not reply:
                        raise RuntimeError("Consumer ended before reconstruction")
                    checked = json.loads(reply)
                    if checked["id"] != result["id"] or checked["digest"] != result["digest"]:
                        raise RuntimeError("Consumer identity mismatch")
                    result["tree"] = checked["tree"]
                    wire_total[0] += result.pop("wire_bytes")
                    result.pop("wire_hash")
                    result.pop("wire" if transport == "pipe" else "wire_path")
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
        if transport != "local":
            consumer = subprocess.Popen(
                ["php", "-d", "memory_limit=256M", str(CONSUMER)],
                stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=consumer_error,
                text=True, bufsize=1)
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
        if consumer:
            consumer.stdin.close()
            if consumer.wait(timeout=10) != 0:
                raise RuntimeError("Consumer failed")
        if list(Path(spool.name).iterdir()):
            raise RuntimeError("Undrained spool")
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
                "worker_counts": counts, "wire_bytes": wire_total[0],
                "nodes": sum(r["tree"]["nodes"] for r in ordered), "workers": workers}
    finally:
        if consumer and consumer.poll() is None:
            consumer.kill()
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
        if consumer:
            consumer.wait()
            consumer.stdout.close()
            if not consumer.stdin.closed:
                consumer.stdin.close()
        for stream in errors:
            stream.close()
        consumer_error.close()
        spool.cleanup()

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
        cpu = report["cpu_affinity"]
        # These are deterministic workload cohorts, not a random corpus sample.
        cohorts = {
            "tiny": records[-12:],
            "skew": records[:16] + records[-48:],
            "full": records,
        }
        assert choose_workers([{"bytes": 10}]*12, 512, 4) == 1
        assert choose_workers([{"bytes": 10000}]*64, 512, 4) == 2
        assert choose_workers([{"bytes": 10000}]*192, 256, 4) == 2
        assert choose_workers([{"bytes": 10000}]*192, 512, 4) == 4
        assert choose_workers([{"bytes": 10000}]*192, 512, 1) == 1
        try:
            choose_workers([{"bytes": 10}], 127, 4)
        except ValueError:
            pass
        else:
            raise RuntimeError("Budget refusal failed")
        for cohort, subset in cohorts.items():
            for mode in ["syntax", "semantic"]:
                jobs = [{"id": i, "path": p, "source_hash": h, "bytes": size,
                         "mode": mode, "limited": p.endswith("fixture-5.php")}
                        for i, (p, h, size) in enumerate(subset)]
                variants = [
                    ("local1", 1, "static", "local"),
                    ("contiguous2", 2, "static", "local"),
                    ("balanced2", 2, "balanced", "local"),
                    ("dynamic2", 2, "dynamic", "local"),
                    ("balanced4", 4, "balanced", "local"),
                    ("dynamic4", 4, "dynamic", "local"),
                    ("adaptive256", choose_workers(jobs, 256, cpu), "dynamic", "local"),
                    ("adaptive512", choose_workers(jobs, 512, cpu), "dynamic", "local"),
                ]
                if cohort == "full":
                    variants += [("spool2", 2, "dynamic", "spool")]
                samples = {name: [] for name, _, _, _ in variants}
                expected = None
                for round_id in range(4):
                    order = variants if round_id % 2 == 0 else list(reversed(variants))
                    for name, workers, strategy, transport in order:
                        result = run(jobs, workers, strategy, transport)
                        if expected is None:
                            expected = result["digest"]
                        if result["digest"] != expected:
                            raise RuntimeError(f"Output mismatch {cohort}/{mode}/{name}")
                        samples[name].append(result)
                baseline = [s["elapsed_ms"] for s in samples["local1"]]
                key = f"{cohort}/{mode}"
                report["modes"][key] = {}
                for name, _, _, _ in variants:
                    values = samples[name]
                    elapsed = [v["elapsed_ms"] for v in values]
                    report["modes"][key][name] = {
                        "digest": expected,
                        "files": len(jobs),
                        "workers": values[0]["workers"],
                        "nodes": values[0]["nodes"],
                        "wire_bytes": values[0]["wire_bytes"],
                        "median_ms": statistics.median(elapsed),
                        "median_paired_speedup": statistics.median(a/b for a,b in zip(baseline, elapsed)),
                        "median_aggregate_rss_kib": statistics.median(v["sampled_aggregate_rss_kib"] for v in values),
                        "max_aggregate_rss_kib": max(v["sampled_aggregate_rss_kib"] for v in values),
                        "samples": values}
        bad = dict(jobs[0], id=0, source_hash="0"*64)
        try:
            run([bad], 2, "dynamic", "local")
        except RuntimeError:
            report["failure_closed"] = True
        else:
            raise RuntimeError("Failed job incorrectly accepted")
        print(json.dumps(report, indent=2))

if __name__ == "__main__":
    main()
