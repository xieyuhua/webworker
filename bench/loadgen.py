#!/usr/bin/env python3
# 简易压测器: 多线程 + keep-alive, 输出 RPS / 平均 / p50 / p90 / p99 / max
# 用法: loadgen.py <host> <port> <path> <conns> <duration_sec>
import socket
import threading
import time
import sys
import statistics

def run(host, port, path, conns, duration):
    stop_at = time.time() + duration
    latencies = []
    errors = [0]
    lock = threading.Lock()
    request = (
        "GET %s HTTP/1.1\r\nHost: %s:%d\r\nConnection: keep-alive\r\n\r\n"
        % (path, host, port)
    ).encode()

    def worker():
        try:
            sock = socket.create_connection((host, port), timeout=5)
            sock.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
            while time.time() < stop_at:
                t0 = time.perf_counter()
                sock.sendall(request)
                buf = b""
                while b"\r\n\r\n" not in buf:
                    d = sock.recv(65536)
                    if not d:
                        raise ConnectionError("closed")
                    buf += d
                head, rest = buf.split(b"\r\n\r\n", 1)
                length = 0
                for line in head.split(b"\r\n"):
                    if line.lower().startswith(b"content-length:"):
                        length = int(line.split(b":", 1)[1].strip())
                body = rest
                while len(body) < length:
                    d = sock.recv(65536)
                    if not d:
                        raise ConnectionError("closed")
                    body += d
                dt = time.perf_counter() - t0
                with lock:
                    latencies.append(dt)
            sock.close()
        except Exception:
            with lock:
                errors[0] += 1

    threads = [threading.Thread(target=worker) for _ in range(conns)]
    start = time.time()
    for t in threads:
        t.start()
    for t in threads:
        t.join()
    elapsed = time.time() - start

    with lock:
        count = len(latencies)
    if count == 0:
        print("RESULT requests=0 errs=%d" % errors[0])
        return
    ms = sorted(x * 1000 for x in latencies)

    def pct(p):
        return ms[min(len(ms) - 1, int(len(ms) * p))]

    print("RESULT conns=%d duration=%.2f requests=%d rps=%.1f avg_ms=%.3f p50=%.3f p90=%.3f p99=%.3f max_ms=%.3f errs=%d" % (
        conns, elapsed, count, count / elapsed, statistics.mean(ms),
        pct(0.50), pct(0.90), pct(0.99), ms[-1], errors[0],
    ))

if __name__ == "__main__":
    run(sys.argv[1], int(sys.argv[2]), sys.argv[3], int(sys.argv[4]), int(sys.argv[5]))
