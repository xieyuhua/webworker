#!/usr/bin/env python3
# 模拟 php-fpm: 每个请求 fork 一个 php 进程执行 TP 引导(冷启动成本),
# 用线程池上限模拟 fpm 的 pm.max_children。
# 用法: fpm_sim.py <port> <max_children> <php_binary> <script>
import socket
import sys
import threading
import subprocess
from concurrent.futures import ThreadPoolExecutor

PORT = int(sys.argv[1])
MAX_CHILDREN = int(sys.argv[2])
PHP = sys.argv[3]
SCRIPT = sys.argv[4]

POOL = ThreadPoolExecutor(max_workers=MAX_CHILDREN)
OK = b"HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nOK"
FAIL = b"HTTP/1.1 500 X\r\nContent-Length: 0\r\n\r\n"


def run_php():
    p = subprocess.run([PHP, SCRIPT], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    return p.returncode == 0


def handle(conn):
    try:
        buf = b""
        while True:
            data = conn.recv(65536)
            if not data:
                break
            buf += data
            while b"\r\n\r\n" in buf:
                _, buf = buf.split(b"\r\n\r\n", 1)
                ok = POOL.submit(run_php).result()
                conn.sendall(OK if ok else FAIL)
    except Exception:
        pass
    finally:
        conn.close()


def main():
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    s.bind(("127.0.0.1", PORT))
    s.listen(4096)
    print("fpm_sim on %d (max_children=%d)" % (PORT, MAX_CHILDREN), flush=True)
    while True:
        c, _ = s.accept()
        threading.Thread(target=handle, args=(c,), daemon=True).start()


if __name__ == "__main__":
    main()
