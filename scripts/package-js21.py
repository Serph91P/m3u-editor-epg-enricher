#!/usr/bin/env python3
"""Build the local Alpha.11 plugin ZIP without touching the PHP release package."""

import argparse
import hashlib
from pathlib import Path
from zipfile import ZIP_STORED, ZipFile, ZipInfo


def main():
    root = Path(__file__).resolve().parents[1]
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path, nargs='?', default=root / 'dist/epg-enricher-js21-alpha11.zip')
    archive = parser.parse_args().output
    entries = {name: (root / 'rust' / name).read_bytes() for name in ('plugin.json', 'plugin.js')}
    archive.parent.mkdir(parents=True, exist_ok=True)
    with ZipFile(archive, mode='x', compression=ZIP_STORED) as out:
        for name, data in entries.items():
            record = ZipInfo(name, date_time=(1980, 1, 1, 0, 0, 0))
            record.create_system = 3  # stable Unix regular-file permissions
            record.external_attr = 0o100644 << 16
            out.writestr(record, data)
    print(f'{hashlib.sha256(archive.read_bytes()).hexdigest()}  {archive}')


if __name__ == '__main__':
    main()
