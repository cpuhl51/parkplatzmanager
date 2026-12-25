"""Lädt die App per FTPS auf den Server und legt eine Sicherung unter app-rohdaten ab.
Es wird nie etwas gelöscht, inc/config.php wird nie angefasst.
Die Protokolle dieses Repos sind öffentlich: keine Server-Pfade oder Zugangsdaten ausgeben."""
import ftplib, io, json, os, re, ssl, sys

SKIP_DIRS = {".git", ".github"}
SKIP_FILES = {".gitignore", ".gitattributes"}


class FTPS(ftplib.FTP_TLS):
    def ntransfercmd(self, cmd, rest=None):  # Datenkanal nutzt dieselbe TLS-Sitzung
        conn, size = ftplib.FTP.ntransfercmd(self, cmd, rest)
        if self._prot_p:
            conn = self.context.wrap_socket(conn, server_hostname=self.host, session=self.sock.session)
        return conn, size


def stop(text):
    print("::error::" + text)
    sys.exit(1)


def join(a, b):
    return a.rstrip("/") + "/" + b


def listing(ftp, path):
    """(Ordner, Dateien) eines Verzeichnisses."""
    dirs, files = [], []
    try:
        for name, facts in ftp.mlsd(path, ["type"]):
            if facts.get("type") == "dir":
                dirs.append(name)
            elif facts.get("type") == "file":
                files.append(name)
    except ftplib.error_perm:
        pass
    return dirs, files


def read(ftp, path):
    buf = io.BytesIO()
    ftp.retrbinary("RETR " + path, buf.write)
    return buf.getvalue()


def find(ftp, depth=4):
    """Sucht den Ordner der Live-App und den Ordner app-rohdaten."""
    apps, stores, queue = [], [], [(ftp.pwd(), 0)]
    while queue:
        path, level = queue.pop(0)
        dirs, files = listing(ftp, path)
        name = path.rstrip("/").rsplit("/", 1)[-1].lower()
        if name == "app-rohdaten":
            stores.append(path)
            continue
        if "manifest.php" in files and "install.php" in files and name != "beta":
            if b"Parkplatzmanager" in read(ftp, join(path, "manifest.php")) and "config.php" in listing(ftp, join(path, "inc"))[1]:
                apps.append(path)
            continue
        if level < depth:
            queue += [(join(path, d), level + 1) for d in dirs if not d.startswith(".") and d not in ("logs", "node_modules")]
    return apps, stores


def local_files():
    out = []
    for root, dirs, files in os.walk("."):
        dirs[:] = [d for d in dirs if d not in SKIP_DIRS]
        out += [os.path.relpath(os.path.join(root, f), ".").replace(os.sep, "/") for f in files if f not in SKIP_FILES]
    # Grundlagen zuerst, Versionsangaben zuletzt
    return sorted(out, key=lambda f: (f in ("sw.js", "version.json"), not f.startswith("inc/"), f))


def mkdirs(ftp, base, rel):
    for part in rel.split("/"):
        base = join(base, part)
        try:
            ftp.mkd(base)
        except ftplib.error_perm:
            pass  # gibt es schon
    return base


def upload(ftp, target, files):
    for f in files:
        if f == "inc/config.php":
            continue
        if "/" in f:
            mkdirs(ftp, target, f.rsplit("/", 1)[0])
        final = join(target, f)
        tmp = final + ".neu"
        with open(f, "rb") as h:
            ftp.storbinary("STOR " + tmp, h)
        ftp.rename(tmp, final)  # ersetzt die alte Datei in einem Schritt


def main():
    env = {k: os.environ.get(k, "").strip() for k in ("FTP_HOST", "FTP_USER", "FTP_PASSWORD", "BRANCH")}
    if not (env["FTP_HOST"] and env["FTP_USER"] and env["FTP_PASSWORD"]):
        print("::notice::Zugangsdaten sind noch nicht eingetragen, es wurde nichts hochgeladen.")
        return
    with open("version.json", encoding="utf-8") as h:
        entry = json.load(h)["verlauf"][0]
    label = entry["version"] + " - " + entry.get("stichworte", "ohne Stichworte")
    label = re.sub(r"[^\w .-]", "", label).strip()
    if env["BRANCH"] != "main":
        label += " (beta)"

    ftp = FTPS(context=ssl.create_default_context(), timeout=60, encoding="utf-8")
    ftp.connect(env["FTP_HOST"], int(os.environ.get("FTP_PORT") or 21))
    ftp.login(env["FTP_USER"], env["FTP_PASSWORD"])
    ftp.prot_p()
    apps, stores = find(ftp)
    files = local_files()
    problems = []

    if len(stores) == 1:
        target = mkdirs(ftp, stores[0], "Parkplatzmanager/" + label)
        upload(ftp, target, files)
        print(f"Sicherung abgelegt: app-rohdaten/Parkplatzmanager/{label} ({len(files)} Dateien)")
    else:
        problems.append(f"Ordner app-rohdaten {len(stores)}-mal gefunden (erwartet: 1). Zugriffsrechte des FTP-Benutzers prüfen.")

    if len(apps) == 1:
        target = apps[0]
        if env["BRANCH"] != "main":
            target = join(target, "beta")
            if "config.php" not in listing(ftp, join(target, "inc"))[1]:
                target = None
        if target:
            upload(ftp, target, files)
            print(f"App {entry['version']} hochgeladen: {'Live' if env['BRANCH'] == 'main' else 'Beta'}")
        else:
            problems.append("Keine eingerichtete Beta gefunden.")
    else:
        problems.append(f"Ordner der Live-App {len(apps)}-mal gefunden (erwartet: 1). Zugriffsrechte des FTP-Benutzers prüfen.")

    ftp.quit()
    if problems:
        stop(" ".join(problems))


if __name__ == "__main__":
    try:
        main()
    except ftplib.all_errors as e:
        code = str(e)[:3]
        stop(f"FTP-Fehler: {type(e).__name__} {code if code.isdigit() else ''}")
