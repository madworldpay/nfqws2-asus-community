"""Keep CLI, panel error identifiers and both published guides in sync."""
import json
import sys
import re
import subprocess
import unittest

import error_guide as guide


class ErrorCatalogTest(unittest.TestCase):
    def test_tables_match_the_shipped_catalog(self):
        guide.sync()
        for lang in ["ru", "en"]:
            rows = guide.table(lang).splitlines()[2:]
            self.assertEqual(len(rows), sum(len(x["codes"]) for x in guide.catalog.values()))
            self.assertTrue(all(line.count("|") == 4 for line in rows))

    def test_unmapped_error_is_detected_even_if_another_group_has_that_code(self):
        update = guide.catalog["update"]["codes"]
        old = update.pop("invalid_request")
        try:
            self.assertIn("invalid_request", guide.catalog["mtproto"]["codes"])
            with self.assertRaisesRegex(ValueError, "missing service codes"):
                guide.check_emitted_codes()
        finally:
            update["invalid_request"] = old

    def test_same_code_can_have_different_recovery_steps(self):
        self.assertNotEqual(guide.catalog["dns"]["codes"]["busy"], guide.catalog["ark"]["codes"]["busy"])
        for lang in ("ru", "en"):
            text = json.loads((guide.src / "translations" / (lang+".json")).read_text())
            self.assertIn("unknown", text["diagnosis"])
            self.assertIn("download_failed", text["package_update"])

    def test_search_is_scoped_and_never_echoes_unknown_text(self):
        def lookup(name):
            return subprocess.run([sys.executable, str(guide.project / "tests/error_guide.py"),
                                   "--code", name], capture_output=True, text=True, timeout=5)

        self.assertIn("Обновление", lookup("  DOWNLOAD_FAILED ").stdout)
        self.assertIn("install_download", lookup(" [INSTALL_DOWNLOAD] ").stdout)
        busy = lookup("busy")
        self.assertEqual(busy.returncode, 0)
        self.assertIn("SmartDNS", busy.stdout)
        self.assertIn("MTProto", busy.stdout)
        missing = lookup("https://user:PRIVATE@192.0.2.7/")
        self.assertEqual(missing.returncode, 1)
        self.assertNotIn("PRIVATE", missing.stdout + missing.stderr)
        self.assertIn("ID", missing.stdout)

    def test_installer_preserves_exit_code_and_does_not_invent_a_cause(self):
        # Exercise only the failure formatter. No installer body is evaluated.
        scripts = [
            (guide.root / "install.sh", "fail"),
            (guide.root / "install.sh", "worker_fail"),
            (guide.project / "openwrt/install-entry.sh", "nfqws_native_fail"),
            (guide.project.parent / "installer/keenetic-offline-install.sh", "fail"),
        ]
        for path, name in scripts:
            lines = [line for line in path.read_text().splitlines() if line.startswith(name+"()")]
            self.assertTrue(lines)
            for line in lines:
                for value, expected in (("Unclassified", "install_unknown"), ("[install_temp] Temp", "install_temp")):
                    command = line + '\n' + name + ' "$1"'
                    result = subprocess.run(["sh", "-uc", "NFQWS_NATIVE_WORK=\n"+command, "test", value],
                                            text=True, capture_output=True, timeout=3)
                    self.assertEqual(result.returncode, 1)
                    self.assertEqual(result.stdout, "")
                    self.assertEqual(re.findall(r"\[(install_[a-z_]+)\]", result.stderr), [expected])
                    self.assertIn(value, result.stderr)


if __name__ == "__main__":
    unittest.main()
