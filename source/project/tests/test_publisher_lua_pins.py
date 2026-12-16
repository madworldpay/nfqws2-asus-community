"""Integrity checks for the stock Lua references in a portable profile."""
import hashlib
import io
import json
from pathlib import Path
import runpy
import tarfile
import tempfile
import unittest

PUBLISHER = Path(__file__).resolve().parents[1] / 'profile-catalog/publish.py'
read_pins = runpy.run_path(str(PUBLISHER))['packaged_lua_pins']


class PublisherLuaPinsTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        (self.root/'sources').mkdir()
        (self.root/'metadata').mkdir()
        self.name = 'zapret-lib.lua'
        self.payload = b'-- fixture\n'
        self.sha = hashlib.sha256(self.payload).hexdigest()

    def fixture(self, copies=1):
        obj = io.BytesIO()
        with tarfile.open(fileobj=obj, mode='w:gz') as archive:
            for _ in range(copies):
                entry = tarfile.TarInfo('lua/' + self.name)
                entry.size = len(self.payload)
                archive.addfile(entry, io.BytesIO(self.payload))
        raw = obj.getvalue()
        (self.root/'sources/core.tar.gz').write_bytes(raw)
        return {'asset': 'core.tar.gz', 'sha256': hashlib.sha256(raw).hexdigest(),
                'members': {'lua/' + self.name: self.sha}}

    def check(self, manifest):
        (self.root/'metadata/engine-provenance.json').write_text(json.dumps(manifest))
        return read_pins(self.root, {self.name})

    def test_current_and_legacy_match_the_same_payload(self):
        expected = {self.name: (self.sha, len(self.payload))}
        self.assertEqual(self.check(self.fixture()), expected)
        self.assertEqual(self.check({'lua_resources': {self.name: {
            'sha256': self.sha, 'bytes': len(self.payload)}}}), expected)

    def test_rejects_bad_archive_digest(self):
        with self.assertRaisesRegex(ValueError, 'archive'):
            self.check(dict(self.fixture(), sha256='0'*64))

    def test_rejects_bad_member_even_with_legacy_fallback(self):
        with self.assertRaisesRegex(ValueError, 'member'):
            self.check(dict(self.fixture(), members={'lua/' + self.name: '0'*64},
                            lua_resources={self.name: {'sha256': self.sha, 'bytes': len(self.payload)}}))

    def test_rejects_missing_or_duplicated_lua_member(self):
        for copies in (0, 2):
            with self.subTest(copies=copies), self.assertRaises(ValueError):
                self.check(self.fixture(copies))

    def test_refuses_parent_directory(self):
        with self.assertRaisesRegex(ValueError, 'asset path'):
            self.check(dict(self.fixture(), asset='../core.tar.gz'))
