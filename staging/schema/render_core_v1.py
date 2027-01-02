#!/usr/bin/env python3
"""Reviewed MariaDB 10.11 schema projection for a fresh, dedicated staging DB.

The full application must remain gated. This is NOT a production migration runner.
No connection, config, production seeds, passwords, or live data are accepted.
"""
import hashlib
import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
HERE = pathlib.Path(__file__).resolve().parent
PKG = HERE / 'core-v1'
PINS = {
    'database/schema.sql': 'b82ba214e6e09e53c42ff2a46a59a7793af62f5a1a0c304b10e6b154e59023df',
    'staging/schema/core-v1/manifest.json': '7590eda85d3ef40506ba16e6fa5eec27864bbf8154d1b084e48b69d193bea63a',
    'staging/schema/core-v1/crm-identity-ddl.sql': 'f5539b9f34ff2a33879d282985fea832e145d0c79b267588b1dadd5d830def3b',
    'staging/schema/core-v1/crm-planned-ddl.sql': '634606d5cfd2c2c9b819472c07a0e553a51539bfa870efdc4e7748f8721e9456',
    'staging/schema/core-v1/crm-test-fixtures.sql': '774689a8fe7df33252df64c9b04768b2dd7efbbdaa042153c1260bfa4809db94',
    'staging/schema/hr-fixture.sql': '3843964105cf8323ff78ba3c0298c6c634a4953bf3fe10f7b4651aca45b31055',
}


def pinned(rel):
    b = (ROOT / rel).read_bytes()
    if hashlib.sha256(b).hexdigest() != PINS[rel]:
        raise ValueError('Reviewed source changed: ' + rel)
    return b.decode('utf-8')


def statements(source):
    # Only known, hash-pinned files and their reviewed line-delimited terminators.
    stripped = '\n'.join(l for l in source.splitlines() if not l.lstrip().startswith('--'))
    return [part.strip() for part in re.split(r';\s*(?:\n|$)', stripped) if part.strip()]


def ddl(sql):
    if not re.match(r'(?:CREATE TABLE(?: IF NOT EXISTS)?|ALTER TABLE|CREATE(?: UNIQUE)? INDEX(?: IF NOT EXISTS)?|CREATE OR REPLACE VIEW)\s+', sql, re.I):
        raise ValueError('Non-DDL statement in approved list')
    # DDL cannot point to another schema. No procedural/dynamic SQL or file I/O.
    if re.search(r'\btp_crm\b|\b(?:OUTFILE|DUMPFILE|LOAD DATA|CREATE USER|CREATE DATABASE|GRANT|DEFINER)\b', sql, re.I):
        raise ValueError('Unsafe reference in DDL')
    return sql + ';\n'


def render():
    manifest = json.loads(pinned('staging/schema/core-v1/manifest.json'))
    actual = {str(p.relative_to(ROOT)) for p in (ROOT / 'database/migrations').glob('*.sql')}
    if len(manifest['migrations']) != 30 or actual != {f['path'] for f in manifest['migrations']}:
        raise ValueError('Migration set changed, review required')
    data = []
    # All 30 migration files are pinned, including deferred files. Never run an
    # unchecked migration wholesale, even those that contain only additive DDL.
    for f in manifest['migrations']:
        b = (ROOT / f['path']).read_bytes()
        if hashlib.sha1(b'blob ' + str(len(b)).encode() + b'\0' + b).hexdigest() != f['blob_sha1']:
            raise ValueError('Migration changed: ' + f['path'])
        parsed = statements(b.decode('utf-8'))
        if len(parsed) != f['source_statements']:
            raise ValueError('Statement layout changed: ' + f['path'])
        selected = [ddl(parsed[i]) for i in f['approved_ddl_indices']]
        if selected:
            data.append('-- Reviewed DDL subset: ' + pathlib.Path(f['path']).name + '\n' + ''.join(selected))

    base = statements(pinned('database/schema.sql'))
    if base[0] != 'USE tp_crm' or len(base) != 24:
        raise ValueError('Unexpected HR baseline layout')
    base = ''.join(ddl(s) for s in base[1:])
    identity = ''.join(ddl(s) for s in statements(pinned('staging/schema/core-v1/crm-identity-ddl.sql')))
    planned = ''.join(ddl(s) for s in statements(pinned('staging/schema/core-v1/crm-planned-ddl.sql')))
    fixtures = []
    for rel in ['staging/schema/core-v1/crm-test-fixtures.sql', 'staging/schema/hr-fixture.sql']:
        for stmt in statements(pinned(rel)):
            if not re.match(r'INSERT INTO (?:roles|users|hr_[a-z_]+)\s*\(', stmt):
                raise ValueError('Unapproved fixture operation')
            fixtures.append(stmt + ';\n')
    # Table is created without IF NOT EXISTS to refuse a repeated import.
    # Always use a stop-on-first-error client and independently verify emptiness.
    # Marker row added last; never activate a partly populated schema.
    header = """-- TP-HR Core Staging v1 / MariaDB 10.11
-- Fresh tphrstaging ONLY. Never import via root or a production DB user.
USE tphrstaging;
CREATE TABLE tphr_stage_install_guard (
 version VARCHAR(32) PRIMARY KEY,
 installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
"""
    result = (header + identity + '\n' + base + '\n' + planned + '\n'
        + '\n'.join(data) + '\n' + ''.join(fixtures)
        + "INSERT INTO hr_org_mutex (id) VALUES (1);\n"
        + "INSERT INTO tphr_stage_install_guard (version) VALUES ('core-v1');\n")
    if re.search(r'\btp_crm\b', result, re.I):
        raise ValueError('Unexpected production DB reference')
    return result


if __name__ == '__main__':
    if len(sys.argv) != 1:
        sys.exit('No arguments; output is fixed to tphrstaging')
    try:
        sys.stdout.write(render())
    except (OSError, ValueError, IndexError, KeyError) as e:
        sys.exit('Core schema render refused: ' + str(e))
