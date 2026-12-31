#!/usr/bin/env python3
"""Build a standalone WordPress.org ZIP from the audited public Free release, offline."""
from __future__ import annotations

import argparse
import hashlib
import io
import json
from pathlib import Path
import re
import zipfile

SLUG = "wss-weight-products"
VERSION = "1.0.0"
RELEASE = f"releases/{SLUG}/free/{SLUG}-{VERSION}.zip"
FREE_SHA256 = "7fac60980ce929176d7f3d6f2512a0c29efd57318fb5f6a81a2acb2571d83693"
MAIN = SLUG + ".php"
FILES = {
    MAIN, "readme.txt", "assets/weight.js", "assets/weight.css",
    "includes/Cart.php", "includes/Labels.php", "includes/Orders.php",
    "includes/Plugin.php", "includes/ProductEditor.php", "includes/ProductForm.php",
    "includes/Weight.php", f"languages/{SLUG}.pot",
    f"languages/{SLUG}-ru_RU.mo", f"languages/{SLUG}-ru_RU.po",
}
OMIT = {"README.md", "includes/class-wss-free-updater.php", "includes/class-wss-update-state-sanitizer.php"}
REMOVE = (
    " * Update URI: https://website-support.ru/plugins/wss-weight-products/\n",
    """require_once __DIR__ . '/includes/class-wss-free-updater.php';
WSS_WEIGHT_PRODUCTS_Updater::register();
require_once __DIR__ . '/includes/class-wss-update-state-sanitizer.php';
WSS_Update_State_Sanitizer_20260915::register( WSS_WEIGHT_PRODUCTS_FILE );

""",
)
BLOCKED = re.compile(
    r"Update URI:|_Updater\b|update.state.sanitizer|_Update_State_|update_plugins_|"
    r"site_transient_update_plugins|githubusercontent|wp_(?:safe_)?remote_|"
    r"wp_http_|curl_|download_url\s*\(|\bfetch\s*\(|XMLHttpRequest|navigator\.sendBeacon|"
    r"(?:https?:)?//[a-z0-9][a-z0-9.-]*\.[a-z]{2,}",
    re.I,
)


def require(ok: bool, reason: str) -> None:
    if not ok:
        raise ValueError(reason)


def digest(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sources(root: Path) -> dict[str, bytes]:
    manifest = json.loads((root / "manifest.json").read_bytes())
    entry = manifest["plugins"]["wss_weight_products_free"]
    expected = {"version": VERSION, "type": "free", "source_path": f"plugins/{SLUG}",
                "package_dir": SLUG, "zip_path": RELEASE}
    require(all(entry[k] == v for k, v in expected.items()), "Review the new manifest before changing pins")
    source = root / expected["source_path"]
    release = (root / RELEASE).read_bytes()
    require(digest(release) == FREE_SHA256, "The original Free ZIP changed. Review it before updating this build.")
    paths = list(source.rglob("*"))
    require(not source.is_symlink() and not any(p.is_symlink() for p in paths), "Symlink in Free source")
    files = {p.relative_to(source).as_posix(): p.read_bytes() for p in paths if p.is_file()}
    require(set(files) == FILES | OMIT, "Unexpected Free source tree")
    with zipfile.ZipFile(io.BytesIO(release)) as archive:
        members = [p for p in archive.infolist() if not p.is_dir()]
        require(sorted(p.filename for p in members) == sorted(f"{SLUG}/{name}" for name in files), "Free ZIP layout changed")
        for path, data in files.items():
            require(archive.read(f"{SLUG}/{path}") == data, f"Original release differs from source: {path}")
    return files


def readme(contributors: list[str]) -> bytes:
    text = Path(__file__).with_name("readme.txt").read_text(encoding="utf-8")
    top, rest = text.split("\n", 1)
    require(top == "=== WSS Weight Products ===" and "Contributors:" not in rest, "Unexpected header in template")
    require("Stable tag: " + VERSION + "\n" in rest, "Readme version mismatch")
    require(len(text.split("\n\n")[1]) <= 150, "Short description exceeds 150 characters")
    require(len(set(contributors)) == len(contributors), "Duplicate contributor")
    for user in contributors:
        require(bool(re.fullmatch(r"[A-Za-z0-9_.-]{1,60}", user)), "Use an exact confirmed WordPress.org username")
    if contributors:
        top += "\nContributors: " + ", ".join(contributors)
    return (top + "\n" + rest).encode("utf-8")


def candidate(root: Path, contributors: list[str]) -> dict[str, bytes]:
    original = sources(root)
    result = {name: original[name] for name in FILES}
    main = original[MAIN].decode("utf-8")
    for needle in REMOVE:
        require(main.count(needle) == 1, "Free updater has changed")
        main = main.replace(needle, "")
    require(f" * Version: {VERSION}\n" in main and f" * Text Domain: {SLUG}\n" in main, "Main plugin headers changed")
    result[MAIN] = main.encode("utf-8")
    result["readme.txt"] = readme(contributors)
    for name, data in result.items():
        if name.endswith((".php", ".js", ".css")):
            code = data.decode("utf-8")
            if name == MAIN:
                # The author, license and plugin URIs are metadata. No runtime requests.
                code = code.split("*/", 1)[1]
            require(not BLOCKED.search(code), f"Unexpected updater or network reference in {name}")
    return result


def pack(files: dict[str, bytes]) -> bytes:
    output = io.BytesIO()
    with zipfile.ZipFile(output, "w") as archive:
        for path, data in sorted(files.items()):
            info = zipfile.ZipInfo(f"{SLUG}/{path}", date_time=(2026, 12, 31, 0, 0, 0))
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            archive.writestr(info, data, compress_type=zipfile.ZIP_STORED)
    return output.getvalue()


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path.cwd(), help="wss-free-plugins checkout")
    parser.add_argument("--out", type=Path, default=Path("dist/wporg"), help="Separate disposable output directory")
    parser.add_argument("--contributor", action="append", default=[], help="Confirmed WordPress.org login. Repeat if needed.")
    args = parser.parse_args()
    root, out = args.root.resolve(), args.out.resolve()
    for path in (root / "plugins", root / "releases"):
        require(not out.is_relative_to(path.resolve()), "Output must be outside plugins and releases")
    data = pack(candidate(root, args.contributor))
    mode = "submission" if args.contributor else "preview"
    target = out / f"{SLUG}-wporg-{mode}-{VERSION}.zip"
    receipt = target.with_suffix(".zip.sha256")
    out.mkdir(parents=True, exist_ok=True)
    for dest in (target, receipt):
        require(not dest.is_symlink(), "Refusing to overwrite a link")
    target.write_bytes(data)
    sign = f"{digest(data)}  {target.name}\n"
    receipt.write_bytes(sign.encode("ascii"))
    print(sign.strip())
    if not args.contributor:
        print("PREVIEW ONLY. No confirmed WordPress.org contributor. Do not submit.")


if __name__ == "__main__":
    main()
