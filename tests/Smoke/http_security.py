#!/usr/bin/env python3
"""Exercise deployment access rules using a native server bound to loopback."""

import argparse
import grp
import os
from pathlib import Path
import pwd
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request


def verify(server, binary):
    with tempfile.TemporaryDirectory(prefix="formflow-http-security-") as temporary:
        root = Path(temporary).resolve()
        app = root / "app"
        (app / "public/assets").mkdir(parents=True)
        (app / "storage/uploads").mkdir(parents=True)
        private = b"private-formflow-test-marker"
        (app / "public/assets/health.txt").write_bytes(b"public-ok")
        for path in [app / ".env", app / "public/.env", app / "public/.env.bak", app / "public/.env.php", app / "storage/submissions.sqlite", app / "storage/backup.tar", app / "storage/uploads/private.txt"]:
            path.write_bytes(private)
        (app / "public/storage").symlink_to(app / "storage", target_is_directory=True)
        with socket.socket() as available:
            available.bind(("127.0.0.1", 0))
            port = available.getsockname()[1]
        repo = Path(__file__).resolve().parents[2]
        if server == "apache":
            modules = next((p for p in [Path("/usr/libexec/apache2"), Path("/usr/lib/apache2/modules"), Path("/opt/homebrew/lib/httpd/modules")] if p.is_dir()), None)
            if modules is None:
                raise RuntimeError("Apache module directory was not found")
            names = ["mpm_prefork", "authz_core", "authz_host", "dir", "mime", "unixd", "setenvif", "log_config"]
            loads = "\n".join(f'LoadModule {name}_module "{modules}/mod_{name}.so"' for name in names if (modules / f"mod_{name}.so").is_file())
            user = pwd.getpwuid(os.getuid()).pw_name if os.getuid() else "nobody"
            group = grp.getgrgid(os.getgid()).gr_name if os.getuid() else "nogroup"
            prefix = f'ServerRoot "{root}"\nErrorLog "{root}/error.log"\nPidFile "{root}/server.pid"\nDefaultRuntimeDir "{root}"\nListen 127.0.0.1:{port}\nServerName localhost\n{loads}\nUser {user}\nGroup {group}\nTypesConfig /dev/null\n'
            deployed = (repo / "deploy/apache-formflow.conf").read_text().replace("*:80", f"127.0.0.1:{port}").replace("/var/www/html", str(app)).replace("/proc/self/fd/2", str(root / "error.log")).replace("/proc/self/fd/1", str(root / "access.log"))
            command = [binary, "-f", str(root / "server.conf"), "-DFOREGROUND"]
        else:
            (root / "fastcgi_params").write_text("")
            prefix = f'pid {root}/server.pid;\nerror_log {root}/error.log;\nevents {{}}\nhttp {{\naccess_log off;\n'
            deployed = (repo / "deploy/nginx.conf").read_text().replace("listen 80;", f"listen 127.0.0.1:{port};").replace("/var/www/formflow", str(app)).replace("include fastcgi_params;", f"include {root}/fastcgi_params;") + "\n}\n"
            command = [binary, "-p", str(root), "-c", str(root / "server.conf"), "-g", "daemon off;"]
        (root / "server.conf").write_text(prefix + deployed)
        # Avoid proxies: requests must stay on the loopback interface.
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))

        def request(path):
            try:
                response = opener.open(f"http://127.0.0.1:{port}{path}", timeout=2)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, response.read()

        with (root / "process.log").open("w+") as log:
            process = subprocess.Popen(command, stdout=log, stderr=log, start_new_session=True)
            try:
                deadline = time.monotonic() + 10
                while True:
                    if process.poll() is not None:
                        log.seek(0)
                        details = log.read()
                        if (root / "error.log").exists():
                            details += (root / "error.log").read_text()
                        raise RuntimeError("Server startup failed: " + details)
                    try:
                        status, body = request("/assets/health.txt")
                        if status == 200 and body == b"public-ok":
                            break
                    except (OSError, urllib.error.URLError):
                        pass
                    if time.monotonic() >= deadline:
                        raise RuntimeError("Local HTTP server did not become ready")
                    time.sleep(0.05)
                paths = ["/.env", "/.env.bak", "/.env.php", "/%2eenv", "/storage/submissions.sqlite", "/storage%2fsubmissions.sqlite", "/storage/backup.tar", "/storage/uploads/private.txt"]
                for path in paths:
                    status, body = request(path)
                    if status not in (403, 404) or private in body:
                        raise AssertionError(f"{server}: private path was exposed: {path} (HTTP {status})")
                print(f"{server}: public asset and {len(paths)} private-path checks passed")
            finally:
                process.terminate()
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=5)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--server", required=True, choices=["apache", "nginx"])
    parser.add_argument("--binary")
    args = parser.parse_args()
    binary = args.binary or shutil.which("apache2" if args.server == "apache" else "nginx")
    if not binary and args.server == "apache":
        binary = shutil.which("httpd")
    if not binary:
        parser.error(f"Native {args.server} executable is unavailable; pass --binary")
    verify(args.server, binary)
