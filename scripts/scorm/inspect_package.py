"""Read-only R01 manifest inventory. It does not extract, launch or approve ZIPs."""

import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
from urllib.parse import unquote, urlsplit
from xml.etree import ElementTree
from zipfile import BadZipFile, ZipFile

MAX_ARCHIVE_BYTES = 100 * 1024 * 1024
MAX_MEMBER_BYTES = 1024 * 1024
RISE_HOST = "packages.articulateusercontent.com"


def read_text(archive, path):
    info = archive.getinfo(path)
    if info.is_dir() or info.file_size > MAX_MEMBER_BYTES:
        raise ValueError("Manifest/launcher exceeds the offline inspection limit.")
    with archive.open(info) as member:
        data = member.read(MAX_MEMBER_BYTES + 1)
    if len(data) > MAX_MEMBER_BYTES:
        raise ValueError("Manifest/launcher exceeds the offline inspection limit.")
    return data.decode("utf-8-sig")


def resolve_local_launch(href):
    parts = urlsplit(href)
    path = unquote(parts.path)
    if not path or parts.scheme or parts.netloc or path.startswith("/") or "\\" in path or ".." in PurePosixPath(path).parts:
        raise ValueError("SCO launch href is not a local archive path.")
    return PurePosixPath(path).as_posix()


def inspect_package(path):
    with path.open("rb") as source:
        if source.seek(0, 2) > MAX_ARCHIVE_BYTES:
            raise ValueError("Package exceeds the offline inspection limit.")
        source.seek(0)
        checksum = hashlib.file_digest(source, "sha256").hexdigest()
        source.seek(0)

        with ZipFile(source) as archive:
            manifest_text = read_text(archive, "imsmanifest.xml")
            if re.search(r"<!\s*(DOCTYPE|ENTITY)\b", manifest_text, re.IGNORECASE):
                raise ValueError("DTD/entity processing is outside the offline spike.")
            manifest = ElementTree.fromstring(manifest_text)
            schema = manifest.findtext("./{*}metadata/{*}schema", default="").strip()
            version = manifest.findtext("./{*}metadata/{*}schemaversion", default="").strip()
            if (schema, version) != ("ADL SCORM", "2004 4th Edition"):
                raise ValueError("The R01 inventory expects an ADL SCORM 2004 4th-edition manifest.")

            orgs = manifest.find("./{*}organizations")
            if orgs is None:
                raise ValueError("Manifest is missing an organization.")
            organizations = orgs.findall("./{*}organization")
            selected = [org for org in organizations if org.get("identifier") == orgs.get("default")]
            if not orgs.get("default") and len(organizations) == 1:
                selected = organizations
            if len(selected) != 1:
                raise ValueError("Manifest does not resolve a single default organization.")

            sco_paths = {
                res.get("identifier"): res.get("href", "")
                for res in manifest.findall("./{*}resources/{*}resource")
                if res.get("{http://www.adlnet.org/xsd/adlcp_v1p3}scormType", "").lower() == "sco"
            }
            items = [
                item for item in selected[0].findall(".//{*}item")
                if item.get("identifierref") in sco_paths
            ]
            launchers = sorted({resolve_local_launch(sco_paths[item.get("identifierref")]) for item in items})
            if not launchers:
                raise ValueError("Default organization has no referenced SCO launcher.")

            has_connected_reference = False
            for launcher in launchers:
                html = read_text(archive, launcher)
                if re.search(r'https://packages\.articulateusercontent\.com(?:/|["\'])', html):
                    has_connected_reference = True

            return {
                "archive": path.name,
                "sha256": checksum,
                "standard": f"{schema} {version}",
                "sco_items": len(items),
                "launch_paths": launchers,
                "connected_host_reference": RISE_HOST if has_connected_reference else None,
            }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("packages", metavar="PACKAGE.zip", type=Path, nargs="+")
    args = parser.parse_args()
    try:
        print(json.dumps([inspect_package(path) for path in args.packages], indent=2))
    except (ValueError, KeyError, OSError, RuntimeError, ElementTree.ParseError, BadZipFile) as error:
        parser.exit(1, f"Inspection failed: {error}\n")


if __name__ == "__main__":
    main()
